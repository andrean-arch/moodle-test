<?php

declare(strict_types=1);

namespace EnrolmentSync\Output;

use EnrolmentSync\Import\PlanListener;
use EnrolmentSync\Import\PlanSummary;
use EnrolmentSync\Import\Removal;
use EnrolmentSync\Import\RowOutcome;

/**
 * Writes rows and removals as JSON Lines so a stored preview can be paged and
 * filtered later without re-running the plan. Every line starts with
 * {"line":N,"action":"...","reason":"..." so filters can match it as text.
 */
final class JsonLinesWriter implements PlanListener
{
    /**
     * @param resource $rows
     * @param resource $removals
     */
    public function __construct(private $rows, private $removals)
    {
    }

    public function onRow(RowOutcome $outcome): void
    {
        $data = $outcome->toArray();
        if (!$outcome->action->isRejected()) {
            unset($data['raw']); // only rejected rows need their original values shown
        }
        fwrite($this->rows, json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
    }

    public function onRemoval(Removal $removal): void
    {
        fwrite($this->removals, json_encode($removal->toArray(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
    }

    public function onComplete(PlanSummary $summary): void
    {
    }
}
