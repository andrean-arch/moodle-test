<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Support;

use EnrolmentSync\Import\Enrolment;
use EnrolmentSync\Import\EnrolmentReader;
use EnrolmentSync\Import\IdentityKey;
use EnrolmentSync\Import\Removal;

final class InMemoryEnrolments implements EnrolmentReader
{
    /** @var array<string, array{int, Enrolment}> */
    private array $rows = [];
    private int $nextId = 1;

    public function add(Enrolment $enrolment): void
    {
        $this->rows[IdentityKey::of($enrolment->email, $enrolment->courseCode)] = [$this->nextId++, $enrolment];
    }

    public function findExisting(array $enrolments): array
    {
        $found = [];
        foreach ($enrolments as $enrolment) {
            $key = IdentityKey::of($enrolment->email, $enrolment->courseCode);
            if (isset($this->rows[$key])) {
                $found[$key] = $this->rows[$key][1];
            }
        }

        return $found;
    }

    public function allIdentities(): iterable
    {
        foreach ($this->rows as [$id, $enrolment]) {
            yield new Removal($id, $enrolment->email, $enrolment->courseCode);
        }
    }
}
