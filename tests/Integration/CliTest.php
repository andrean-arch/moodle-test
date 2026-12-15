<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Integration;

use EnrolmentSync\Cli\Application;
use EnrolmentSync\Config;
use EnrolmentSync\Services;
use EnrolmentSync\Tests\Support\CsvFixture;
use EnrolmentSync\Tests\Support\DatabaseTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class CliTest extends DatabaseTestCase
{
    private const SAMPLE = __DIR__ . '/../../sample/enrolments_sample.csv';

    /** @var resource */
    private $stdout;
    /** @var resource */
    private $stderr;

    public function testDryRunJsonMatchesTheContractExactly(): void
    {
        [$code, $stdout] = $this->runCli(['import', '--file', self::SAMPLE, '--dry-run', '--format=json']);

        self::assertSame(Application::OK, $code);
        self::assertSame(file_get_contents(__DIR__ . '/../fixtures/sample_dry_run.json'), $stdout);
    }

    public function testRealBinaryAgainstAnEmptyDatabase(): void
    {
        $process = proc_open(
            [PHP_BINARY, '-d', 'memory_limit=128M', __DIR__ . '/../../bin/sync', 'import', '--file', self::SAMPLE, '--dry-run', '--format', 'json'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            ['DB_NAME' => $this->config->dbName, 'DB_PORT' => (string) $this->config->dbPort] + getenv(),
        );
        self::assertIsResource($process);
        $stdout = stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);

        self::assertSame(0, proc_close($process));
        $decoded = json_decode((string) $stdout, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['rows'], array_keys($decoded));
        self::assertSame(['line' => 5, 'action' => 'skip', 'reason' => 'invalid_email'], $decoded['rows'][4]);
    }

    public function testDryRunDoesNotModifyTheDatabase(): void
    {
        $this->runCli(['import', '--file', self::SAMPLE, '--dry-run']);

        self::assertSame([], $this->enrolmentsSnapshot());
        self::assertSame(0, (int) $this->db->pdo()->query('SELECT count(*) FROM import_runs')?->fetchColumn());
    }

    public function testImportThenReimportReportsUnchangedRows(): void
    {
        [$first] = $this->runCli(['import', '--file', self::SAMPLE]);
        [$second, $stdout, $stderr] = $this->runCli(['import', '--file', self::SAMPLE, '--format', 'text']);

        self::assertSame(Application::OK, $first);
        self::assertSame(Application::OK, $second);
        self::assertStringContainsString('line 1      unchanged ok', $stdout);
        self::assertStringContainsString('create 0, update 0, unchanged 32', $stderr);
    }

    public function testRejectsFileListsRowsThatNeedFixing(): void
    {
        $rejects = $this->tempFile('');

        $this->runCli(['import', '--file', self::SAMPLE, '--dry-run', '--rejects', $rejects]);

        $lines = array_map(static fn (string $l): array => str_getcsv($l, ',', '"', ''), file($rejects, FILE_IGNORE_NEW_LINES) ?: []);
        self::assertSame(['line', 'action', 'reason', 'message', 'email'], array_slice($lines[0], 0, 5));
        self::assertSame(['5', '10', '15', '16'], array_column(array_slice($lines, 1), 0));
        self::assertSame('john@example.com@example.com', $lines[1][4]);
    }

    /** @return iterable<string, array{list<string>, string}> */
    public static function usageErrors(): iterable
    {
        yield 'no command' => [[], 'Usage:'];
        yield 'unknown command' => [['sync-all'], 'Unknown command "sync-all"'];
        yield 'missing file' => [['import', '--dry-run'], 'import needs --file'];
        yield 'file without value' => [['import', '--file'], 'needs a value'];
        yield 'typo in flag' => [['import', '--file', 'x.csv', '--dryrun'], 'Unknown option "--dryrun"'];
        yield 'flag with value' => [['import', '--file', 'x.csv', '--dry-run=no'], 'does not take a value'];
        yield 'bad format' => [['import', '--file', 'x.csv', '--format=xml'], '--format must be json or text'];
        yield 'repeated option' => [['import', '--file', 'a.csv', '--file', 'b.csv'], 'more than once'];
        yield 'stray argument' => [['import', 'x.csv'], 'Unexpected argument "x.csv"'];
    }

    /** @param list<string> $argv */
    #[DataProvider('usageErrors')]
    public function testInvalidArgumentsExitWithUsageError(array $argv, string $message): void
    {
        [$code, $stdout, $stderr] = $this->runCli($argv);

        self::assertSame(Application::USAGE, $code);
        self::assertSame('', $stdout);
        self::assertStringContainsString($message, $stderr);
    }

    /** @return iterable<string, array{string, string}> */
    public static function badFiles(): iterable
    {
        yield 'empty file' => ['', 'is empty'];
        yield 'wrong header' => ["name,course\nAnn,CS101\n", 'missing required column(s)'];
    }

    #[DataProvider('badFiles')]
    public function testUnusableFilesFailWithoutPartialOutput(string $contents, string $message): void
    {
        [$code, $stdout, $stderr] = $this->runCli(['import', '--file', $this->tempFile($contents), '--format=json']);

        self::assertSame(Application::FAILED, $code);
        self::assertSame('', $stdout);
        self::assertStringContainsString($message, $stderr);
    }

    public function testMissingFileFails(): void
    {
        [$code, , $stderr] = $this->runCli(['import', '--file', '/no/such/file.csv', '--dry-run']);

        self::assertSame(Application::FAILED, $code);
        self::assertStringContainsString('does not exist', $stderr);
    }

    public function testUnreachableDatabaseFailsClearlyWithoutLeakingThePassword(): void
    {
        $config = new Config('127.0.0.1', 1, 'nowhere', 'sync', 's3cret-value', 'Pacific/Auckland', sys_get_temp_dir(), 1000, 1000);
        $app = new Application($this->stdout, $this->stderr, static fn (): Services => new Services($config));

        $code = $app->run(['import', '--file', self::SAMPLE, '--dry-run']);

        self::assertSame(Application::FAILED, $code);
        $stderr = $this->read($this->stderr);
        self::assertStringContainsString('Could not connect to PostgreSQL at 127.0.0.1:1/nowhere', $stderr);
        self::assertStringNotContainsString('s3cret-value', $stderr);
    }

    public function testApplyFailsClearlyWhenSchemaIsMissing(): void
    {
        $this->db->pdo()->exec('DROP VIEW people; DROP TABLE enrolments, sync_state, import_runs');
        $csv = $this->tempFile(CsvFixture::csv([[]]));

        [$code, , $stderr] = $this->runCli(['import', '--file', $csv]);

        self::assertSame(Application::FAILED, $code);
        self::assertStringContainsString('run "php bin/sync create-schema"', $stderr);
    }

    /**
     * @param list<string> $argv
     *
     * @return array{int, string, string}
     */
    private function runCli(array $argv): array
    {
        $this->stdout = fopen('php://memory', 'w+b') ?: throw new \RuntimeException();
        $this->stderr = fopen('php://memory', 'w+b') ?: throw new \RuntimeException();
        $config = $this->config;
        $app = new Application($this->stdout, $this->stderr, static fn (): Services => new Services($config));

        $code = $app->run($argv);

        return [$code, $this->read($this->stdout), $this->read($this->stderr)];
    }

    /** @param resource $stream */
    private function read($stream): string
    {
        rewind($stream);

        return (string) stream_get_contents($stream);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->stdout = fopen('php://memory', 'w+b') ?: throw new \RuntimeException();
        $this->stderr = fopen('php://memory', 'w+b') ?: throw new \RuntimeException();
    }
}
