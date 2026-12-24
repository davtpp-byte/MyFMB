<?php
declare(strict_types=1);

namespace FmbTest;

use DateTimeImmutable;
use DateTimeZone;
use Fmb\Db;
use Fmb\Migrator;
use PDO;
use RuntimeException;

/**
 * Integration fixtures. Requires FMB_TEST_DSN, FMB_TEST_USER, FMB_TEST_PASSWORD. The database name
 * MUST start with fmb_test_; the helper drops and recreates tables only inside that database.
 */
final class Support
{
    private static bool $ready = false;

    public static function pdo(): PDO
    {
        if (!self::$ready) {
            $dsn = getenv('FMB_TEST_DSN') ?: '';
            if (!preg_match('/dbname=(fmb_test_[a-z0-9_]+)/', $dsn)) {
                throw new RuntimeException('FMB_TEST_DSN must name a database starting with fmb_test_.');
            }
            putenv('APP_ENCRYPTION_KEY=' . base64_encode(random_bytes(32)));
            $pdo = Db::open($dsn, (string) getenv('FMB_TEST_USER'), (string) getenv('FMB_TEST_PASSWORD'));
            Db::setConnection($pdo);
            self::dropAll($pdo);
            (new Migrator($pdo, dirname(__DIR__, 2) . '/app/migrations'))->migrate();
            self::$ready = true;
        }
        return Db::pdo();
    }

    public static function reset(): void
    {
        self::$ready = false;
        self::pdo();
    }

    private static function dropAll(PDO $pdo): void
    {
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        foreach ($pdo->query('SHOW FULL TABLES WHERE Table_type = "BASE TABLE"')->fetchAll(PDO::FETCH_NUM) as [$table]) {
            $pdo->exec('DROP TABLE IF EXISTS `' . str_replace('`', '', (string) $table) . '`');
        }
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
    }

    public static function user(string $role = 'CUSTOMER', string $enrollment = 'APPROVED', bool $mfa = false, string $password = 'correct horse battery'): int
    {
        $email = 'user' . bin2hex(random_bytes(4)) . '@example.test';
        Db::run('INSERT INTO users (email, password_hash, first_name, last_name, role, enrollment_status, mfa_enabled) VALUES (?, ?, ?, ?, ?, ?, ?)', [
            $email, password_hash($password, PASSWORD_DEFAULT), 'Test', 'User', $role, $enrollment, $mfa ? 1 : 0,
        ]);
        return (int) Db::pdo()->lastInsertId();
    }

    /** The customer that owns an account, or 0 when the account does not exist. */
    public static function ownerOf(int $accountId): int
    {
        $row = Db::one('SELECT user_id FROM accounts WHERE id = ?', [$accountId]);
        return $row === null ? 0 : (int) $row['user_id'];
    }

    public static function account(int $userId, int $balanceCents, string $type = 'CHECKING'): int
    {
        Db::run('INSERT INTO accounts (user_id, type, name, account_number, routing_number, balance) VALUES (?, ?, ?, ?, ?, ?)', [
            $userId, $type, 'Test account', (string) random_int(1_000_000_000, 1_999_999_999), '021000021', $balanceCents,
        ]);
        return (int) Db::pdo()->lastInsertId();
    }

    /** A pending payment debit (negative) or admin credit (positive). Returns the transaction id. */
    public static function pending(int $accountId, int $amountCents, string $reference, string $method = 'ACH'): int
    {
        Db::run("INSERT INTO transactions (account_id, amount, type, category, description, payment_method, status, reference)
                 VALUES (?, ?, 'WITHDRAWAL', 'OTHER', 'Test payment', ?, 'PENDING_APPROVAL', ?)", [$accountId, $amountCents, $method, $reference]);
        return (int) Db::pdo()->lastInsertId();
    }

    public static function balance(int $accountId): int
    {
        return (int) Db::one('SELECT balance FROM accounts WHERE id = ?', [$accountId])['balance'];
    }

    public static function status(string $reference): string
    {
        return (string) Db::one('SELECT MIN(status) AS s FROM transactions WHERE reference = ?', [$reference])['s'];
    }

    /** A fixed "now" for deterministic tests: Friday 2026-12-04 15:00 Eastern (after the ACH cutoff). */
    public static function fridayAfterCutoff(): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-12-04 15:00:00', new DateTimeZone('America/New_York'));
    }
}
