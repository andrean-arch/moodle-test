<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Support;

use EnrolmentSync\Import\RowValidator;

/**
 * Writes a large, deterministic and deliberately messy export: mostly valid
 * rows, plus regular invalid emails, missing fields, bad dates, reversed
 * date ranges, in-file duplicates, stale duplicates and role conflicts.
 */
final class LargeCsv
{
    private const COURSES = ['CS101', 'MATH200', 'ENG120', 'BIO150', 'PHY210', 'HIST310', 'CHEM101', 'ART100'];
    private const ROLES = ['student', 'teacher', 'assistant'];

    public static function write(string $path, int $rows): void
    {
        $handle = fopen($path, 'wb');
        if ($handle === false) {
            throw new \RuntimeException(sprintf('Cannot write "%s".', $path));
        }
        fwrite($handle, implode(',', RowValidator::COLUMNS) . "\r\n");
        $previous = null;
        for ($i = 1; $i <= $rows; $i++) {
            $row = self::row($i);
            if ($previous !== null && $i % 101 === 0) {
                $row = $previous; // duplicate of the row before
            } elseif ($previous !== null && $i % 103 === 0) {
                $row = $previous;
                $row[8] = '2025-01-01T08:00:00'; // stale duplicate
            } elseif ($previous !== null && $i % 107 === 0) {
                $row = $previous;
                $row[4] = $previous[4] === 'student' ? 'teacher' : 'student'; // role conflict
            } elseif ($i % 89 === 0) {
                $row[0] = 'not-an-email';
            } elseif ($i % 97 === 0) {
                $row[2] = '';
            } elseif ($i % 109 === 0) {
                $row[5] = '2026-02-30T09:00:00';
            } elseif ($i % 113 === 0) {
                [$row[5], $row[6]] = [$row[6], $row[5]];
            }
            fputcsv($handle, $row, ',', '"', '', "\r\n");
            $previous = $row;
        }
        fclose($handle);
    }

    /** @return list<string> */
    private static function row(int $i): array
    {
        $day = 1 + $i % 28;

        return [
            sprintf('user%d@example.com', intdiv($i, 3)),
            'First' . $i,
            'Last' . $i,
            self::COURSES[$i % 3 === 0 ? $i % count(self::COURSES) : ($i + 3) % count(self::COURSES)],
            self::ROLES[$i % 3],
            sprintf('2026-03-%02dT09:00:00', $day),
            sprintf('2026-11-%02dT17:00:00', $day),
            $i % 5 === 0 ? 'suspended' : 'active',
            sprintf('2026-02-%02dT08:00:00', $day),
        ];
    }
}
