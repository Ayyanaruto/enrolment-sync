<?php
declare(strict_types=1);

namespace App\Http;

use App\Core\Csv\CsvReader;
use App\Core\Exception\ImportAlreadyAppliedException;
use App\Core\Exception\ImportNotFoundException;
use App\Core\Exception\InvalidFileException;
use App\Core\ImportService;
use App\Core\Model\Action;
use App\Core\Model\Reason;
use Closure;
use PDOException;
use Throwable;

/**
 * The HTTP API. Thin on purpose: it reads the request, calls ImportService, and writes JSON.
 *
 *   POST /imports                     upload a CSV (form field "file") and build the preview
 *   GET  /imports/{id}                summary and counts
 *   GET  /imports/{id}/rows           preview rows: ?action=&reason=&after=&limit=
 *   POST /imports/{id}/apply          apply a previewed import
 *   GET  /imports/{id}/rejects.csv    rows that need fixing, as CSV
 *   GET  /health                      is the API up?
 */
final class Api
{
    private const UUID = '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}';

    /** @param Closure(): ImportService $importService */
    public function __construct(
        private readonly Closure $importService,
        private readonly string $uploadDir,
    ) {}

    public function handle(string $method, string $uri): void
    {
        $path = rtrim((string) parse_url($uri, PHP_URL_PATH), '/') ?: '/';
        $path = (string) preg_replace('#^/api(?=/)#', '', $path);

        try {
            match (true) {
                $method === 'GET' && $path === '/health'
                    => $this->json(200, ['ok' => true]),
                $method === 'POST' && $path === '/imports'
                    => $this->upload(),
                $method === 'GET' && preg_match('#^/imports/(' . self::UUID . ')$#', $path, $m) === 1
                    => $this->json(200, $this->service()->summary($m[1])),
                $method === 'GET' && preg_match('#^/imports/(' . self::UUID . ')/rows$#', $path, $m) === 1
                    => $this->rows($m[1]),
                $method === 'POST' && preg_match('#^/imports/(' . self::UUID . ')/apply$#', $path, $m) === 1
                    => $this->apply($m[1]),
                $method === 'GET' && preg_match('#^/imports/(' . self::UUID . ')/rejects\.csv$#', $path, $m) === 1
                    => $this->rejects($m[1]),
                default
                    => $this->json(404, ['error' => "No route for {$method} {$path}"]),
            };
        } catch (BadRequest $e) {
            $this->json($e->status, ['error' => $e->getMessage()]);
        } catch (ImportNotFoundException $e) {
            $this->json(404, ['error' => $e->getMessage()]);
        } catch (ImportAlreadyAppliedException $e) {
            $this->json(409, ['error' => $e->getMessage()]);
        } catch (InvalidFileException $e) {
            $this->json(422, ['error' => $e->getMessage()]);
        } catch (PDOException $e) {
            error_log('Database error: ' . $e->getMessage());
            $this->json(503, ['error' => 'Database error. Please try again.']);
        } catch (Throwable $e) {
            error_log($e::class . ': ' . $e->getMessage());
            $message = str_starts_with($e->getMessage(), 'Could not connect') ? 'Database is unavailable.' : 'Unexpected server error.';
            $this->json(str_starts_with($e->getMessage(), 'Could not connect') ? 503 : 500, ['error' => $message]);
        }
    }

    private function service(): ImportService
    {
        return ($this->importService)();
    }

    private function upload(): void
    {
        $file = $_FILES['file'] ?? null;
        if (!is_array($file) || !isset($file['error'])) {
            throw new BadRequest('Send the CSV as a multipart form field named "file".');
        }

        match ((int) $file['error']) {
            UPLOAD_ERR_OK => null,
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => throw new BadRequest('The file is too large.', 413),
            UPLOAD_ERR_NO_FILE => throw new BadRequest('No file was uploaded.'),
            UPLOAD_ERR_PARTIAL => throw new BadRequest('The upload was interrupted. Please try again.'),
            default => throw new BadRequest('The upload failed on the server.', 500),
        };

        // Connect first: if the database is down, fail before the file is stored.
        $service = $this->service();

        if (!is_dir($this->uploadDir) && !@mkdir($this->uploadDir, 0775, true) && !is_dir($this->uploadDir)) {
            throw new BadRequest('The server cannot store uploads.', 500);
        }

        $originalName = basename((string) ($file['name'] ?? 'upload.csv')) ?: 'upload.csv';
        $storedPath = $this->uploadDir . '/' . bin2hex(random_bytes(16)) . '.csv';

        if (!move_uploaded_file((string) $file['tmp_name'], $storedPath)) {
            throw new BadRequest('The server could not save the upload.', 500);
        }

        try {
            $importId = $service->preview($storedPath, $originalName);
        } catch (InvalidFileException $e) {
            @unlink($storedPath);
            // Show the user's file name, never the server's internal path.
            throw new InvalidFileException(str_replace($storedPath, $originalName, $e->getMessage()));
        } catch (Throwable $e) {
            @unlink($storedPath);
            throw $e;
        }

        $this->json(201, $service->summary($importId));
    }

    private function rows(string $importId): void
    {
        $action = $this->enumParam('action', Action::class);
        $reason = $this->enumParam('reason', Reason::class);
        $after = $this->intParam('after', 0);
        $limit = $this->intParam('limit', 100);

        $rows = $this->service()->page($importId, $action, $reason, $after, $limit);
        $last = $rows === [] ? null : $rows[array_key_last($rows)]['line'];

        $this->json(200, [
            'rows' => $rows,
            'next_after' => count($rows) === max(1, min($limit, 500)) ? $last : null,
        ]);
    }

    private function apply(string $importId): void
    {
        $service = $this->service();
        $service->applyPreview($importId);

        $this->json(200, $service->summary($importId));
    }

    private function rejects(string $importId): void
    {
        $service = $this->service();
        $summary = $service->summary($importId);
        $rows = $service->rejects($importId);
        // Start the generator before sending headers, so a database error can still become a JSON response.
        // Then walk it with valid()/next(): a generator that has already started cannot be used in foreach.
        $rows->current();

        $name = 'rejects-' . (string) preg_replace('/[^A-Za-z0-9._-]/', '_', $summary['file_name']);
        http_response_code(200);
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $name . '"');

        $out = fopen('php://output', 'wb');
        if ($out === false) {
            return;
        }

        fputcsv($out, ['line', 'reason', 'message', ...CsvReader::REQUIRED_COLUMNS], ',', '"', '');
        while ($rows->valid()) {
            $row = $rows->current();
            $values = array_map(fn (string $column): string => (string) ($row['raw'][$column] ?? ''), CsvReader::REQUIRED_COLUMNS);
            fputcsv($out, [$row['line'], $row['reason'], $row['message'], ...$values], ',', '"', '');
            $rows->next();
        }
        fclose($out);
    }

    /**
     * @template T of \BackedEnum
     * @param class-string<T> $enum
     * @return T|null
     */
    private function enumParam(string $name, string $enum): ?\BackedEnum
    {
        $value = $_GET[$name] ?? '';
        if (!is_string($value) || $value === '') {
            return null;
        }

        return $enum::tryFrom($value) ?? throw new BadRequest("Unknown {$name}: {$value}");
    }

    private function intParam(string $name, int $default): int
    {
        $value = $_GET[$name] ?? null;
        if ($value === null || $value === '') {
            return $default;
        }
        if (!is_string($value) || !ctype_digit($value)) {
            throw new BadRequest("{$name} must be a whole number");
        }

        return (int) $value;
    }

    /** @param array<string, mixed> $body */
    private function json(int $status, array $body): void
    {
        http_response_code($status);
        header('Content-Type: application/json');
        echo json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
    }
}
