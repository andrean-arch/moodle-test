<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

/**
 * One normalised enrolment, whether it came from a file row or from the database.
 * Timestamps are UTC and whole seconds. Identity is (email, courseCode).
 */
final readonly class Enrolment
{
    public const ROLES = ['student', 'teacher', 'assistant'];
    public const STATUSES = ['active', 'suspended'];

    public function __construct(
        public string $email,
        public string $courseCode,
        public string $firstName,
        public string $lastName,
        public string $role,
        public string $status,
        public \DateTimeImmutable $startsAt,
        public \DateTimeImmutable $endsAt,
        public \DateTimeImmutable $sourceUpdatedAt,
    ) {
    }

    /**
     * Field-by-field differences, as [field => [stored, incoming]] using display values.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public function changesFrom(self $stored): array
    {
        $changes = [];
        foreach ($this->comparableValues() as $field => $value) {
            $old = $stored->comparableValues()[$field];
            if ($old !== $value) {
                $changes[$field] = [$old, $value];
            }
        }

        return $changes;
    }

    /** @return array<string, string> */
    public function comparableValues(): array
    {
        return [
            'first_name' => $this->firstName,
            'last_name' => $this->lastName,
            'role' => $this->role,
            'status' => $this->status,
            'starts_at' => self::utc($this->startsAt),
            'ends_at' => self::utc($this->endsAt),
            'source_updated_at' => self::utc($this->sourceUpdatedAt),
        ];
    }

    public static function utc(\DateTimeImmutable $time): string
    {
        return $time->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    }
}
