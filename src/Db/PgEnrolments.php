<?php

declare(strict_types=1);

namespace EnrolmentSync\Db;

use EnrolmentSync\Import\Enrolment;
use EnrolmentSync\Import\EnrolmentReader;
use EnrolmentSync\Import\IdentityKey;
use EnrolmentSync\Import\Removal;

final class PgEnrolments implements EnrolmentReader
{
    private const PAGE_SIZE = 5000;

    public function __construct(private readonly Database $db)
    {
    }

    public function findExisting(array $enrolments): array
    {
        $keys = array_map(
            static fn (Enrolment $e): array => ['email' => $e->email, 'course_code' => $e->courseCode],
            $enrolments,
        );
        $statement = $this->db->pdo()->prepare(<<<'SQL'
            SELECT e.email, e.course_code, e.first_name, e.last_name, e.role, e.status,
                   EXTRACT(EPOCH FROM e.starts_at)::bigint         AS starts_at,
                   EXTRACT(EPOCH FROM e.ends_at)::bigint           AS ends_at,
                   EXTRACT(EPOCH FROM e.source_updated_at)::bigint AS source_updated_at
            FROM jsonb_to_recordset(CAST(:keys AS jsonb)) AS k(email text, course_code text)
            JOIN enrolments e ON e.email = k.email AND e.course_code = k.course_code
            SQL);
        $statement->execute(['keys' => json_encode($keys, JSON_THROW_ON_ERROR)]);

        $found = [];
        foreach ($statement as $row) {
            $found[IdentityKey::of($row['email'], $row['course_code'])] = new Enrolment(
                email: $row['email'],
                courseCode: $row['course_code'],
                firstName: $row['first_name'],
                lastName: $row['last_name'],
                role: $row['role'],
                status: $row['status'],
                startsAt: self::fromEpoch((int) $row['starts_at']),
                endsAt: self::fromEpoch((int) $row['ends_at']),
                sourceUpdatedAt: self::fromEpoch((int) $row['source_updated_at']),
            );
        }

        return $found;
    }

    public function allIdentities(): iterable
    {
        $statement = $this->db->pdo()->prepare(
            'SELECT id, email, course_code FROM enrolments WHERE id > :after ORDER BY id LIMIT ' . self::PAGE_SIZE,
        );
        $after = 0;
        do {
            $statement->execute(['after' => $after]);
            $rows = $statement->fetchAll();
            foreach ($rows as $row) {
                $after = (int) $row['id'];
                yield new Removal($after, $row['email'], $row['course_code']);
            }
        } while (count($rows) === self::PAGE_SIZE);
    }

    /**
     * Inserts or updates in one statement. The WHERE guard means stored data is
     * never replaced by data with an older source_updated_at, even if a caller
     * forgot to hold the import lock.
     *
     * @param list<Enrolment> $enrolments
     *
     * @return int rows actually written
     */
    public function upsert(array $enrolments): int
    {
        if ($enrolments === []) {
            return 0;
        }
        $rows = array_map(static fn (Enrolment $e): array => [
            'email' => $e->email,
            'course_code' => $e->courseCode,
            'first_name' => $e->firstName,
            'last_name' => $e->lastName,
            'role' => $e->role,
            'status' => $e->status,
            'starts_at' => $e->startsAt->getTimestamp(),
            'ends_at' => $e->endsAt->getTimestamp(),
            'source_updated_at' => $e->sourceUpdatedAt->getTimestamp(),
        ], $enrolments);

        $statement = $this->db->pdo()->prepare(<<<'SQL'
            INSERT INTO enrolments (email, course_code, first_name, last_name, role, status,
                                    starts_at, ends_at, source_updated_at)
            SELECT r.email, r.course_code, r.first_name, r.last_name, r.role, r.status,
                   to_timestamp(r.starts_at), to_timestamp(r.ends_at), to_timestamp(r.source_updated_at)
            FROM jsonb_to_recordset(CAST(:rows AS jsonb)) AS r(
                email text, course_code text, first_name text, last_name text, role text, status text,
                starts_at bigint, ends_at bigint, source_updated_at bigint)
            ON CONFLICT (email, course_code) DO UPDATE SET
                first_name        = EXCLUDED.first_name,
                last_name         = EXCLUDED.last_name,
                role              = EXCLUDED.role,
                status            = EXCLUDED.status,
                starts_at         = EXCLUDED.starts_at,
                ends_at           = EXCLUDED.ends_at,
                source_updated_at = EXCLUDED.source_updated_at,
                updated_at        = now()
            WHERE enrolments.source_updated_at <= EXCLUDED.source_updated_at
            SQL);
        $statement->execute(['rows' => json_encode($rows, JSON_THROW_ON_ERROR)]);

        return $statement->rowCount();
    }

    /** @param list<int> $ids */
    public function deleteByIds(array $ids): int
    {
        if ($ids === []) {
            return 0;
        }
        $statement = $this->db->pdo()->prepare('DELETE FROM enrolments WHERE id = ANY(CAST(:ids AS bigint[]))');
        $statement->execute(['ids' => '{' . implode(',', array_map('intval', $ids)) . '}']);

        return $statement->rowCount();
    }

    private static function fromEpoch(int $seconds): \DateTimeImmutable
    {
        return (new \DateTimeImmutable('@' . $seconds))->setTimezone(new \DateTimeZone('UTC'));
    }
}
