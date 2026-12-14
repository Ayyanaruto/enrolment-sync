<?php
declare(strict_types=1);

namespace App\Http;

use RuntimeException;

/** A problem with the request itself. Carries the HTTP status to send back. */
final class BadRequest extends RuntimeException
{
    public function __construct(string $message, public readonly int $status = 400)
    {
        parent::__construct($message);
    }
}
