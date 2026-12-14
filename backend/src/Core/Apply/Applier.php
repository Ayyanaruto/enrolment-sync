<?php
declare(strict_types=1);

namespace App\Core\Apply;

use PDO;

/**
 * Writes a classified import to people and enrolments.
 *
 * Every write is guarded so that:
 *  - older data never replaces newer data, and
 *  - a row that is already identical is not written at all,
 * which is what makes importing the same file twice change nothing.
 *
 * Enrolments that are not in the file are never touched.
 */
final class Applier
{
    public function __construct(private readonly PDO $pdo) {}

    public function apply(string $importId): void
    {
        $this->upsertPeople($importId);
        $this->upsertEnrolments($importId);
    }

    /** One person per email: the newest row in this file wins for the name. */
    private function upsertPeople(string $importId): void
    {
        $this->run(<<<'SQL'
            INSERT INTO people (email, first_name, last_name, source_updated_at)
            SELECT DISTINCT ON (email) email, first_name, last_name, source_updated_at
              FROM import_rows
             WHERE import_id = :id AND action IN ('create', 'update', 'unchanged')
             ORDER BY email, source_updated_at DESC, line
            ON CONFLICT (email) DO UPDATE
               SET first_name        = EXCLUDED.first_name,
                   last_name         = EXCLUDED.last_name,
                   source_updated_at = EXCLUDED.source_updated_at,
                   updated_at        = CASE
                       WHEN (people.first_name, people.last_name)
                            IS DISTINCT FROM (EXCLUDED.first_name, EXCLUDED.last_name)
                       THEN now() ELSE people.updated_at END
             WHERE people.source_updated_at < EXCLUDED.source_updated_at
                OR (people.source_updated_at = EXCLUDED.source_updated_at
                    AND (people.first_name, people.last_name)
                        IS DISTINCT FROM (EXCLUDED.first_name, EXCLUDED.last_name))
            SQL, $importId);
    }

    /**
     * 'unchanged' rows are included so a newer source_updated_at is recorded even when the
     * data is the same. Otherwise a later, older file could slip in between.
     */
    private function upsertEnrolments(string $importId): void
    {
        $this->run(<<<'SQL'
            INSERT INTO enrolments (person_id, course_code, role, starts_at, ends_at, status, source_updated_at)
            SELECT p.id, r.course_code, r.role, r.starts_at, r.ends_at, r.status, r.source_updated_at
              FROM import_rows r
              JOIN people p ON p.email = r.email
             WHERE r.import_id = :id AND r.action IN ('create', 'update', 'unchanged')
            ON CONFLICT (person_id, course_code) DO UPDATE
               SET role              = EXCLUDED.role,
                   starts_at         = EXCLUDED.starts_at,
                   ends_at           = EXCLUDED.ends_at,
                   status            = EXCLUDED.status,
                   source_updated_at = EXCLUDED.source_updated_at,
                   updated_at        = CASE
                       WHEN (enrolments.role, enrolments.starts_at, enrolments.ends_at, enrolments.status)
                            IS DISTINCT FROM (EXCLUDED.role, EXCLUDED.starts_at, EXCLUDED.ends_at, EXCLUDED.status)
                       THEN now() ELSE enrolments.updated_at END
             WHERE enrolments.source_updated_at < EXCLUDED.source_updated_at
                OR (enrolments.source_updated_at = EXCLUDED.source_updated_at
                    AND (enrolments.role, enrolments.starts_at, enrolments.ends_at, enrolments.status)
                        IS DISTINCT FROM (EXCLUDED.role, EXCLUDED.starts_at, EXCLUDED.ends_at, EXCLUDED.status))
            SQL, $importId);
    }

    private function run(string $sql, string $importId): void
    {
        $this->pdo->prepare($sql)->execute(['id' => $importId]);
    }
}
