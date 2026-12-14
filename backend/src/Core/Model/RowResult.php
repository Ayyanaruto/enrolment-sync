<?php
declare(strict_types=1);

namespace App\Core\Model;

/** The outcome for one row of the file, as shown in the preview. */
final readonly class RowResult
{
    /** @param array<string, mixed>|null $detail */
    public function __construct(
        public int $line,
        public Action $action,
        public Reason $reason,
        public ?array $detail = null,
    ) {}
}
