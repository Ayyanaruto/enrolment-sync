<?php
declare(strict_types=1);

namespace App\Core\Exception;

use RuntimeException;

final class ImportNotFoundException extends RuntimeException
{
    public static function withId(string $id): self
    {
        return new self("Import not found: {$id}");
    }
}
