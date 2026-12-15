<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Unit\Csv;

use EnrolmentSync\Csv\CsvException;
use EnrolmentSync\Csv\CsvReader;
use EnrolmentSync\Csv\CsvRecord;
use EnrolmentSync\Tests\Support\TempFiles;
use PHPUnit\Framework\TestCase;

final class CsvReaderTest extends TestCase
{
    use TempFiles;

    public function testReadsCrlfFileAndIgnoresExtraColumns(): void
    {
        $path = $this->tempFile("email,first_name,notes\r\na@example.com,Ann,hello\r\nb@example.com,Bob,\r\n");

        $records = $this->records(CsvReader::open($path, ['email', 'first_name']));

        self::assertCount(2, $records);
        self::assertSame(1, $records[0]->line);
        self::assertSame('a@example.com', $records[0]->get('email'));
        self::assertSame('Bob', $records[1]->get('first_name'));
        self::assertSame('', $records[1]->get('notes'));
    }

    public function testStripsUtf8BomAndCanonicalisesHeaderNames(): void
    {
        $path = $this->tempFile("\xEF\xBB\xBF Email ,First Name,Course-Code\nA@example.com,Ann,CS101\n");

        $reader = CsvReader::open($path, ['email', 'first_name', 'course_code']);

        self::assertSame(['email', 'first_name', 'course_code'], $reader->columns());
        self::assertSame('CS101', $this->records($reader)[0]->get('course_code'));
    }

    public function testDetectsSemicolonDelimiter(): void
    {
        $path = $this->tempFile("email;first_name\n\"a@example.com\";\"Doe, Jane\"\n");

        $records = $this->records(CsvReader::open($path, ['email', 'first_name']));

        self::assertSame('Doe, Jane', $records[0]->get('first_name'));
    }

    public function testReadsUtf16FileWithBom(): void
    {
        $utf8 = "email,first_name\r\na@example.com,M\u{0101}ori\r\n";
        $path = $this->tempFile("\xFF\xFE" . mb_convert_encoding($utf8, 'UTF-16LE', 'UTF-8'));

        $records = $this->records(CsvReader::open($path, ['email', 'first_name']));

        self::assertSame("M\u{0101}ori", $records[0]->get('first_name'));
    }

    public function testConvertsWindows1252CellsToUtf8(): void
    {
        $path = $this->tempFile("email,first_name\na@example.com,Ren\xE9e\n");

        $records = $this->records(CsvReader::open($path, ['email', 'first_name']));

        self::assertSame('Renée', $records[0]->get('first_name'));
    }

    public function testQuotedFieldMaySpanLinesAndCountsAsOneRecord(): void
    {
        $path = $this->tempFile("email,notes\na@example.com,\"line one\nline two\"\nb@example.com,x\n");

        $records = $this->records(CsvReader::open($path, ['email']));

        self::assertSame([1, 2], array_map(static fn (CsvRecord $r): int => $r->line, $records));
        self::assertSame('b@example.com', $records[1]->get('email'));
    }

    public function testBlankLinesAreSkippedButStillNumbered(): void
    {
        $path = $this->tempFile("email\na@example.com\n\nb@example.com\n");

        $records = $this->records(CsvReader::open($path, ['email']));

        self::assertSame([1, 3], array_map(static fn (CsvRecord $r): int => $r->line, $records));
    }

    public function testShortRowReportsFieldCountAndEmptyValues(): void
    {
        $path = $this->tempFile("email,first_name,last_name\na@example.com\n");

        $record = $this->records(CsvReader::open($path, ['email']))[0];

        self::assertSame(1, $record->fieldCount);
        self::assertSame('', $record->get('last_name'));
    }

    public function testMissingFileIsReported(): void
    {
        $this->expectException(CsvException::class);
        $this->expectExceptionMessage('does not exist');

        CsvReader::open('/definitely/not/here.csv');
    }

    public function testEmptyFileIsReported(): void
    {
        $this->expectException(CsvException::class);
        $this->expectExceptionMessage('is empty');

        CsvReader::open($this->tempFile(''));
    }

    public function testBinaryFileIsReported(): void
    {
        $this->expectException(CsvException::class);
        $this->expectExceptionMessage('not a text CSV');

        CsvReader::open($this->tempFile("\x89PNG\r\n\x1a\n\0\0\0\rIHDR"));
    }

    public function testMissingRequiredColumnsAreListed(): void
    {
        $this->expectException(CsvException::class);
        $this->expectExceptionMessage('missing required column(s): role, status');

        CsvReader::open($this->tempFile("email,first_name\n"), ['email', 'role', 'status']);
    }

    public function testDuplicateColumnsAreRejected(): void
    {
        $this->expectException(CsvException::class);
        $this->expectExceptionMessage('duplicate column(s): email');

        CsvReader::open($this->tempFile("email,Email\n"), ['email']);
    }

    /** @return list<CsvRecord> */
    private function records(CsvReader $reader): array
    {
        return array_values(iterator_to_array($reader));
    }
}
