<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

/**
 * The closed set of reason codes from the brief. The machine-readable contract
 * (CLI JSON) only ever uses these; human-readable detail goes in the message.
 */
enum Reason: string
{
    case Ok = 'ok';
    case InvalidEmail = 'invalid_email';
    case MissingField = 'missing_field';
    case BadDate = 'bad_date';
    case EndsBeforeStart = 'ends_before_start';
    case RoleConflictInFile = 'role_conflict_in_file';
    case StaleSource = 'stale_source';
    case DuplicateInFile = 'duplicate_in_file';

    /**
     * When a row has several validation problems, the reported code is the one
     * that appears first in this list.
     */
    public function validationPriority(): int
    {
        return match ($this) {
            self::MissingField => 0,
            self::InvalidEmail => 1,
            self::BadDate => 2,
            self::EndsBeforeStart => 3,
            default => throw new \LogicException(sprintf('%s is not a validation reason.', $this->value)),
        };
    }
}
