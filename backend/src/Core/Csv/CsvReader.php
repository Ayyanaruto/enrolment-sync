<?php
declare(strict_types=1);

namespace App\Core\Csv;

use App\Core\Exception\InvalidFileException;
use Generator;

final class CsvReader
{
    public const REQUIRED_COLUMNS = [
        'email', 'first_name', 'last_name',
        'course_code', 'role',
        'starts_at', 'ends_at',
        'status', 'source_updated_at',
    ];

    private const DELIMITERS = [',', ';', "\t", '|'];

    /**
     * Streams rows one at a time, so memory stays flat for any file size.
     *
     * @return Generator<int, RawRow>
     */
    public function read(string $path): Generator
    {
        if (!is_file($path)) {
            throw InvalidFileException::notFound($path);
        }
        if (!is_readable($path)) {
            throw InvalidFileException::notReadable($path);
        }

        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            throw InvalidFileException::notReadable($path);
        }

        try {
            $headerLine = fgets($handle);
            if ($headerLine === false || trim($headerLine) === '') {
                throw InvalidFileException::empty($path);
            }

            $this->rejectUtf16($headerLine);
            $headerLine = $this->stripUtf8Bom($headerLine);

            $delimiter = $this->detectDelimiter($headerLine);
            $columns   = $this->mapColumns(
                str_getcsv(rtrim($headerLine, "\r\n"), $delimiter, '"', '')
            );

            $line = 0;
            while (($fields = fgetcsv($handle, null, $delimiter, '"', '')) !== false) {
                if ($this->isBlank($fields)) {
                    continue;
                }

                $line++;
                $values = [];
                foreach ($columns as $name => $index) {
                    $values[$name] = $this->toUtf8(trim((string) ($fields[$index] ?? '')));
                }

                yield new RawRow($line, $values);
            }
        } finally {
            fclose($handle);
        }
    }

    private function rejectUtf16(string $firstLine): void
    {
        if (str_starts_with($firstLine, "\xFF\xFE") || str_starts_with($firstLine, "\xFE\xFF")) {
            throw InvalidFileException::unsupportedEncoding('UTF-16');
        }
    }

    private function stripUtf8Bom(string $line): string
    {
        return str_starts_with($line, "\xEF\xBB\xBF") ? substr($line, 3) : $line;
    }

    private function detectDelimiter(string $headerLine): string
    {
        $best = ',';
        $bestCount = 0;
        foreach (self::DELIMITERS as $candidate) {
            $count = substr_count($headerLine, $candidate);
            if ($count > $bestCount) {
                $best = $candidate;
                $bestCount = $count;
            }
        }
        return $best;
    }

    /**
     * @param list<string|null> $header
     * @return array<string, int> column name => position in the row
     */
    private function mapColumns(array $header): array
    {
        $positions = [];
        foreach ($header as $index => $name) {
            $normalised = strtolower(trim((string) $name));
            $normalised = (string) preg_replace('/[\s\-]+/', '_', $normalised);
            if ($normalised !== '' && !isset($positions[$normalised])) {
                $positions[$normalised] = $index;
            }
        }

        $missing = array_values(array_diff(self::REQUIRED_COLUMNS, array_keys($positions)));
        if ($missing !== []) {
            throw InvalidFileException::missingColumns($missing);
        }

        $columns = [];
        foreach (self::REQUIRED_COLUMNS as $name) {
            $columns[$name] = $positions[$name];
        }
        return $columns;
    }

    /** @param list<string|null> $fields */
    private function isBlank(array $fields): bool
    {
        foreach ($fields as $field) {
            if (trim((string) $field) !== '') {
                return false;
            }
        }
        return true;
    }

    private function toUtf8(string $value): string
    {
        if ($value === '' || mb_check_encoding($value, 'UTF-8')) {
            return $value;
        }
        return mb_convert_encoding($value, 'UTF-8', 'Windows-1252');
    }
}