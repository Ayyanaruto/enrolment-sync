<?php
declare(strict_types=1);

namespace App\Core\Classification;

use PDO;

/**
 * Labels every staged row that passed validation. Runs entirely in SQL,
 * so Postgres does the grouping and PHP memory stays flat.
 *
 * Order matters:
 *   1. role conflicts in the file   -> conflict / role_conflict_in_file
 *   2. repeats in the file          -> skip / duplicate_in_file or stale_source
 *   3. compare with the database    -> create / update / unchanged, or skip / stale_source
 */
final class Classifier
{
    public function __construct(private readonly PDO $pdo) {}

    public function classify(string $importId): void
    {
        // Postgres picks query plans from table statistics. Rows just loaded in this transaction
        // are not in those statistics yet, so without this it may think the table is tiny and
        // choose a plan that compares every row with every other row.
        $this->pdo->exec('ANALYZE import_rows');

        $this->markRoleConflicts($importId);
        $this->markDuplicates($importId);
        $this->compareWithDatabase($importId);
    }

    /** Same email and course but more than one role: every one of those rows is a conflict. */
    private function markRoleConflicts(string $importId): void
    {
        $this->run(<<<'SQL'
            UPDATE import_rows r
               SET action = 'conflict', reason = 'role_conflict_in_file'
              FROM (
                    SELECT email, course_code
                      FROM import_rows
                     WHERE import_id = :id AND action IS NULL
                     GROUP BY email, course_code
                    HAVING COUNT(DISTINCT role) > 1
                   ) c
             WHERE r.import_id = :id
               AND r.action IS NULL
               AND r.email = c.email
               AND r.course_code = c.course_code
            SQL, $importId);
    }

    /**
     * Same email, course and role more than once: the first row wins.
     * A later row older than the winner is stale_source, otherwise duplicate_in_file.
     */
    private function markDuplicates(string $importId): void
    {
        $this->run(<<<'SQL'
            UPDATE import_rows r
               SET action = 'skip',
                   reason = CASE WHEN r.source_updated_at < d.winner_updated_at
                                 THEN 'stale_source' ELSE 'duplicate_in_file' END
              FROM (
                    SELECT line,
                           ROW_NUMBER()  OVER w AS position,
                           FIRST_VALUE(source_updated_at) OVER w AS winner_updated_at
                      FROM import_rows
                     WHERE import_id = :id AND action IS NULL
                    WINDOW w AS (PARTITION BY email, course_code, role ORDER BY line)
                   ) d
             WHERE r.import_id = :id
               AND r.line = d.line
               AND d.position > 1
            SQL, $importId);
    }

    /** Compares each remaining row with what is stored now. */
    private function compareWithDatabase(string $importId): void
    {
        $this->run(<<<'SQL'
            UPDATE import_rows r
               SET action = CASE
                       WHEN m.enrolment_id IS NULL                           THEN 'create'
                       WHEN m.e_updated_at > r.source_updated_at             THEN 'skip'
                       WHEN m.changes = '{}'::jsonb                          THEN 'unchanged'
                       ELSE 'update'
                   END,
                   reason = CASE
                       WHEN m.enrolment_id IS NOT NULL AND m.e_updated_at > r.source_updated_at
                       THEN 'stale_source' ELSE 'ok'
                   END,
                   detail = CASE
                       WHEN m.enrolment_id IS NULL OR m.e_updated_at > r.source_updated_at THEN NULL
                       ELSE m.changes
                   END
              FROM (
                    SELECT s.line,
                           e.id                AS enrolment_id,
                           e.source_updated_at AS e_updated_at,
                           jsonb_strip_nulls(jsonb_build_object(
                               'role',      CASE WHEN e.role      IS DISTINCT FROM s.role
                                                 THEN jsonb_build_object('from', e.role, 'to', s.role) END,
                               'starts_at', CASE WHEN e.starts_at IS DISTINCT FROM s.starts_at
                                                 THEN jsonb_build_object('from', e.starts_at, 'to', s.starts_at) END,
                               'ends_at',   CASE WHEN e.ends_at   IS DISTINCT FROM s.ends_at
                                                 THEN jsonb_build_object('from', e.ends_at, 'to', s.ends_at) END,
                               'status',    CASE WHEN e.status    IS DISTINCT FROM s.status
                                                 THEN jsonb_build_object('from', e.status, 'to', s.status) END,
                               -- Names live on people. Only count them if this row is not older than the person record.
                               'first_name', CASE WHEN p.first_name IS DISTINCT FROM s.first_name
                                                   AND s.source_updated_at >= p.source_updated_at
                                                  THEN jsonb_build_object('from', p.first_name, 'to', s.first_name) END,
                               'last_name',  CASE WHEN p.last_name IS DISTINCT FROM s.last_name
                                                   AND s.source_updated_at >= p.source_updated_at
                                                  THEN jsonb_build_object('from', p.last_name, 'to', s.last_name) END
                           )) AS changes
                      FROM import_rows s
                      LEFT JOIN people p     ON p.email = s.email
                      LEFT JOIN enrolments e ON e.person_id = p.id AND e.course_code = s.course_code
                     WHERE s.import_id = :id AND s.action IS NULL
                   ) m
             WHERE r.import_id = :id
               AND r.line = m.line
            SQL, $importId);
    }

    private function run(string $sql, string $importId): void
    {
        $this->pdo->prepare($sql)->execute(['id' => $importId]);
    }
}
