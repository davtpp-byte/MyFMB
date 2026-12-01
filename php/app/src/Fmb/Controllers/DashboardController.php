<?php
declare(strict_types=1);

namespace Fmb\Controllers;

use Fmb\Db;
use Fmb\Guard;
use Fmb\History\Service as HistoryService;
use Fmb\Logger;
use Fmb\Http;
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
        'REJECTED' => 'Declined',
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
        $recent = Db::all(
            'SELECT t.id, t.amount, t.description, t.status, t.created_at, t.posted_at, t.scheduled_for, t.is_history, a.name AS account_name
             FROM transactions t JOIN accounts a ON a.id = t.account_id
             WHERE a.user_id = ? ORDER BY t.created_at DESC, t.id DESC LIMIT 15',
            [$user['id']]
        );
        self::send('dashboard/index', 'Dashboard — FMB', $user, [
            'accounts' => $accounts,
            'recent' => $recent,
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
        $transactions = Db::all(
            'SELECT id, amount, type, category, description, counterparty, payment_method, status, scheduled_for, posted_at, balance_after, is_history, created_at
             FROM transactions WHERE account_id = ? ORDER BY created_at DESC, id DESC LIMIT 200',
            [$id]
        );
        self::send('accounts/show', 'Account — FMB', $user, ['account' => $account, 'transactions' => $transactions]);
    }

    public static function transactions(): void
    {
        $user = Guard::requireUser();
        $rows = Db::all(
            'SELECT t.id, t.amount, t.description, t.status, t.created_at, t.posted_at, t.scheduled_for, t.is_history, a.name AS account_name, a.id AS account_id
             FROM transactions t JOIN accounts a ON a.id = t.account_id
             WHERE a.user_id = ? ORDER BY t.created_at DESC, t.id DESC LIMIT 200',
            [$user['id']]
        );
        self::send('transactions/index', 'Transactions — FMB', $user, ['rows' => $rows]);
    }

    /** Statement index: every account with the months that have posted activity. */
    public static function statements(): void
    {
        $user = Guard::requireUser();
        $accounts = Db::all('SELECT id, name, type, account_number FROM accounts WHERE user_id = ? ORDER BY created_at, id', [$user['id']]);
        $months = [];
        foreach ($accounts as $a) {
            $months[(int) $a['id']] = array_map(
                static fn (array $r): string => (string) $r['ym'],
                Db::all("SELECT DISTINCT DATE_FORMAT(created_at, '%Y-%m') AS ym FROM transactions
                         WHERE account_id = ? AND status = 'COMPLETED' ORDER BY ym DESC LIMIT 60", [$a['id']])
            );
        }
        self::send('statements/index', 'Statements — FMB', $user, ['accounts' => $accounts, 'months' => $months]);
    }

    /**
     * One monthly statement. Opening balance is the sum of posted activity before the month; closing is the
     * opening balance plus the month's posted activity. Only COMPLETED rows are included.
     */
    public static function statement(array $params): void
    {
        $user = Guard::requireUser();
        $id = (int) $params['id'];
        $period = (string) $params['period'];
        if (!preg_match('/^(\d{4})-(0[1-9]|1[0-2])$/', $period, $m)) {
            Http::abort(404);
        }
        $account = Db::one('SELECT * FROM accounts WHERE id = ? AND user_id = ?', [$id, $user['id']]);
        if ($account === null) {
            Http::abort(404);
        }
        $start = sprintf('%04d-%02d-01 00:00:00.000000', (int) $m[1], (int) $m[2]);
        $end = (new \DateTimeImmutable($start, new \DateTimeZone('UTC')))->modify('+1 month')->format('Y-m-d H:i:s.u');
        $opening = (int) Db::one("SELECT COALESCE(SUM(amount), 0) AS s FROM transactions WHERE account_id = ? AND status = 'COMPLETED' AND created_at < ?", [$id, $start])['s'];
        $rows = Db::all("SELECT id, amount, description, counterparty, is_history, created_at FROM transactions
                         WHERE account_id = ? AND status = 'COMPLETED' AND created_at >= ? AND created_at < ? ORDER BY created_at ASC, id ASC",
            [$id, $start, $end]);
        $credits = 0;
        $debits = 0;
        foreach ($rows as $r) {
            $amount = (int) $r['amount'];
            if ($amount >= 0) {
                $credits += $amount;
            } else {
                $debits += $amount;
            }
        }
        $simulated = $rows !== [] && (int) Db::one('SELECT SUM(is_history) AS n FROM transactions WHERE account_id = ? AND created_at >= ? AND created_at < ?', [$id, $start, $end])['n'] > 0;
        self::send('statements/show', 'Statement — FMB', $user, [
            'account' => $account,
            'period' => $period,
            'rows' => $rows,
            'opening' => $opening,
            'credits' => $credits,
            'debits' => $debits,
            'closing' => $opening + $credits + $debits,
            'simulated' => $simulated,
        ]);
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
