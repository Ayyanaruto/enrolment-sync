<?php
declare(strict_types=1);

namespace App\Tests\Unit;

use App\Core\Csv\RawRow;
use App\Core\Model\Reason;
use App\Core\Validation\InvalidRow;
use App\Core\Validation\Normaliser;
use App\Core\Validation\ValidRow;
use App\Core\Validation\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ValidatorTest extends TestCase
{
    private const GOOD = [
        'email'             => ' Ann.Lee@Example.com ',
        'first_name'        => 'ANN',
        'last_name'         => 'lee',
        'course_code'       => ' math101 ',
        'role'              => 'Student',
        'starts_at'         => '2027-02-01T09:00:00',
        'ends_at'           => '2027-06-30T17:00:00',
        'status'            => 'ACTIVE',
        'source_updated_at' => '2026-12-01T10:00:00',
    ];

    private Validator $validator;

    protected function setUp(): void
    {
        $this->validator = new Validator(new Normaliser('Pacific/Auckland'));
    }

    /** @param array<string, string> $overrides */
    private function validate(array $overrides = []): ValidRow|InvalidRow
    {
        return $this->validator->validate(new RawRow(7, array_merge(self::GOOD, $overrides)));
    }

    public function testValidRowIsNormalised(): void
    {
        $row = $this->validate();

        self::assertInstanceOf(ValidRow::class, $row);
        self::assertSame(7, $row->line);
        self::assertSame('ann.lee@example.com', $row->email);
        self::assertSame('Ann', $row->firstName);
        self::assertSame('Lee', $row->lastName);
        self::assertSame('MATH101', $row->courseCode);
        self::assertSame('student', $row->role);
        self::assertSame('active', $row->status);
        self::assertSame('2027-01-31T20:00:00Z', $row->startsAt->format('Y-m-d\TH:i:s\Z'));
        self::assertSame('UTC', $row->startsAt->getTimezone()->getName());
    }

    /** @return array<string, array{array<string, string>, Reason}> */
    public static function invalidRows(): array
    {
        return [
            'empty email'              => [['email' => ''], Reason::MissingField],
            'empty first name'         => [['first_name' => '   '], Reason::MissingField],
            'empty ends_at'            => [['ends_at' => ''], Reason::MissingField],
            'unknown role'             => [['role' => 'lecturer'], Reason::MissingField],
            'unknown status'           => [['status' => 'deleted'], Reason::MissingField],
            'name only invisible chars' => [['first_name' => "\u{200B}"], Reason::MissingField],
            'no @ sign'                => [['email' => 'ann.example.com'], Reason::InvalidEmail],
            'space in email'           => [['email' => 'ann lee@example.com'], Reason::InvalidEmail],
            'two @ signs'              => [['email' => 'a@@example.com'], Reason::InvalidEmail],
            'bad starts_at'            => [['starts_at' => '2027-02-30'], Reason::BadDate],
            'bad source_updated_at'    => [['source_updated_at' => 'yesterday'], Reason::BadDate],
            'DST gap time'             => [['starts_at' => '2027-09-26T02:30:00'], Reason::BadDate],
            'ends before start'        => [['ends_at' => '2027-01-01T00:00:00'], Reason::EndsBeforeStart],
        ];
    }

    /** @param array<string, string> $overrides */
    #[DataProvider('invalidRows')]
    public function testInvalidRows(array $overrides, Reason $expected): void
    {
        $row = $this->validate($overrides);

        self::assertInstanceOf(InvalidRow::class, $row);
        self::assertSame($expected, $row->reason);
        self::assertSame(7, $row->line);
        self::assertNotSame('', $row->message);
    }

    public function testEndsEqualToStartIsAllowed(): void
    {
        self::assertInstanceOf(ValidRow::class, $this->validate(['ends_at' => self::GOOD['starts_at']]));
    }

    public function testMissingFieldIsReportedBeforeInvalidEmail(): void
    {
        $row = $this->validate(['email' => 'bad', 'status' => '']);

        self::assertInstanceOf(InvalidRow::class, $row);
        self::assertSame(Reason::MissingField, $row->reason);
    }

    public function testInvalidEmailIsReportedBeforeBadDate(): void
    {
        $row = $this->validate(['email' => 'bad', 'starts_at' => 'nope']);

        self::assertInstanceOf(InvalidRow::class, $row);
        self::assertSame(Reason::InvalidEmail, $row->reason);
    }

    public function testBadDateIsReportedBeforeEndsBeforeStart(): void
    {
        $row = $this->validate(['starts_at' => 'nope', 'ends_at' => '2020-01-01']);

        self::assertInstanceOf(InvalidRow::class, $row);
        self::assertSame(Reason::BadDate, $row->reason);
    }
}
