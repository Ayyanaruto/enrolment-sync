<?php
declare(strict_types=1);

namespace App\Tests\Integration;

use App\Cli\ImportCommand;
use App\Core\ImportService;
use App\Core\Model\RowResult;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class DryRunTest extends DatabaseTestCase
{
    private function command(): CommandTester
    {
        return new CommandTester(new ImportCommand(fn (): ImportService => ImportService::create($this->pdo)));
    }

    /** @return array<int, string> line => "action/reason" */
    private function dryRun(string $fixture): array
    {
        $results = [];
        ImportService::create($this->pdo)->dryRun(
            $this->fixture($fixture),
            function (RowResult $row) use (&$results): void {
                $results[$row->line] = $row->action->value . '/' . $row->reason->value;
            },
        );
        return $results;
    }

    /** The exact output reviewers compare against. If this fails, the JSON contract broke. */
    public function testSampleFileMatchesExpectedJsonExactly(): void
    {
        $tester = $this->command();

        $exitCode = $tester->execute([
            '--file' => $this->fixture('sample.csv'),
            '--dry-run' => true,
            '--format' => 'json',
        ]);

        self::assertSame(Command::SUCCESS, $exitCode);
        self::assertSame(
            trim((string) file_get_contents($this->fixture('sample_expected.json'))),
            trim($tester->getDisplay()),
        );
    }

    public function testDryRunLeavesTheDatabaseUntouched(): void
    {
        $this->dryRun('sample.csv');

        self::assertSame(0, $this->rowCount('imports'));
        self::assertSame(0, $this->rowCount('import_rows'));
        self::assertSame(0, $this->rowCount('people'));
        self::assertSame(0, $this->rowCount('enrolments'));
    }

    public function testDuplicatesConflictsAndExistingData(): void
    {
        // c: stored and identical. d: stored, status differs. e: stored copy is newer than the file.
        $this->pdo->exec(<<<'SQL'
            INSERT INTO people (email, first_name, last_name, source_updated_at) VALUES
              ('c@x.com', 'Cy', 'Ng', '2026-11-30 21:00Z'),
              ('d@x.com', 'Di', 'Ho', '2026-11-01 00:00Z'),
              ('e@x.com', 'Ed', 'Wu', '2027-01-01 00:00Z');
            INSERT INTO enrolments (person_id, course_code, role, starts_at, ends_at, status, source_updated_at)
              SELECT id, 'ART1', 'student', '2027-01-31 20:00Z', '2027-06-30 05:00Z', 'active', source_updated_at
                FROM people;
            SQL);

        self::assertSame([
            1  => 'create/ok',
            2  => 'skip/duplicate_in_file',        // later repeat, newer: first one still wins
            3  => 'skip/stale_source',             // later repeat, older than the first (and uppercase email)
            4  => 'conflict/role_conflict_in_file', // b@x.com is teacher and student in PHY1
            5  => 'conflict/role_conflict_in_file',
            6  => 'conflict/role_conflict_in_file',
            7  => 'unchanged/ok',
            8  => 'update/ok',
            9  => 'skip/stale_source',             // database has newer data
            10 => 'skip/bad_date',                 // 02:30 on DST night does not exist
        ], $this->dryRun('duplicates_and_db.csv'));

        self::assertSame(3, $this->rowCount('enrolments'), 'dry run must not change existing data');
    }

    public function testUpdateRowExplainsWhatChanges(): void
    {
        $this->pdo->exec(<<<'SQL'
            INSERT INTO people (email, first_name, last_name, source_updated_at)
              VALUES ('d@x.com', 'Di', 'Ho', '2026-11-01 00:00Z');
            INSERT INTO enrolments (person_id, course_code, role, starts_at, ends_at, status, source_updated_at)
              SELECT id, 'ART1', 'student', '2027-01-31 20:00Z', '2027-06-30 05:00Z', 'active', source_updated_at
                FROM people;
            SQL);

        $detail = null;
        ImportService::create($this->pdo)->dryRun(
            $this->fixture('duplicates_and_db.csv'),
            function (RowResult $row) use (&$detail): void {
                if ($row->line === 8) {
                    $detail = $row->detail;
                }
            },
        );

        // assertEquals, not assertSame: jsonb does not keep key order.
        self::assertEquals(['status' => ['from' => 'active', 'to' => 'suspended']], $detail);
    }

    public function testMissingFileFailsCleanly(): void
    {
        $tester = $this->command();

        $exitCode = $tester->execute(['--file' => '/no/such/file.csv', '--dry-run' => true]);

        self::assertSame(Command::FAILURE, $exitCode);
        self::assertStringContainsString('File not found', $tester->getDisplay());
    }

    public function testMissingFileOptionIsInvalid(): void
    {
        self::assertSame(Command::INVALID, $this->command()->execute(['--dry-run' => true]));
    }

    public function testUnknownFormatIsInvalid(): void
    {
        $exitCode = $this->command()->execute([
            '--file' => $this->fixture('sample.csv'),
            '--dry-run' => true,
            '--format' => 'xml',
        ]);

        self::assertSame(Command::INVALID, $exitCode);
    }
}
