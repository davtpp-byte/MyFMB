<?php
declare(strict_types=1);

namespace Fmb;

use DateTimeImmutable;
use Fmb\History\Service as HistoryService;
use Throwable;

/**
 * Administrator customer operations, ported from src/lib/admin-actions.ts:
 * adminEnrollCustomerAction, adminResetAuthenticatorAction and adminDeleteActivityAction.
 * Each returns a fixed notice code (never free text). Callers check the administrator, CSRF and confirmation first.
 */
final class AdminOps
{
    /** Same rule as the original validateUsername: 3–32 letters, numbers, periods, underscores or hyphens; no @. */
    public static function usernameError(string $raw): ?string
    {
        $username = trim($raw);
        $len = strlen($username);
        if ($username === '' || str_contains($username, '@') || $len < 3 || $len > 32) {
            return 'enroll-invalid-username';
        }
        if (!preg_match('/^[A-Za-z0-9](?:[A-Za-z0-9._-]*[A-Za-z0-9])?$/', $username)) {
            return 'enroll-invalid-username';
        }
        if (in_array(strtolower($username), Settings::RESERVED_USERNAMES, true)) {
            return 'enroll-username-exists';
        }
        return null;
    }

    /**
     * Creates an approved customer with two starter accounts, optionally with generated history.
     * @param array{firstName:string,lastName:string,email:string,username:string,phone:string,password:string,historyChoice:string} $in
     */
    public static function enrollCustomer(int $adminId, array $in, DateTimeImmutable $now): string
    {
        $first = trim($in['firstName']);
        $last = trim($in['lastName']);
        $email = strtolower(trim($in['email']));
        $phone = trim($in['phone']);
        if ($first === '' || $last === '' || $email === '' || !preg_match('/^[^\s@]+@[^\s@]+\.[^\s@]+$/', $email)) {
            return 'enroll-error';
        }
        $usernameError = self::usernameError($in['username']);
        if ($usernameError !== null) {
            return $usernameError;
        }
        if (strlen($in['password']) < 8) {
            return 'enroll-error';
        }
        if (!in_array($in['historyChoice'], ['include', 'none'], true)) {
            return 'enrollment-history-choice';
        }
        if (Db::one('SELECT id FROM users WHERE email = ?', [$email]) !== null) {
            return 'enroll-email-exists';
        }
        $username = trim($in['username']);
        if (Db::one('SELECT id FROM users WHERE username_normalized = ?', [strtolower($username)]) !== null) {
            return 'enroll-username-exists';
        }

        $when = $now->format('Y-m-d H:i:s.u');
        try {
            $userId = Db::transaction(function () use ($adminId, $first, $last, $email, $phone, $username, $in, $when): int {
                Db::run(
                    "INSERT INTO users (email, username, username_normalized, password_hash, first_name, last_name, phone, role,
                                        enrollment_status, enrollment_reviewed_by_id, enrollment_reviewed_at, created_at)
                     VALUES (?, ?, ?, ?, ?, ?, ?, 'CUSTOMER', 'APPROVED', ?, ?, ?)",
                    [$email, $username, strtolower($username), password_hash($in['password'], PASSWORD_DEFAULT),
                     $first, $last, $phone === '' ? null : $phone, $adminId, $when, $when]
                );
                $id = (int) Db::pdo()->lastInsertId();
                $suffix = random_int(100000, 999999);
                Db::run(
                    'INSERT INTO accounts (user_id, type, name, account_number, routing_number, balance, status, apy_bps, created_at)
                     VALUES (?, ?, ?, ?, ?, 0, ?, NULL, ?)',
                    [$id, 'CHECKING', 'Everyday Checking', '1847' . $suffix . '14', Products::ROUTING_NUMBER, 'ACTIVE', $when]
                );
                Db::run(
                    'INSERT INTO accounts (user_id, type, name, account_number, routing_number, balance, status, apy_bps, created_at)
                     VALUES (?, ?, ?, ?, ?, 0, ?, ?, ?)',
                    [$id, 'SAVINGS', 'High-Yield Savings', '1847' . $suffix . '22', Products::ROUTING_NUMBER, 'ACTIVE', 425, $when]
                );
                return $id;
            });
        } catch (Throwable $e) {
            Logger::error('admin enrollment failed', ['admin_id' => $adminId]);
            return 'enroll-error';
        }

        if ($in['historyChoice'] === 'include') {
            try {
                HistoryService::includeHistory($userId);
            } catch (Throwable $e) {
                Logger::error('history provisioning failed for admin-enrolled customer', ['user_id' => $userId]);
                return 'enrollment-history-error';
            }
            return 'enrollment-approved-history';
        }
        return 'enrollment-approved';
    }

    /** Clears the authenticator of an approved, enrolled customer so they set up a new one at next sign-in. */
    public static function resetAuthenticator(int $userId): string
    {
        $updated = Db::run(
            "UPDATE users SET mfa_enabled = 0, totp_secret_encrypted = NULL, totp_last_used_step = NULL,
                    mfa_pending_secret_encrypted = NULL, mfa_pending_expires_at = NULL, mfa_failed_attempts = 0, mfa_locked_until = NULL
             WHERE id = ? AND role = 'CUSTOMER' AND enrollment_status = 'APPROVED' AND mfa_enabled = 1",
            [$userId]
        )->rowCount();
        return $updated === 1 ? 'authenticator-reset' : 'authenticator-unavailable';
    }

    /**
     * Deletes one ledger entry, or the whole linked pair for internal transfers, Quick Pay, bill pay and money requests,
     * cancels the linked bill payment and money request, and rebuilds the balances of every affected account.
     */
    public static function deleteActivity(int $transactionId): string
    {
        $selected = Db::one('SELECT id, account_id, reference FROM transactions WHERE id = ?', [$transactionId]);
        if ($selected === null) {
            return 'activity-unavailable';
        }
        try {
            Db::transaction(function () use ($selected): void {
                $reference = $selected['reference'];
                $paired = $reference !== null && preg_match('/^(trf_|pay_|req_|bp)/i', (string) $reference) === 1;
                $rows = $paired
                    ? Db::all('SELECT id, account_id FROM transactions WHERE reference = ?', [$reference])
                    : [['id' => $selected['id'], 'account_id' => $selected['account_id']]];
                if ($rows === []) {
                    throw new \RuntimeException('activity-unavailable');
                }
                $ids = array_map(static fn (array $r): int => (int) $r['id'], $rows);
                $accountIds = array_values(array_unique(array_map(static fn (array $r): int => (int) $r['account_id'], $rows)));
                Db::run('DELETE FROM transactions WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')', $ids);

                if ($reference !== null && $reference !== '') {
                    Db::run("UPDATE bill_payments SET status = 'CANCELED' WHERE confirmation_number = ? AND status <> 'COMPLETED'", [$reference]);
                    Db::run("UPDATE money_requests SET status = 'CANCELED', updated_at = ? WHERE reference = ? AND status IN ('OPEN', 'PENDING_APPROVAL')",
                        [(new DateTimeImmutable('now'))->format('Y-m-d H:i:s.u'), $reference]);
                }
                foreach ($accountIds as $accountId) {
                    self::rebuildLedger($accountId);
                }
            });
        } catch (\RuntimeException $e) {
            return 'activity-unavailable';
        } catch (Throwable $e) {
            Logger::error('admin activity delete failed', ['transaction_id' => $transactionId]);
            return 'error';
        }
        return 'activity-deleted';
    }

    /** Original rebuildAccountLedger: running balance over completed entries in date order, then the account balance. */
    private static function rebuildLedger(int $accountId): void
    {
        $rows = Db::all(
            "SELECT id, amount FROM transactions WHERE account_id = ? AND status = 'COMPLETED' ORDER BY created_at ASC, id ASC",
            [$accountId]
        );
        $balance = 0;
        foreach ($rows as $row) {
            $balance += (int) $row['amount'];
            Db::run('UPDATE transactions SET balance_after = ? WHERE id = ?', [$balance, $row['id']]);
        }
        Db::run('UPDATE accounts SET balance = ? WHERE id = ?', [$balance, $accountId]);
    }
}
