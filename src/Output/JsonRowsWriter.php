<?php

declare(strict_types=1);

namespace EnrolmentSync\Output;

use EnrolmentSync\Import\PlanListener;
use EnrolmentSync\Import\PlanSummary;
use EnrolmentSync\Import\Removal;
use EnrolmentSync\Import\RowOutcome;

/**
 * Streams exactly {"rows":[{"line":1,"action":"create","reason":"ok"},...]}
 * without holding the rows in memory. Nothing is written until the first row,
 * so a file-level error never leaves half a JSON document behind.
 */
final class JsonRowsWriter implements PlanListener
{
    private bool $started = false;

    /** @param resource $stream */
    public function __construct(private $stream)
    {
    }

    public function onRow(RowOutcome $outcome): void
    {
        fwrite($this->stream, ($this->started ? ',' : '{"rows":[') . json_encode($outcome->contract(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        $this->started = true;
    }

    public function onRemoval(Removal $removal): void
    {
        // Not part of the row contract; removals are reported in the summary.
    }

    public function onComplete(PlanSummary $summary): void
    {
        fwrite($this->stream, ($this->started ? '' : '{"rows":[') . "]}\n");
    }
}
