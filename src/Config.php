<?php

declare(strict_types=1);

namespace EnrolmentSync;

/**
 * All runtime settings, read from environment variables (optionally via a .env
 * file). Nothing about the database is hard-coded.
 */
final readonly class Config
{
    public function __construct(
        public string $dbHost,
        public int $dbPort,
        public string $dbName,
        public string $dbUser,
        public string $dbPassword,
        public string $sourceTimezone,
        public string $storageDir,
        public int $lockTimeoutMs,
        public int $chunkSize,
    ) {
    }

    /**
     * @param array<string, string>|null $env defaults to the process environment
     *
     * @throws ConfigException
     */
    public static function fromEnvironment(?array $env = null, ?string $projectDir = null): self
    {
        $projectDir ??= dirname(__DIR__);
        $env ??= self::processEnvironment($projectDir);

        $required = static function (string $name) use ($env): string {
            $value = $env[$name] ?? '';
            if ($value === '') {
                throw new ConfigException(sprintf('Environment variable %s is required (see .env.example).', $name));
            }

            return $value;
        };
        $integer = static function (string $name, int $default) use ($env): int {
            $value = $env[$name] ?? '';
            if ($value === '') {
                return $default;
            }
            if (!ctype_digit($value) || (int) $value <= 0) {
                throw new ConfigException(sprintf('Environment variable %s must be a positive integer, got "%s".', $name, $value));
            }

            return (int) $value;
        };

        $timezone = $env['SOURCE_TIMEZONE'] ?? '';
        $timezone = $timezone === '' ? 'Pacific/Auckland' : $timezone;
        if (!in_array($timezone, \DateTimeZone::listIdentifiers(), true)) {
            throw new ConfigException(sprintf('SOURCE_TIMEZONE "%s" is not a known IANA time zone.', $timezone));
        }

        $storage = $env['STORAGE_DIR'] ?? '';

        return new self(
            dbHost: $required('DB_HOST'),
            dbPort: $integer('DB_PORT', 5432),
            dbName: $required('DB_NAME'),
            dbUser: $required('DB_USER'),
            dbPassword: $required('DB_PASSWORD'),
            sourceTimezone: $timezone,
            storageDir: $storage === '' ? $projectDir . '/var/imports' : $storage,
            lockTimeoutMs: $integer('IMPORT_LOCK_TIMEOUT_MS', 30000),
            chunkSize: $integer('IMPORT_CHUNK_SIZE', 1000),
        );
    }

    public function withDatabaseName(string $name): self
    {
        return new self(
            $this->dbHost,
            $this->dbPort,
            $name,
            $this->dbUser,
            $this->dbPassword,
            $this->sourceTimezone,
            $this->storageDir,
            $this->lockTimeoutMs,
            $this->chunkSize,
        );
    }

    /**
     * Real environment variables win over values in .env, so containers and CI
     * can override a developer's local file.
     *
     * @return array<string, string>
     */
    private static function processEnvironment(string $projectDir): array
    {
        $env = [];
        $file = $projectDir . '/.env';
        if (is_file($file) && is_readable($file)) {
            foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
                $line = trim($line);
                if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
                    continue;
                }
                [$name, $value] = explode('=', $line, 2);
                $env[trim($name)] = trim(trim($value), "\"'");
            }
        }

        foreach (getenv() as $name => $value) {
            $env[$name] = $value;
        }

        return $env;
    }
}
