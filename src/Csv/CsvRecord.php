<?php

declare(strict_types=1);

namespace EnrolmentSync\Csv;

final readonly class CsvRecord
{
    /**
     * @param int                  $line       1-based data row number (header excluded)
     * @param array<string,string> $fields     values keyed by canonical column name; absent cells are ''
     * @param int                  $fieldCount number of cells actually present in the row
     */
    public function __construct(
        public int $line,
        public array $fields,
        public int $fieldCount,
    ) {
    }

    public function get(string $column): string
    {
        return $this->fields[$column] ?? '';
    }
}
