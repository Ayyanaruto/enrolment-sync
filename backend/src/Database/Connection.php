<?php
declare(strict_types=1);

namespace App\Database;

use PDO;
use PDOException;
use RuntimeException;

final class Connection
{
    public static function fromEnv(): PDO
    {
        $host = self::env('DB_HOST', '127.0.0.1');
        $port = self::env('DB_PORT', '5432');
        $name = self::env('DB_NAME', 'sync');
        $user = self::env('DB_USER', 'sync');
        $pass = self::env('DB_PASSWORD', 'sync');

        $dsn = sprintf('pgsql:host=%s;port=%s;dbname=%s', $host, $port, $name);

        try {
            $pdo = new PDO($dsn, $user, $pass, [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
            ]);
        } catch (PDOException $e) {
            throw new RuntimeException(
                sprintf('Could not connect to PostgreSQL at %s:%s/%s: %s', $host, $port, $name, $e->getMessage()),
                previous: $e,
            );
        }

        $pdo->exec("SET TIME ZONE 'UTC'");

        return $pdo;
    }

    private static function env(string $key, string $default): string
    {
        $value = getenv($key);

        return ($value === false || $value === '') ? $default : $value;
    }
}