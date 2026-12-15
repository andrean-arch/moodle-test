<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

final class PlanSummary
{
    public int $rows = 0;
    public int $removals = 0;
    /** @var array<string, int> */
    public array $actions = [];
    /** @var array<string, int> */
    public array $reasons = [];

    public function __construct()
    {
        foreach (Action::cases() as $action) {
            $this->actions[$action->value] = 0;
        }
        foreach (Reason::cases() as $reason) {
            $this->reasons[$reason->value] = 0;
        }
    }

    public function count(RowOutcome $outcome): void
    {
        $this->rows++;
        $this->actions[$outcome->action->value]++;
        $this->reasons[$outcome->reason->value]++;
    }

    public function changesDatabase(): bool
    {
        return $this->actions[Action::Create->value] > 0
            || $this->actions[Action::Update->value] > 0
            || $this->removals > 0;
    }

    /** @return array{rows: int, actions: array<string, int>, reasons: array<string, int>, removals: int} */
    public function toArray(): array
    {
        return [
            'rows' => $this->rows,
            'actions' => $this->actions,
            'reasons' => $this->reasons,
            'removals' => $this->removals,
        ];
    }

    /** @param array{rows: int, actions: array<string, int>, reasons: array<string, int>, removals: int} $data */
    public static function fromArray(array $data): self
    {
        $summary = new self();
        $summary->rows = $data['rows'];
        $summary->actions = $data['actions'];
        $summary->reasons = $data['reasons'];
        $summary->removals = $data['removals'];

        return $summary;
    }
}
