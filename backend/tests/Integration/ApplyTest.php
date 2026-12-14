<?php
declare(strict_types=1);

namespace App\Tests\Integration;

use App\Core\ImportService;

final class ApplyTest extends DatabaseTestCase
{
    private const HEADER = 'email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at';

    /** @var list<string> */
    private array $tempFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $file) {
            @unlink($file);
        }
    }

    private function csv(string ...$rows): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'apply');
        file_put_contents($path, self::HEADER . "\n" . implode("\n", $rows) . "\n");
        $this->tempFiles[] = $path;
        return $path;
    }

    /** @return array<int, string> line => "action/reason" */
    private function apply(string $path): array
    {
        $service = ImportService::create($this->pdo);
        $results = [];
        foreach ($service->rows($service->apply($path, basename($path))) as $row) {
            $results[$row->line] = $row->action->value . '/' . $row->reason->value;
        }
        return $results;
    }

    private function statusOf(string $email, string $course): string
    {
        $statement = $this->pdo->prepare(
            'SELECT e.status FROM enrolments e JOIN people p ON p.id = e.person_id
              WHERE p.email = :email AND e.course_code = :course'
        );
        $statement->execute(['email' => $email, 'course' => $course]);
        return (string) $statement->fetchColumn();
    }

    /**
     * A fingerprint of every stored row, including xmin, Postgres's row version.
     * If any row is written, even with identical values, xmin changes.
     */
    private function fingerprint(): string
    {
        return (string) $this->pdo->query(<<<'SQL'
            SELECT md5(string_agg(t, '|' ORDER BY t)) FROM (
                SELECT p.xmin::text || row(p.*)::text AS t FROM people p
                UNION ALL
                SELECT e.xmin::text || row(e.*)::text FROM enrolments e
            ) x
            SQL)->fetchColumn();
    }

    public function testApplyingSampleCreatesValidRowsOnly(): void
    {
        $this->apply($this->fixture('sample.csv'));

        // 36 rows: 1 invalid email, 1 missing field, 2 role conflicts -> 32 created
        self::assertSame(32, $this->rowCount('enrolments'));
        self::assertSame(32, $this->rowCount('people'));
        self::assertSame('applied', $this->pdo->query('SELECT status FROM imports')->fetchColumn());
    }

    public function testImportingTheSameFileTwiceChangesNothing(): void
    {
        $this->apply($this->fixture('sample.csv'));
        $before = $this->fingerprint();

        $second = $this->apply($this->fixture('sample.csv'));

        self::assertSame($before, $this->fingerprint(), 'second import must not write any row');
        self::assertNotContains('create/ok', $second);
        self::assertNotContains('update/ok', $second);
    }

    public function testOlderDataNeverOverwritesNewerData(): void
    {
        $this->apply($this->csv('a@x.com,Ann,Lee,MATH101,student,2027-02-01T09:00:00,2027-06-30T17:00:00,active,2026-12-01T10:00:00'));

        $result = $this->apply($this->csv('a@x.com,Ann,Lee,MATH101,student,2027-02-01T09:00:00,2027-06-30T17:00:00,suspended,2026-11-01T10:00:00'));

        self::assertSame([1 => 'skip/stale_source'], $result);
        self::assertSame('active', $this->statusOf('a@x.com', 'MATH101'));
    }

    public function testNewerDataUpdatesAndOtherRowsAreUntouched(): void
    {
        $this->apply($this->csv(
            'a@x.com,Ann,Lee,MATH101,student,2027-02-01T09:00:00,2027-06-30T17:00:00,active,2026-12-01T10:00:00',
            'b@x.com,Bo,Kim,MATH101,student,2027-02-01T09:00:00,2027-06-30T17:00:00,active,2026-12-01T10:00:00',
        ));

        $result = $this->apply($this->csv(
            'a@x.com,Ann,Lee,MATH101,student,2027-02-01T09:00:00,2027-06-30T17:00:00,suspended,2026-12-02T10:00:00',
        ));

        self::assertSame([1 => 'update/ok'], $result);
        self::assertSame('suspended', $this->statusOf('a@x.com', 'MATH101'));
        self::assertSame('active', $this->statusOf('b@x.com', 'MATH101'), 'rows missing from the file stay as they are');
    }

    public function testNewEnrolmentsGetSyncRev(): void
    {
        $this->apply($this->fixture('sample.csv'));

        self::assertSame(['80bf0e70'], $this->pdo->query('SELECT DISTINCT sync_rev FROM enrolments')->fetchAll(\PDO::FETCH_COLUMN));
    }

    public function testFailedImportWritesNothing(): void
    {
        try {
            ImportService::create($this->pdo)->apply('/no/such/file.csv', 'file.csv');
            self::fail('Expected an exception');
        } catch (\Throwable) {
        }

        self::assertSame(0, $this->rowCount('imports'));
        self::assertSame(0, $this->rowCount('enrolments'));
        self::assertFalse($this->pdo->inTransaction());
    }

    /** Runs two real CLI processes at the same moment against the same database. */
    public function testTwoImportsAtTheSameTimeDoNotCorruptData(): void
    {
        $command = sprintf('php %s import --file %s --format=json',
            escapeshellarg(__DIR__ . '/../../bin/sync'),
            escapeshellarg($this->fixture('sample.csv')),
        );

        $processes = [];
        for ($i = 0; $i < 2; $i++) {
            $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            self::assertIsResource($process);
            $processes[] = [$process, $pipes];
        }

        $actions = [];
        foreach ($processes as [$process, $pipes]) {
            $stdout = (string) stream_get_contents($pipes[1]);
            $stderr = (string) stream_get_contents($pipes[2]);
            self::assertSame(0, proc_close($process), $stderr);

            $rows = json_decode($stdout, true, 512, JSON_THROW_ON_ERROR)['rows'];
            $actions[] = array_count_values(array_column($rows, 'action'));
        }

        // One import created the rows, the other waited and found them unchanged.
        usort($actions, fn (array $a, array $b): int => isset($a['create']) <=> isset($b['create']));
        self::assertSame(32, $actions[0]['unchanged'] ?? 0);
        self::assertSame(32, $actions[1]['create'] ?? 0);
        self::assertSame(32, $this->rowCount('enrolments'));
    }
}
