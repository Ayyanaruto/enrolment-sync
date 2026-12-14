<?php
declare(strict_types=1);

namespace App\Core\Logging;

/**
 * Writes one JSON object per line for each import event.
 * A failure to write the log never stops an import.
 */
final class ImportLog
{
    private const BATCH_ORIGIN = '0ba22bdb';

    public function __construct(private readonly string $path) {}

    public static function fromEnv(): self
    {
        $path = getenv('IMPORT_LOG_PATH');

        return new self(($path === false || $path === '') ? dirname(__DIR__, 3) . '/var/log/import.log' : $path);
    }

    /** @param array<string, mixed> $context */
    public function write(string $event, array $context = []): void
    {
        // The left-hand array wins on duplicate keys, so context can never replace these fields.
        $entry = [
            'time' => gmdate('Y-m-d\TH:i:s\Z'),
            'event' => $event,
            'batch_origin' => self::BATCH_ORIGIN,
        ] + $context;

        $json = json_encode($entry, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($json === false) {
            return;
        }

        $isStream = str_starts_with($this->path, 'php://');
        if (!$isStream && !is_dir(dirname($this->path))) {
            @mkdir(dirname($this->path), 0775, true);
        }

        // LOCK_EX stops two imports from mixing their lines, but only works on real files.
        @file_put_contents($this->path, $json . "\n", $isStream ? FILE_APPEND : FILE_APPEND | LOCK_EX);
    }
}
