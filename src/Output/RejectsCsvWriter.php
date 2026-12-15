<?php

declare(strict_types=1);

namespace EnrolmentSync\Output;

use EnrolmentSync\Import\PlanListener;
use EnrolmentSync\Import\PlanSummary;
use EnrolmentSync\Import\Removal;
use EnrolmentSync\Import\RowOutcome;

/**
 * Writes every row that was not imported (skip or conflict) with the problem
 * next to the original values, so it can be fixed and re-imported.
 */
final class RejectsCsvWriter implements PlanListener
{
    /** @var list<string>|null */
    private ?array $columns = null;

    /** @param resource $stream */
    public function __construct(private $stream)
    {
    }

    public function onRow(RowOutcome $outcome): void
    {
        if ($outcome->action->isRejected()) {
            $this->write($outcome->line, $outcome->action->value, $outcome->reason->value, $outcome->message, $outcome->raw);
        }
    }

    /** @param array<string, string> $raw */
    public function write(int $line, string $action, string $reason, string $message, array $raw): void
    {
        if ($this->columns === null) {
            $this->columns = array_keys($raw);
            $this->put(array_merge(['line', 'action', 'reason', 'message'], $this->columns));
        }
        $values = array_map(static fn (string $column): string => $raw[$column] ?? '', $this->columns);
        $this->put(array_merge([(string) $line, $action, $reason, $message], $values));
    }

    public function onRemoval(Removal $removal): void
    {
    }

    public function onComplete(PlanSummary $summary): void
    {
        if ($this->columns === null) {
            $this->put(['line', 'action', 'reason', 'message']);
        }
    }

    /** @param list<string> $fields */
    private function put(array $fields): void
    {
        // Neutralise spreadsheet formula injection from untrusted cell values.
        $fields = array_map(
            static fn (string $v): string => $v !== '' && in_array($v[0], ['=', '+', '-', '@'], true) && !is_numeric($v) ? "'" . $v : $v,
            $fields,
        );
        fputcsv($this->stream, $fields, ',', '"', '');
    }
}
