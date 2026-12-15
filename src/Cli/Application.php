<?php

declare(strict_types=1);

namespace EnrolmentSync\Cli;

use EnrolmentSync\ConfigException;
use EnrolmentSync\Csv\CsvException;
use EnrolmentSync\Db\DatabaseException;
use EnrolmentSync\Db\Schema;
use EnrolmentSync\Import\ImportFailed;
use EnrolmentSync\Import\ImportReport;
use EnrolmentSync\Output\Fanout;
use EnrolmentSync\Output\JsonRowsWriter;
use EnrolmentSync\Output\RejectsCsvWriter;
use EnrolmentSync\Output\TextRowsWriter;
use EnrolmentSync\Services;

/**
 * Exit codes: 0 success (rows may still have been rejected; see the output),
 * 1 the import or command failed and nothing was changed, 2 invalid usage.
 *
 * stdout carries only the requested format; diagnostics and summaries go to stderr.
 */
final class Application
{
    public const OK = 0;
    public const FAILED = 1;
    public const USAGE = 2;

    private const COMMANDS = [
        'import' => ['file', 'format', 'rejects', '!dry-run'],
        'create-schema' => [],
        'help' => [],
    ];

    private const USAGE_TEXT = <<<'TXT'
        Usage:
          php bin/sync import --file <csv> [--dry-run] [--format=json|text] [--rejects=<csv>]
          php bin/sync create-schema

        import         Validate a CSV export, classify every row and apply it to the database.
          --file       CSV file to import (required)
          --dry-run    Show what would happen without changing the database
          --format     json (exact row contract) or text (default)
          --rejects    Also write rows that were not imported, with reasons, to this CSV file
        create-schema  Create the database tables (safe to run repeatedly)

        Exit codes: 0 success, 1 failure (nothing changed), 2 invalid arguments.
        TXT;

    /** @var \Closure(): Services */
    private \Closure $services;

    /**
     * @param resource                   $stdout
     * @param resource                   $stderr
     * @param (\Closure(): Services)|null $services
     */
    public function __construct(private $stdout, private $stderr, ?\Closure $services = null)
    {
        $this->services = $services ?? static fn (): Services => Services::fromEnvironment();
    }

    /** @param list<string> $argv without the script name */
    public function run(array $argv): int
    {
        try {
            $args = Arguments::parse($argv, self::COMMANDS);
            if ($args->command === null || $args->command === 'help' || $args->flag('help')) {
                fwrite($args->command === null && !$args->flag('help') ? $this->stderr : $this->stdout, self::USAGE_TEXT . "\n");

                return $args->command === null && !$args->flag('help') ? self::USAGE : self::OK;
            }

            return match ($args->command) {
                'import' => $this->import($args),
                'create-schema' => $this->createSchema(),
            };
        } catch (UsageError $e) {
            $this->error($e->getMessage() . "\n\n" . self::USAGE_TEXT);

            return self::USAGE;
        } catch (ConfigException | CsvException | DatabaseException | ImportFailed $e) {
            $this->error($e->getMessage());

            return self::FAILED;
        } catch (\PDOException $e) {
            $this->error('Database error: ' . \EnrolmentSync\Db\Database::firstLine($e->getMessage()));

            return self::FAILED;
        }
    }

    private function import(Arguments $args): int
    {
        $file = $args->value('file') ?? throw new UsageError('import needs --file <csv>.');
        $format = $args->value('format') ?? 'text';
        if (!in_array($format, ['json', 'text'], true)) {
            throw new UsageError(sprintf('--format must be json or text, got "%s".', $format));
        }
        $dryRun = $args->flag('dry-run');

        $listeners = [$format === 'json' ? new JsonRowsWriter($this->stdout) : new TextRowsWriter($this->stdout)];
        $rejectsHandle = null;
        $rejectsPath = $args->value('rejects');
        if ($rejectsPath !== null) {
            $rejectsHandle = @fopen($rejectsPath, 'wb');
            if ($rejectsHandle === false) {
                throw new UsageError(sprintf('Cannot write rejects file "%s".', $rejectsPath));
            }
            $listeners[] = new RejectsCsvWriter($rejectsHandle);
        }

        try {
            $service = ($this->services)()->importService();
            $listener = new Fanout(...$listeners);
            $report = $dryRun ? $service->preview($file, $listener) : $service->apply($file, $listener, fileName: basename($file));
        } finally {
            if ($rejectsHandle !== null) {
                fclose($rejectsHandle);
            }
        }

        $this->summarise($report, $dryRun);

        return self::OK;
    }

    private function createSchema(): int
    {
        Schema::create(($this->services)()->database());
        fwrite($this->stderr, "Schema is up to date.\n");

        return self::OK;
    }

    private function summarise(ImportReport $report, bool $dryRun): void
    {
        $summary = $report->summary;
        $lines = [];
        if ($report->schemaMissing) {
            $lines[] = 'Note: database schema does not exist yet; compared against an empty database.';
        }
        $lines[] = sprintf(
            '%s: %d rows -- create %d, update %d, unchanged %d, skip %d, conflict %d; %d stored enrolment(s) not in the file %s.',
            $dryRun ? 'Dry run (nothing written)' : 'Imported',
            $summary->rows,
            $summary->actions['create'],
            $summary->actions['update'],
            $summary->actions['unchanged'],
            $summary->actions['skip'],
            $summary->actions['conflict'],
            $summary->removals,
            $dryRun ? 'would be deleted' : 'deleted',
        );
        $reasons = array_filter($summary->reasons, static fn (int $n, string $r): bool => $n > 0 && $r !== 'ok', ARRAY_FILTER_USE_BOTH);
        if ($reasons !== []) {
            $lines[] = 'Not imported: ' . implode(', ', array_map(
                static fn (string $r, int $n): string => "{$r} {$n}",
                array_keys($reasons),
                $reasons,
            )) . '.';
        }
        $lines[] = sprintf('Peak memory %.1f MB.', memory_get_peak_usage(true) / 1048576);
        fwrite($this->stderr, implode("\n", $lines) . "\n");
    }

    private function error(string $message): void
    {
        fwrite($this->stderr, 'Error: ' . $message . "\n");
    }
}
