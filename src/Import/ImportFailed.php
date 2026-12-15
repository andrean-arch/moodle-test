<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

/**
 * An import could not be completed and nothing was written. The code tells
 * callers (CLI exit status, HTTP status, MCP error) what kind of failure it was.
 */
final class ImportFailed extends \RuntimeException
{
    public const IN_PROGRESS = 'import_in_progress';
    public const PREVIEW_OUTDATED = 'preview_outdated';
    public const SCHEMA_MISSING = 'schema_missing';
    public const DATABASE_ERROR = 'database_error';

    private function __construct(public readonly string $errorCode, string $message, ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }

    public static function inProgress(int $waitedMs, ?\Throwable $previous = null): self
    {
        return new self(self::IN_PROGRESS, sprintf(
            'Another import is running; gave up waiting after %d ms. Nothing was changed; try again shortly.',
            $waitedMs,
        ), $previous);
    }

    public static function previewOutdated(int $expected, int $actual): self
    {
        return new self(self::PREVIEW_OUTDATED, sprintf(
            'The data changed since the preview was made (revision %d, now %d). Nothing was changed; preview again.',
            $expected,
            $actual,
        ));
    }

    public static function schemaMissing(): self
    {
        return new self(self::SCHEMA_MISSING, 'Database schema is missing; run "php bin/sync create-schema" first.');
    }

    public static function database(\PDOException $e): self
    {
        return new self(
            self::DATABASE_ERROR,
            'Database error; nothing was changed: ' . \EnrolmentSync\Db\Database::firstLine($e->getMessage()),
            $e,
        );
    }
}
