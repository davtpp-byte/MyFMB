<?php
declare(strict_types=1);

namespace Fmb\Controllers;

use DateTimeImmutable;
use DateTimeZone;
use Fmb\BusinessCalendar;
use Fmb\Db;
use Fmb\Guard;
use Fmb\Http;
use Fmb\Logger;
use Fmb\Payments;
use Fmb\PaymentException;
use Fmb\Session;
use Fmb\View;

/** Administrator queue: searchable customer payment review in Normal or Real-life mode. */
final class AdminController
{
    public static function queue(): void
    {
        $admin = Guard::requireAdmin();
        $session = Guard::session();
        $mode = $session['admin_mode'] ?? 'NORMAL';
        $q = Http::query('q') ?? '';
        $like = '%' . addcslashes($q, '\\%_') . '%';
        $groups = Db::all(
            "SELECT CASE WHEN t.reference IS NULL THEN CONCAT('id:', t.id) ELSE CONCAT('ref:', t.reference) END AS group_key,
                    MIN(t.id) AS first_id, MIN(t.description) AS description, MIN(t.payment_method) AS payment_method,
                    MIN(t.reference) AS reference, MIN(t.status) AS status, SUM(t.amount) AS amount, MIN(t.created_at) AS created_at,
                    MIN(u.id) AS user_id, MIN(CONCAT(u.first_name, ' ', u.last_name)) AS customer_name, MIN(u.email) AS customer_email,
                    MIN(t.scheduled_for) AS scheduled_for
             FROM transactions t JOIN accounts a ON a.id = t.account_id JOIN users u ON u.id = a.user_id
             WHERE t.status IN ('PENDING_APPROVAL', 'PROCESSING')
               AND (? = '' OR u.email LIKE ? OR CONCAT(u.first_name, ' ', u.last_name) LIKE ? OR u.username_normalized LIKE ?)
             GROUP BY group_key, t.status ORDER BY MIN(t.created_at) DESC LIMIT 200",
            [$q, $like, $like, strtolower($like)]
        );
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $earliest = [];
        foreach (['ACH', 'WIRE', 'BILL_PAY', 'MOBILE_DEPOSIT', 'CARD'] as $method) {
            $window = BusinessCalendar::postingWindow($method, $now);
            $earliest[$method] = $window !== null ? $window['earliest'] : null;
        }
        http_response_code(200);
        header('Content-Type: text/html; charset=utf-8');
        echo View::page('Approvals — FMB', 'admin/queue', [
            'groups' => $groups,
            'mode' => $mode,
            'q' => $q,
            'earliest' => $earliest,
            'notice' => self::notice(),
        ], ['user' => $admin, 'mode' => $mode, 'admin' => true]);
    }

    public static function setMode(): void
    {
        Guard::requireAdmin();
        Guard::requireCsrf();
        $mode = (string) Http::post('mode');
        if (!in_array($mode, Payments::MODES, true)) {
            Http::abort(400, 'Unknown mode.');
        }
        Session::setAdminMode(Guard::session()['token_hash'], $mode);
        Http::redirect('/admin');
    }

    public static function review(): void
    {
        $admin = Guard::requireAdmin();
        Guard::requireCsrf();
        $session = Guard::session();
        $mode = $session['admin_mode'];   // The mode comes from the server-side session, never from the form.
        $key = (string) Http::post('group');
        $action = (string) Http::post('action');
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        try {
            if ($action === 'approve') {
                $result = Payments::approve((int) $admin['id'], $key, (string) Http::post('posting_date'), (string) Http::post('reason'), $now, $mode);
            } elseif ($action === 'reject') {
                Payments::reject((int) $admin['id'], $key, $now);
                self::audit((int) $admin['id'], 'payment.reject', $key, $mode);
                Http::redirect('/admin?notice=declined');
            } else {
                throw new PaymentException('unavailable');
            }
            self::audit((int) $admin['id'], 'payment.' . $action, $key, $mode);
            Http::redirect('/admin?notice=' . ($result['status'] ?? 'declined') . '&mode=' . $mode);
        } catch (PaymentException $e) {
            Http::redirect('/admin?error=' . rawurlencode($e->codeName));
        }
    }

    /** Fixed notice codes only; no customer-supplied or exception text is reflected into the page. */
    private static function notice(): ?array
    {
        $notice = Http::query('notice');
        $error = Http::query('error');
        if ($notice !== null) {
            return match ($notice) {
                'approved' => ['text' => 'Approved and posted. Balances updated.', 'error' => false],
                'scheduled' => ['text' => 'Scheduled. Balances change only when the posting time arrives.', 'error' => false],
                'declined' => ['text' => 'Payment declined.', 'error' => false],
                default => null,
            };
        }
        if ($error !== null) {
            return match ($error) {
                'unauthorized' => ['text' => 'You are not allowed to do that.', 'error' => true],
                'unavailable' => ['text' => 'That payment was already reviewed or is no longer pending. Refresh the queue.', 'error' => true],
                'insufficient' => ['text' => 'The customer no longer has enough available funds.', 'error' => true],
                'account' => ['text' => 'The account is not active.', 'error' => true],
                'enrollment-pending' => ['text' => 'The customer enrollment is not approved.', 'error' => true],
                'balance-capacity' => ['text' => 'This posting would exceed the account balance limit.', 'error' => true],
                'schedule' => ['text' => 'The posting date is not eligible. Choose a valid business day and reason.', 'error' => true],
                'invalid-mode' => ['text' => 'Unknown approval mode.', 'error' => true],
                default => ['text' => 'The payment could not be processed. No balances were changed.', 'error' => true],
            };
        }
        return null;
    }

    private static function audit(int $actorId, string $action, string $target, string $detail): void
    {
        try {
            Db::run('INSERT INTO admin_audit_events (actor_id, action, target, detail) VALUES (?, ?, ?, ?)', [$actorId, $action, substr($target, 0, 190), substr($detail, 0, 500)]);
        } catch (\Throwable $e) {
            Logger::error('audit write failed', ['action' => $action]);
        }
    }
}
