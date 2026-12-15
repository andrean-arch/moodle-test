<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

use EnrolmentSync\Csv\CsvException;
use EnrolmentSync\Csv\CsvReader;
use EnrolmentSync\Csv\CsvRecord;

/**
 * Classifies every row of a file against the file itself and the stored data.
 * Shared by preview and apply, so both always agree on what a row means.
 *
 * Two streaming passes: the first builds a FileIndex (role conflicts depend on rows
 * that come later), the second classifies rows in order, looking stored data up in
 * chunks, then reports stored enrolments the file no longer contains.
 */
final class ImportPlanner
{
    public function __construct(
        private readonly RowValidator $validator,
        private readonly int $chunkSize = 1000,
    ) {
    }

    /** @throws CsvException when the file itself is unusable */
    public function plan(string $path, EnrolmentReader $stored, PlanListener $listener): PlanSummary
    {
        $reader = CsvReader::open($path, RowValidator::COLUMNS);
        $index = $this->indexFile($reader);
        $summary = new PlanSummary();

        /** @var list<array{CsvRecord, RowOutcome|Enrolment}> $buffer */
        $buffer = [];
        $pending = [];
        foreach ($reader as $record) {
            $item = $this->classifyInFile($record, $index);
            $buffer[] = [$record, $item];
            if ($item instanceof Enrolment) {
                $pending[] = $item;
            }
            if (count($pending) >= $this->chunkSize) {
                $this->flush($buffer, $pending, $stored, $listener, $summary);
                $buffer = [];
                $pending = [];
            }
        }
        $this->flush($buffer, $pending, $stored, $listener, $summary);

        foreach ($stored->allIdentities() as $identity) {
            if (!$index->references(IdentityKey::of($identity->email, $identity->courseCode))) {
                $summary->removals++;
                $listener->onRemoval($identity);
            }
        }

        $listener->onComplete($summary);

        return $summary;
    }

    /** @throws CsvException when the file has no data rows */
    private function indexFile(CsvReader $reader): FileIndex
    {
        $index = new FileIndex();
        $records = 0;
        foreach ($reader as $record) {
            $records++;
            $result = $this->validator->validate($record);
            if ($result->enrolment !== null) {
                $index->addValid($result->enrolment);
            } elseif ($result->identityKey !== null) {
                $index->addReference($result->identityKey);
            }
        }

        // Read literally, an empty file means "delete every enrolment". A truncated
        // or failed export is far more likely, so it is refused instead.
        if ($records === 0) {
            throw new CsvException('File has a header but no data rows; refusing to treat it as "remove every enrolment".');
        }

        return $index;
    }

    /** Returns a final outcome, or the Enrolment when the stored data decides. */
    private function classifyInFile(CsvRecord $record, FileIndex $index): RowOutcome|Enrolment
    {
        $result = $this->validator->validate($record);
        $enrolment = $result->enrolment;
        if ($enrolment === null) {
            return $this->outcome($record, Action::Skip, $result->reason ?? Reason::MissingField, $result->message());
        }

        $key = IdentityKey::of($enrolment->email, $enrolment->courseCode);
        $roles = $index->conflictingRoles($key);
        if ($roles !== []) {
            return $this->outcome($record, Action::Conflict, Reason::RoleConflictInFile, sprintf(
                'this person has different roles for this course in the file (%s); keep one role per person and course',
                implode(', ', $roles),
            ), $enrolment);
        }

        $first = $index->firstOccurrence($key);
        if ($first !== null) {
            $firstLine = $first['line'] > 0 ? sprintf('line %d', $first['line']) : 'an earlier line';
            if ($enrolment->sourceUpdatedAt->getTimestamp() < $first['sourceUpdatedAt']) {
                return $this->outcome($record, Action::Skip, Reason::StaleSource, sprintf(
                    'older source_updated_at than %s for the same email, course and role; %s is used',
                    $firstLine,
                    $firstLine,
                ), $enrolment);
            }

            return $this->outcome($record, Action::Skip, Reason::DuplicateInFile, sprintf(
                'same email, course and role as %s; the first occurrence is used',
                $firstLine,
            ), $enrolment);
        }

        $index->markFirstOccurrence($key, $record->line, $enrolment->sourceUpdatedAt);

        return $enrolment;
    }

    /**
     * @param list<array{CsvRecord, RowOutcome|Enrolment}> $buffer
     * @param list<Enrolment>                              $pending
     */
    private function flush(array $buffer, array $pending, EnrolmentReader $stored, PlanListener $listener, PlanSummary $summary): void
    {
        $existing = $pending === [] ? [] : $stored->findExisting($pending);
        foreach ($buffer as [$record, $item]) {
            $outcome = $item instanceof Enrolment
                ? $this->classifyAgainstStored($record, $item, $existing[IdentityKey::of($item->email, $item->courseCode)] ?? null)
                : $item;
            $summary->count($outcome);
            $listener->onRow($outcome);
        }
    }

    private function classifyAgainstStored(CsvRecord $record, Enrolment $incoming, ?Enrolment $stored): RowOutcome
    {
        if ($stored === null) {
            return $this->outcome($record, Action::Create, Reason::Ok, 'new enrolment', $incoming);
        }
        if ($incoming->sourceUpdatedAt < $stored->sourceUpdatedAt) {
            return $this->outcome($record, Action::Skip, Reason::StaleSource, sprintf(
                'stored record is newer (stored source_updated_at %s, file %s); stored data kept',
                Enrolment::utc($stored->sourceUpdatedAt),
                Enrolment::utc($incoming->sourceUpdatedAt),
            ), $incoming);
        }

        $changes = $incoming->changesFrom($stored);
        if ($changes === []) {
            return $this->outcome($record, Action::Unchanged, Reason::Ok, 'matches stored record', $incoming);
        }

        return $this->outcome($record, Action::Update, Reason::Ok, 'changes: ' . implode(', ', array_keys($changes)), $incoming, $changes);
    }

    /** @param array<string, array{0: string, 1: string}> $changes */
    private function outcome(
        CsvRecord $record,
        Action $action,
        Reason $reason,
        string $message,
        ?Enrolment $enrolment = null,
        array $changes = [],
    ): RowOutcome {
        return new RowOutcome($record->line, $action, $reason, $message, $enrolment, $changes, $record->fields);
    }
}
