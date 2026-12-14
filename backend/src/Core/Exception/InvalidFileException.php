<?php
declare(strict_types=1);

namespace App\Core\Exception;

use RuntimeException;

final class InvalidFileException extends RuntimeException
{
    public static function notFound(string $path): self
    {
        return new self("File not found: {$path}");
    }

    public static function notReadable(string $path): self
    {
        return new self("File is not readable: {$path}");
    }

    public static function empty(string $path): self
    {
        return new self("File is empty: {$path}");
    }

    public static function unsupportedEncoding(string $encoding): self
    {
        return new self("Unsupported file encoding: {$encoding}. Please export as UTF-8.");
    }

    /** @param list<string> $columns */
    public static function missingColumns(array $columns): self
    {
        return new self('Missing required columns: ' . implode(', ', $columns));
    }
}