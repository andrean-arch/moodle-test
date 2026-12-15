<?php

declare(strict_types=1);

namespace EnrolmentSync\Output;

use EnrolmentSync\Import\PlanListener;
use EnrolmentSync\Import\PlanSummary;
use EnrolmentSync\Import\Removal;
use EnrolmentSync\Import\RowOutcome;

final class Fanout implements PlanListener
{
    /** @var list<PlanListener> */
    private array $listeners;

    public function __construct(PlanListener ...$listeners)
    {
        $this->listeners = array_values($listeners);
    }

    public function onRow(RowOutcome $outcome): void
    {
        foreach ($this->listeners as $listener) {
            $listener->onRow($outcome);
        }
    }

    public function onRemoval(Removal $removal): void
    {
        foreach ($this->listeners as $listener) {
            $listener->onRemoval($removal);
        }
    }

    public function onComplete(PlanSummary $summary): void
    {
        foreach ($this->listeners as $listener) {
            $listener->onComplete($summary);
        }
    }
}
