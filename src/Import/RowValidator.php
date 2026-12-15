<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

use EnrolmentSync\Csv\CsvRecord;
use EnrolmentSync\Import\Normalise\EmailNormaliser;
use EnrolmentSync\Import\Normalise\InvalidTimestamp;
use EnrolmentSync\Import\Normalise\LocalTimestampParser;
use EnrolmentSync\Import\Normalise\NameNormaliser;
use EnrolmentSync\Import\Normalise\TextCleaner;

/**
 * Turns one CSV record into a normalised Enrolment or a list of problems.
 * Every problem is collected; the reported reason is the highest-priority one.
 */
final class RowValidator
{
    public const COLUMNS = [
        'email',
        'first_name',
        'last_name',
        'course_code',
        'role',
        'starts_at',
        'ends_at',
        'status',
        'source_updated_at',
    ];

    private const DATE_COLUMNS = ['starts_at', 'ends_at', 'source_updated_at'];

    public function __construct(
        private readonly EmailNormaliser $emails,
        private readonly NameNormaliser $names,
        private readonly LocalTimestampParser $timestamps,
    ) {
    }

    public static function forTimezone(string $timezone): self
    {
        return new self(new EmailNormaliser(), new NameNormaliser(), new LocalTimestampParser(new \DateTimeZone($timezone)));
    }

    public function validate(CsvRecord $record): ValidationResult
    {
        /** @var array<string, array{Reason, string}> $problems keyed by column so each column reports once */
        $problems = [];
        $value = static fn (string $column): string => TextCleaner::clean($record->get($column));

        $positions = array_flip(array_keys($record->fields));
        foreach (self::COLUMNS as $column) {
            if ($value($column) !== '') {
                continue;
            }
            $problems[$column] = [Reason::MissingField, ($positions[$column] ?? 0) >= $record->fieldCount
                ? sprintf('%s is missing (row has only %d of %d fields)', $column, $record->fieldCount, count($record->fields))
                : sprintf('%s is empty', $column)];
        }

        $email = $this->emails->normalise($record->get('email'));
        if (!isset($problems['email']) && !$this->emails->isValid($email)) {
            $problems['email'] = [Reason::InvalidEmail, sprintf("email '%s' is not a valid address", $email)];
        }

        $role = mb_strtolower($value('role'));
        if (!isset($problems['role']) && !in_array($role, Enrolment::ROLES, true)) {
            $problems['role'] = [Reason::MissingField, sprintf(
                "role '%s' is not one of %s",
                $value('role'),
                implode(', ', Enrolment::ROLES),
            )];
        }

        $status = mb_strtolower($value('status'));
        if (!isset($problems['status']) && !in_array($status, Enrolment::STATUSES, true)) {
            $problems['status'] = [Reason::MissingField, sprintf(
                "status '%s' is not one of %s",
                $value('status'),
                implode(', ', Enrolment::STATUSES),
            )];
        }

        $dates = [];
        foreach (self::DATE_COLUMNS as $column) {
            if (isset($problems[$column])) {
                continue;
            }
            try {
                $dates[$column] = $this->timestamps->parse($value($column));
            } catch (InvalidTimestamp $e) {
                $problems[$column] = [Reason::BadDate, sprintf('%s %s', $column, $e->getMessage())];
            }
        }

        if (isset($dates['starts_at'], $dates['ends_at']) && $dates['ends_at'] < $dates['starts_at']) {
            $problems['ends_at'] = [Reason::EndsBeforeStart, sprintf(
                'ends_at %s is before starts_at %s',
                $value('ends_at'),
                $value('starts_at'),
            )];
        }

        $courseCode = mb_strtoupper($value('course_code'));
        $identityKey = !isset($problems['email']) && !isset($problems['course_code'])
            ? IdentityKey::of($email, $courseCode)
            : null;

        if ($problems !== []) {
            return $this->invalid($problems, $identityKey);
        }

        return ValidationResult::valid(new Enrolment(
            email: $email,
            courseCode: $courseCode,
            firstName: $this->names->normalise($record->get('first_name')),
            lastName: $this->names->normalise($record->get('last_name')),
            role: $role,
            status: $status,
            startsAt: $dates['starts_at'],
            endsAt: $dates['ends_at'],
            sourceUpdatedAt: $dates['source_updated_at'],
        ));
    }

    /** @param array<string, array{Reason, string}> $problems */
    private function invalid(array $problems, ?string $identityKey): ValidationResult
    {
        $reasons = array_map(static fn (array $p): Reason => $p[0], $problems);
        usort($reasons, static fn (Reason $a, Reason $b): int => $a->validationPriority() <=> $b->validationPriority());

        return ValidationResult::invalid(
            $reasons[0],
            array_values(array_map(static fn (array $p): string => $p[1], $problems)),
            $identityKey,
        );
    }
}
