<?php

declare(strict_types=1);

namespace EnrolmentSync\Output;

use EnrolmentSync\Import\PlanListener;
use EnrolmentSync\Import\PlanSummary;
use EnrolmentSync\Import\Removal;
use EnrolmentSync\Import\RowOutcome;

final class TextRowsWriter implements PlanListener
{
    /** @param resource $stream */
    public function __construct(private $stream)
    {
    }

    public function onRow(RowOutcome $outcome): void
    {
        $detail = $outcome->message;
        if ($outcome->changes !== []) {
            $detail = implode('; ', array_map(
                static fn (string $field, array $c): string => sprintf('%s: %s -> %s', $field, $c[0], $c[1]),
                array_keys($outcome->changes),
                $outcome->changes,
            ));
        }
        fwrite($this->stream, sprintf(
            "line %-6d %-9s %-21s %s%s\n",
            $outcome->line,
            $outcome->action->value,
            $outcome->reason->value,
            $outcome->enrolment !== null ? $outcome->enrolment->email . ' ' . $outcome->enrolment->courseCode . ': ' : '',
            $detail,
        ));
    }

    public function onRemoval(Removal $removal): void
    {
        fwrite($this->stream, sprintf(
            "stored     %-9s %-21s %s %s: stored enrolment is not in the file\n",
            'delete',
            'not_in_file',
            $removal->email,
            $removal->courseCode,
        ));
    }

    public function onComplete(PlanSummary $summary): void
    {
    }
}
