<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

use EnrolmentSync\Db\Database;
use EnrolmentSync\Db\PgEnrolments;
use EnrolmentSync\Db\Schema;

/**
 * The single import core used by the CLI, the HTTP API and the MCP server.
 *
 * Every apply runs in one transaction holding a PostgreSQL advisory lock, so
 * concurrent imports queue (up to a timeout) instead of interleaving, and a
 * failure part-way leaves the database exactly as it was.
 *
 * A revision counter is bumped by every apply that changes data. A preview
 * records the revision it saw; applying with that revision refuses to run if
 * anything changed in between, so what was previewed is what gets applied.
 */
final class ImportService
{
    private const LOCK_KEY = 'enrolment-sync:import';

    public function __construct(
        private readonly Database $db,
        private readonly ImportPlanner $planner,
        private readonly int $lockTimeoutMs,
        private readonly int $batchSize = 1000,
    ) {
    }

    public function preview(string $path, PlanListener $listener): ImportReport
    {
        $sha256 = self::sha256($path);
        try {
            if (!Schema::exists($this->db)) {
                $summary = $this->planner->plan($path, new EmptyEnrolments(), $listener);

                return new ImportReport($summary, false, 0, 0, $sha256, schemaMissing: true);
            }

            // One snapshot for the whole plan, without blocking writers.
            return $this->db->transaction(function () use ($path, $listener, $sha256): ImportReport {
                $revision = $this->revision();
                $summary = $this->planner->plan($path, new PgEnrolments($this->db), $listener);

                return new ImportReport($summary, false, $revision, $revision, $sha256);
            }, 'BEGIN ISOLATION LEVEL REPEATABLE READ READ ONLY');
        } catch (\PDOException $e) {
            throw ImportFailed::database($e);
        }
    }

    /**
     * @param int|null $expectedRevision the revision a preview saw; null applies
     *                                   whatever the current state is (CLI import)
     */
    public function apply(string $path, PlanListener $listener, ?int $expectedRevision = null, ?string $fileName = null): ImportReport
    {
        $sha256 = self::sha256($path);
        $startedAt = gmdate('Y-m-d\TH:i:s\Z');
        try {
            if (!Schema::exists($this->db)) {
                throw ImportFailed::schemaMissing();
            }

            return $this->db->transaction(function () use ($path, $listener, $expectedRevision, $sha256, $startedAt, $fileName): ImportReport {
                $this->acquireLock();
                $before = $this->revision();
                if ($expectedRevision !== null && $expectedRevision !== $before) {
                    throw ImportFailed::previewOutdated($expectedRevision, $before);
                }

                $enrolments = new PgEnrolments($this->db);
                $writer = new ApplyingListener($enrolments, $listener, $this->batchSize);
                $summary = $this->planner->plan($path, $enrolments, $writer);

                $after = $before;
                if ($writer->written > 0 || $writer->deleted > 0) {
                    $after = (int) $this->db->pdo()
                        ->query('UPDATE sync_state SET revision = revision + 1, updated_at = now() WHERE id = 1 RETURNING revision')
                        ?->fetchColumn();
                }
                $this->recordRun($fileName ?? basename($path), $sha256, $after, $summary, $startedAt, $writer);

                return new ImportReport($summary, true, $before, $after, $sha256);
            });
        } catch (\PDOException $e) {
            if ($e->getCode() === '55P03') {
                throw ImportFailed::inProgress($this->lockTimeoutMs, $e);
            }
            throw ImportFailed::database($e);
        }
    }

    public function currentRevision(): int
    {
        return Schema::exists($this->db) ? $this->revision() : 0;
    }

    private function acquireLock(): void
    {
        $pdo = $this->db->pdo();
        $pdo->exec(sprintf("SET LOCAL lock_timeout = '%dms'", $this->lockTimeoutMs));
        $statement = $pdo->prepare('SELECT pg_advisory_xact_lock(hashtext(:key))');
        $statement->execute(['key' => self::LOCK_KEY]);
    }

    private function revision(): int
    {
        return (int) $this->db->pdo()->query('SELECT revision FROM sync_state WHERE id = 1')?->fetchColumn();
    }

    private function recordRun(string $fileName, string $sha256, int $revision, PlanSummary $summary, string $startedAt, ApplyingListener $writer): void
    {
        $statement = $this->db->pdo()->prepare(<<<'SQL'
            INSERT INTO import_runs (file_name, file_sha256, revision, summary, started_at)
            VALUES (:file_name, :sha256, :revision, CAST(:summary AS jsonb), :started_at)
            SQL);
        $statement->execute([
            'file_name' => $fileName,
            'sha256' => $sha256,
            'revision' => $revision,
            'summary' => json_encode($summary->toArray() + [
                'written' => $writer->written,
                'deleted' => $writer->deleted,
            ], JSON_THROW_ON_ERROR),
            'started_at' => $startedAt,
        ]);
    }

    private static function sha256(string $path): string
    {
        $hash = is_file($path) && is_readable($path) ? hash_file('sha256', $path) : false;

        return $hash === false ? '' : $hash;
    }
}
