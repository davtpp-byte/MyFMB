<?php
declare(strict_types=1);

namespace FmbTest;

use DateTimeImmutable;
use DateTimeZone;
use Fmb\Db;
use Fmb\History\Generator;
use Fmb\History\Service;

/**
 * Database-backed history: includes the generated 2023-2026 history for a fixed fictional identity, then
 * continues it. Expected values come from the ORIGINAL TypeScript output in php/tests/fixtures/history-golden.json.
 */
final class HistoryServiceTest
{
    private const KEY = 'golden.one@example.test';

    /** @return array<string,mixed> */
    private static function golden(): array
    {
        $raw = file_get_contents(__DIR__ . '/../fixtures/history-golden.json');
        if ($raw === false) {
            throw new \RuntimeException('golden fixture missing');
        }
        return json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    }

    private static function fixedUser(): int
    {
        Db::run("INSERT INTO users (email, password_hash, first_name, last_name, role, enrollment_status) VALUES (?, ?, 'Golden', 'One', 'CUSTOMER', 'APPROVED')",
            [self::KEY, password_hash('correct horse battery', PASSWORD_DEFAULT)]);
        return (int) Db::pdo()->lastInsertId();
    }

    private static function accountOf(int $userId, string $type): array
    {
        return Db::one('SELECT * FROM accounts WHERE user_id = ? AND type = ? ORDER BY created_at, id LIMIT 1', [$userId, $type]);
    }

    private static function ts(string $iso): int
    {
        return (new DateTimeImmutable($iso))->getTimestamp();
    }

    public function testIncludeHistoryMatchesOriginalReconciliation(): void
    {
        Support::reset();
        $g = self::golden();
        $userId = self::fixedUser();

        Assert::true(Service::includeHistory($userId), 'first include applies history');
        Assert::false(Service::includeHistory($userId), 'second include is a no-op (never overwrites)');

        $checking = self::accountOf($userId, 'CHECKING');
        $savings = self::accountOf($userId, 'SAVINGS');
        $s = $g['history'][self::KEY]['summary'];
        Assert::same($s['checkingEnding'], (int) $checking['balance'], 'checking ending matches original');
        Assert::same($s['savingsEnding'], (int) $savings['balance'], 'savings ending matches original');
        $rows = (int) Db::one("SELECT COUNT(*) AS n FROM transactions WHERE account_id IN (?, ?)", [$checking['id'], $savings['id']])['n'];
        Assert::same(count($g['history'][self::KEY]['events']), $rows, 'row count matches original');
        Assert::same(2, (int) Db::one('SELECT COUNT(*) AS n FROM bill_payees WHERE user_id = ?', [$userId])['n'], 'canonical bill payees');
        Assert::same(1, (int) Db::one('SELECT COUNT(*) AS n FROM cards WHERE account_id = ?', [$checking['id']])['n'], 'debit card issued');
        Assert::same('1', substr((string) $checking['account_number'], 0, 1), 'history account numbers keep the "1" prefix');
    }

    public function testContinuationMatchesOriginalWindowsAndIsIdempotent(): void
    {
        Support::reset();
        $g = self::golden();
        $userId = self::fixedUser();
        Service::includeHistory($userId);
        $checking = self::accountOf($userId, 'CHECKING');
        $savings = self::accountOf($userId, 'SAVINGS');

        foreach ($g['continuation'][self::KEY] as $window) {
            $through = self::ts($window['to']);
            $expected = $window['events'];
            $expectedChecking = array_values(array_filter($expected, static fn (array $e) => $e['account'] === 'CHECKING'));
            $expectedSavings = array_values(array_filter($expected, static fn (array $e) => $e['account'] === 'SAVINGS'));

            $result = Service::continueUser($userId, $through);
            Assert::false($result['skipped'], 'continuation runs for an included user');
            Assert::same(count($expected), $result['added'], "window ending {$window['to']} posts the original number of events");
            $again = Service::continueUser($userId, $through);
            Assert::same(0, $again['added'], "second run at {$window['to']} is a no-op");

            $sumChecking = array_sum(array_column($expectedChecking, 'amount'));
            $sumSavings = array_sum(array_column($expectedSavings, 'amount'));
            $lastChecking = self::accountOf($userId, 'CHECKING');
            $lastSavings = self::accountOf($userId, 'SAVINGS');
            Assert::same($sumChecking + (int) $checking['balance'], (int) $lastChecking['balance'], 'checking balance moves by the original amounts');
            Assert::same($sumSavings + (int) $savings['balance'], (int) $lastSavings['balance'], 'savings balance moves by the original amounts');
            $checking = $lastChecking;
            $savings = $lastSavings;
        }
    }

    public function testPausedHistoryIsNotContinued(): void
    {
        Support::reset();
        $userId = self::fixedUser();
        Service::includeHistory($userId);
        Db::run('UPDATE users SET history_paused = 1, history_paused_at = UTC_TIMESTAMP(6) WHERE id = ?', [$userId]);
        $before = (int) Db::one('SELECT COUNT(*) AS n FROM transactions')['n'];
        $result = Service::continueUser($userId, self::ts('2027-02-15T12:00:00Z'));
        Assert::true($result['skipped'], 'paused history is skipped');
        Assert::same(0, $result['added'], 'paused history adds nothing');
        Assert::same($before, (int) Db::one('SELECT COUNT(*) AS n FROM transactions')['n'], 'no rows written while paused');
    }

    public function testCustomerRowsAreNeverTouched(): void
    {
        Support::reset();
        $userId = self::fixedUser();
        Service::includeHistory($userId);
        $checking = self::accountOf($userId, 'CHECKING');
        Db::run("INSERT INTO transactions (account_id, amount, type, category, description, status, reference, balance_after, created_at)
                 VALUES (?, -12345, 'WITHDRAWAL', 'OTHER', 'Customer transfer', 'COMPLETED', 'cust-1', 0, UTC_TIMESTAMP(6))", [$checking['id']]);
        Service::continueUser($userId, self::ts('2027-02-15T12:00:00Z'));
        Assert::same(1, (int) Db::one("SELECT COUNT(*) AS n FROM transactions WHERE reference = 'cust-1' AND amount = -12345")['n'], 'customer row kept intact');
    }

    public function testExtraProductAccountContinuesFromItsOwnOpening(): void
    {
        Support::reset();
        $g = self::golden();
        $userId = self::fixedUser();
        Service::includeHistory($userId);

        // An opted-in Premier Money Market account: its opening deposit is already posted.
        Db::run("INSERT INTO accounts (user_id, type, name, account_number, routing_number, balance, apy_bps, created_at)
                 VALUES (?, 'MONEY_MARKET', 'Premier Money Market', '1700000000001', '021000021', 0, 390, ?)",
            [$userId, gmdate('Y-m-d H:i:s', Generator::HISTORY_START) . '.000000']);
        $mm = Db::one("SELECT * FROM accounts WHERE account_number = '1700000000001'");
        Db::run("INSERT INTO transactions (account_id, amount, type, category, description, counterparty, payment_method, status, balance_after, created_at)
                 VALUES (?, 2500000, 'DEPOSIT', 'TRANSFER', 'Opening deposit — Premier Money Market', 'External bank ••1234', 'ACH', 'COMPLETED', 2500000, ?)",
            [$mm['id'], gmdate('Y-m-d H:i:s', Generator::HISTORY_START) . '.000000']);
        Db::run('UPDATE accounts SET balance = 2500000 WHERE id = ?', [$mm['id']]);

        $through = self::ts('2027-02-15T12:00:00Z');
        $result = Service::continueUser($userId, $through);
        $expected = 0;
        foreach ($g['products'][self::KEY]['MONEY_MARKET'] as $e) {
            if (self::ts($e['date']) > Generator::HISTORY_START && self::ts($e['date']) <= $through) {
                $expected++;
            }
        }
        Assert::true($expected > 0, 'fixture has money market activity');
        $mm = Db::one("SELECT * FROM accounts WHERE account_number = '1700000000001'");
        Assert::same($expected, (int) Db::one('SELECT COUNT(*) AS n FROM transactions WHERE account_id = ? AND reference IS NULL', [$mm['id']])['n'] - 1, 'money market continuation rows match the original product history');
        Assert::true($result['added'] >= $expected, 'continuation reports the product rows');
    }
}

