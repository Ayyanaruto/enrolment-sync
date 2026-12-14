<?php
declare(strict_types=1);

namespace App\Tests\Unit;

use App\Core\Csv\CsvReader;
use App\Core\Exception\InvalidFileException;
use PHPUnit\Framework\TestCase;

final class CsvReaderTest extends TestCase
{
    private const HEADER = 'email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at';
    private const ROW    = 'a@x.com,Ann,Lee,MATH101,student,2027-02-01T09:00:00,2027-06-30T17:00:00,active,2026-12-01T10:00:00';

    /** @var list<string> */
    private array $tempFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $file) {
            @unlink($file);
        }
    }

    private function csv(string $content): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'csv');
        file_put_contents($path, $content);
        $this->tempFiles[] = $path;
        return $path;
    }

    /** @return list<\App\Core\Csv\RawRow> */
    private function readAll(string $path): array
    {
        return iterator_to_array((new CsvReader())->read($path), false);
    }

    public function testReadsSimpleFile(): void
    {
        $rows = $this->readAll($this->csv(self::HEADER . "\n" . self::ROW . "\n"));

        self::assertCount(1, $rows);
        self::assertSame(1, $rows[0]->line);
        self::assertSame('a@x.com', $rows[0]->values['email']);
        self::assertSame('MATH101', $rows[0]->values['course_code']);
    }

    public function testStripsUtf8Bom(): void
    {
        $rows = $this->readAll($this->csv("\xEF\xBB\xBF" . self::HEADER . "\n" . self::ROW));

        self::assertSame('a@x.com', $rows[0]->values['email']);
    }

    public function testDetectsSemicolonDelimiter(): void
    {
        $content = str_replace(',', ';', self::HEADER . "\n" . self::ROW);
        $rows = $this->readAll($this->csv($content));

        self::assertSame('Ann', $rows[0]->values['first_name']);
    }

    public function testHeaderCaseAndOrderDoNotMatter(): void
    {
        $header = ' Status ,EMAIL,First Name,last_name,course_code,role,starts_at,ends_at,source_updated_at';
        $row    = 'active,a@x.com,Ann,Lee,MATH101,student,2027-02-01T09:00:00,2027-06-30T17:00:00,2026-12-01T10:00:00';
        $rows = $this->readAll($this->csv($header . "\n" . $row));

        self::assertSame('active', $rows[0]->values['status']);
        self::assertSame('Ann', $rows[0]->values['first_name']);
    }

    public function testSkipsBlankLinesWithoutCountingThem(): void
    {
        $rows = $this->readAll($this->csv(self::HEADER . "\n\n" . self::ROW . "\n\n" . self::ROW . "\n"));

        self::assertCount(2, $rows);
        self::assertSame([1, 2], [$rows[0]->line, $rows[1]->line]);
    }

    public function testQuotedFieldWithNewlineIsOneRow(): void
    {
        $row = 'a@x.com,"Ann' . "\n" . 'Marie",Lee,MATH101,student,2027-02-01T09:00:00,2027-06-30T17:00:00,active,2026-12-01T10:00:00';
        $rows = $this->readAll($this->csv(self::HEADER . "\n" . $row . "\n" . self::ROW));

        self::assertCount(2, $rows);
        self::assertSame(2, $rows[1]->line);
    }

    public function testShortRowGivesEmptyValues(): void
    {
        $rows = $this->readAll($this->csv(self::HEADER . "\n" . 'a@x.com,Ann'));

        self::assertSame('', $rows[0]->values['status']);
    }

    public function testConvertsWindows1252ToUtf8(): void
    {
        $row = "a@x.com,Ren\xE9,Lee,MATH101,student,2027-02-01T09:00:00,2027-06-30T17:00:00,active,2026-12-01T10:00:00";
        $rows = $this->readAll($this->csv(self::HEADER . "\n" . $row));

        self::assertSame('René', $rows[0]->values['first_name']);
    }

    public function testMissingFileThrows(): void
    {
        $this->expectException(InvalidFileException::class);
        $this->readAll('/no/such/file.csv');
    }

    public function testMissingColumnThrows(): void
    {
        $this->expectException(InvalidFileException::class);
        $this->expectExceptionMessage('status');
        $this->readAll($this->csv('email,first_name,last_name,course_code,role,starts_at,ends_at,source_updated_at' . "\n"));
    }

    public function testEmptyFileThrows(): void
    {
        $this->expectException(InvalidFileException::class);
        $this->readAll($this->csv(''));
    }
}