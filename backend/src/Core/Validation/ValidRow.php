<?php
declare(strict_types=1);

namespace App\Core\Validation;

use DateTimeImmutable;

/**
 * A row that passed validation, with every field normalised:
 * lower-case email, title-case names, upper-case course code, UTC dates.
 */
final readonly class ValidRow
{
    /** @param array<string, string> $raw */
    public function __construct(
        public int $line,
        public string $email,
        public string $firstName,
        public string $lastName,
        public string $courseCode,
        public string $role,
        public DateTimeImmutable $startsAt,
        public DateTimeImmutable $endsAt,
        public string $status,
        public DateTimeImmutable $sourceUpdatedAt,
        public array $raw,
    ) {}
}
