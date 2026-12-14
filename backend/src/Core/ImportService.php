<?php
declare(strict_types=1);

namespace App\Core;

use App\Core\Apply\Applier;
use App\Core\Classification\Classifier;
use App\Core\Classification\Stager;
use App\Core\Csv\CsvReader;
use App\Core\Exception\ImportAlreadyAppliedException;
use App\Core\Exception\ImportNotFoundException;
use App\Core\Exception\InvalidFileException;
use App\Core\Logging\ImportLog;
use App\Core\Model\Action;
use App\Core\Model\Reason;
use App\Core\Model\RowResult;
use App\Core\Validation\Normaliser;
use App\Core\Validation\Validator;
use Generator;
use PDO;
use Throwable;

/**
 * The import core. The CLI, HTTP API and MCP server all go through this class.
 */
final class ImportService
{
    private const PAGE_SIZE = 5000;

    /** Any fixed number works: every import asks Postgres for this same lock. */
    private const IMPORT_LOCK_KEY = 7301_2027;

    public function __construct(
        private readonly PDO $pdo,
        private readonly Stager $stager,
        private readonly Classifier $classifier,
        private readonly Applier $applier,
        private readonly ImportLog $log,
    ) {}

    /** Wires up the default collaborators, so every entry point builds the core the same way. */
    public static function create(PDO $pdo, string $institutionTimezone = 'Pacific/Auckland', ?ImportLog $log = null): self
    {
        $validator = new Validator(new Normaliser($institutionTimezone));

        return new self(
            $pdo,
            new Stager($pdo, new CsvReader(), $validator),
            new Classifier($pdo),
            new Applier($pdo),
            $log ?? ImportLog::fromEnv(),
        );
    }

    // ---------------------------------------------------------------- writing

    /**
     * Builds the preview and keeps it, so it can be reviewed and applied later.
     * @return string the import id
     */
    public function preview(string $path, string $fileName): string
    {
        return $this->inTransaction($fileName, function () use ($path, $fileName): string {
            $importId = $this->createImport($path, $fileName, dryRun: false);
            $this->classifyInto($importId, $path, dryRun: false);
            return $importId;
        });
    }

    /**
     * Builds the preview, hands every row to $onRow, then rolls everything back.
     * Nothing is left in the database afterwards.
     *
     * @param callable(RowResult): void $onRow
     */
    public function dryRun(string $path, callable $onRow): void
    {
        $this->pdo->beginTransaction();
        try {
            $importId = $this->createImport($path, basename($path), dryRun: true);
            $this->classifyInto($importId, $path, dryRun: true);
            foreach ($this->rows($importId) as $row) {
                $onRow($row);
            }
        } catch (Throwable $e) {
            $this->logFailure(basename($path), $e);
            throw $e;
        } finally {
            $this->pdo->rollBack();
        }
    }

    /**
     * Classifies and writes a file in one go (used by the CLI).
     * @return string the import id
     */
    public function apply(string $path, string $fileName): string
    {
        $importId = $this->inTransaction($fileName, function () use ($path, $fileName): string {
            $this->lock();
            $importId = $this->createImport($path, $fileName, dryRun: false);
            $this->classifyInto($importId, $path, dryRun: false);
            $this->applier->apply($importId);
            $this->markApplied($importId);
            return $importId;
        });

        $this->log->write('import_applied', ['import_id' => $importId, 'file_name' => $fileName]);

        return $importId;
    }

    /**
     * Applies an import that was previewed earlier (used by the web UI).
     *
     * The rows are classified again after taking the lock, because the database
     * may have changed since the preview. The returned rows show what really happened.
     */
    public function applyPreview(string $importId): void
    {
        $fileName = $importId;

        $this->inTransaction($importId, function () use ($importId, &$fileName): void {
            $this->lock();

            $statement = $this->pdo->prepare('SELECT status, file_name, file_path FROM imports WHERE id = :id FOR UPDATE');
            $statement->execute(['id' => $importId]);
            $import = $statement->fetch(PDO::FETCH_ASSOC);

            if ($import === false) {
                throw ImportNotFoundException::withId($importId);
            }
            if ($import['status'] !== 'previewed') {
                throw ImportAlreadyAppliedException::withId($importId);
            }
            if (!is_string($import['file_path']) || !is_file($import['file_path'])) {
                throw InvalidFileException::notFound((string) $import['file_name']);
            }

            $fileName = (string) $import['file_name'];

            $this->pdo->prepare('DELETE FROM import_rows WHERE import_id = :id')->execute(['id' => $importId]);
            $this->classifyInto($importId, $import['file_path'], dryRun: false);
            $this->applier->apply($importId);
            $this->markApplied($importId);
        });

        $this->log->write('import_applied', ['import_id' => $importId, 'file_name' => $fileName]);
    }

    // ---------------------------------------------------------------- reading

    /**
     * @return array{id: string, file_name: string, status: string, created_at: string, applied_at: ?string,
     *               counts: array<string, int>, reasons: array<string, int>}
     */
    public function summary(string $importId): array
    {
        $statement = $this->pdo->prepare(
            'SELECT id, file_name, status, created_at, applied_at FROM imports WHERE id = :id'
        );
        $statement->execute(['id' => $importId]);
        $import = $statement->fetch(PDO::FETCH_ASSOC);

        if ($import === false) {
            throw ImportNotFoundException::withId($importId);
        }

        $statement = $this->pdo->prepare(
            'SELECT action, reason, COUNT(*) AS n FROM import_rows WHERE import_id = :id GROUP BY action, reason'
        );
        $statement->execute(['id' => $importId]);

        $counts = [];
        $reasons = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $counts[$r['action']] = ($counts[$r['action']] ?? 0) + (int) $r['n'];
            $reasons[$r['reason']] = ($reasons[$r['reason']] ?? 0) + (int) $r['n'];
        }

        return [
            'id' => (string) $import['id'],
            'file_name' => (string) $import['file_name'],
            'status' => (string) $import['status'],
            'created_at' => (string) $import['created_at'],
            'applied_at' => $import['applied_at'] === null ? null : (string) $import['applied_at'],
            'counts' => $counts,
            'reasons' => $reasons,
        ];
    }

    /**
     * One page of preview rows, optionally filtered. Use the last line as $afterLine for the next page.
     *
     * @return list<array{line: int, action: string, reason: string, detail: mixed, raw: array<string, string>}>
     */
    public function page(string $importId, ?Action $action, ?Reason $reason, int $afterLine, int $limit): array
    {
        $this->summary($importId); // throws if the import does not exist

        $statement = $this->pdo->prepare(<<<'SQL'
            SELECT line, action, reason, detail, raw
              FROM import_rows
             WHERE import_id = :id
               AND line > :after
               AND (CAST(:action AS text) IS NULL OR action = :action)
               AND (CAST(:reason AS text) IS NULL OR reason = :reason)
             ORDER BY line
             LIMIT :limit
            SQL);
        $statement->execute([
            'id' => $importId,
            'after' => $afterLine,
            'action' => $action?->value,
            'reason' => $reason?->value,
            'limit' => max(1, min($limit, 500)),
        ]);

        $rows = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $rows[] = [
                'line' => (int) $r['line'],
                'action' => (string) $r['action'],
                'reason' => (string) $r['reason'],
                'detail' => $r['detail'] === null ? null : json_decode($r['detail'], true, flags: JSON_THROW_ON_ERROR),
                'raw' => json_decode($r['raw'], true, flags: JSON_THROW_ON_ERROR),
            ];
        }
        return $rows;
    }

    /**
     * Streams results in line order, one page at a time.
     * @return Generator<int, RowResult>
     */
    public function rows(string $importId): Generator
    {
        foreach ($this->stream($importId, onlyRejects: false) as $r) {
            yield new RowResult(
                (int) $r['line'],
                Action::from($r['action']),
                Reason::from($r['reason']),
                $r['detail'] === null ? null : json_decode($r['detail'], true, flags: JSON_THROW_ON_ERROR),
            );
        }
    }

    /**
     * Rows that were skipped or in conflict, with their original values, for rejects.csv.
     * @return Generator<int, array{line: int, reason: string, message: string, raw: array<string, string>}>
     */
    public function rejects(string $importId): Generator
    {
        $this->summary($importId); // throws if the import does not exist

        foreach ($this->stream($importId, onlyRejects: true) as $r) {
            $detail = $r['detail'] === null ? [] : json_decode($r['detail'], true, flags: JSON_THROW_ON_ERROR);
            $reason = Reason::from($r['reason']);

            yield [
                'line' => (int) $r['line'],
                'reason' => $reason->value,
                'message' => is_string($detail['message'] ?? null) ? $detail['message'] : self::explain($reason),
                'raw' => json_decode($r['raw'], true, flags: JSON_THROW_ON_ERROR),
            ];
        }
    }

    /** A plain-English explanation for reasons that are not about one field. */
    public static function explain(Reason $reason): string
    {
        return match ($reason) {
            Reason::RoleConflictInFile => 'The same person and course appear in the file with different roles',
            Reason::DuplicateInFile => 'The same person, course and role appear earlier in the file',
            Reason::StaleSource => 'Newer data for this enrolment already exists',
            Reason::MissingField => 'A required value is missing',
            Reason::InvalidEmail => 'The email address is not valid',
            Reason::BadDate => 'A date is not valid',
            Reason::EndsBeforeStart => 'ends_at is before starts_at',
            Reason::Ok => 'OK',
        };
    }

    // ---------------------------------------------------------------- internals

    /** @return Generator<int, array<string, mixed>> */
    private function stream(string $importId, bool $onlyRejects): Generator
    {
        $filter = $onlyRejects ? "AND action IN ('skip', 'conflict')" : '';
        $statement = $this->pdo->prepare(<<<SQL
            SELECT line, action, reason, detail, raw
              FROM import_rows
             WHERE import_id = :id AND line > :after {$filter}
             ORDER BY line
             LIMIT :limit
            SQL);

        $after = 0;
        do {
            $statement->execute(['id' => $importId, 'after' => $after, 'limit' => self::PAGE_SIZE]);
            $fetched = 0;
            while (($r = $statement->fetch(PDO::FETCH_ASSOC)) !== false) {
                $fetched++;
                $after = (int) $r['line'];
                yield $r;
            }
        } while ($fetched === self::PAGE_SIZE);
    }

    /**
     * @template T
     * @param callable(): T $work
     * @return T
     */
    private function inTransaction(string $label, callable $work): mixed
    {
        $this->pdo->beginTransaction();
        try {
            $result = $work();
            $this->pdo->commit();
            return $result;
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            $this->logFailure($label, $e);
            throw $e;
        }
    }

    /** Makes concurrent imports wait for each other. Released automatically at commit or rollback. */
    private function lock(): void
    {
        $this->pdo->prepare('SELECT pg_advisory_xact_lock(:key)')->execute(['key' => self::IMPORT_LOCK_KEY]);
    }

    private function createImport(string $path, string $fileName, bool $dryRun): string
    {
        if (!is_file($path)) {
            throw InvalidFileException::notFound($path);
        }
        if (!is_readable($path)) {
            throw InvalidFileException::notReadable($path);
        }

        $hash = (string) hash_file('sha256', $path);
        $statement = $this->pdo->prepare(
            'INSERT INTO imports (file_name, file_sha256, file_path) VALUES (:name, :hash, :path) RETURNING id'
        );
        $statement->execute(['name' => $fileName, 'hash' => $hash, 'path' => $path]);
        $importId = (string) $statement->fetchColumn();

        $this->log->write('import_started', [
            'import_id' => $importId,
            'file_name' => $fileName,
            'file_sha256' => $hash,
            'dry_run' => $dryRun,
        ]);

        return $importId;
    }

    private function classifyInto(string $importId, string $path, bool $dryRun): void
    {
        $startedAt = microtime(true);

        $this->stager->stage($importId, $path);
        $this->classifier->classify($importId);

        $statement = $this->pdo->prepare(<<<'SQL'
            UPDATE imports
               SET counts = (SELECT COALESCE(jsonb_object_agg(action, n), '{}'::jsonb)
                               FROM (SELECT action, COUNT(*) AS n FROM import_rows
                                      WHERE import_id = :id GROUP BY action) c)
             WHERE id = :id
            RETURNING counts
            SQL);
        $statement->execute(['id' => $importId]);

        $this->log->write('import_classified', [
            'import_id' => $importId,
            'dry_run' => $dryRun,
            'counts' => json_decode((string) $statement->fetchColumn(), true),
            'duration_ms' => (int) round((microtime(true) - $startedAt) * 1000),
        ]);
    }

    private function markApplied(string $importId): void
    {
        $this->pdo->prepare("UPDATE imports SET status = 'applied', applied_at = now() WHERE id = :id")
            ->execute(['id' => $importId]);
    }

    private function logFailure(string $label, Throwable $e): void
    {
        $this->log->write('import_failed', ['file_name' => $label, 'error' => $e->getMessage()]);
    }
}
