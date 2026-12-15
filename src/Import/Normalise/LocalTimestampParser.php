<?php

declare(strict_types=1);

namespace EnrolmentSync\Import\Normalise;

/**
 * Parses ISO-8601 timestamps written in the institution's local time and returns
 * them in UTC, truncated to whole seconds.
 *
 * Accepted: `YYYY-MM-DD`, `YYYY-MM-DDTHH:MM`, `YYYY-MM-DDTHH:MM:SS` with optional
 * fractional seconds, `T` or a space as separator, and an optional explicit offset
 * (`Z`, `+13:00`, `+1300`) which is honoured when present because it is unambiguous.
 */
final class LocalTimestampParser
{
    private const PATTERN = '/^(\d{4})-(\d{2})-(\d{2})(?:[T ](\d{2}):(\d{2})(?::(\d{2})(?:[.,]\d{1,9})?)?)?(Z|[+-]\d{2}:?\d{2})?$/i';

    private readonly \DateTimeZone $utc;

    public function __construct(private readonly \DateTimeZone $localZone)
    {
        $this->utc = new \DateTimeZone('UTC');
    }

    /**
     * @throws InvalidTimestamp with a message suitable for showing to a person
     */
    public function parse(string $value): \DateTimeImmutable
    {
        $value = trim($value);
        if (preg_match(self::PATTERN, $value, $m) !== 1) {
            throw new InvalidTimestamp(sprintf("'%s' is not an ISO-8601 date-time (expected YYYY-MM-DDTHH:MM:SS)", $value));
        }
        [$year, $month, $day] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        $hour = (int) ($m[4] ?? 0);
        $minute = (int) ($m[5] ?? 0);
        $second = (int) ($m[6] ?? 0);
        $offset = $m[7] ?? '';

        if (!checkdate($month, $day, $year) || $hour > 23 || $minute > 59 || $second > 59) {
            throw new InvalidTimestamp(sprintf("'%s' is not a real calendar date/time", $value));
        }
        $wallClock = sprintf('%04d-%02d-%02dT%02d:%02d:%02d', $year, $month, $day, $hour, $minute, $second);

        if ($offset !== '') {
            $zone = new \DateTimeZone(strtoupper($offset) === 'Z' ? 'UTC' : $offset);
            $parsed = new \DateTimeImmutable($wallClock, $zone);

            return $parsed->setTimezone($this->utc);
        }

        return $this->fromLocalWallClock($wallClock, $value);
    }

    private function fromLocalWallClock(string $wallClock, string $original): \DateTimeImmutable
    {
        $parsed = new \DateTimeImmutable($wallClock, $this->localZone);

        // PHP silently shifts times inside a DST gap (e.g. 02:30 on the spring-forward
        // night). Such a local time never happened, so it is rejected, not guessed.
        if ($parsed->format('Y-m-d\TH:i:s') !== $wallClock) {
            throw new InvalidTimestamp(sprintf(
                "'%s' does not exist in %s (skipped by a daylight-saving change)",
                $original,
                $this->localZone->getName(),
            ));
        }

        // In the repeated hour when DST ends PHP picks the later instant. We take the
        // earlier one: it is what the wall clock showed first.
        $earlier = $parsed->setTimestamp($parsed->getTimestamp() - 3600);
        if ($earlier->format('Y-m-d\TH:i:s') === $wallClock) {
            $parsed = $earlier;
        }

        return $parsed->setTimezone($this->utc);
    }
}
