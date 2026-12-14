<?php
declare(strict_types=1);

namespace App\Core\Validation;

use DateTimeImmutable;
use DateTimeZone;
use Normalizer;

/**
 * Pure cleaning functions. No database, no side effects.
 */
final class Normaliser
{
    private const LOCAL_FORMATS = [
        'Y-m-d\TH:i:s.u',
        'Y-m-d\TH:i:s',
        'Y-m-d\TH:i',
        'Y-m-d H:i:s.u',
        'Y-m-d H:i:s',
        'Y-m-d H:i',
        'Y-m-d',
    ];

    private readonly DateTimeZone $local;
    private readonly DateTimeZone $utc;

    public function __construct(string $institutionTimezone = 'Pacific/Auckland')
    {
        $this->local = new DateTimeZone($institutionTimezone);
        $this->utc = new DateTimeZone('UTC');
    }

    public function email(string $value): string
    {
        return mb_strtolower(trim($value));
    }

    public function name(string $value): string
    {
        $value = Normalizer::normalize($value, Normalizer::FORM_C) ?: $value;
        // Whitespace first (tabs and newlines become spaces), then drop invisible characters.
        $value = (string) preg_replace('/[\s\p{Z}]+/u', ' ', $value);
        $value = trim((string) preg_replace('/[\p{Cc}\p{Cf}]/u', '', $value));

        $hasLetters = preg_match('/\p{L}/u', $value) === 1;
        $allUpper = $value === mb_strtoupper($value);
        $allLower = $value === mb_strtolower($value);

        if ($hasLetters && ($allUpper || $allLower)) {
            $value = mb_convert_case($value, MB_CASE_TITLE);
        }

        return $value;
    }

    public function courseCode(string $value): string
    {
        return mb_strtoupper(trim($value));
    }

    public function keyword(string $value): string
    {
        return strtolower(trim($value));
    }

    /**
     * Parses an institution-local timestamp and returns it in UTC.
     * Returns null when the value is not a real date or time.
     */
    public function localDateTime(string $value): ?DateTimeImmutable
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }

        if ($this->hasExplicitOffset($value)) {
            return $this->parseWithOffset($value);
        }

        foreach (self::LOCAL_FORMATS as $format) {
            $local = $this->strictParse($format, $value, $this->local);
            if ($local === null) {
                continue;
            }

            // Daylight-saving gap: e.g. 02:30 on the spring-forward night does not exist
            // in Auckland. PHP silently shifts it, so compare against the same wall-clock
            // time in UTC (which has no DST) and reject if they differ.
            $wallClock = $this->strictParse($format, $value, $this->utc);
            if ($wallClock === null || $local->format('Y-m-d H:i:s.u') !== $wallClock->format('Y-m-d H:i:s.u')) {
                return null;
            }

            return $local->setTimezone($this->utc);
        }

        return null;
    }

    private function hasExplicitOffset(string $value): bool
    {
        return preg_match('/[T ]\d{2}:\d{2}(:\d{2}(\.\d+)?)?(Z|[+-]\d{2}:?\d{2})$/i', $value) === 1;
    }

    private function parseWithOffset(string $value): ?DateTimeImmutable
    {
        $value = (string) preg_replace('/Z$/i', '+00:00', $value);

        foreach (self::LOCAL_FORMATS as $format) {
            foreach (['P', 'O'] as $offset) {
                $parsed = $this->strictParse($format . $offset, $value, $this->utc);
                if ($parsed !== null) {
                    return $parsed->setTimezone($this->utc);
                }
            }
        }

        return null;
    }

    private function strictParse(string $format, string $value, DateTimeZone $zone): ?DateTimeImmutable
    {
        $parsed = DateTimeImmutable::createFromFormat('!' . $format, $value, $zone);
        if ($parsed === false) {
            return null;
        }

        // Catches overflow such as 2027-02-30 or 25:00, which PHP would otherwise roll over.
        $errors = DateTimeImmutable::getLastErrors();
        if ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0)) {
            return null;
        }

        return $parsed;
    }
}
