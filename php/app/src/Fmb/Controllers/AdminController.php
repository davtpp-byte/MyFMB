<?php
declare(strict_types=1);

namespace Fmb\Controllers;

use DateTimeImmutable;
use DateTimeZone;
use Fmb\AccountHolds;
use Fmb\AdminAdministrators;
use Fmb\AdminAccountMfa;
use Fmb\Qr;
use Fmb\Totp;
use Fmb\AdminCredits;
use Fmb\AdminOps;
use Fmb\BusinessCalendar;
use Fmb\Csrf;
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
use Fmb\Telegram\Config;
use Fmb\View;

/** Administrator queue: searchable customer payment review in Normal or Real-life mode. */
final class AdminController
{
    /** Original admin views (src/app/(app)/admin/page.tsx SECTIONS). Enroll and Telegram are handled elsewhere or not ported. */
    private const VIEWS = ['overview', 'approvals', 'customers', 'scheduled', 'bulk', 'enroll', 'administrators'];
    private const FILTERS = ['all', 'payments', 'enrollments', 'products', 'external'];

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
                    MIN(t.scheduled_for) AS scheduled_for, MIN(t.posting_error) AS posting_error,
                    MIN(t.approval_mode) AS approval_mode, MIN(t.schedule_reason) AS schedule_reason, MIN(a.name) AS account_name,
                    MIN(a.id) AS account_id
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
            "SELECT u.id, u.email, u.first_name, u.last_name, u.history_paused, u.history_paused_at, u.access_locked, u.lock_reason,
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

        // Original: the customer panels show only the selected customer (?customer=).
        $customerId = (int) (Http::query('customer') ?? 0);
        $selectedAccounts = $customerId > 0 ? Db::all(
            'SELECT id, name, type, account_number, status, balance FROM accounts WHERE user_id = ? ORDER BY id',
            [$customerId]
        ) : [];
        $selectedCustomers = array_values(array_filter($customers, static fn ($c) => (int) $c['id'] === $customerId));

        // Original: the view comes from ?view=; a notice or error without a view opens Approvals, otherwise Overview.
        $view = Http::query('view') ?? '';
        if (!in_array($view, self::VIEWS, true)) {
            $view = (Http::query('notice') !== null || Http::query('error') !== null) ? 'approvals' : 'overview';
        }
        $filter = Http::query('filter') ?? 'all';
        if (!in_array($filter, self::FILTERS, true)) {
            $filter = 'all';
        }

        // Original: each pending group lists its account entries (rows) under the group.
        $pendingRows = Db::all(
            "SELECT t.id, t.reference, t.description, t.counterparty, t.amount, t.status, a.name AS account_name, u.email AS customer_email,
                    u.first_name, u.last_name
             FROM transactions t JOIN accounts a ON a.id = t.account_id JOIN users u ON u.id = a.user_id
             WHERE t.status = 'PENDING_APPROVAL' ORDER BY t.created_at ASC, t.id ASC LIMIT 500"
        );
        $rowsByKey = [];
        foreach ($pendingRows as $row) {
            $rowsByKey[$row['reference'] !== null ? 'ref:' . $row['reference'] : 'id:' . $row['id']][] = $row;
        }
        $groups = array_map(static function (array $g) use ($rowsByKey): array {
            $g['rows'] = $rowsByKey[$g['group_key']] ?? [];
            return $g;
        }, $groups);
        $pendingGroups = array_values(array_filter($groups, static fn ($g) => $g['status'] === 'PENDING_APPROVAL'));
        // Original queue.length: every PENDING_APPROVAL transaction grouped by reference (or id), with no search and no cap.
        // The displayed list above is filtered by the search box, so the count is taken separately.
        $pendingTransactionGroups = (int) Db::one(
            "SELECT COUNT(*) AS n FROM (SELECT 1 FROM transactions WHERE status = 'PENDING_APPROVAL'
              GROUP BY CASE WHEN NULLIF(reference, '') IS NULL THEN CONCAT('id:', id) ELSE CONCAT('ref:', reference) END) g"
        )['n'];

        // Original Customers picker: search by name, Username / User ID or email; first 30 matches.
        $customerMatches = [];
        $searchQuery = trim((string) (Http::query('q') ?? ''));
        if ($view === 'customers' && $searchQuery !== '') {
            $needle = '%' . addcslashes($searchQuery, '\\%_') . '%';
            $customerMatches = Db::all(
                "SELECT id, email, username, first_name, last_name FROM users
                 WHERE role = 'CUSTOMER' AND enrollment_status = 'APPROVED'
                   AND (email LIKE ? OR username_normalized LIKE ? OR CONCAT(first_name, ' ', last_name) LIKE ?)
                 ORDER BY last_name, first_name, id LIMIT 31",
                [$needle, strtolower($needle), $needle]
            );
        }
        // Original Delete account activity: the selected account's entries, newest first (75 rows).
        $selectedAccountId = (int) (Http::query('account') ?? 0);
        $activityRows = $customerId > 0 && $selectedAccountId > 0 ? Db::all(
            "SELECT t.id, t.description, t.counterparty, t.status, t.amount, t.created_at
             FROM transactions t JOIN accounts a ON a.id = t.account_id
             WHERE t.account_id = ? AND a.user_id = ? ORDER BY t.created_at DESC, t.id DESC LIMIT 75",
            [$selectedAccountId, $customerId]
        ) : [];
        // Original Authenticator management: every approved customer or admin with an enrolled authenticator.
        $authenticatorUsers = Db::all(
            "SELECT id, email, first_name, last_name, role FROM users
             WHERE enrollment_status = 'APPROVED' AND mfa_enabled = 1 ORDER BY last_name, first_name, id LIMIT 200"
        );
        // Administrators section: listed only when it is open, so the other views do no extra work.
        $administrators = $view === 'administrators' ? AdminAdministrators::listing() : ['admins' => [], 'customers' => [], 'usable' => 0];
        if ($view === 'administrators') {
            // The administrator's own MFA choice. A pending re-enable shows its QR code to this administrator only.
            $self = AdminAccountMfa::state((int) $admin['id']);
            $self['qrDataUrl'] = null;
            $self['secretGroups'] = '';
            if ($self['pendingSecret'] !== null) {
                $uri = Totp::provisioningUri((string) $admin['email'], $self['pendingSecret']);
                $self['qrDataUrl'] = Qr::dataUri($uri, 'admin-mfa-enroll');
                $self['secretGroups'] = trim(chunk_split($self['pendingSecret'], 4, ' '));
            }
            $administrators['self'] = $self;
        }
        $scheduledGroups = array_values(array_filter($groups, static fn ($g) => $g['status'] === 'PROCESSING'));
        $postingErrors = count(array_filter($scheduledGroups, static fn ($g) => !empty($g['posting_error'])));
        $pendingTotal = $pendingTransactionGroups + count($enrollments) + count($productApps) + count($externals);
        $summary = [
            ['label' => 'Transactions', 'count' => $pendingTransactionGroups, 'href' => '/admin?view=approvals&filter=payments'],
            ['label' => 'Enrollments', 'count' => count($enrollments), 'href' => '/admin?view=approvals&filter=enrollments'],
            ['label' => 'Account & card applications', 'count' => count($productApps), 'href' => '/admin?view=approvals&filter=products'],
            ['label' => 'External accounts', 'count' => count($externals), 'href' => '/admin?view=approvals&filter=external'],
        ];
        $heartbeat = Db::one("SELECT created_at FROM processor_events WHERE id = 'workflow-heartbeat'");

        http_response_code(200);
        header('Content-Type: text/html; charset=utf-8');
        echo View::page('Admin approvals — FMB', 'admin/queue', [
            'enrollments' => $enrollments,
            'customers' => $customers,
            'groups' => $pendingGroups,
            'scheduledGroups' => $scheduledGroups,
            'postingErrors' => $postingErrors,
            'mode' => $mode,
            'q' => $q,
            'view' => $view,
            'customerId' => $customerId,
            'customerMatches' => $customerMatches,
            'searchQuery' => $searchQuery,
            'activityRows' => $activityRows,
            'selectedAccountId' => $selectedAccountId,
            'authenticatorUsers' => $authenticatorUsers,
            'administrators' => $administrators,
            'selectedCustomers' => $selectedCustomers,
            'selectedAccounts' => $selectedAccounts,
            'filter' => $filter,
            'summary' => $summary,
            'pendingTotal' => $pendingTotal,
            'telegramMode' => Config::mode(),
            'heartbeat' => $heartbeat['created_at'] ?? null,
            'earliest' => $earliest,
            'creditAccounts' => $creditAccounts,
            'externals' => $externals,
            'productApps' => $productApps,
            'today' => $now->format('Y-m-d'),
            'notice' => self::notice(),
            'adminEmail' => (string) $admin['email'],
            'csrf' => Csrf::token(),
        ], ['user' => $admin, 'mode' => $mode, 'admin' => true]);
    }

    /** Original adminEnrollCustomerAction: creates an approved customer with the entered Username / User ID and passcode. */
    public static function enrollCustomer(): void
    {
        $admin = Guard::requireAdmin();
        Guard::requireCsrf();
        if (($admin['access_locked'] ?? 0) == 1) {
            Http::abort(403);
        }
        $code = AdminOps::enrollCustomer((int) $admin['id'], [
            'firstName' => (string) Http::post('firstName'),
            'lastName' => (string) Http::post('lastName'),
            'email' => (string) Http::post('email'),
            'username' => (string) Http::post('username'),
            'phone' => (string) Http::post('phone'),
            'password' => (string) Http::post('password'),
            'historyChoice' => (string) Http::post('historyChoice'),
        ], new DateTimeImmutable('now', new DateTimeZone('UTC')));
        self::audit((int) $admin['id'], 'customer.enroll', 'code:' . $code, '');
        Http::redirect('/admin?notice=' . $code);
    }

    /** Original adminResetAuthenticatorAction. */
    public static function resetAuthenticator(): void
    {
        $admin = Guard::requireAdmin();
        Guard::requireCsrf();
        if (($admin['access_locked'] ?? 0) == 1) {
            Http::abort(403);
        }
        $userId = (int) Http::post('userId');
        if ($userId <= 0 || (string) Http::post('confirm') !== 'yes') {
            Http::redirect('/admin?view=customers&customer=' . max(0, $userId) . '&notice=authenticator-reset-confirm');
        }
        $code = AdminOps::resetAuthenticator($userId);
        self::audit((int) $admin['id'], $code === 'authenticator-reset' ? 'authenticator.reset' : 'authenticator.reset_refused', 'user:' . $userId, '');
        Http::redirect('/admin?view=customers&customer=' . $userId . '&notice=' . $code);
    }

    /**
     * Bulk delete of selected account activity. Requires the administrator's CSRF token, a server-side confirmation,
     * and a nonempty list of 1..100 distinct positive integer entry IDs from the account shown on screen.
     * Any malformed, stale, missing or foreign selection refuses the whole batch.
     */
    public static function deleteActivity(): void
    {
        $admin = Guard::requireAdmin();
        Guard::requireCsrf();
        if (($admin['access_locked'] ?? 0) == 1) {
            Http::abort(403);
        }
        $customerId = (int) Http::post('customerId');
        $accountId = (int) Http::post('accountId');
        $back = '/admin?view=customers' . ($customerId > 0 ? '&customer=' . $customerId : '') . ($accountId > 0 ? '&account=' . $accountId : '');
        $ids = AdminOps::parseActivitySelection($_POST['transactionIds'] ?? null);
        if ($accountId <= 0 || $ids === null) {
            self::audit((int) $admin['id'], 'activity.refused', $accountId > 0 ? 'account:' . $accountId : 'account:none', 'selection-malformed');
            Http::redirect($back . '&notice=activity-selection');
        }
        if ((string) Http::post('confirm') !== 'yes') {
            Http::redirect($back . '&notice=activity-confirm');
        }
        $code = AdminOps::deleteActivities((int) $admin['id'], $customerId, $accountId, $ids);
        if ($code !== 'activity-deleted') {
            self::audit((int) $admin['id'], 'activity.refused', 'account:' . $accountId, $code . ' count=' . count($ids));
        }
        Http::redirect($back . '&notice=' . $code);
    }

    /**
     * Outgoing-funds hold. Scope is one account or every existing account of the customer. The customer can still sign
     * in and receive credits. Requires a customer-visible reason, confirmation, and the sensitive-admin step-up.
     */
    public static function placeHold(): void
    {
        $admin = Guard::requireAdmin();
        Guard::requireCsrf();
        if (($admin['access_locked'] ?? 0) == 1) {
            Http::abort(403);
        }
        $customerId = (int) Http::post('customerId');
        $accountId = (int) Http::post('accountId');
        $back = '/admin?view=customers' . ($customerId > 0 ? '&customer=' . $customerId : '') . ($accountId > 0 ? '&account=' . $accountId : '');
        if ($customerId <= 0) {
            Http::redirect('/admin?view=customers&notice=customer-unavailable');
        }
        if ((string) Http::post('confirm') !== 'yes') {
            Http::redirect($back . '&notice=hold-confirm');
        }
        $code = AccountHolds::place(
            (int) $admin['id'],
            $customerId,
            (string) Http::post('scope'),
            $accountId,
            (string) Http::post('holdReason'),
            (string) Http::post('password'),
            trim((string) Http::post('totpCode')),
            (string) Http::post('accountSet')
        );
        Http::redirect($back . '&notice=' . $code);
    }

    /** Releases the hold on one account of the customer. Requires a remark, confirmation and the step-up. */
    public static function releaseHold(): void
    {
        $admin = Guard::requireAdmin();
        Guard::requireCsrf();
        if (($admin['access_locked'] ?? 0) == 1) {
            Http::abort(403);
        }
        $customerId = (int) Http::post('customerId');
        $accountId = (int) Http::post('accountId');
        $back = '/admin?view=customers' . ($customerId > 0 ? '&customer=' . $customerId : '') . ($accountId > 0 ? '&account=' . $accountId : '');
        if ($customerId <= 0 || $accountId <= 0) {
            Http::redirect('/admin?view=customers&notice=hold-account');
        }
        if ((string) Http::post('confirm') !== 'yes') {
            Http::redirect($back . '&notice=hold-confirm');
        }
        $code = AccountHolds::release(
            (int) $admin['id'],
            $customerId,
            $accountId,
            (string) Http::post('holdRemark'),
            (string) Http::post('password'),
            trim((string) Http::post('totpCode')),
            (string) Http::post('overdueSet'),
            (string) Http::post('overdueAck') === 'yes'
        );
        Http::redirect($back . '&notice=' . $code);
    }

    /** Original lockAdminUserAction: a reason of 8–280 characters and an explicit confirmation are required. */
    public static function lock(): void
    {
        $admin = Guard::requireAdmin();
        Guard::requireCsrf();
        $userId = (int) Http::post('userId');
        $reason = trim((string) preg_replace('/\s+/', ' ', (string) Http::post('lockReason')));
        if ($userId <= 0) {
            Http::redirect('/admin?view=customers&notice=customer-unavailable');
        }
        if ($userId === (int) $admin['id']) {
            Http::redirect('/admin?view=customers&notice=lock-self');
        }
        $length = mb_strlen($reason);
        if ($length < 8 || $length > 280) {
            Http::redirect('/admin?view=customers&notice=lock-reason');
        }
        if ((string) Http::post('confirm') !== 'yes') {
            Http::redirect('/admin?view=customers&notice=lock-confirm');
        }
        $result = Db::run(
            "UPDATE users SET access_locked = 1, lock_reason = ? WHERE id = ? AND role = 'CUSTOMER' AND enrollment_status = 'APPROVED'",
            [$reason, $userId]
        )->rowCount();
        if ($result !== 1) {
            Http::redirect('/admin?view=customers&notice=customer-unavailable');
        }
        self::audit((int) $admin['id'], 'user.lock', 'user:' . $userId, '');
        Http::redirect('/admin?view=customers&notice=locked');
    }

    /** Original adminUnlockUserAction. */
    public static function unlock(): void
    {
        $admin = Guard::requireAdmin();
        Guard::requireCsrf();
        $userId = (int) Http::post('userId');
        $result = $userId > 0 ? Db::run(
            "UPDATE users SET access_locked = 0, lock_reason = NULL WHERE id = ? AND role = 'CUSTOMER' AND access_locked = 1",
            [$userId]
        )->rowCount() : 0;
        if ($result !== 1) {
            Http::redirect('/admin?view=customers&notice=customer-unavailable');
        }
        self::audit((int) $admin['id'], 'user.unlock', 'user:' . $userId, '');
        Http::redirect('/admin?view=customers&notice=unlocked');
    }

    /** Administrators section: promote an approved customer. Needs the acting administrator's password and a current code. */
    public static function grantAdministrator(): void
    {
        self::administratorChange('grant');
    }

    /** Administrators section: remove administrator access. Same step-up; refused for the last usable administrator. */
    public static function revokeAdministrator(): void
    {
        self::administratorChange('revoke');
    }

    /** Own account: turns MFA off (the administrator-only opt-out). Password and a fresh code; this account only. */
    public static function accountMfaDisable(): void
    {
        $admin = Guard::requireAdmin();
        Guard::requireCsrf();
        $adminId = (int) $admin['id'];
        // There is no target: the acting administrator is always the account changed.
        $result = AdminAccountMfa::disable($adminId, (string) Http::post('password'), trim((string) Http::post('totpCode')));
        if ($result !== 'mfa-disabled') {
            self::audit($adminId, 'admin.mfa_disable_refused', 'user:' . $adminId, $result);
        } else {
            // The session was ended with the change: a fresh sign-in is required.
            Session::destroy();
            Http::redirect('/login');
        }
        Http::redirect('/admin?view=administrators&notice=' . $result);
    }

    /** Own account: starts turning MFA back on (password). The opt-out is not changed by starting. */
    public static function accountMfaEnableStart(): void
    {
        $admin = Guard::requireAdmin();
        Guard::requireCsrf();
        $adminId = (int) $admin['id'];
        $result = AdminAccountMfa::enableStart($adminId, (string) Http::post('password'));
        if ($result !== 'mfa-enrollment-started') {
            self::audit($adminId, 'admin.mfa_enable_refused', 'user:' . $adminId, $result);
        }
        Http::redirect('/admin?view=administrators&notice=' . $result);
    }

    /** Own account: completes turning MFA back on with a verified code. */
    public static function accountMfaEnableVerify(): void
    {
        $admin = Guard::requireAdmin();
        Guard::requireCsrf();
        $adminId = (int) $admin['id'];
        $result = AdminAccountMfa::enableVerify($adminId, trim((string) Http::post('totpCode')));
        if ($result !== 'mfa-enabled') {
            self::audit($adminId, 'admin.mfa_enable_refused', 'user:' . $adminId, $result);
            Http::redirect('/admin?view=administrators&notice=' . $result);
        }
        // Protection is back on: the service has ended every session and challenge of this account. This browser's
        // session is cleared too, so the next page needs a fresh password and authenticator sign-in.
        Session::destroy();
        Http::redirect('/login?notice=mfa-enabled');
    }

    private static function administratorChange(string $kind): void
    {
        $admin = Guard::requireAdmin();
        Guard::requireCsrf();
        $adminId = (int) $admin['id'];
        $targetId = (int) Http::post('userId');
        $base = '/admin?view=administrators';
        if ($targetId <= 0 || (string) Http::post('confirm') !== 'yes') {
            Http::redirect($base . '&notice=admin-confirm');
        }
        // The password and code are read here, passed on, and never stored, logged or put in a URL.
        $password = (string) Http::post('password');
        $code = trim((string) Http::post('totpCode'));
        $result = $kind === 'grant'
            ? AdminAdministrators::grant($adminId, $targetId, $password, $code)
            : AdminAdministrators::revoke($adminId, $targetId, $password, $code);
        $succeeded = $result === 'admin-granted' || $result === 'admin-revoked';
        if (!$succeeded) {
            // Refusals are audited here; successes were audited inside the change's transaction.
            self::audit($adminId, 'admin.' . $kind . '_refused', 'user:' . $targetId, $result);
        }
        if ($succeeded && $kind === 'revoke' && $targetId === $adminId) {
            // The acting administrator removed their own access: their session was ended with the change.
            Session::destroy();
            Http::redirect('/login');
        }
        Http::redirect($base . '&notice=' . $result);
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
                'locked' => ['text' => 'Account locked. The customer cannot sign in. They will see the reason you entered.', 'error' => false],
                'unlocked' => ['text' => 'Account unlocked. The customer can sign in again.', 'error' => false],
                'lock-self' => ['text' => 'Administrators cannot lock their own access.', 'error' => true],
                'admin-granted' => ['text' => 'Administrator access granted. The customer must sign in again to use it.', 'error' => false],
                'admin-revoked' => ['text' => 'Administrator access removed. Their sessions and sign-in challenges were ended.', 'error' => false],
                'admin-target-unavailable' => ['text' => 'That account cannot be changed. Only approved customers with an enrolled authenticator can become administrators, and only active administrators can be removed.', 'error' => true],
                'admin-last-usable' => ['text' => 'The last usable administrator cannot be removed. Grant access to another administrator first.', 'error' => true],
                'admin-actor-unavailable' => ['text' => 'Your administrator access is no longer active. Nothing was changed.', 'error' => true],
                'admin-confirm' => ['text' => 'Confirm the change to continue. Nothing was changed.', 'error' => true],
                'stepup-password' => ['text' => 'Your password was not accepted. Nothing was changed.', 'error' => true],
                'stepup-code' => ['text' => 'The authenticator code was not accepted, or it was already used. Wait for the next code. Nothing was changed.', 'error' => true],
                'mfa-disabled' => ['text' => 'Authenticator protection is now off for your account. Your sessions were ended. You will sign in with your password only.', 'error' => false],
                'mfa-locked' => ['text' => 'Too many incorrect codes. Try again in a few minutes. Nothing was changed.', 'error' => true],
                'mfa-not-enabled' => ['text' => 'Authenticator protection is already off for your account. Nothing was changed.', 'error' => true],
                'mfa-account-unavailable' => ['text' => 'This change is not available for your account. Nothing was changed.', 'error' => true],
                'mfa-enrollment-started' => ['text' => 'Scan the code below with your authenticator app, then enter a current code. MFA is required again only after that.', 'error' => false],
                'mfa-enabled' => ['text' => 'Authenticator protection is back on for your account.', 'error' => false],
                'mfa-enrollment-expired' => ['text' => 'The setup code expired. Start again.', 'error' => true],
                'stepup-limited' => ['text' => 'Too many verification attempts. Wait a few minutes. Nothing was changed.', 'error' => true],
                'lock-reason' => ['text' => 'Enter a reason between 8 and 280 characters so the customer knows why access was locked.', 'error' => true],
                'lock-confirm' => ['text' => "Confirm the lockout before restricting this customer's access.", 'error' => true],
                'customer-unavailable' => ['text' => 'That customer is no longer available for this action.', 'error' => true],
                'enroll-error' => ['text' => 'Check the name, email, username and passcode (8+ characters) and try again.', 'error' => true],
                'enroll-invalid-username' => ['text' => 'Use 3–32 letters, numbers, periods, underscores or hyphens (no @). Case-insensitive.', 'error' => true],
                'enroll-email-exists' => ['text' => 'An account with that email already exists.', 'error' => true],
                'enroll-username-exists' => ['text' => 'That Username / User ID is already taken.', 'error' => true],
                'enrollment-history-choice' => ['text' => 'Select whether to include the generated Jan 2023–Oct 2026 history before approving this enrollment.', 'error' => true],
                'enrollment-history-error' => ['text' => 'Enrollment was approved, but the generated activity could not be provisioned. Review the new account before proceeding.', 'error' => true],
                'authenticator-reset' => ['text' => 'The user must set up Google Authenticator again the next time they sign in.', 'error' => false],
                'authenticator-reset-confirm' => ['text' => 'Confirm the user reset before changing authenticator access.', 'error' => true],
                'authenticator-unavailable' => ['text' => 'That user may already have an active reset or no authenticator to reset.', 'error' => false],
                'activity-deleted' => ['text' => 'The selected entries were removed and the account balance was rebuilt from remaining posted activity.', 'error' => false],
                'hold-placed' => ['text' => 'Hold placed. Outgoing payments and transfers from the held account are refused. The customer can still sign in and receive credits.', 'error' => false],
                'hold-released' => ['text' => 'Hold released. Outgoing payments from the account can resume. Your remark was recorded.', 'error' => false],
                'hold-reason' => ['text' => 'Enter a reason the customer will see, 1 to 1000 characters. Nothing was changed.', 'error' => true],
                'hold-remark' => ['text' => 'Enter a release remark, 1 to 1000 characters. Nothing was changed.', 'error' => true],
                'hold-unavailable' => ['text' => 'That hold is not active, or the account is no longer available. Nothing was changed.', 'error' => true],
                'hold-account' => ['text' => 'Choose the account whose hold you want to release. Nothing was changed.', 'error' => true],
                'hold-confirm' => ['text' => 'Tick the confirmation before submitting the hold change. Nothing was changed.', 'error' => true],
                'activity-confirm' => ['text' => 'Confirm deletion before removing activity. This cannot be undone.', 'error' => true],
                'hold-overdue-ack' => ['text' => 'This account has scheduled payments that are already overdue. They will post after the hold is released. Review the list, tick the acknowledgment and release again. Nothing was released.', 'error' => true],
                'hold-accounts-changed' => ['text' => "The customer's accounts changed since the preview. Nothing was placed. Review the list and confirm again.", 'error' => true],
                'hold-admin-locked' => ['text' => 'Your administrator sign-in is under a temporary MFA lockout. Holds cannot be placed or released until it ends. Nothing changed.', 'error' => true],
                'hold-admin-ineligible' => ['text' => 'Your administrator access no longer allows this change. Nothing changed.', 'error' => true],
                'activity-unavailable' => ['text' => 'Some selected entries are no longer on this account. Nothing was deleted. Refresh the list and try again.', 'error' => true],
                'activity-selection' => ['text' => 'Select between 1 and 100 entries from the list. Nothing was deleted.', 'error' => true],
                'error' => ['text' => 'No balance change was made. Please review the item and try again.', 'error' => true],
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
