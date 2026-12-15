<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

/** Stands in for a database whose schema has not been created yet. */
final class EmptyEnrolments implements EnrolmentReader
{
    public function findExisting(array $enrolments): array
    {
        return [];
    }

    public function allIdentities(): iterable
    {
        return [];
    }
}
