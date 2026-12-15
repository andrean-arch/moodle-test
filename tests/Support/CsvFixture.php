<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Support;

use EnrolmentSync\Import\RowValidator;

final class CsvFixture
{
    public const DEFAULTS = [
        'email' => 'ann@example.com',
        'first_name' => 'Ann',
        'last_name' => 'Lee',
        'course_code' => 'CS101',
        'role' => 'student',
        'starts_at' => '2026-03-01T09:00:00',
        'ends_at' => '2026-11-01T17:00:00',
        'status' => 'active',
        'source_updated_at' => '2026-02-01T08:00:00',
    ];

    /** @param list<array<string, string>> $rows overrides applied to DEFAULTS */
    public static function csv(array $rows): string
    {
        $handle = fopen('php://memory', 'w+b');
        if ($handle === false) {
            throw new \RuntimeException('Could not open memory stream.');
        }
        fputcsv($handle, RowValidator::COLUMNS, ',', '"', '');
        foreach ($rows as $row) {
            fputcsv($handle, array_values(array_merge(self::DEFAULTS, $row)), ',', '"', '');
        }
        rewind($handle);
        $csv = (string) stream_get_contents($handle);
        fclose($handle);

        return $csv;
    }
}
