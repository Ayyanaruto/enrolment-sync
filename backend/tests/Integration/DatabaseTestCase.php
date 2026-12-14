<?php
declare(strict_types=1);

namespace App\Tests\Integration;

use App\Database\Connection;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Base class for tests that need a real Postgres.
 * Start it first: docker compose up -d db
 */
abstract class DatabaseTestCase extends TestCase
{
    protected PDO $pdo;

    protected function setUp(): void
    {
        $this->pdo = Connection::fromEnv();

        foreach (glob(__DIR__ . '/../../migrations/*.sql') ?: [] as $file) {
            $this->pdo->exec((string) file_get_contents($file));
        }

        $this->pdo->exec('TRUNCATE people, enrolments, imports, import_rows RESTART IDENTITY CASCADE');
    }

    protected function fixture(string $name): string
    {
        return __DIR__ . '/../fixtures/' . $name;
    }

    protected function rowCount(string $table): int
    {
        return (int) $this->pdo->query("SELECT COUNT(*) FROM {$table}")->fetchColumn();
    }
}
