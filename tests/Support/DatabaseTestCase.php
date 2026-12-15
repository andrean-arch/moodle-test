<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Support;

use EnrolmentSync\Config;
use EnrolmentSync\ConfigException;
use EnrolmentSync\Db\Database;
use EnrolmentSync\Db\DatabaseException;
use EnrolmentSync\Db\Schema;
use EnrolmentSync\Import\ImportPlanner;
use EnrolmentSync\Import\ImportService;
use EnrolmentSync\Import\RowValidator;
use PHPUnit\Framework\TestCase;

/**
 * Runs against a dedicated test database (TEST_DB_NAME, default sync_test),
 * created on first use and wiped before every test. Skipped when PostgreSQL is
 * not reachable so the unit suite still runs anywhere.
 */
abstract class DatabaseTestCase extends TestCase
{
    use TempFiles;

    protected Config $config;
    protected Database $db;

    protected function setUp(): void
    {
        try {
            $base = Config::fromEnvironment();
        } catch (ConfigException $e) {
            self::markTestSkipped('Database not configured: ' . $e->getMessage());
        }
        $testName = getenv('TEST_DB_NAME') ?: 'sync_test';
        if ($testName === $base->dbName) {
            self::fail('TEST_DB_NAME must differ from DB_NAME: the tests wipe their database.');
        }
        $this->config = $base->withDatabaseName($testName);

        try {
            $this->db = $this->connectCreatingDatabase($base, $testName);
        } catch (DatabaseException $e) {
            self::markTestSkipped('PostgreSQL unavailable: ' . $e->getMessage());
        }

        $this->db->pdo()->exec('DROP VIEW IF EXISTS people; DROP TABLE IF EXISTS enrolments, sync_state, import_runs');
        Schema::create($this->db);
    }

    protected function service(int $lockTimeoutMs = 2000, int $chunkSize = 1000): ImportService
    {
        return new ImportService(
            $this->db,
            new ImportPlanner(RowValidator::forTimezone('Pacific/Auckland'), $chunkSize),
            $lockTimeoutMs,
            $chunkSize,
        );
    }

    /** @return list<array<string, mixed>> */
    protected function enrolmentsSnapshot(): array
    {
        return $this->db->pdo()->query(
            'SELECT email, course_code, first_name, last_name, role, status, starts_at, ends_at, source_updated_at, updated_at
             FROM enrolments ORDER BY email, course_code',
        )?->fetchAll() ?: [];
    }

    private function connectCreatingDatabase(Config $base, string $testName): Database
    {
        try {
            return Database::connect($this->config);
        } catch (DatabaseException $e) {
            if (!str_contains($e->getMessage(), 'does not exist')) {
                throw $e;
            }
        }
        Database::connect($base)->pdo()->exec(sprintf('CREATE DATABASE "%s"', str_replace('"', '', $testName)));

        return Database::connect($this->config);
    }
}
