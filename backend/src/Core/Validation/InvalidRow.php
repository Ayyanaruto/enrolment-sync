<?php
declare(strict_types=1);

namespace App\Core\Validation;

use App\Core\Model\Reason;

/**
 * A row that failed validation: the reason code for the JSON output,
 * plus a human-readable message for the UI and rejects.csv.
 */
final readonly class InvalidRow
{
    /** @param array<string, string> $raw */
    public function __construct(
        public int $line,
        public Reason $reason,
        public string $message,
        public array $raw,
    ) {}
}