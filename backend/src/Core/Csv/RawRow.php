<?php
declare(strict_types=1);

namespace App\Core\Csv;

final readonly class RawRow
{
    /** @param array<string, string> $values column name => raw value */
    public function __construct(
        public int $line,
        public array $values,
    ) {}
}