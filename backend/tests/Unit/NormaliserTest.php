<?php
declare(strict_types=1);

namespace App\Tests\Unit;

use App\Core\Validation\Normaliser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class NormaliserTest extends TestCase
{
    private Normaliser $n;

    protected function setUp(): void
    {
        $this->n = new Normaliser('Pacific/Auckland');
    }

    /** @return array<string, array{string, ?string}> */
    public static function dates(): array
    {
        return [
            'summer time NZDT +13'          => ['2027-01-15T09:00:00', '2027-01-14T20:00:00Z'],
            'winter time NZST +12'          => ['2027-07-15T09:00:00', '2027-07-14T21:00:00Z'],
            'space instead of T'            => ['2027-07-15 09:00', '2027-07-14T21:00:00Z'],
            'date only means midnight'      => ['2027-07-15', '2027-07-14T12:00:00Z'],
            'fractional seconds'            => ['2027-07-15T09:00:00.5', '2027-07-14T21:00:00Z'],
            'explicit Z is respected'       => ['2027-07-15T09:00:00Z', '2027-07-15T09:00:00Z'],
            'explicit offset is respected'  => ['2027-07-15T09:00:00+05:30', '2027-07-15T03:30:00Z'],
            'surrounding spaces'            => ['  2027-07-15T09:00:00 ', '2027-07-14T21:00:00Z'],
            'Feb 30 is rejected'            => ['2027-02-30T09:00:00', null],
            'hour 25 is rejected'           => ['2027-02-01T25:00:00', null],
            'month 13 is rejected'          => ['2027-13-01', null],
            'US format is rejected'         => ['02/01/2027', null],
            'text is rejected'              => ['next tuesday', null],
            'empty is rejected'             => ['', null],
            // Clocks jump 02:00 -> 03:00 on 26 Sep 2027, so 02:30 never happens.
            'DST gap time is rejected'      => ['2027-09-26T02:30:00', null],
            'just after DST gap is fine'    => ['2027-09-26T03:00:00', '2027-09-25T14:00:00Z'],
            // Clocks go 03:00 -> 02:00 on 4 Apr 2027, so 02:30 happens twice.
            // PHP picks the later one (standard time, +12). Documented in DECISIONS.md.
            'DST overlap picks later time'  => ['2027-04-04T02:30:00', '2027-04-03T14:30:00Z'],
        ];
    }

    #[DataProvider('dates')]
    public function testLocalDateTime(string $input, ?string $expectedUtc): void
    {
        $result = $this->n->localDateTime($input);

        self::assertSame($expectedUtc, $result?->format('Y-m-d\TH:i:s\Z'));
    }

    /** @return array<string, array{string, string}> */
    public static function names(): array
    {
        return [
            'all caps is fixed'          => ['JOHN', 'John'],
            'all lower is fixed'         => ['mary-jane', 'Mary-Jane'],
            'mixed case is kept'         => ['McDonald', 'McDonald'],
            'particles are kept'         => ['van der Berg', 'van der Berg'],
            'extra spaces and tabs'      => ["  van   der\tBerg ", 'van der Berg'],
            'decomposed accent to NFC'   => ["Rene\u{0301}", "Ren\u{00E9}"],
            'zero-width space removed'   => ["Ann\u{200B}a", 'Anna'],
            'non-breaking space'         => ["Ann\u{00A0}Marie", 'Ann Marie'],
        ];
    }

    #[DataProvider('names')]
    public function testName(string $input, string $expected): void
    {
        self::assertSame($expected, $this->n->name($input));
    }

    public function testEmailIsTrimmedAndLowercased(): void
    {
        self::assertSame('ayyan@example.com', $this->n->email('  Ayyan@Example.COM '));
    }

    public function testCourseCodeIsTrimmedAndUppercased(): void
    {
        self::assertSame('MATH101', $this->n->courseCode(' math101 '));
    }

    public function testKeywordIsTrimmedAndLowercased(): void
    {
        self::assertSame('student', $this->n->keyword(' Student '));
    }
}
