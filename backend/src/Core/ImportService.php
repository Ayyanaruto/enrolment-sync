<?php
declare(strict_types=1);

namespace App\Core;

use App\Core\Apply\Applier;
use App\Core\Classification\Classifier;
use App\Core\Classification\Stager;
use App\Core\Csv\CsvReader;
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

    /**
     * Builds the preview and keeps it (for the web UI: preview now, apply later).
     * @return string the import id
     */
    public function preview(string $path, string $fileName): string
    {
        $this->pdo->beginTransaction();
        try {
            $importId = $this->stageAndClassify($path, $fileName, dryRun: false);
            $this->pdo->commit();
            return $importId;
        } catch (Throwable $e) {
            $this->pdo->rollBack();
            $this->logFailure($fileName, $e);
            throw $e;
        }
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
            $importId = $this->stageAndClassify($path, basename($path), dryRun: true);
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
     * Classifies and writes the file in one transaction.
     *
     * The lock makes concurrent imports wait for each other, and classification runs
     * after the lock is taken, so it always compares against the latest data.
     * If anything fails, nothing is written.
     *
     * @return string the import id, so results can be read with rows()
     */
    public function apply(string $path, string $fileName): string
    {
        $this->pdo->beginTransaction();
        try {
            $this->pdo->prepare('SELECT pg_advisory_xact_lock(:key)')->execute(['key' => self::IMPORT_LOCK_KEY]);

            $importId = $this->stageAndClassify($path, $fileName, dryRun: false);
            $this->applier->apply($importId);

            $this->pdo->prepare("UPDATE imports SET status = 'applied', applied_at = now() WHERE id = :id")
                ->execute(['id' => $importId]);

            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            $this->logFailure($fileName, $e);
            throw $e;
        }

        $this->log->write('import_applied', ['import_id' => $importId, 'file_name' => $fileName]);

        return $importId;
    }

    /**
     * Streams results in line order, one page at a time.
     * @return Generator<int, RowResult>
     */
    public function rows(string $importId): Generator
    {
        $statement = $this->pdo->prepare(<<<'SQL'
            SELECT line, action, reason, detail
              FROM import_rows
             WHERE import_id = :id AND line > :after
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
                yield new RowResult(
                    $after,
                    Action::from($r['action']),
                    Reason::from($r['reason']),
                    $r['detail'] === null ? null : json_decode($r['detail'], true, flags: JSON_THROW_ON_ERROR),
                );
            }
        } while ($fetched === self::PAGE_SIZE);
    }

    private function stageAndClassify(string $path, string $fileName, bool $dryRun): string
    {
        $startedAt = microtime(true);

        if (!is_file($path)) {
            throw InvalidFileException::notFound($path);
        }
        if (!is_readable($path)) {
            throw InvalidFileException::notReadable($path);
        }

        $statement = $this->pdo->prepare(
            'INSERT INTO imports (file_name, file_sha256) VALUES (:name, :hash) RETURNING id'
        );
        $hash = (string) hash_file('sha256', $path);
        $statement->execute(['name' => $fileName, 'hash' => $hash]);
        $importId = (string) $statement->fetchColumn();

        $this->log->write('import_started', [
            'import_id' => $importId,
            'file_name' => $fileName,
            'file_sha256' => $hash,
            'dry_run' => $dryRun,
        ]);

        $this->stager->stage($importId, $path);
        $this->classifier->classify($importId);

        $this->pdo->prepare(<<<'SQL'
            UPDATE imports
               SET counts = (SELECT COALESCE(jsonb_object_agg(action, n), '{}'::jsonb)
                               FROM (SELECT action, COUNT(*) AS n FROM import_rows
                                      WHERE import_id = :id GROUP BY action) c)
             WHERE id = :id
            SQL)->execute(['id' => $importId]);

        $counts = $this->pdo->prepare('SELECT counts FROM imports WHERE id = :id');
        $counts->execute(['id' => $importId]);

        $this->log->write('import_classified', [
            'import_id' => $importId,
            'dry_run' => $dryRun,
            'counts' => json_decode((string) $counts->fetchColumn(), true),
            'duration_ms' => (int) round((microtime(true) - $startedAt) * 1000),
        ]);

        return $importId;
    }

    private function logFailure(string $fileName, Throwable $e): void
    {
        $this->log->write('import_failed', [
            'file_name' => $fileName,
            'error' => $e->getMessage(),
        ]);
    }
}
