<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

/**
 * Per-(email, course) facts about the whole file, packed into one integer per key
 * so 200k+ keys fit in a 128M memory limit:
 *
 *   bits 0-2   roles seen on valid rows (student, teacher, assistant)
 *   bit  3     first occurrence already classified (second pass)
 *   bits 4-25  line of the first occurrence
 *   bits 26-62 source_updated_at of the first occurrence, offset to stay positive
 *
 * A key with value 0 is referenced only by invalid rows.
 */
final class FileIndex
{
    private const ROLE_BITS = ['student' => 1, 'teacher' => 2, 'assistant' => 4];
    private const ROLE_MASK = 0b111;
    private const SEEN = 0b1000;
    private const LINE_SHIFT = 4;
    private const LINE_MASK = (1 << 22) - 1;
    private const TIME_SHIFT = 26;
    private const TIME_OFFSET = 1 << 36;

    /** @var array<string, int> */
    private array $keys = [];

    public function addValid(Enrolment $enrolment): void
    {
        $key = IdentityKey::of($enrolment->email, $enrolment->courseCode);
        $this->keys[$key] = ($this->keys[$key] ?? 0) | self::ROLE_BITS[$enrolment->role];
    }

    public function addReference(string $identityKey): void
    {
        $this->keys[$identityKey] ??= 0;
    }

    public function references(string $identityKey): bool
    {
        return isset($this->keys[$identityKey]);
    }

    /** @return list<string> roles seen for this key, when more than one */
    public function conflictingRoles(string $identityKey): array
    {
        $mask = ($this->keys[$identityKey] ?? 0) & self::ROLE_MASK;
        $roles = array_keys(array_filter(self::ROLE_BITS, static fn (int $bit): bool => ($mask & $bit) !== 0));

        return count($roles) > 1 ? $roles : [];
    }

    /** @return array{line: int, sourceUpdatedAt: int}|null */
    public function firstOccurrence(string $identityKey): ?array
    {
        $value = $this->keys[$identityKey] ?? 0;
        if (($value & self::SEEN) === 0) {
            return null;
        }

        return [
            'line' => ($value >> self::LINE_SHIFT) & self::LINE_MASK,
            'sourceUpdatedAt' => ($value >> self::TIME_SHIFT) - self::TIME_OFFSET,
        ];
    }

    public function markFirstOccurrence(string $identityKey, int $line, \DateTimeImmutable $sourceUpdatedAt): void
    {
        $roles = ($this->keys[$identityKey] ?? 0) & self::ROLE_MASK;
        $storedLine = $line <= self::LINE_MASK ? $line : 0;
        $this->keys[$identityKey] = $roles
            | self::SEEN
            | ($storedLine << self::LINE_SHIFT)
            | (($sourceUpdatedAt->getTimestamp() + self::TIME_OFFSET) << self::TIME_SHIFT);
    }
}
