<?php
declare(strict_types=1);

namespace App\Core\Validation;

use App\Core\Csv\CsvReader;
use App\Core\Csv\RawRow;
use App\Core\Model\Reason;

/**
 * Checks one row on its own. Checks run in a fixed order and stop at the first failure:
 * missing_field -> invalid_email -> bad_date -> ends_before_start.
 */
final class Validator
{
    public const ROLES = ['student', 'teacher', 'assistant'];
    public const STATUSES = ['active', 'suspended'];

    private const DATE_FIELDS = ['starts_at', 'ends_at', 'source_updated_at'];

    public function __construct(private readonly Normaliser $normaliser) {}

    public function validate(RawRow $row): ValidRow|InvalidRow
    {
        $v = $row->values;

        foreach (CsvReader::REQUIRED_COLUMNS as $column) {
            if (trim($v[$column] ?? '') === '') {
                return $this->invalid($row, Reason::MissingField, "{$column} is empty");
            }
        }

        $role = $this->normaliser->keyword($v['role']);
        if (!in_array($role, self::ROLES, true)) {
            return $this->invalid($row, Reason::MissingField, "role '{$v['role']}' is not one of " . implode(', ', self::ROLES));
        }

        $status = $this->normaliser->keyword($v['status']);
        if (!in_array($status, self::STATUSES, true)) {
            return $this->invalid($row, Reason::MissingField, "status '{$v['status']}' is not one of " . implode(', ', self::STATUSES));
        }

        $email = $this->normaliser->email($v['email']);
        if (filter_var($email, FILTER_VALIDATE_EMAIL, FILTER_FLAG_EMAIL_UNICODE) === false) {
            return $this->invalid($row, Reason::InvalidEmail, "'{$v['email']}' is not a valid email address");
        }

        $dates = [];
        foreach (self::DATE_FIELDS as $field) {
            $parsed = $this->normaliser->localDateTime($v[$field]);
            if ($parsed === null) {
                return $this->invalid($row, Reason::BadDate, "{$field} '{$v[$field]}' is not a valid date and time in the institution's time zone");
            }
            $dates[$field] = $parsed;
        }

        if ($dates['ends_at'] < $dates['starts_at']) {
            return $this->invalid($row, Reason::EndsBeforeStart, "ends_at {$v['ends_at']} is before starts_at {$v['starts_at']}");
        }

        $firstName = $this->normaliser->name($v['first_name']);
        $lastName = $this->normaliser->name($v['last_name']);
        if ($firstName === '' || $lastName === '') {
            return $this->invalid($row, Reason::MissingField, 'name is empty after cleaning');
        }

        return new ValidRow(
            line: $row->line,
            email: $email,
            firstName: $firstName,
            lastName: $lastName,
            courseCode: $this->normaliser->courseCode($v['course_code']),
            role: $role,
            startsAt: $dates['starts_at'],
            endsAt: $dates['ends_at'],
            status: $status,
            sourceUpdatedAt: $dates['source_updated_at'],
            raw: $v,
        );
    }

    private function invalid(RawRow $row, Reason $reason, string $message): InvalidRow
    {
        return new InvalidRow($row->line, $reason, $message, $row->values);
    }
}
