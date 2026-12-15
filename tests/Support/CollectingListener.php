<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Support;

use EnrolmentSync\Import\PlanListener;
use EnrolmentSync\Import\PlanSummary;
use EnrolmentSync\Import\Removal;
use EnrolmentSync\Import\RowOutcome;

final class CollectingListener implements PlanListener
{
    /** @var list<RowOutcome> */
    public array $rows = [];
    /** @var list<Removal> */
    public array $removals = [];
    public ?PlanSummary $summary = null;

    public function onRow(RowOutcome $outcome): void
    {
        $this->rows[] = $outcome;
    }

    public function onRemoval(Removal $removal): void
    {
        $this->removals[] = $removal;
    }

    public function onComplete(PlanSummary $summary): void
    {
        $this->summary = $summary;
    }

    /** @return list<string> "line:action:reason" for compact assertions */
    public function compact(): array
    {
        return array_map(
            static fn (RowOutcome $o): string => sprintf('%d:%s:%s', $o->line, $o->action->value, $o->reason->value),
            $this->rows,
        );
    }
}
