<?php

declare(strict_types=1);

namespace EnrolmentSync\Csv;

/**
 * Streams a CSV file one record at a time so memory use does not grow with file size.
 *
 * Tolerates the differences we expect between exporting systems: UTF-8/UTF-16 byte
 * order marks, CRLF line endings, `;`/tab/`|` delimiters, header names that differ in
 * case or spacing, extra columns, and Windows-1252 encoded cells.
 *
 * @implements \IteratorAggregate<int, CsvRecord>
 */
final class CsvReader implements \IteratorAggregate
{
    private const DELIMITERS = [',', ';', "\t", '|'];

    /**
     * @param list<string> $columns canonical header names, in file order
     */
    private function __construct(
        private readonly string $path,
        private readonly array $columns,
        private readonly string $delimiter,
    ) {
    }

    /**
     * @param list<string> $requiredColumns
     *
     * @throws CsvException when the file cannot be read or its header is unusable
     */
    public static function open(string $path, array $requiredColumns = []): self
    {
        $handle = self::openStream($path);
        try {
            $headerLine = fgets($handle);
            if ($headerLine === false || trim($headerLine) === '') {
                throw new CsvException(sprintf('File "%s" is empty; expected a header row.', basename($path)));
            }
            $sample = $headerLine . (string) fread($handle, 1024);
            if (str_contains($sample, "\0")) {
                throw new CsvException(sprintf('File "%s" is not a text CSV file.', basename($path)));
            }
        } finally {
            fclose($handle);
        }

        $headerLine = self::stripUtf8Bom(rtrim($headerLine, "\r\n"));
        $delimiter = self::detectDelimiter($headerLine);
        $columns = array_map(
            self::canonicalColumn(...),
            str_getcsv($headerLine, $delimiter, '"', ''),
        );

        $duplicates = array_keys(array_filter(array_count_values($columns), static fn (int $n): bool => $n > 1));
        if ($duplicates !== []) {
            throw new CsvException('Header has duplicate column(s): ' . implode(', ', $duplicates) . '.');
        }
        $missing = array_values(array_diff($requiredColumns, $columns));
        if ($missing !== []) {
            throw new CsvException(sprintf(
                'Header is missing required column(s): %s. Found: %s.',
                implode(', ', $missing),
                implode(', ', array_filter($columns, static fn (string $c): bool => $c !== '')) ?: '(none)',
            ));
        }

        return new self($path, $columns, $delimiter);
    }

    /** @return list<string> */
    public function columns(): array
    {
        return $this->columns;
    }

    public function getIterator(): \Generator
    {
        $handle = self::openStream($this->path);
        try {
            fgets($handle); // header, already parsed in open()
            $line = 0;
            while (($cells = fgetcsv($handle, null, $this->delimiter, '"', '')) !== false) {
                $line++;
                if ($cells === [null]) {
                    continue; // blank line: counted so line numbers stay aligned, but not a record
                }
                $fields = [];
                foreach ($this->columns as $i => $column) {
                    if ($column !== '') {
                        $fields[$column] = self::toUtf8((string) ($cells[$i] ?? ''));
                    }
                }
                yield $line => new CsvRecord($line, $fields, count($cells));
            }
        } finally {
            fclose($handle);
        }
    }

    /** @return resource */
    private static function openStream(string $path)
    {
        if ($path === '') {
            throw new CsvException('No file given.');
        }
        if (!is_file($path)) {
            throw new CsvException(sprintf('File "%s" does not exist or is not a regular file.', $path));
        }
        if (!is_readable($path)) {
            throw new CsvException(sprintf('File "%s" is not readable.', $path));
        }
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            throw new CsvException(sprintf('File "%s" could not be opened.', $path));
        }

        $bom = (string) fread($handle, 2);
        if ($bom === "\xFF\xFE" || $bom === "\xFE\xFF") {
            rewind($handle);
            // The generic UTF-16 converter reads the BOM to pick the byte order and drops it.
            if (@stream_filter_append($handle, 'convert.iconv.UTF-16/UTF-8', STREAM_FILTER_READ) === false) {
                fclose($handle);
                throw new CsvException('File is UTF-16 encoded but the iconv extension is unavailable.');
            }
        } else {
            rewind($handle);
        }

        return $handle;
    }

    private static function stripUtf8Bom(string $line): string
    {
        return str_starts_with($line, "\xEF\xBB\xBF") ? substr($line, 3) : $line;
    }

    private static function detectDelimiter(string $headerLine): string
    {
        $best = ',';
        $bestCount = 0;
        foreach (self::DELIMITERS as $candidate) {
            $count = substr_count($headerLine, $candidate);
            if ($count > $bestCount) {
                $best = $candidate;
                $bestCount = $count;
            }
        }

        return $best;
    }

    private static function canonicalColumn(?string $name): string
    {
        $name = strtolower(trim(self::toUtf8((string) $name)));

        return (string) preg_replace('/[\s\-]+/', '_', $name);
    }

    private static function toUtf8(string $value): string
    {
        if (mb_check_encoding($value, 'UTF-8')) {
            return $value;
        }

        // Legacy exports are typically Windows-1252; every byte sequence is valid in it.
        return mb_convert_encoding($value, 'UTF-8', 'Windows-1252');
    }
}
