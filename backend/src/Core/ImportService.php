<?php
declare(strict_types=1);

namespace App\Core;

use App\Core\Classification\Classifier;
use App\Core\Classification\Stager;
use App\Core\Csv\CsvReader;
use App\Core\Exception\InvalidFileException;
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

    public function __construct(
        private readonly PDO $pdo,
        private readonly Stager $stager,
        private readonly Classifier $classifier,
    ) {}

    /** Wires up the default collaborators, so every entry point builds the core the same way. */
    public static function create(PDO $pdo, string $institutionTimezone = 'Pacific/Auckland'): self
    {
        $validator = new Validator(new Normaliser($institutionTimezone));

        return new self($pdo, new Stager($pdo, new CsvReader(), $validator), new Classifier($pdo));
    }

    /**
     * Builds the preview and keeps it (for the web UI: preview now, apply later).
     * @return string the import id
     */
    public function preview(string $path, string $fileName): string
    {
        $this->pdo->beginTransaction();
        try {
            $importId = $this->stageAndClassify($path, $fileName);
            $this->pdo->commit();
            return $importId;
        } catch (Throwable $e) {
            $this->pdo->rollBack();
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
            $importId = $this->stageAndClassify($path, basename($path));
            foreach ($this->rows($importId) as $row) {
                $onRow($row);
            }
        } finally {
            $this->pdo->rollBack();
        }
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

    private function stageAndClassify(string $path, string $fileName): string
    {
        if (!is_file($path)) {
            throw InvalidFileException::notFound($path);
        }
        if (!is_readable($path)) {
            throw InvalidFileException::notReadable($path);
        }

        $statement = $this->pdo->prepare(
            'INSERT INTO imports (file_name, file_sha256) VALUES (:name, :hash) RETURNING id'
        );
        $statement->execute(['name' => $fileName, 'hash' => (string) hash_file('sha256', $path)]);
        $importId = (string) $statement->fetchColumn();

        $this->stager->stage($importId, $path);
        $this->classifier->classify($importId);

        $this->pdo->prepare(<<<'SQL'
            UPDATE imports
               SET counts = (SELECT COALESCE(jsonb_object_agg(action, n), '{}'::jsonb)
                               FROM (SELECT action, COUNT(*) AS n FROM import_rows
                                      WHERE import_id = :id GROUP BY action) c)
             WHERE id = :id
            SQL)->execute(['id' => $importId]);

        return $importId;
    }
}
