<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Integration;

use EnrolmentSync\Tests\Support\DatabaseTestCase;
use EnrolmentSync\Tests\Support\LargeCsv;
use PHPUnit\Framework\Attributes\Group;

/**
 * The brief's scale requirement, run through the real binary in a separate PHP
 * process so memory_limit=128M is actually enforced. Excluded from the default
 * run (about a minute); run with: vendor/bin/phpunit --group slow
 */
#[Group('slow')]
final class LargeImportTest extends DatabaseTestCase
{
    private const ROWS = 200_000;

    public function testTwoHundredThousandRowsImportWithin128Megabytes(): void
    {
        $csv = $this->tempFile('');
        LargeCsv::write($csv, self::ROWS);
        $json = $this->tempFile('', '.json');

        [$code, $stderr] = $this->sync(['import', '--file', $csv, '--dry-run', '--format=json'], $json);
        self::assertSame(0, $code, $stderr);
        self::assertSame(self::ROWS, $this->countOccurrences($json, '{"line":'));
        self::assertSame(0, (int) $this->db->pdo()->query('SELECT count(*) FROM enrolments')?->fetchColumn());

        [$code, $stderr] = $this->sync(['import', '--file', $csv], '/dev/null');
        self::assertSame(0, $code, $stderr);
        self::assertMatchesRegularExpression('/create [1-9]\d{4,}/', $stderr);
        self::assertLessThan(128.0, $this->peakMegabytes($stderr));

        [$code, $stderr] = $this->sync(['import', '--file', $csv], '/dev/null');
        self::assertSame(0, $code, $stderr);
        self::assertStringContainsString('create 0, update 0,', $stderr, 'a second import of the same file changes nothing');
        self::assertStringContainsString('0 stored enrolment(s) not in the file deleted', $stderr);
    }

    /**
     * @param list<string> $args
     *
     * @return array{int, string}
     */
    private function sync(array $args, string $stdoutPath): array
    {
        $process = proc_open(
            [PHP_BINARY, '-d', 'memory_limit=128M', __DIR__ . '/../../bin/sync', ...$args],
            [1 => ['file', $stdoutPath, 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            ['DB_NAME' => $this->config->dbName, 'DB_HOST' => $this->config->dbHost, 'DB_PORT' => (string) $this->config->dbPort] + getenv(),
        );
        self::assertIsResource($process);
        $stderr = (string) stream_get_contents($pipes[2]);

        return [proc_close($process), $stderr];
    }

    private function peakMegabytes(string $stderr): float
    {
        self::assertSame(1, preg_match('/Peak memory ([\d.]+) MB/', $stderr, $m), $stderr);

        return (float) $m[1];
    }

    private function countOccurrences(string $path, string $needle): int
    {
        $handle = fopen($path, 'rb');
        self::assertIsResource($handle);
        $count = 0;
        $carry = '';
        while (!feof($handle)) {
            $chunk = $carry . fread($handle, 1 << 20);
            $count += substr_count($chunk, $needle);
            // Shorter than the needle, so a match split across chunks is found once and never twice.
            $carry = substr($chunk, -(strlen($needle) - 1));
        }
        fclose($handle);

        return $count;
    }
}
