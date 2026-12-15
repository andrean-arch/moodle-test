<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Unit\Import;

use EnrolmentSync\Csv\CsvException;
use EnrolmentSync\Import\Enrolment;
use EnrolmentSync\Import\ImportPlanner;
use EnrolmentSync\Import\RowValidator;
use EnrolmentSync\Tests\Support\CollectingListener;
use EnrolmentSync\Tests\Support\CsvFixture;
use EnrolmentSync\Tests\Support\InMemoryEnrolments;
use EnrolmentSync\Tests\Support\TempFiles;
use PHPUnit\Framework\TestCase;

final class ImportPlannerTest extends TestCase
{
    use TempFiles;

    private InMemoryEnrolments $stored;

    protected function setUp(): void
    {
        $this->stored = new InMemoryEnrolments();
    }

    public function testSampleFileAgainstEmptyDatabase(): void
    {
        $listener = $this->plan(dirname(__DIR__, 3) . '/sample/enrolments_sample.csv');

        $notCreated = array_values(array_filter($listener->compact(), static fn (string $r): bool => !str_ends_with($r, ':create:ok')));
        self::assertSame([
            '5:skip:invalid_email',
            '10:skip:missing_field',
            '15:conflict:role_conflict_in_file',
            '16:conflict:role_conflict_in_file',
        ], $notCreated);
        self::assertCount(36, $listener->rows);
    }

    public function testLaterRowWithSameKeyIsDuplicateAndFirstWins(): void
    {
        $listener = $this->planRows([
            ['first_name' => 'First'],
            ['first_name' => 'Same time'],
            ['first_name' => 'Newer', 'source_updated_at' => '2026-02-05T08:00:00'],
        ]);

        self::assertSame(['1:create:ok', '2:skip:duplicate_in_file', '3:skip:duplicate_in_file'], $listener->compact());
        self::assertStringContainsString('line 1', $listener->rows[1]->message);
    }

    public function testLaterRowWithOlderSourceIsStale(): void
    {
        $listener = $this->planRows([
            [],
            ['source_updated_at' => '2026-01-01T08:00:00'],
        ]);

        self::assertSame(['1:create:ok', '2:skip:stale_source'], $listener->compact());
    }

    public function testEmailCaseDoesNotCreateASecondPerson(): void
    {
        $listener = $this->planRows([[], ['email' => 'ANN@Example.com']]);

        self::assertSame(['1:create:ok', '2:skip:duplicate_in_file'], $listener->compact());
    }

    public function testEveryRowOfARoleConflictIsAConflictIncludingEarlierAndDuplicateRows(): void
    {
        $listener = $this->planRows([
            ['role' => 'teacher'],
            ['course_code' => 'BIO150'],
            ['role' => 'student'],
            ['role' => 'teacher'],
        ]);

        self::assertSame([
            '1:conflict:role_conflict_in_file',
            '2:create:ok',
            '3:conflict:role_conflict_in_file',
            '4:conflict:role_conflict_in_file',
        ], $listener->compact());
    }

    public function testInvalidRowsTakeNoPartInFileChecks(): void
    {
        $listener = $this->planRows([
            ['role' => 'teacher', 'starts_at' => 'not a date'],
            ['role' => 'student'],
            ['role' => 'student', 'ends_at' => '2020-01-01T00:00:00'],
        ]);

        self::assertSame(['1:skip:bad_date', '2:create:ok', '3:skip:ends_before_start'], $listener->compact());
    }

    public function testComparesWithStoredData(): void
    {
        $this->stored->add($this->enrolment('same@example.com'));
        $this->stored->add($this->enrolment('changed@example.com'));
        $this->stored->add($this->enrolment('newer@example.com', sourceUpdatedAt: '2026-06-01T00:00:00Z'));
        $this->stored->add($this->enrolment('touched@example.com'));

        $listener = $this->planRows([
            ['email' => 'same@example.com'],
            ['email' => 'changed@example.com', 'status' => 'suspended', 'source_updated_at' => '2026-02-02T08:00:00'],
            ['email' => 'newer@example.com', 'status' => 'suspended', 'source_updated_at' => '2026-03-01T08:00:00'],
            ['email' => 'touched@example.com', 'source_updated_at' => '2026-02-03T08:00:00'],
            ['email' => 'brand-new@example.com'],
        ]);

        self::assertSame([
            '1:unchanged:ok',
            '2:update:ok',
            '3:skip:stale_source',
            '4:update:ok',
            '5:create:ok',
        ], $listener->compact());
        self::assertSame(['active', 'suspended'], $listener->rows[1]->changes['status']);
        self::assertSame(['source_updated_at'], array_keys($listener->rows[3]->changes));
    }

    public function testStoredEnrolmentsMissingFromTheFileAreReportedForRemoval(): void
    {
        $this->stored->add($this->enrolment('kept@example.com'));
        $this->stored->add($this->enrolment('gone@example.com'));
        $this->stored->add($this->enrolment('invalid-row@example.com'));

        $listener = $this->planRows([
            ['email' => 'kept@example.com'],
            ['email' => 'invalid-row@example.com', 'starts_at' => 'garbage'],
        ]);

        self::assertSame(['gone@example.com'], array_map(static fn ($r): string => $r->email, $listener->removals));
        self::assertSame(1, $listener->summary?->removals);
    }

    public function testRowOrderIsPreservedAcrossLookupChunks(): void
    {
        $rows = [];
        for ($i = 1; $i <= 7; $i++) {
            $rows[] = ['email' => "u{$i}@example.com"];
            $rows[] = ['email' => "u{$i}@example.com"];
        }

        $listener = $this->planRows($rows, chunkSize: 2);

        self::assertSame(range(1, 14), array_map(static fn ($o): int => $o->line, $listener->rows));
        self::assertSame(7, $listener->summary?->actions['create']);
        self::assertSame(7, $listener->summary?->reasons['duplicate_in_file']);
    }

    public function testFileLevelProblemsAreThrownBeforeAnyRowIsReported(): void
    {
        $this->expectException(CsvException::class);

        $this->plan($this->tempFile("email,first_name\nx@example.com,X\n"));
    }

    public function testAFileWithAHeaderButNoRowsIsRefusedRatherThanDeletingEverything(): void
    {
        $this->stored->add($this->enrolment('kept@example.com'));
        $header = implode(',', RowValidator::COLUMNS);

        try {
            $this->plan($this->tempFile($header . "\r\n\r\n"));
            self::fail('A header-only file must not be planned.');
        } catch (CsvException $e) {
            self::assertStringContainsString('no data rows', $e->getMessage());
        }
    }

    /** @param list<array<string, string>> $rows */
    private function planRows(array $rows, int $chunkSize = 1000): CollectingListener
    {
        return $this->plan($this->tempFile(CsvFixture::csv($rows)), $chunkSize);
    }

    private function plan(string $path, int $chunkSize = 1000): CollectingListener
    {
        $listener = new CollectingListener();
        (new ImportPlanner(RowValidator::forTimezone('Pacific/Auckland'), $chunkSize))->plan($path, $this->stored, $listener);

        return $listener;
    }

    private function enrolment(string $email, string $sourceUpdatedAt = '2026-01-31T19:00:00Z'): Enrolment
    {
        $utc = new \DateTimeZone('UTC');

        return new Enrolment(
            email: $email,
            courseCode: 'CS101',
            firstName: 'Ann',
            lastName: 'Lee',
            role: 'student',
            status: 'active',
            startsAt: new \DateTimeImmutable('2026-02-28T20:00:00Z', $utc),
            endsAt: new \DateTimeImmutable('2026-11-01T04:00:00Z', $utc),
            sourceUpdatedAt: new \DateTimeImmutable($sourceUpdatedAt, $utc),
        );
    }
}
