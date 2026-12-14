<?php
declare(strict_types=1);

namespace App\Core\Classification;

use App\Core\Csv\CsvReader;
use App\Core\Validation\InvalidRow;
use App\Core\Validation\ValidRow;
use App\Core\Validation\Validator;
use DateTimeImmutable;
use PDO;

/**
 * Streams the file row by row, validates each row, and bulk-loads it into import_rows.
 * Only BATCH_SIZE rows are ever held in PHP memory, whatever the file size.
 */
final class Stager
{
    private const BATCH_SIZE = 1000;

    private const COLUMNS = 'import_id, line, raw, email, first_name, last_name, course_code, role, '
        . 'starts_at, ends_at, status, source_updated_at, action, reason, detail';

    public function __construct(
        private readonly PDO $pdo,
        private readonly CsvReader $reader,
        private readonly Validator $validator,
    ) {}

    /** @return int number of rows staged */
    public function stage(string $importId, string $path): int
    {
        $batch = [];
        $count = 0;

        foreach ($this->reader->read($path) as $raw) {
            $batch[] = $this->toCopyLine($importId, $this->validator->validate($raw));
            $count++;

            if (count($batch) >= self::BATCH_SIZE) {
                $this->flush($batch);
                $batch = [];
            }
        }

        if ($batch !== []) {
            $this->flush($batch);
        }

        return $count;
    }

    /** @param list<string> $lines */
    private function flush(array $lines): void
    {
        // COPY is Postgres's bulk-load command: far faster than one INSERT per row.
        $this->pdo->pgsqlCopyFromArray('import_rows', $lines, "\t", '\\\\N', self::COLUMNS);
    }

    private function toCopyLine(string $importId, ValidRow|InvalidRow $row): string
    {
        $raw = json_encode($row->raw, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);

        if ($row instanceof InvalidRow) {
            $detail = json_encode(['message' => $row->message], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
            $fields = [$importId, (string) $row->line, $raw, null, null, null, null, null, null, null, null, null, 'skip', $row->reason->value, $detail];
        } else {
            // action and reason stay NULL: the Classifier decides them.
            $fields = [
                $importId, (string) $row->line, $raw,
                $row->email, $row->firstName, $row->lastName, $row->courseCode, $row->role,
                $this->timestamp($row->startsAt), $this->timestamp($row->endsAt),
                $row->status, $this->timestamp($row->sourceUpdatedAt),
                null, null, null,
            ];
        }

        return implode("\t", array_map($this->escape(...), $fields));
    }

    private function timestamp(DateTimeImmutable $value): string
    {
        return $value->format('Y-m-d H:i:s.uP');
    }

    /** Escapes a value for COPY's text format. NULL is written as \N. */
    private function escape(?string $value): string
    {
        if ($value === null) {
            return '\\N';
        }

        return strtr($value, ['\\' => '\\\\', "\t" => '\\t', "\n" => '\\n', "\r" => '\\r']);
    }
}
