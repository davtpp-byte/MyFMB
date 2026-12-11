<?php
declare(strict_types=1);

namespace Fmb\Controllers;

use Fmb\Db;
use Fmb\Guard;
use Fmb\History\Service as HistoryService;
use Fmb\Logger;
use Fmb\Overview;
use Fmb\Http;
use Fmb\Ledger;
use Fmb\Payments;
use Fmb\View;

final class DashboardController
{
    /** Customer-facing labels. Pending = awaiting review; Processing = approved, scheduled, not yet posted. */
    public const STATUS_LABELS = [
        'PENDING_APPROVAL' => 'Pending',
        'PROCESSING_APPROVAL' => 'Processing',
        'PROCESSING' => 'Processing',
        'COMPLETED' => 'Posted',
        'REJECTED' => 'Declined', // presentation only: the original shows "Not completed" (src/components/transactions.tsx TransactionRow)
        'PENDING' => 'Pending',
        'FAILED' => 'Failed',
    ];

    /**
     * Posts any pattern activity due since the last load (as the original did on every dashboard view).
     * Failures are logged without fixed-text leakage and never block the page.
     */
    private static function continueHistory(int $userId): void
    {
        try {
            HistoryService::continueUser($userId, time());
        } catch (\Throwable $e) {
            Logger::error('history continuation failed', ['user_id' => $userId]);
        }
    }

    public static function dashboard(): void
    {
        $user = Guard::requireUser();
        self::continueHistory((int) $user['id']);
        $accounts = self::accountsFor((int) $user['id']);
        self::send('dashboard/index', 'Account Summary — FMB', $user, [
            'accounts' => $accounts,
            'overview' => Overview::build((int) $user['id'], $accounts),
            'toast' => Http::query('toast'),
        ]);
    }

    public static function accountDetail(array $params): void
    {
        $user = Guard::requireUser();
        $id = (int) $params['id'];
        $account = Db::one('SELECT * FROM accounts WHERE id = ? AND user_id = ?', [$id, $user['id']]);
        if ($account === null) {
            Http::abort(404);
        }
        $account['available'] = Payments::availableCents($id);
        // Original: getAccountForUser (cards, available balance) and getTransactions(take: 100), all statuses.
        $account['cards'] = Db::all('SELECT id, last4, brand, kind, status FROM cards WHERE account_id = ? ORDER BY created_at, id', [$id]);
        $transactions = Db::all(
            'SELECT id, amount, type, category, description, counterparty, payment_method, status, reference, scheduled_for, posted_at, balance_after, is_history, created_at
             FROM transactions WHERE account_id = ? ORDER BY created_at DESC, id DESC LIMIT 100',
            [$id]
        );
        // Original: monthTx = rows dated within the last 30 days (of the 100 listed); sums are credits and debits.
        $monthAgo = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->modify('-30 days')->format('Y-m-d H:i:s.u');
        $monthIn = 0;
        $monthOut = 0;
        foreach ($transactions as $t) {
            if ((string) $t['created_at'] < $monthAgo) {
                continue;
            }
            $amount = (int) $t['amount'];
            if ($amount > 0) {
                $monthIn += $amount;
            } elseif ($amount < 0) {
                $monthOut += -$amount;
            }
        }
        self::send('accounts/show', 'Account Details — FMB', $user, [
            'account' => $account,
            'transactions' => $transactions,
            'monthIn' => $monthIn,
            'monthOut' => $monthOut,
        ]);
    }

    /** Category labels, in the original's order (src/app/(app)/transactions/page.tsx). */
    public const CATEGORY_LIST = [
        'INCOME' => 'Income', 'HOUSING' => 'Housing', 'FOOD' => 'Food & dining', 'TRANSPORT' => 'Transportation',
        'SHOPPING' => 'Shopping', 'ENTERTAINMENT' => 'Entertainment', 'UTILITIES' => 'Utilities', 'HEALTH' => 'Health',
        'TRANSFER' => 'Transfers', 'SAVINGS' => 'Savings', 'OTHER' => 'Other',
    ];

    public static function transactions(): void
    {
        $user = Guard::requireUser();
        $q = trim((string) (Http::query('q') ?? ''));
        $category = (string) (Http::query('category') ?? 'ALL');
        $type = (string) (Http::query('type') ?? 'ALL');
        $account = (string) (Http::query('account') ?? 'ALL');

        // Same filters as getTransactions() in src/lib/queries.ts. The original fetches up to 500 rows (2000 when
        // searching), then filters search text on description and counterparty.
        $where = ['a.user_id = ?'];
        $params = [(int) $user['id']];
        if ($account !== 'ALL' && ctype_digit($account)) {
            $where[] = 't.account_id = ?';
            $params[] = (int) $account;
        } elseif ($account !== 'ALL') {
            $where[] = '1 = 0';
        }
        if ($category !== 'ALL' && isset(self::CATEGORY_LIST[$category])) {
            $where[] = 't.category = ?';
            $params[] = $category;
        } elseif ($category !== 'ALL') {
            $where[] = '1 = 0';
        }
        if ($type === 'CREDIT') {
            $where[] = 't.amount > 0';
        } elseif ($type === 'DEBIT') {
            $where[] = 't.amount < 0';
        }
        if ($q !== '') {
            $escaped = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($q));
            $where[] = "(LOWER(t.description) LIKE ? ESCAPE '!' OR LOWER(COALESCE(t.counterparty, '')) LIKE ? ESCAPE '!')";
            $params[] = '%' . $escaped . '%';
            $params[] = '%' . $escaped . '%';
        }
        $limit = $q !== '' ? 2000 : 500;
        $rows = Db::all(
            'SELECT t.*, a.name AS account_name FROM transactions t JOIN accounts a ON a.id = t.account_id
             WHERE ' . implode(' AND ', $where) . " ORDER BY t.created_at DESC, t.id DESC LIMIT {$limit}",
            $params
        );
        self::send('transactions/index', 'Account Activity — FMB', $user, [
            'rows' => $rows,
            'filters' => ['q' => $q, 'category' => $category, 'type' => $type, 'account' => $account],
            'accounts' => Db::all('SELECT id, name FROM accounts WHERE user_id = ? ORDER BY id', [(int) $user['id']]),
        ]);
    }

    /** Statement index: every account with the months that have posted activity. */
    /**
     * Original: getStatementsData (src/lib/queries.ts). Posted (COMPLETED) activity across all of the user's
     * accounts, grouped by calendar month, newest month first. Inflow sums credits; outflow sums debits as
     * positive amounts. Months and times are UTC (see Ledger::dateTime).
     *
     * @return array{accounts:list<array<string,mixed>>, statements:list<array<string,mixed>>}
     */
    public static function statementsData(int $userId): array
    {
        $accounts = Db::all('SELECT id, name, type, account_number, balance FROM accounts WHERE user_id = ? ORDER BY created_at, id', [$userId]);
        $rows = Db::all(
            "SELECT t.id, t.account_id, t.amount, t.category, t.description, t.counterparty, t.status, t.reference, t.created_at
               FROM transactions t JOIN accounts a ON a.id = t.account_id
              WHERE a.user_id = ? ORDER BY t.created_at DESC, t.id DESC LIMIT 5000",
            [$userId]
        );
        $byMonth = [];
        foreach ($rows as $r) {
            if ($r['status'] === 'COMPLETED') {
                $byMonth[substr((string) $r['created_at'], 0, 7)][] = $r;
            }
        }
        krsort($byMonth);
        $statements = [];
        foreach ($byMonth as $key => $list) {
            // Oldest first. Rows with the same timestamp (a transfer's two legs) keep the original's order: its
            // newest-first query is re-sorted by time with a stable sort, so the later-recorded row comes first.
            usort($list, [Ledger::class, 'statementOrder']);
            $inflow = 0;
            $outflow = 0;
            foreach ($list as $t) {
                $amount = (int) $t['amount'];
                if ($amount > 0) {
                    $inflow += $amount;
                } elseif ($amount < 0) {
                    $outflow += -$amount;
                }
            }
            $statements[] = [
                'key' => (string) $key,
                'label' => (new \DateTimeImmutable($key . '-01', new \DateTimeZone('UTC')))->format('F Y'),
                'inflow' => $inflow,
                'outflow' => $outflow,
                'transactions' => $list,
            ];
        }
        return ['accounts' => $accounts, 'statements' => $statements];
    }

    public static function statements(): void
    {
        $user = Guard::requireUser();
        $data = self::statementsData((int) $user['id']);
        self::send('statements/index', 'Statements & Documents — FMB', $user, ['statements' => $data['statements']]);
    }

    /** One monthly statement (original: src/app/(app)/statements/[month]/page.tsx). Unknown months are 404. */
    public static function statement(array $params): void
    {
        $user = Guard::requireUser();
        $month = (string) $params['month'];
        if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) {
            Http::abort(404);
        }
        $data = self::statementsData((int) $user['id']);
        $statement = null;
        foreach ($data['statements'] as $s) {
            if ($s['key'] === $month) {
                $statement = $s;
                break;
            }
        }
        if ($statement === null) {
            Http::abort(404);
        }
        self::send('statements/show', 'Statement — FMB', $user, ['statement' => $statement, 'accounts' => $data['accounts']]);
    }

    /** @return list<array<string,mixed>> */
    public static function accountsFor(int $userId): array
    {
        $accounts = Db::all('SELECT id, type, name, account_number, balance, status, apy_bps FROM accounts WHERE user_id = ? ORDER BY created_at, id', [$userId]);
        foreach ($accounts as &$account) {
            $account['available'] = Payments::availableCents((int) $account['id']);
        }
        unset($account);
        return $accounts;
    }

    /** @param array<string,mixed> $user */
    private static function send(string $template, string $title, array $user, array $data): void
    {
        http_response_code(200);
        header('Content-Type: text/html; charset=utf-8');
        echo View::page($title, $template, $data + ['user' => $user, 'statusLabels' => self::STATUS_LABELS], [
            'user' => $user,
            'mode' => 'NORMAL',
            'admin' => $user['role'] === 'ADMIN',
        ]);
    }
}
