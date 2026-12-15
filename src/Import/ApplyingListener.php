<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

use EnrolmentSync\Db\PgEnrolments;

/**
 * Writes the plan as it streams past, in batches, then forwards each event to
 * the caller's listener. Runs inside the apply transaction.
 */
final class ApplyingListener implements PlanListener
{
    /** @var list<Enrolment> */
    private array $writes = [];
    /** @var list<int> */
    private array $deletes = [];
    public int $written = 0;
    public int $deleted = 0;

    public function __construct(
        private readonly PgEnrolments $enrolments,
        private readonly PlanListener $inner,
        private readonly int $batchSize,
    ) {
    }

    public function onRow(RowOutcome $outcome): void
    {
        if ($outcome->action->writes() && $outcome->enrolment !== null) {
            $this->writes[] = $outcome->enrolment;
            if (count($this->writes) >= $this->batchSize) {
                $this->flushWrites();
            }
        }
        $this->inner->onRow($outcome);
    }

    public function onRemoval(Removal $removal): void
    {
        // Removals are only reported after every row, so all writes are flushed first.
        $this->flushWrites();
        $this->deletes[] = $removal->id;
        if (count($this->deletes) >= $this->batchSize) {
            $this->flushDeletes();
        }
        $this->inner->onRemoval($removal);
    }

    public function onComplete(PlanSummary $summary): void
    {
        $this->flushWrites();
        $this->flushDeletes();
        $this->inner->onComplete($summary);
    }

    private function flushWrites(): void
    {
        $this->written += $this->enrolments->upsert($this->writes);
        $this->writes = [];
    }

    private function flushDeletes(): void
    {
        $this->deleted += $this->enrolments->deleteByIds($this->deletes);
        $this->deletes = [];
    }
}
