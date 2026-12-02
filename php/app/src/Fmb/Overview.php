<?php
declare(strict_types=1);

namespace Fmb;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Dashboard data, mirroring getOverview() in src/lib/queries.ts. Month windows and labels use bank
 * time (America/New_York): the original reads the month from the server's local zone, and the bank's
 * business calendar is fixed to that zone. The 30-day window is elapsed time. Only posted (COMPLETED)
 * transactions count, as in the original.
 */
final class Overview
{
    /** categoryMeta() from src/lib/categories.ts. */
    private const CATEGORY_META = [
        'INCOME' => ['Income', '#0e7c4a'],
        'HOUSING' => ['Housing', '#002855'],
        'FOOD' => ['Food & dining', '#d8232a'],
        'TRANSPORT' => ['Transportation', '#e07b39'],
        'SHOPPING' => ['Shopping', '#7b5ea7'],
        'ENTERTAINMENT' => ['Entertainment', '#2f80ed'],
        'UTILITIES' => ['Utilities', '#b7791f'],
        'HEALTH' => ['Health', '#219653'],
        'TRANSFER' => ['Transfers', '#5b7a99'],
        'SAVINGS' => ['Savings', '#0f766e'],
        'OTHER' => ['Other', '#8a8f98'],
    ];

    public static function categoryMeta(string $category): array
    {
        return self::CATEGORY_META[$category] ?? self::CATEGORY_META['OTHER'];
    }

    /** accountTypeLabel() from src/lib/products.ts. */
    public static function accountTypeLabel(string $type): string
    {
        return match ($type) {
            'SAVINGS' => 'Savings',
            'BUSINESS_CHECKING' => 'Business checking',
            'BUSINESS_SAVINGS' => 'Business savings',
            'MONEY_MARKET' => 'Money market',
            'CD' => 'Certificate of deposit',
            'CREDIT' => 'Credit card',
            default => 'Checking',
        };
    }

    /** accountIcon() in the dashboard page: the Lucide icon name for an account type. */
    public static function accountIconName(string $type): string
    {
        return match ($type) {
            'SAVINGS', 'BUSINESS_SAVINGS', 'MONEY_MARKET' => 'PiggyBank',
            'BUSINESS_CHECKING' => 'Briefcase',
            'CD' => 'Landmark',
            'CREDIT' => 'CreditCard',
            default => 'Wallet',
        };
    }

    /** "4.25", "4.5", "4" from basis points, as JavaScript prints the APY number. */
    public static function apyText(?int $bps): ?string
    {
        if ($bps === null || $bps === 0) {
            return null;
        }
        return rtrim(rtrim(sprintf('%.2f', $bps / 100), '0'), '.');
    }

    /** JavaScript Math.round for the percentages used on the dashboard. */
    private static function jsRound(float $x): int
    {
        return (int) floor($x + 0.5);
    }

    /**
     * @param list<array<string,mixed>> $accounts rows from DashboardController::accountsFor (with 'available')
     * @return array<string,mixed>
     */
    public static function build(int $userId, array $accounts): array
    {
        $deposit = array_values(array_filter($accounts, static fn (array $a): bool => $a['type'] !== 'CREDIT'));
        $credit = array_values(array_filter($accounts, static fn (array $a): bool => $a['type'] === 'CREDIT'));
        $totalBalance = array_sum(array_map(static fn (array $a): int => (int) $a['balance'], $deposit));
        $savings = null;
        foreach ($deposit as $a) {
            if ($a['type'] === 'SAVINGS') {
                $savings = $a;
                break;
            }
        }

        $cards = Db::all(
            'SELECT c.id, c.account_id, c.last4, c.brand, c.kind, c.status, a.name AS account_name, a.type AS account_type, a.balance AS account_balance
             FROM cards c JOIN accounts a ON a.id = c.account_id WHERE a.user_id = ? ORDER BY c.created_at, c.id',
            [$userId]
        );
        $pending = (int) (Db::one("SELECT COUNT(*) AS n FROM product_applications WHERE user_id = ? AND status = 'PENDING_APPROVAL'", [$userId])['n'] ?? 0);
        $recent = Db::all(
            'SELECT t.id, t.account_id, t.amount, t.type, t.category, t.description, t.counterparty, t.payment_method, t.status,
                    t.reference, t.scheduled_for, t.posting_error, t.created_at, a.name AS account_name
             FROM transactions t JOIN accounts a ON a.id = t.account_id
             WHERE a.user_id = ? ORDER BY t.created_at DESC, t.id DESC LIMIT 12',
            [$userId]
        );
        $posted = Db::all(
            "SELECT t.account_id, t.amount, t.category, t.created_at
             FROM transactions t JOIN accounts a ON a.id = t.account_id
             WHERE a.user_id = ? AND t.status = 'COMPLETED' ORDER BY t.created_at DESC, t.id DESC LIMIT 4000",
            [$userId]
        );

        // Month windows and labels use bank time (America/New_York), the zone the original app runs in.
        $now = time();
        $bank = new DateTimeZone(BusinessCalendar::BANK_TIME_ZONE);
        $local = (new DateTimeImmutable('@' . $now))->setTimezone($bank);
        $startOfMonth = static fn (string $relative): int => $local->modify($relative)->setTime(0, 0)->getTimestamp();
        $monthStart = $startOfMonth('first day of this month');
        $nextMonth = $startOfMonth('first day of next month');
        $lastMonthStart = $startOfMonth('first day of last month');
        $thirtyDaysAgo = $now - 30 * 86400;

        $depositIds = array_map(static fn (array $a): int => (int) $a['id'], $deposit);
        $depositPosted = [];
        foreach ($posted as $t) {
            $t['ts'] = Db::ts((string) $t['created_at']);
            $t['amount'] = (int) $t['amount'];
            if (in_array((int) $t['account_id'], $depositIds, true)) {
                $depositPosted[] = $t;
            }
        }
        $sumRange = static function (int $from, int $to, int $sign) use ($depositPosted): int {
            $sum = 0;
            foreach ($depositPosted as $t) {
                if ($t['ts'] >= $from && $t['ts'] < $to && ($sign === 1 ? $t['amount'] > 0 : $t['amount'] < 0)) {
                    $sum += abs($t['amount']);
                }
            }
            return $sum;
        };
        $monthIncome = $sumRange($monthStart, $nextMonth, 1);
        $monthSpending = $sumRange($monthStart, $nextMonth, -1);
        $lastIncome = $sumRange($lastMonthStart, $monthStart, 1);
        $lastSpending = $sumRange($lastMonthStart, $monthStart, -1);
        $pct = static fn (int $cur, int $prev): int => $prev > 0 ? self::jsRound((($cur - $prev) / $prev) * 100) : 0;

        $byCategory = [];
        foreach ($posted as $t) {
            $amount = (int) $t['amount'];
            $ts = Db::ts((string) $t['created_at']);
            if ($amount >= 0 || $ts < $thirtyDaysAgo) {
                continue;
            }
            $byCategory[$t['category']] = ($byCategory[$t['category']] ?? 0) + abs($amount);
        }
        arsort($byCategory); // stable: equal totals keep their order, as the original's JavaScript sort does
        $spendingByCategory = [];
        foreach ($byCategory as $category => $total) {
            $meta = self::categoryMeta((string) $category);
            $spendingByCategory[] = ['category' => (string) $category, 'label' => $meta[0], 'total' => $total, 'color' => $meta[1]];
        }

        $sortedAsc = $depositPosted;
        usort($sortedAsc, static fn (array $a, array $b): int => $a['ts'] <=> $b['ts']);
        $balanceHistory = [];
        for ($w = 7; $w >= 0; $w--) {
            $point = $now - $w * 7 * 86400;
            $balance = 0;
            foreach ($sortedAsc as $t) {
                if ($t['ts'] <= $point) {
                    $balance += $t['amount'];
                }
            }
            $balanceHistory[] = ['label' => (new DateTimeImmutable('@' . $point))->setTimezone($bank)->format('M j'), 'balance' => $balance];
        }

        $cardRows = [];
        foreach ($cards as $c) {
            $cardRows[] = $c + ['account_balance' => (int) $c['account_balance']];
        }

        $savingsRate = null;
        if ($monthIncome > 0) {
            $savingsRate = max(0, self::jsRound((($monthIncome - $monthSpending) / $monthIncome) * 100));
        }

        return [
            'accounts' => $deposit,
            'creditAccounts' => $credit,
            'totalBalance' => $totalBalance,
            'savingsAccount' => $savings,
            'cards' => $cardRows,
            'pendingApplications' => $pending,
            'recentTransactions' => $recent,
            'monthIncome' => $monthIncome,
            'monthSpending' => $monthSpending,
            'incomeDelta' => $pct($monthIncome, $lastIncome),
            'spendingDelta' => $pct($monthSpending, $lastSpending),
            'savingsRate' => $savingsRate,
            'spendingByCategory' => $spendingByCategory,
            'balanceHistory' => $balanceHistory,
            'monthLabel' => $local->format('F j, Y'),
        ];
    }
}
