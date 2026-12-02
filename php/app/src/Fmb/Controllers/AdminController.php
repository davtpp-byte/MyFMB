<?php
declare(strict_types=1);

namespace Fmb\Controllers;

use DateTimeImmutable;
use DateTimeZone;
use Fmb\AdminCredits;
use Fmb\BusinessCalendar;
use Fmb\Db;
use Fmb\Enrollment;
use Fmb\Guard;
use Fmb\Http;
use Fmb\LinkedAccounts;
use Fmb\Logger;
use Fmb\Notices;
use Fmb\Payments;
use Fmb\ProductApplications;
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
        $enrollments = Db::all(
            "SELECT id, email, first_name, last_name, created_at FROM users
             WHERE role = 'CUSTOMER' AND enrollment_status = 'PENDING_APPROVAL' ORDER BY created_at ASC, id ASC LIMIT 100"
        );
        $customers = Db::all(
            "SELECT u.id, u.email, u.first_name, u.last_name, u.history_paused, u.history_paused_at,
                    (SELECT COUNT(*) FROM accounts a WHERE a.user_id = u.id) AS account_count,
                    (SELECT COUNT(*) FROM transactions t JOIN accounts a ON a.id = t.account_id WHERE a.user_id = u.id AND t.is_history = 1) AS history_rows
             FROM users u WHERE u.role = 'CUSTOMER' AND u.enrollment_status = 'APPROVED' ORDER BY u.created_at DESC, u.id DESC LIMIT 100"
        );
        $externals = Db::all(
            "SELECT e.id, e.institution_name, e.nickname, e.account_type, e.account_mask, e.status, e.microdeposit_amount1, e.microdeposit_amount2,
                    e.microdeposit_expires_at, e.microdeposit_attempts, e.created_at, u.first_name, u.last_name, u.email
             FROM external_accounts e JOIN users u ON u.id = e.user_id
             WHERE e.status IN ('PENDING_APPROVAL', 'CHALLENGE_ACTIVE') ORDER BY e.created_at ASC, e.id ASC LIMIT 100"
        );
        $productApps = Db::all(
            "SELECT pa.id, pa.product_code, pa.kind, pa.nickname, pa.linked_account_id, pa.created_at, u.first_name, u.last_name, u.email, u.enrollment_status
             FROM product_applications pa JOIN users u ON u.id = pa.user_id
             WHERE pa.status = 'PENDING_APPROVAL' ORDER BY pa.created_at ASC, pa.id ASC LIMIT 100"
        );
        $creditAccounts = Db::all(
            "SELECT a.id, a.type, a.name, a.account_number, u.first_name, u.last_name, u.email
             FROM accounts a JOIN users u ON u.id = a.user_id
             WHERE a.status = 'ACTIVE' AND u.role = 'CUSTOMER' AND u.enrollment_status = 'APPROVED'
             ORDER BY u.last_name, u.first_name, a.id LIMIT 500"
        );
        http_response_code(200);
        header('Content-Type: text/html; charset=utf-8');
        echo View::page('Admin approvals — FMB', 'admin/queue', [
            'enrollments' => $enrollments,
            'customers' => $customers,
            'groups' => $groups,
            'mode' => $mode,
            'q' => $q,
            'earliest' => $earliest,
            'creditAccounts' => $creditAccounts,
            'externals' => $externals,
            'productApps' => $productApps,
            'today' => $now->format('Y-m-d'),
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

    /** Approves or rejects a pending enrollment, with an explicit include/none history choice on approval. */
    public static function enrollment(): void
    {
        $admin = Guard::requireAdmin();
        Guard::requireCsrf();
        if (($admin['access_locked'] ?? 0) == 1) {
            Http::abort(403);
        }
        $userId = (int) Http::post('userId');
        $decision = (string) Http::post('decision');
        $code = Enrollment::review((int) $admin['id'], $userId, $decision, (string) Http::post('historyChoice'), new DateTimeImmutable('now', new DateTimeZone('UTC')));
        self::audit((int) $admin['id'], 'enrollment.' . $decision, 'user:' . $userId, $code);
        // Success codes render as notices; refusals and failures render as errors (fixed text in notice()).
        $ok = in_array($code, ['enrollment-approved', 'enrollment-approved-history', 'enrollment-rejected'], true);
        Http::redirect('/admin?' . ($ok ? 'notice=' : 'error=') . rawurlencode($code));
    }

    /** Pauses or resumes automatic history for one customer. Admin-only; the actor and time are recorded. */
    public static function historyPause(): void
    {
        $admin = Guard::requireAdmin();
        Guard::requireCsrf();
        $userId = (int) Http::post('userId');
        $paused = (string) Http::post('paused') === 'yes';
        $now = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s.u');
        $result = Db::run(
            "UPDATE users SET history_paused = ?, history_paused_at = ?, history_paused_by_id = ? WHERE id = ? AND role = 'CUSTOMER'",
            [$paused ? 1 : 0, $paused ? $now : null, $paused ? (int) $admin['id'] : null, $userId]
        )->rowCount();
        if ($result !== 1) {
            Http::redirect('/admin?error=customer-unavailable');
        }
        self::audit((int) $admin['id'], $paused ? 'history.pause' : 'history.resume', 'user:' . $userId, '');
        Http::redirect('/admin?notice=' . ($paused ? 'history-paused' : 'history-resumed'));
    }

    /** Fixed notice codes only; no customer-supplied or exception text is reflected into the page. */
    /** Records an administrator credit as pending approval (single account, or every approved customer's checking). */
    public static function credit(): void
    {
        $admin = Guard::requireAdmin();
        Guard::requireCsrf();
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $recipient = (string) Http::post('recipient');
        try {
            $result = AdminCredits::submit($recipient, [
                'paymentMethod' => Http::post('paymentMethod'),
                'senderName' => Http::post('senderName'),
                'sourceName' => Http::post('sourceName'),
                'sourceLast4' => Http::post('sourceLast4'),
                'amount' => Http::post('amount'),
                'activityDate' => Http::post('activityDate'),
                'confirm' => Http::post('confirm'),
                'bulkConfirm' => Http::post('bulkConfirm'),
            ], $now);
            self::audit((int) $admin['id'], 'credit.submit', $result['reference'], 'recipients=' . $result['count']);
            Http::redirect('/admin?notice=credit-submitted&count=' . (int) $result['count'] . '#credit');
        } catch (PaymentException $e) {
            Http::redirect('/admin?error=' . rawurlencode($e->codeName) . '#credit');
        }
    }

    /**
     * Approves or declines several pending groups at once. Each group is decided on its own, so one
     * that cannot post (insufficient funds, already reviewed) is reported and left unchanged.
     */
    public static function bulkReview(): void
    {
        $admin = Guard::requireAdmin();
        Guard::requireCsrf();
        $session = Guard::session();
        $mode = $session['admin_mode'];
        $action = (string) Http::post('action');
        $raw = $_POST['groups'] ?? [];
        if (!is_array($raw) || $raw === [] || count($raw) > 100 || !in_array($action, ['approve', 'reject'], true)) {
            Http::redirect('/admin?error=unavailable#payments');
        }
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $ok = 0;
        $failed = 0;
        $seen = [];
        foreach ($raw as $key) {
            if (!is_string($key) || !preg_match('/^(ref|id):[A-Za-z0-9_.:-]{1,120}$/', $key) || isset($seen[$key])) {
                $failed++;
                continue;
            }
            $seen[$key] = true;
            try {
                if ($action === 'approve') {
                    Payments::approve((int) $admin['id'], $key, (string) Http::post('posting_date'), (string) Http::post('reason'), $now, $mode);
                } else {
                    Payments::reject((int) $admin['id'], $key, $now);
                }
                self::audit((int) $admin['id'], 'payment.bulk.' . $action, $key, $mode);
                $ok++;
            } catch (PaymentException) {
                $failed++;
            }
        }
        Http::redirect('/admin?notice=bulk&action=' . $action . '&ok=' . $ok . '&failed=' . $failed . '#payments');
    }

    /** Starts a microdeposit challenge or rejects a linked external destination. */
    public static function external(): void
    {
        $admin = Guard::requireAdmin();
        Guard::requireCsrf();
        if (($admin['access_locked'] ?? 0) == 1) {
            Http::abort(403);
        }
        $id = (int) Http::post('externalAccountId');
        $decision = (string) Http::post('decision');
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $code = match ($decision) {
            'issue' => LinkedAccounts::issueChallenge((int) $admin['id'], $id, $now),
            'reject' => LinkedAccounts::reject((int) $admin['id'], $id, $now),
            default => 'external-unavailable',
        };
        // The detail is the fixed code only: microdeposit amounts are never written to the audit trail.
        self::audit((int) $admin['id'], 'external.' . $decision, 'external:' . $id, $code);
        $ok = in_array($code, ['challenge-issued', 'external-rejected'], true);
        Http::redirect('/admin?' . ($ok ? 'notice=' : 'error=') . rawurlencode($code) . '#linked');
    }

    /** Approves (with an explicit history choice) or rejects a product application. */
    public static function product(): void
    {
        $admin = Guard::requireAdmin();
        Guard::requireCsrf();
        if (($admin['access_locked'] ?? 0) == 1) {
            Http::abort(403);
        }
        $id = (int) Http::post('applicationId');
        $decision = (string) Http::post('decision');
        $code = ProductApplications::review((int) $admin['id'], $id, $decision, (string) Http::post('historyChoice'), new DateTimeImmutable('now', new DateTimeZone('UTC')));
        self::audit((int) $admin['id'], 'product.' . $decision, 'application:' . $id, $code);
        $ok = in_array($code, ['product-approved', 'product-approved-history', 'product-rejected'], true);
        Http::redirect('/admin?' . ($ok ? 'notice=' : 'error=') . rawurlencode($code) . '#products');
    }

    private static function notice(): ?array
    {
        $notice = Http::query('notice');
        $error = Http::query('error');
        if ($notice !== null) {
            return match ($notice) {
                'approved' => ['text' => 'Approved and posted. Balances updated.', 'error' => false],
                'enrollment-approved' => ['text' => 'Enrollment approved. No history was added.', 'error' => false],
                'enrollment-approved-history' => ['text' => 'Enrollment approved. Standard history was added.', 'error' => false],
                'enrollment-rejected' => ['text' => 'Enrollment rejected.', 'error' => false],
                'history-paused' => ['text' => 'Automatic history paused for this customer.', 'error' => false],
                'history-resumed' => ['text' => 'Automatic history resumed for this customer.', 'error' => false],
                'scheduled' => ['text' => 'Scheduled. Balances change only when the posting time arrives.', 'error' => false],
                'declined' => ['text' => 'Payment declined.', 'error' => false],
                'credit-submitted' => ['text' => 'Payment submitted for approval. It posts only after an administrator approves it.', 'error' => false],
                'bulk' => self::bulkNotice(),
                default => Notices::get($notice, false),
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
                'enrollment-unavailable' => ['text' => 'That enrollment was already decided or is no longer pending.', 'error' => true],
                'enrollment-history-choice' => ['text' => 'Choose whether to include standard history before approving.', 'error' => true],
                'enrollment-history-error' => ['text' => 'The enrollment was approved, but the history could not be added. Check the logs and retry.', 'error' => true],
                'customer-unavailable' => ['text' => 'That customer could not be found.', 'error' => true],
                'credit-error' => ['text' => 'Check the payment details: sender 2–65 characters, a valid amount and date, and the optional source last four digits.', 'error' => true],
                'credit-confirm' => ['text' => 'Confirm the details before submitting. Bulk credits need the second confirmation too.', 'error' => true],
                'credit-limit' => ['text' => 'The amount is above the limit for this payment method.', 'error' => true],
                default => Notices::get($error, true) ?? ['text' => 'The payment could not be processed. No balances were changed.', 'error' => true],
            };
        }
        return null;
    }

    /** @return array{text:string,error:bool} */
    private static function bulkNotice(): array
    {
        $ok = (int) Http::query('ok');
        $failed = (int) Http::query('failed');
        $verb = Http::query('action') === 'reject' ? 'declined' : 'approved';
        $text = "{$ok} payment group(s) {$verb}.";
        if ($failed > 0) {
            $text .= " {$failed} could not be processed and were left unchanged; refresh the queue to see them.";
        }
        return ['text' => $text, 'error' => $ok === 0 && $failed > 0];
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
