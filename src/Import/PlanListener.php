<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

/**
 * Receives the plan as it is produced, in file order, so callers can stream it
 * (CLI output, preview files) or act on it (applying writes) without buffering.
 */
interface PlanListener
{
    public function onRow(RowOutcome $outcome): void;

    /** Called after every row has been reported. */
    public function onRemoval(Removal $removal): void;

    public function onComplete(PlanSummary $summary): void;
}
