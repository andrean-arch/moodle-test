<?php

declare(strict_types=1);

namespace EnrolmentSync\Mcp;

use EnrolmentSync\Import\Action;
use EnrolmentSync\Import\PlanListener;
use EnrolmentSync\Import\PlanSummary;
use EnrolmentSync\Import\Removal;
use EnrolmentSync\Import\RowOutcome;

/**
 * Keeps the first rows a reviewer has to look at (updates, skips, conflicts)
 * and the first removals, so a preview fits in a tool result however large
 * the file is. The summary still counts everything.
 */
final class SamplingListener implements PlanListener
{
    /** @var list<array<string, mixed>> */
    public array $rows = [];
    /** @var list<array{id: int, email: string, course_code: string}> */
    public array $removals = [];
    public bool $truncated = false;

    public function __construct(private readonly int $limit)
    {
    }

    public function onRow(RowOutcome $outcome): void
    {
        if ($outcome->action === Action::Create || $outcome->action === Action::Unchanged) {
            return;
        }
        if (count($this->rows) >= $this->limit) {
            $this->truncated = true;

            return;
        }
        $row = $outcome->toArray();
        unset($row['raw']);
        $this->rows[] = $row;
    }

    public function onRemoval(Removal $removal): void
    {
        if (count($this->removals) >= $this->limit) {
            $this->truncated = true;

            return;
        }
        $this->removals[] = $removal->toArray();
    }

    public function onComplete(PlanSummary $summary): void
    {
    }
}
