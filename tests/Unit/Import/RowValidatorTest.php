<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Unit\Import;

use EnrolmentSync\Csv\CsvRecord;
use EnrolmentSync\Import\Reason;
use EnrolmentSync\Import\RowValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RowValidatorTest extends TestCase
{
    private const VALID = [
        'email' => ' Jane.Doe@Example.com ',
        'first_name' => ' Jane ',
        'last_name' => 'Doe',
        'course_code' => 'cs101',
        'role' => 'Student',
        'starts_at' => '2026-03-11T09:00:00',
        'ends_at' => '2026-11-11T17:00:00',
        'status' => 'ACTIVE',
        'source_updated_at' => '2026-02-11T08:00:00',
        'notes' => '',
    ];

    public function testValidRowIsNormalised(): void
    {
        $result = $this->validate([]);

        self::assertTrue($result->isValid());
        $enrolment = $result->enrolment;
        self::assertNotNull($enrolment);
        self::assertSame('jane.doe@example.com', $enrolment->email);
        self::assertSame('CS101', $enrolment->courseCode);
        self::assertSame('Jane', $enrolment->firstName);
        self::assertSame('student', $enrolment->role);
        self::assertSame('active', $enrolment->status);
        self::assertSame('2026-03-10T20:00:00Z', $enrolment->startsAt->format('Y-m-d\TH:i:s\Z'));
    }

    /** @return iterable<string, array{array<string,string>, Reason}> */
    public static function invalidRows(): iterable
    {
        yield 'empty last name' => [['last_name' => ''], Reason::MissingField];
        yield 'whitespace-only course' => [['course_code' => "  \u{00A0}"], Reason::MissingField];
        yield 'missing source_updated_at' => [['source_updated_at' => ''], Reason::MissingField];
        yield 'unknown role' => [['role' => 'tutor'], Reason::MissingField];
        yield 'unknown status' => [['status' => 'inactive'], Reason::MissingField];
        yield 'invalid email' => [['email' => 'john@example.com@example.com'], Reason::InvalidEmail];
        yield 'bad start date' => [['starts_at' => '11/03/2026'], Reason::BadDate];
        yield 'bad source date' => [['source_updated_at' => '2026-13-01T00:00:00'], Reason::BadDate];
        yield 'ends before start' => [['ends_at' => '2026-03-10T09:00:00'], Reason::EndsBeforeStart];
        yield 'missing beats invalid email' => [['email' => 'nope', 'first_name' => ''], Reason::MissingField];
        yield 'invalid email beats bad date' => [['email' => 'nope', 'starts_at' => 'x'], Reason::InvalidEmail];
        yield 'bad date beats ends before start' => [['source_updated_at' => 'x', 'ends_at' => '2026-01-01T00:00:00'], Reason::BadDate];
    }

    /** @param array<string,string> $overrides */
    #[DataProvider('invalidRows')]
    public function testInvalidRowsReportTheHighestPriorityReason(array $overrides, Reason $expected): void
    {
        $result = $this->validate($overrides);

        self::assertFalse($result->isValid());
        self::assertSame($expected, $result->reason);
    }

    public function testEveryProblemIsListedInTheMessage(): void
    {
        $result = $this->validate(['first_name' => '', 'email' => 'nope', 'starts_at' => 'tomorrow']);

        self::assertSame(
            "first_name is empty; email 'nope' is not a valid address; starts_at 'tomorrow' is not an ISO-8601 date-time (expected YYYY-MM-DDTHH:MM:SS)",
            $result->message(),
        );
    }

    public function testEndsEqualToStartIsAllowed(): void
    {
        self::assertTrue($this->validate(['ends_at' => self::VALID['starts_at']])->isValid());
    }

    public function testInvalidRowKeepsIdentityKeyWhenEmailAndCourseAreUsable(): void
    {
        self::assertNotNull($this->validate(['starts_at' => 'x'])->identityKey);
        self::assertNull($this->validate(['email' => 'nope'])->identityKey);
    }

    public function testShortRowExplainsMissingColumns(): void
    {
        $fields = array_fill_keys(array_keys(self::VALID), '');
        $fields['email'] = 'a@example.com';
        $record = new CsvRecord(1, $fields, 1);

        $result = RowValidator::forTimezone('Pacific/Auckland')->validate($record);

        self::assertSame(Reason::MissingField, $result->reason);
        self::assertStringContainsString('first_name is missing (row has only 1 of 10 fields)', $result->message());
    }

    /** @param array<string,string> $overrides */
    private function validate(array $overrides): \EnrolmentSync\Import\ValidationResult
    {
        $fields = array_merge(self::VALID, $overrides);

        return RowValidator::forTimezone('Pacific/Auckland')->validate(new CsvRecord(1, $fields, count($fields)));
    }
}
