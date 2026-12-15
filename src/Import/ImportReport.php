<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

final readonly class ImportReport
{
    public function __construct(
        public PlanSummary $summary,
        public bool $applied,
        public int $revisionBefore,
        public int $revisionAfter,
        public string $fileSha256,
        public bool $schemaMissing = false,
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'applied' => $this->applied,
            'revision_before' => $this->revisionBefore,
            'revision_after' => $this->revisionAfter,
            'file_sha256' => $this->fileSha256,
            'schema_missing' => $this->schemaMissing,
            'summary' => $this->summary->toArray(),
        ];
    }
}
