<?php

declare(strict_types=1);

namespace EnrolmentSync;

use EnrolmentSync\Db\Database;
use EnrolmentSync\Import\ImportPlanner;
use EnrolmentSync\Import\ImportService;
use EnrolmentSync\Import\RowValidator;

/**
 * Builds the shared import core for each entry point (CLI, HTTP API, MCP).
 * The database connection is opened lazily so argument errors and help output
 * never need one.
 */
final class Services
{
    private ?Database $database = null;

    public function __construct(public readonly Config $config)
    {
    }

    public static function fromEnvironment(): self
    {
        return new self(Config::fromEnvironment());
    }

    public function database(): Database
    {
        return $this->database ??= Database::connect($this->config);
    }

    public function importService(): ImportService
    {
        return new ImportService(
            $this->database(),
            new ImportPlanner(RowValidator::forTimezone($this->config->sourceTimezone), $this->config->chunkSize),
            $this->config->lockTimeoutMs,
            $this->config->chunkSize,
        );
    }
}
