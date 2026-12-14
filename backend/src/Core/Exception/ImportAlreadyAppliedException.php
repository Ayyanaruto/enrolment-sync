<?php
declare(strict_types=1);

namespace App\Core\Exception;

use RuntimeException;

final class ImportAlreadyAppliedException extends RuntimeException
{
    public static function withId(string $id): self
    {
        return new self("Import {$id} has already been applied. Upload the file again to re-import it.");
    }
}
