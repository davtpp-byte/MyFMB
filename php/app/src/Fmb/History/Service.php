<?php
declare(strict_types=1);

namespace Fmb\History;

use Fmb\Db;
use Fmb\Products;
use RuntimeException;

/**
 * Database side of automatic history. A faithful port of applyUserHistory / ensureUserHistory /
 * continueUserHistory in src/lib/history.ts and src/lib/history-continue.ts.
 *
 * - includeHistory(): the enrollment "include history" choice. Creates Everyday Checking and
 *   High-Yield Savings if missing, then applies the full 2023-2026 history ONCE. It is a no-op
 *   (returns false) for any user who already has completed activity, so real transactions are never
 *   overwritten.
 * - continueUser(): posts pattern activity after the last generated row, up to $through, plus
 *   product-history for opted-in extra accounts. Skipped entirely while history is paused for the user.
 *
 * Generated rows have reference = NULL (customer activity always has a reference, so the continuation
 * never touches it). is_history = 1 marks generated rows so the UI can label them fictional; the
 * original application did not set this flag, and no logic here depends on it.
 */
final class Service
{
    public const CHECKING_FLOOR_CENTS = 500_000;   // discretionary debits skipped below $5,000
    public const SAVINGS_APY_BPS = 425;            // 4.25%
    public const ROUTING_NUMBER = Products::ROUTING_NUMBER;

    /** Applies the full standard history. Returns false when completed activity already exists. */
    public static function includeHistory(int $userId): bool
    {
        return Db::transaction(function () use ($userId): bool {
            $user = self::lockUser($userId);
            $checking = self::ensureAccount($user, 'CHECKING');
            $savings = self::ensureAccount($user, 'SAVINGS');
            $existing = Db::one("SELECT id FROM transactions WHERE account_id IN (?, ?) AND status = 'COMPLETED' LIMIT 1",
                [$checking['id'], $savings['id']]);
            if ($existing !== null) {
                return false;
            }
            $generated = Generator::userHistory((string) $user['email'])['events'];
            $accountIds = ['CHECKING' => (int) $checking['id'], 'SAVINGS' => (int) $savings['id']];
            foreach ($accountIds as $id) {
                Db::run('UPDATE accounts SET created_at = ?, balance = 0 WHERE id = ?', [self::historyStartSql(), $id]);
            }
            $balances = ['CHECKING' => 0, 'SAVINGS' => 0];
            foreach ($generated as $e) {
                $balances[$e['account']] += $e['amount'];
                self::insertRow($accountIds[$e['account']], $e, $balances[$e['account']]);
            }
            foreach ($accountIds as $type => $id) {
                Db::run('UPDATE accounts SET balance = ? WHERE id = ?', [$balances[$type], $id]);
            }
            self::ensureBillPayee($userId, 'ComEd', 'UTILITIES', '•••• 0481');
            self::ensureBillPayee($userId, 'Lakeshore Properties', 'HOUSING', '•••• 5519');
            return true;
        });
    }

    /**
     * Posts missing pattern activity up to $through (inclusive). Idempotent; safe on every dashboard load.
     *
     * @return array{skipped:bool,added:int}
     */
    public static function continueUser(int $userId, int $through): array
    {
        return Db::transaction(function () use ($userId, $through): array {
            $user = self::lockUser($userId);
            if ((int) $user['history_paused'] === 1) {
                return ['skipped' => true, 'added' => 0];
            }
            $accounts = Db::all("SELECT * FROM accounts WHERE user_id = ? AND status = 'ACTIVE' ORDER BY created_at ASC, id ASC", [$userId]);
            if ($accounts === []) {
                return ['skipped' => true, 'added' => 0];
            }
            $checking = self::firstOfType($accounts, 'CHECKING');
            $savings = self::firstOfType($accounts, 'SAVINGS');
            $added = 0;
            $hadHistory = false;

            if ($checking !== null && self::hasOpening((int) $checking['id'], Generator::OPENING_DESCRIPTION)) {
                $hadHistory = true;
                $lastChecking = self::lastGenerated((int) $checking['id']) ?? Generator::HISTORY_END;
                $lastSavings = $savings !== null ? (self::lastGenerated((int) $savings['id']) ?? Generator::HISTORY_END) : Generator::HISTORY_END;
                $from = max(Generator::HISTORY_END, $lastChecking, $lastSavings);
                $events = ContinuingGenerator::generate((string) $user['email'], $from, $through);
                $added += self::insertEvents($checking, array_values(array_filter($events, static fn ($e) => $e['account'] === 'CHECKING')));
                if ($savings !== null) {
                    $added += self::insertEvents($savings, array_values(array_filter($events, static fn ($e) => $e['account'] === 'SAVINGS')));
                }
            }

            // Extra product accounts (business, money market, CD, extra savings, credit cards, extra checking).
            $extra = array_values(array_filter($accounts, static function (array $account) use ($checking, $savings): bool {
                if ($checking === null) {
                    return true;
                }
                if ((int) $account['id'] === (int) $checking['id']) {
                    return false;
                }
                if ($savings !== null && (int) $account['id'] === (int) $savings['id']) {
                    return false;
                }
                return Products::isDepositAccountType((string) $account['type']) || Products::isCreditAccountType((string) $account['type']);
            }));
            foreach ($extra as $account) {
                $productCode = self::productCodeForAccountType((string) $account['type'], (string) $account['name']);
                $opening = ProductHistory::openingDescriptionFor($productCode);
                $lastGen = self::lastGenerated((int) $account['id']);
                $optedIn = self::hasOpening((int) $account['id'], $opening)
                    || (Products::isCreditAccountType((string) $account['type']) && $lastGen !== null);
                if (!$optedIn) {
                    continue;
                }
                $hadHistory = true;
                $last = $lastGen ?? 0;
                $events = array_values(array_filter(
                    ProductHistory::generate((string) $user['email'], $productCode, $through),
                    static fn (array $e): bool => $e['ts'] > $last && $e['ts'] <= $through,
                ));
                $added += self::insertEvents($account, $events);
            }

            return ['skipped' => !$hadHistory, 'added' => $added];
        });
    }

    /** @return array<string,mixed> */
    private static function lockUser(int $userId): array
    {
        $user = Db::one('SELECT id, email, history_paused FROM users WHERE id = ? FOR UPDATE', [$userId]);
        if ($user === null) {
            throw new RuntimeException('User not found.');
        }
        return $user;
    }

    /** @param array<string,mixed> $user @return array<string,mixed> */
    private static function ensureAccount(array $user, string $type): array
    {
        $existing = Db::one('SELECT * FROM accounts WHERE user_id = ? AND type = ? ORDER BY created_at ASC, id ASC LIMIT 1', [$user['id'], $type]);
        if ($existing !== null) {
            return $existing;
        }
        $number = self::uniqueAccountNumber((string) $user['email'], $type);
        $name = $type === 'CHECKING' ? 'Everyday Checking' : 'High-Yield Savings';
        Db::run('INSERT INTO accounts (user_id, type, name, account_number, routing_number, balance, status, apy_bps, created_at)
                 VALUES (?, ?, ?, ?, ?, 0, ?, ?, ?)', [
            $user['id'], $type, $name, $number, self::ROUTING_NUMBER, 'ACTIVE',
            $type === 'SAVINGS' ? self::SAVINGS_APY_BPS : null, self::historyStartSql(),
        ]);
        $id = (int) Db::pdo()->lastInsertId();
        if ($type === 'CHECKING') {
            Db::run("INSERT INTO cards (account_id, last4, brand, kind, status, daily_limit) VALUES (?, ?, 'Visa', 'DEBIT', 'ACTIVE', 50000)",
                [$id, substr($number, -4)]);
        }
        return Db::one('SELECT * FROM accounts WHERE id = ?', [$id]);
    }

    /** Port of uniqueAccountNumber/derivedAccountNumber in history.ts (leading "1", salt "TYPE:attempt"). */
    private static function uniqueAccountNumber(string $email, string $type): string
    {
        for ($attempt = 0; $attempt < 50; $attempt++) {
            $candidate = self::derivedAccountNumber($email, "{$type}:{$attempt}");
            if (Db::one('SELECT id FROM accounts WHERE account_number = ?', [$candidate]) === null) {
                return $candidate;
            }
        }
        throw new RuntimeException('Could not allocate an account number.');
    }

    public static function derivedAccountNumber(string $key, string $salt): string
    {
        $rng = new Rng(Rng::hashSeed("{$key}:{$salt}"));
        $num = '1';
        for ($i = 0; $i < 11; $i++) {
            $num .= (string) (int) floor($rng->next() * 10);
        }
        return $num;
    }

    private static function ensureBillPayee(int $userId, string $name, string $category, string $mask): void
    {
        if (Db::one('SELECT id FROM bill_payees WHERE user_id = ? AND name = ?', [$userId, $name]) === null) {
            Db::run('INSERT INTO bill_payees (user_id, name, category, account_mask) VALUES (?, ?, ?, ?)', [$userId, $name, $category, $mask]);
        }
    }

    /** @param list<array<string,mixed>> $accounts */
    private static function firstOfType(array $accounts, string $type): ?array
    {
        foreach ($accounts as $a) {
            if ($a['type'] === $type) {
                return $a;
            }
        }
        return null;
    }

    private static function hasOpening(int $accountId, string $description): bool
    {
        return Db::one("SELECT id FROM transactions WHERE account_id = ? AND description = ? AND status = 'COMPLETED' LIMIT 1",
            [$accountId, $description]) !== null;
    }

    /** Unix seconds of the latest generated row (reference IS NULL), or null. */
    private static function lastGenerated(int $accountId): ?int
    {
        $row = Db::one("SELECT created_at FROM transactions WHERE account_id = ? AND status = 'COMPLETED' AND reference IS NULL
                        ORDER BY created_at DESC, id DESC LIMIT 1", [$accountId]);
        return $row === null ? null : Db::ts((string) $row['created_at']);
    }

    /**
     * Running-balance insert. Debits on non-credit accounts that would take the balance below the floor are
     * skipped, as in the original. Returns the number of rows inserted.
     *
     * @param array<string,mixed>       $account
     * @param list<array<string,mixed>> $events
     */
    private static function insertEvents(array $account, array $events): int
    {
        if ($events === []) {
            return 0;
        }
        $isCredit = Products::isCreditAccountType((string) $account['type']);
        $plan = self::applyFloor((int) $account['balance'], $events, $isCredit);
        if ($plan['rows'] === []) {
            return 0;
        }
        foreach ($plan['rows'] as $row) {
            self::insertRow((int) $account['id'], $row['event'], $row['balance']);
        }
        Db::run('UPDATE accounts SET balance = ? WHERE id = ?', [$plan['balance'], (int) $account['id']]);
        return count($plan['rows']);
    }

    /**
     * Pure floor rule (unit-tested). Walks the events in order from $startBalance. A debit on a non-credit account
     * whose resulting balance would be below CHECKING_FLOOR_CENTS is skipped and does not move the balance.
     * Credits always post, and debits on credit (card) accounts are never skipped.
     *
     * @param list<array<string,mixed>> $events
     * @return array{rows:list<array{event:array<string,mixed>,balance:int}>,balance:int,skipped:int}
     */
    public static function applyFloor(int $startBalance, array $events, bool $isCredit): array
    {
        $balance = $startBalance;
        $rows = [];
        $skipped = 0;
        foreach ($events as $e) {
            $next = $balance + (int) $e['amount'];
            if (!$isCredit && (int) $e['amount'] < 0 && $next < self::CHECKING_FLOOR_CENTS) {
                $skipped++;
                continue;
            }
            $balance = $next;
            $rows[] = ['event' => $e, 'balance' => $balance];
        }
        return ['rows' => $rows, 'balance' => $balance, 'skipped' => $skipped];
    }

    /** @param array<string,mixed> $e */
    private static function insertRow(int $accountId, array $e, int $balanceAfter): void
    {
        Db::run('INSERT INTO transactions (account_id, amount, type, category, description, counterparty, payment_method,
                    status, reference, balance_after, is_history, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, NULL, ?, 1, ?)', [
            $accountId, $e['amount'], $e['type'], $e['category'], $e['description'],
            $e['counterparty'], $e['paymentMethod'], 'COMPLETED', $balanceAfter,
            gmdate('Y-m-d H:i:s', (int) $e['ts']) . '.000000',
        ]);
    }

    private static function historyStartSql(): string
    {
        return gmdate('Y-m-d H:i:s', Generator::HISTORY_START) . '.000000';
    }

    /** Port of productCodeForAccountType in history-continue.ts. */
    public static function productCodeForAccountType(string $type, string $name): string
    {
        return match (true) {
            $type === 'BUSINESS_CHECKING' => 'BUSINESS_CHECKING',
            $type === 'BUSINESS_SAVINGS' => 'BUSINESS_SAVINGS',
            $type === 'MONEY_MARKET' => 'MONEY_MARKET',
            $type === 'CD' => 'CD_12',
            $type === 'CREDIT' => (($travel = Products::byCode('CREDIT_TRAVEL')) !== null && str_contains($name, (string) $travel['shortName']))
                ? 'CREDIT_TRAVEL' : 'CREDIT_CASH_REWARDS',
            $type === 'SAVINGS' => 'HIGH_YIELD_SAVINGS',
            default => 'EVERYDAY_CHECKING',
        };
    }
}
