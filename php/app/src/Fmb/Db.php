<?php
declare(strict_types=1);

namespace Fmb;

use PDO;
use PDOStatement;
use Throwable;

/**
 * Thin PDO wrapper for MySQL/MariaDB. Prepared statements only, exceptions on error,
 * UTC session time zone, strict SQL mode, and transactions that roll back on any throwable.
 */
final class Db
{
    private static ?PDO $pdo = null;

    public static function connect(): PDO
    {
        if (self::$pdo !== null) {
            return self::$pdo;
        }
        $dsn = Env::get('DB_DSN');
        $user = Env::get('DB_USER', '') ?? '';
        $pass = Env::get('DB_PASSWORD', '') ?? '';
        if ($dsn === null || $dsn === '') {
            $host = Env::get('DB_HOST', 'localhost');
            $name = Env::get('DB_NAME', '');
            $port = Env::get('DB_PORT', '3306');
            $dsn = "mysql:host={$host};port={$port};dbname={$name};charset=utf8mb4";
        }
        self::$pdo = self::open($dsn, $user, $pass);
        return self::$pdo;
    }

    /** Opens a new connection (used by tests and the CLI tools). */
    public static function open(string $dsn, string $user, string $pass): PDO
    {
        $pdo = new PDO($dsn, $user, $pass, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            // Report matched rows (not just changed rows) so claim checks like "exactly one row" are reliable.
            PDO::MYSQL_ATTR_FOUND_ROWS => true,
        ]);
        $pdo->exec("SET time_zone = '+00:00'");
        $pdo->exec("SET SESSION sql_mode = 'STRICT_ALL_TABLES,NO_ENGINE_SUBSTITUTION,ONLY_FULL_GROUP_BY'");
        return $pdo;
    }

    /** Parses a UTC DATETIME(6) string from MySQL into a Unix timestamp. */
    public static function ts(?string $value): int
    {
        if ($value === null || $value === '') {
            return 0;
        }
        $dt = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', substr($value, 0, 19), new \DateTimeZone('UTC'));
        return $dt === false ? 0 : $dt->getTimestamp();
    }

    public static function setConnection(PDO $pdo): void
    {
        self::$pdo = $pdo;
    }

    public static function pdo(): PDO
    {
        return self::connect();
    }

    /** @param array<int|string,mixed> $params */
    public static function run(string $sql, array $params = []): PDOStatement
    {
        $stmt = self::connect()->prepare($sql);
        $stmt->execute($params);
        return $stmt;
    }

    /** @param array<int|string,mixed> $params @return array<string,mixed>|null */
    public static function one(string $sql, array $params = []): ?array
    {
        $row = self::run($sql, $params)->fetch();
        return $row === false ? null : $row;
    }

    /** @param array<int|string,mixed> $params @return list<array<string,mixed>> */
    public static function all(string $sql, array $params = []): array
    {
        return self::run($sql, $params)->fetchAll();
    }

    /**
     * Runs $fn inside a transaction. Rolls back on any throwable and rethrows.
     * Nested calls use a savepoint, so an outer caller (for example one customer's whole backfill) can make
     * several steps atomic: if any step fails, the savepoint and everything inside it is rolled back.
     */
    public static function transaction(callable $fn): mixed
    {
        $pdo = self::connect();
        if ($pdo->inTransaction()) {
            $savepoint = 'fmb_sp_' . bin2hex(random_bytes(4));
            $pdo->exec('SAVEPOINT ' . $savepoint);
            try {
                $result = $fn($pdo);
                $pdo->exec('RELEASE SAVEPOINT ' . $savepoint);
                return $result;
            } catch (Throwable $e) {
                $pdo->exec('ROLLBACK TO SAVEPOINT ' . $savepoint);
                throw $e;
            }
        }
        // READ COMMITTED: every plain read inside the transaction sees the latest committed row,
        // so balance and reservation checks made after taking an account lock are never stale.
        $pdo->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
        $pdo->beginTransaction();
        try {
            $result = $fn($pdo);
            $pdo->commit();
            return $result;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }
}
