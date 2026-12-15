<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

final readonly class RowOutcome
{
    /**
     * @param array<string, array{0: string, 1: string}> $changes field => [stored, incoming], for updates
     * @param array<string, string>                      $raw     the row as it appeared in the file
     */
    public function __construct(
        public int $line,
        public Action $action,
        public Reason $reason,
        public string $message,
        public ?Enrolment $enrolment,
        public array $changes,
        public array $raw,
    ) {
    }

    /** @return array{line: int, action: string, reason: string} */
    public function contract(): array
    {
        return ['line' => $this->line, 'action' => $this->action->value, 'reason' => $this->reason->value];
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return $this->contract() + [
            'message' => $this->message,
            'email' => $this->enrolment?->email,
            'course_code' => $this->enrolment?->courseCode,
            'changes' => $this->changes === [] ? new \stdClass() : array_map(
                static fn (array $c): array => ['from' => $c[0], 'to' => $c[1]],
                $this->changes,
            ),
            'raw' => $this->raw,
        ];
    }
}
