<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Unit\Import\Normalise;

use EnrolmentSync\Import\Normalise\InvalidTimestamp;
use EnrolmentSync\Import\Normalise\LocalTimestampParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class LocalTimestampParserTest extends TestCase
{
    private LocalTimestampParser $parser;

    protected function setUp(): void
    {
        $this->parser = new LocalTimestampParser(new \DateTimeZone('Pacific/Auckland'));
    }

    /** @return iterable<string, array{string, string}> */
    public static function validTimestamps(): iterable
    {
        yield 'NZ daylight time (+13)' => ['2026-03-11T09:00:00', '2026-03-10T20:00:00Z'];
        yield 'NZ standard time (+12)' => ['2026-07-01T09:00:00', '2026-06-30T21:00:00Z'];
        yield 'space separator' => ['2026-07-01 09:00:00', '2026-06-30T21:00:00Z'];
        yield 'no seconds' => ['2026-07-01T09:00', '2026-06-30T21:00:00Z'];
        yield 'date only means local midnight' => ['2026-07-01', '2026-06-30T12:00:00Z'];
        yield 'fractional seconds truncated' => ['2026-07-01T09:00:00.987', '2026-06-30T21:00:00Z'];
        yield 'surrounding whitespace' => ['  2026-07-01T09:00:00 ', '2026-06-30T21:00:00Z'];
        yield 'explicit UTC is honoured' => ['2026-07-01T09:00:00Z', '2026-07-01T09:00:00Z'];
        yield 'explicit offset is honoured' => ['2026-07-01T09:00:00+10:00', '2026-06-30T23:00:00Z'];
        yield 'compact offset' => ['2026-07-01T09:00:00+1000', '2026-06-30T23:00:00Z'];
        yield 'repeated hour at DST end resolves to first occurrence' => ['2026-04-05T02:30:00', '2026-04-04T13:30:00Z'];
        yield 'hour after the repeated hour is unambiguous' => ['2026-04-05T03:30:00', '2026-04-04T15:30:00Z'];
    }

    #[DataProvider('validTimestamps')]
    public function testParsesToUtc(string $input, string $expectedUtc): void
    {
        self::assertSame($expectedUtc, $this->parser->parse($input)->format('Y-m-d\TH:i:s\Z'));
    }

    /** @return iterable<string, array{string}> */
    public static function invalidTimestamps(): iterable
    {
        yield 'day-first format' => ['11/03/2026 09:00'];
        yield 'impossible date' => ['2026-02-30T09:00:00'];
        yield 'hour 24' => ['2026-03-11T24:00:00'];
        yield 'local time skipped by DST start' => ['2026-09-27T02:30:00'];
        yield 'garbage' => ['soon'];
        yield 'trailing text' => ['2026-03-11T09:00:00 NZDT'];
    }

    #[DataProvider('invalidTimestamps')]
    public function testRejectsInvalidTimestamps(string $input): void
    {
        $this->expectException(InvalidTimestamp::class);

        $this->parser->parse($input);
    }
}
