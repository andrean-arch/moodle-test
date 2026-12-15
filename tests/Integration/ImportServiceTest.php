<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Integration;

use EnrolmentSync\Db\Database;
use EnrolmentSync\Import\ImportFailed;
use EnrolmentSync\Tests\Support\CollectingListener;
use EnrolmentSync\Tests\Support\CsvFixture;
use EnrolmentSync\Tests\Support\DatabaseTestCase;

final class ImportServiceTest extends DatabaseTestCase
{
    private const SAMPLE = __DIR__ . '/../../sample/enrolments_sample.csv';

    public function testApplyingTheSampleStoresValidRowsInUtc(): void
    {
        $report = $this->service()->apply(self::SAMPLE, new CollectingListener());

        self::assertTrue($report->applied);
        self::assertSame(32, $report->summary->actions['create']);
        self::assertSame(1, $report->revisionAfter);
        $row = $this->db->pdo()->query(
            "SELECT first_name, to_char(starts_at AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS') AS starts_utc
             FROM enrolments WHERE email = 'user1@example.com'",
        )?->fetch();
        // 2026-03-11T09:00 in Auckland is NZDT (+13).
        self::assertSame(['first_name' => 'Linh', 'starts_utc' => '2026-03-10T20:00:00'], $row);
    }

    public function testImportingTheSameFileTwiceChangesNothingTheSecondTime(): void
    {
        $this->service()->apply(self::SAMPLE, new CollectingListener());
        $before = $this->enrolmentsSnapshot();

        $second = $this->service()->apply(self::SAMPLE, new CollectingListener());

        self::assertSame(0, $second->summary->actions['create']);
        self::assertSame(0, $second->summary->actions['update']);
        self::assertSame(32, $second->summary->actions['unchanged']);
        self::assertSame(0, $second->summary->removals);
        self::assertSame($second->revisionBefore, $second->revisionAfter);
        self::assertSame($before, $this->enrolmentsSnapshot());
    }

    public function testPreviewDoesNotModifyTheDatabase(): void
    {
        $this->service()->apply($this->tempFile(CsvFixture::csv([['email' => 'old@example.com']])), new CollectingListener());
        $before = $this->enrolmentsSnapshot();

        $listener = new CollectingListener();
        $report = $this->service()->preview(self::SAMPLE, $listener);

        self::assertFalse($report->applied);
        self::assertSame(32, $report->summary->actions['create']);
        self::assertSame(['old@example.com'], array_map(static fn ($r): string => $r->email, $listener->removals));
        self::assertSame($before, $this->enrolmentsSnapshot());
        self::assertSame(1, $this->service()->currentRevision());
    }

    public function testOlderSourceNeverOverwritesNewerStoredData(): void
    {
        $this->service()->apply($this->tempFile(CsvFixture::csv([
            ['status' => 'suspended', 'source_updated_at' => '2026-05-01T08:00:00'],
        ])), new CollectingListener());

        $listener = new CollectingListener();
        $this->service()->apply($this->tempFile(CsvFixture::csv([
            ['status' => 'active', 'source_updated_at' => '2026-04-01T08:00:00'],
        ])), $listener);

        self::assertSame(['1:skip:stale_source'], $listener->compact());
        self::assertSame('suspended', $this->db->pdo()->query('SELECT status FROM enrolments')?->fetchColumn());
    }

    public function testApplyMakesTheDatabaseMatchTheFile(): void
    {
        $this->service()->apply($this->tempFile(CsvFixture::csv([
            ['email' => 'stays@example.com'],
            ['email' => 'leaves@example.com'],
            ['email' => 'changes@example.com'],
        ])), new CollectingListener());

        $report = $this->service()->apply($this->tempFile(CsvFixture::csv([
            ['email' => 'stays@example.com'],
            ['email' => 'changes@example.com', 'role' => 'teacher', 'source_updated_at' => '2026-02-02T08:00:00'],
            ['email' => 'arrives@example.com'],
        ])), new CollectingListener());

        self::assertSame(1, $report->summary->removals);
        self::assertSame(
            [['email' => 'arrives@example.com', 'role' => 'student'], ['email' => 'changes@example.com', 'role' => 'teacher'], ['email' => 'stays@example.com', 'role' => 'student']],
            $this->db->pdo()->query('SELECT email, role FROM enrolments ORDER BY email')?->fetchAll(),
        );
    }

    public function testApplyRefusesWhenDataChangedSincePreview(): void
    {
        $file = $this->tempFile(CsvFixture::csv([[]]));
        $preview = $this->service()->preview($file, new CollectingListener());
        $this->service()->apply($this->tempFile(CsvFixture::csv([['email' => 'other@example.com']])), new CollectingListener());

        try {
            $this->service()->apply($file, new CollectingListener(), $preview->revisionAfter);
            self::fail('Expected the outdated preview to be refused.');
        } catch (ImportFailed $e) {
            self::assertSame(ImportFailed::PREVIEW_OUTDATED, $e->errorCode);
        }
        self::assertSame(['other@example.com'], $this->db->pdo()->query('SELECT email FROM enrolments')?->fetchAll(\PDO::FETCH_COLUMN));
    }

    public function testConcurrentImportWaitsForTheLockThenGivesUpWithoutWriting(): void
    {
        $other = Database::connect($this->config);
        $other->pdo()->exec('BEGIN');
        $other->pdo()->exec("SELECT pg_advisory_xact_lock(hashtext('enrolment-sync:import'))");

        try {
            $this->service(lockTimeoutMs: 200)->apply(self::SAMPLE, new CollectingListener());
            self::fail('Expected the import to give up waiting for the lock.');
        } catch (ImportFailed $e) {
            self::assertSame(ImportFailed::IN_PROGRESS, $e->errorCode);
        } finally {
            $other->pdo()->exec('ROLLBACK');
        }

        self::assertSame([], $this->enrolmentsSnapshot());
        self::assertSame(0, $this->service()->currentRevision());
    }

    public function testFailedApplyRollsBackEverything(): void
    {
        // A constraint PHP knows nothing about makes the second write batch fail
        // after the first has already been written inside the transaction.
        $this->db->pdo()->exec('ALTER TABLE enrolments ADD CONSTRAINT no_bio CHECK (course_code <> \'BIO150\')');

        try {
            $this->service(chunkSize: 1)->apply(self::SAMPLE, new CollectingListener());
            self::fail('Expected a database error.');
        } catch (ImportFailed $e) {
            self::assertSame(ImportFailed::DATABASE_ERROR, $e->errorCode);
        }

        self::assertSame([], $this->enrolmentsSnapshot());
        self::assertSame(0, (int) $this->db->pdo()->query('SELECT count(*) FROM import_runs')?->fetchColumn());
    }

    public function testPreviewWorksBeforeTheSchemaExists(): void
    {
        $this->db->pdo()->exec('DROP VIEW people; DROP TABLE enrolments, sync_state, import_runs');

        $report = $this->service()->preview(self::SAMPLE, new CollectingListener());

        self::assertTrue($report->schemaMissing);
        self::assertSame(32, $report->summary->actions['create']);
    }

    public function testRunsAreRecorded(): void
    {
        $this->service()->apply(self::SAMPLE, new CollectingListener(), fileName: 'sis-export.csv');

        $run = $this->db->pdo()->query('SELECT file_name, revision, summary FROM import_runs')?->fetch();

        self::assertIsArray($run);
        self::assertSame('sis-export.csv', $run['file_name']);
        self::assertSame(32, json_decode((string) $run['summary'], true)['written']);
    }
}
