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
