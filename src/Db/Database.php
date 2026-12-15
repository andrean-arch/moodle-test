<?php

declare(strict_types=1);

namespace EnrolmentSync\Db;

use EnrolmentSync\Config;

final class Database
{
    private function __construct(private readonly \PDO $pdo)
    {
    }

    /** @throws DatabaseException without exposing the password */
    public static function connect(Config $config): self
    {
        $dsn = sprintf(
            'pgsql:host=%s;port=%d;dbname=%s;connect_timeout=5;application_name=enrolment-sync',
            $config->dbHost,
            $config->dbPort,
            $config->dbName,
        );
        try {
            $pdo = new \PDO($dsn, $config->dbUser, $config->dbPassword, [
                \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
                \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
                \PDO::ATTR_EMULATE_PREPARES => false,
            ]);
            $pdo->exec("SET TIME ZONE 'UTC'");
        } catch (\PDOException $e) {
            throw new DatabaseException(sprintf(
                'Could not connect to PostgreSQL at %s:%d/%s as %s: %s',
                $config->dbHost,
                $config->dbPort,
                $config->dbName,
                $config->dbUser,
                self::firstLine($e->getMessage()),
            ), 0, $e);
        }

        return new self($pdo);
    }

    public function pdo(): \PDO
    {
        return $this->pdo;
    }

    public function tableExists(string $table): bool
    {
        $statement = $this->pdo->prepare('SELECT to_regclass(:table) IS NOT NULL');
        $statement->execute(['table' => $table]);

        return (bool) $statement->fetchColumn();
    }

    /**
     * @template T
     *
     * @param callable(): T $work
     *
     * @return T
     */
    public function transaction(callable $work, string $begin = 'BEGIN'): mixed
    {
        $this->pdo->exec($begin);
        try {
            $result = $work();
            $this->pdo->exec('COMMIT');

            return $result;
        } catch (\Throwable $e) {
            try {
                $this->pdo->exec('ROLLBACK');
            } catch (\PDOException) {
                // The connection may already be gone; the original error matters more.
            }
            throw $e;
        }
    }

    public static function firstLine(string $message): string
    {
        return trim(strtok($message, "\n") ?: $message);
    }
}
