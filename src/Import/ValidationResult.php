<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

final readonly class ValidationResult
{
    /**
     * @param list<string> $problems every problem found, in column order
     * @param string|null  $identityKey (email, course) key when both are usable, even
     *                                  if the row is invalid for another reason
     */
    private function __construct(
        public ?Enrolment $enrolment,
        public ?Reason $reason,
        public array $problems,
        public ?string $identityKey,
    ) {
    }

    public static function valid(Enrolment $enrolment): self
    {
        return new self($enrolment, null, [], IdentityKey::of($enrolment->email, $enrolment->courseCode));
    }

    /** @param list<string> $problems */
    public static function invalid(Reason $reason, array $problems, ?string $identityKey): self
    {
        return new self(null, $reason, $problems, $identityKey);
    }

    public function isValid(): bool
    {
        return $this->enrolment !== null;
    }

    public function message(): string
    {
        return implode('; ', $this->problems);
    }
}
