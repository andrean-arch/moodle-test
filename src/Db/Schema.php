<?php

declare(strict_types=1);

namespace EnrolmentSync\Db;

final class Schema
{
    /**
     * Idempotent: safe to run on every start-up.
     *
     * Names live on the enrolment row (one row per CSV row) rather than in a
     * separate people table; see DECISIONS.md. The `people` view gives the most
     * recent name per email.
     */
    private const STATEMENTS = [
        <<<'SQL'
        CREATE TABLE IF NOT EXISTS enrolments (
            id                bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
            email             text        NOT NULL,
            course_code       text        NOT NULL,
            first_name        text        NOT NULL,
            last_name         text        NOT NULL,
            role              text        NOT NULL CHECK (role IN ('student', 'teacher', 'assistant')),
            status            text        NOT NULL CHECK (status IN ('active', 'suspended')),
            starts_at         timestamptz NOT NULL,
            ends_at           timestamptz NOT NULL,
            source_updated_at timestamptz NOT NULL,
            created_at        timestamptz NOT NULL DEFAULT now(),
            updated_at        timestamptz NOT NULL DEFAULT now(),
            CONSTRAINT enrolments_email_course_key UNIQUE (email, course_code),
            CONSTRAINT enrolments_ends_not_before_starts CHECK (ends_at >= starts_at)
        )
        SQL,
        <<<'SQL'
        CREATE OR REPLACE VIEW people AS
        SELECT DISTINCT ON (email) email, first_name, last_name, source_updated_at
        FROM enrolments
        ORDER BY email, source_updated_at DESC, id DESC
        SQL,
        <<<'SQL'
        CREATE TABLE IF NOT EXISTS sync_state (
            id         smallint    PRIMARY KEY CHECK (id = 1),
            revision   bigint      NOT NULL DEFAULT 0,
            updated_at timestamptz NOT NULL DEFAULT now()
        )
        SQL,
        'INSERT INTO sync_state (id) VALUES (1) ON CONFLICT (id) DO NOTHING',
        <<<'SQL'
        CREATE TABLE IF NOT EXISTS import_runs (
            id          bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
            file_name   text        NOT NULL,
            file_sha256 text        NOT NULL,
            revision    bigint      NOT NULL,
            summary     jsonb       NOT NULL,
            started_at  timestamptz NOT NULL,
            finished_at timestamptz NOT NULL DEFAULT now()
        )
        SQL,
    ];

    public static function create(Database $db): void
    {
        $db->transaction(static function () use ($db): void {
            // Serialise concurrent create-schema runs (e.g. several containers starting).
            $db->pdo()->exec("SELECT pg_advisory_xact_lock(hashtext('enrolment-sync:schema'))");
            foreach (self::STATEMENTS as $sql) {
                $db->pdo()->exec($sql);
            }
        });
    }

    public static function exists(Database $db): bool
    {
        return $db->tableExists('enrolments') && $db->tableExists('sync_state') && $db->tableExists('import_runs');
    }
}
