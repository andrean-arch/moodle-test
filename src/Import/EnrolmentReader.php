<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

/** Read access to stored enrolments, as the planner needs it. */
interface EnrolmentReader
{
    /**
     * @param list<Enrolment> $enrolments
     *
     * @return array<string, Enrolment> stored enrolments keyed by IdentityKey
     */
    public function findExisting(array $enrolments): array;

    /**
     * Every stored identity, streamed so memory does not grow with table size.
     *
     * @return iterable<Removal>
     */
    public function allIdentities(): iterable;
}
