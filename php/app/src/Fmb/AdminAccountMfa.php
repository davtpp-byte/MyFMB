<?php
declare(strict_types=1);

namespace Fmb;

use Throwable;

/**
 * An administrator's choice about MFA for their OWN account only (the administrator-only opt-out).
 *
 * - Only a current administrator can use it, and only on their own account. There is no target: the acting
 *   administrator is the account. Customers cannot opt out, and one administrator cannot change another's MFA.
 * - Turning MFA off needs the current password and a fresh, replay-protected authenticator code. It sets
 *   admin_mfa_optout = 1 and mfa_enabled = 0, and ends every session and sign-in challenge of the account.
 * - Turning MFA back on is a verified enrollment. Starting it (password) changes nothing about the preference. Only a
 *   verified code sets mfa_enabled = 1 and clears the opt-out. An abandoned enrollment leaves the opt-out in place.
 * - Lost-authenticator recovery is separate and is not provided here.
 * - Temporary MFA lockouts are enforced, not changed. While mfa_locked_until is in the future, turning MFA off and
 *   starting or completing a re-enable are refused ('mfa-locked') before any password or code is checked. Failed
 *   attempts and the lockout time are never cleared by these actions. Lockouts end only when their time passes.
 */
final class AdminAccountMfa
{
    public const STEPUP_LIMIT = 5;
    public const STEPUP_WINDOW = 900;

    /** @return array<string,mixed>|null */
    private static function row(int $adminId): ?array
    {
        return Db::one(
            'SELECT id, role, enrollment_status, access_locked, mfa_enabled, admin_mfa_optout, password_hash,
                    totp_secret_encrypted, totp_last_used_step
             FROM users WHERE id = ?',
            [$adminId]
        );
    }

    /** The account row, locked for the rest of the transaction. Every change to the MFA state takes this lock. */
    private static function lockedRow(int $adminId): ?array
    {
        return Db::one(
            'SELECT id, role, enrollment_status, access_locked, mfa_enabled, admin_mfa_optout, password_hash,
                    totp_secret_encrypted, totp_last_used_step, mfa_pending_secret_encrypted, mfa_pending_expires_at,
                    mfa_locked_until
             FROM users WHERE id = ? FOR UPDATE',
            [$adminId]
        );
    }

    /** True while a temporary MFA lockout is in force. Read from the locked row, so it cannot change mid-action. */
    private static function lockedOut(array $row): bool
    {
        return $row['mfa_locked_until'] !== null && Db::ts((string) $row['mfa_locked_until']) > time();
    }

    /** An approved, unlocked administrator. */
    private static function eligible(?array $row): bool
    {
        return $row !== null && $row['role'] === 'ADMIN' && $row['enrollment_status'] === 'APPROVED'
            && (int) $row['access_locked'] === 0;
    }

    /**
     * Password, and (when $needCode) a current code that has not been used before. Returns a notice on refusal.
     */
    private static function confirm(int $adminId, array $row, string $password, string $code, bool $needCode): ?string
    {
        if (!RateLimiter::hit('admin-own-mfa', (string) $adminId, self::STEPUP_LIMIT, self::STEPUP_WINDOW)) {
            return 'stepup-limited';
        }
        if ($password === '' || !password_verify($password, (string) $row['password_hash'])) {
            return 'stepup-password';
        }
        if (!$needCode) {
            return null;
        }
        if ($row['totp_secret_encrypted'] === null || preg_match('/^\d{6}$/', $code) !== 1) {
            return 'stepup-code';
        }
        $secret = Crypto::decrypt((string) $row['totp_secret_encrypted'], Crypto::key());
        $afterStep = $row['totp_last_used_step'] !== null ? (int) $row['totp_last_used_step'] : null;
        $step = Totp::verify($secret, $code, $afterStep);
        if ($step === null) {
            return 'stepup-code';
        }
        $claimed = Db::run(
            'UPDATE users SET totp_last_used_step = ? WHERE id = ? AND (totp_last_used_step IS NULL OR totp_last_used_step < ?)',
            [$step, $adminId, $step]
        )->rowCount();
        return $claimed === 1 ? null : 'stepup-code';
    }

    /** Turns MFA off for the administrator's own account. */
    public static function disable(int $adminId, string $password, string $code): string
    {
        try {
            return Db::transaction(function () use ($adminId, $password, $code): string {
                // The account row is locked for the whole change: a lockout, a secret and a counter are all read consistently.
                $row = self::lockedRow($adminId);
                if (!self::eligible($row)) {
                    return 'mfa-account-unavailable';
                }
                if ((int) $row['mfa_enabled'] !== 1) {
                    return 'mfa-not-enabled';
                }
                if (self::lockedOut($row)) {
                    return 'mfa-locked';
                }
                $refused = self::confirm($adminId, $row, $password, $code, true);
                if ($refused !== null) {
                    return $refused;
                }
                // Lockout fields (mfa_failed_attempts, mfa_locked_until) are deliberately left as they are.
                $updated = Db::run(
                    "UPDATE users SET mfa_enabled = 0, admin_mfa_optout = 1, totp_secret_encrypted = NULL,
                            totp_last_used_step = NULL, mfa_pending_secret_encrypted = NULL, mfa_pending_expires_at = NULL
                     WHERE id = ? AND role = 'ADMIN' AND enrollment_status = 'APPROVED' AND access_locked = 0 AND mfa_enabled = 1",
                    [$adminId]
                )->rowCount();
                if ($updated !== 1) {
                    return 'mfa-account-unavailable';
                }
                AdminAdministrators::endSessionsAndChallenges($adminId);
                AdminAdministrators::audit($adminId, 'admin.mfa_disable', 'user:' . $adminId, 'mfa-disabled');
                return 'mfa-disabled';
            });
        } catch (Throwable) {
            Logger::error('administrator MFA change failed', ['kind' => 'disable']);
            return 'error';
        }
    }

    /**
     * Starts turning MFA back on: a new pending secret. The opt-out preference is left exactly as it is.
     * The account row is locked first, so this write cannot interleave with a verification in progress.
     */
    public static function enableStart(int $adminId, string $password): string
    {
        try {
            return Db::transaction(function () use ($adminId, $password): string {
                $row = self::lockedRow($adminId);
                if (!self::eligible($row) || (int) $row['admin_mfa_optout'] !== 1 || (int) $row['mfa_enabled'] !== 0) {
                    return 'mfa-account-unavailable';
                }
                if (self::lockedOut($row)) {
                    return 'mfa-locked';
                }
                $refused = self::confirm($adminId, $row, $password, '', false);
                if ($refused !== null) {
                    return $refused;
                }
                Auth::beginSetup($adminId);
                AdminAdministrators::audit($adminId, 'admin.mfa_enable_started', 'user:' . $adminId, 'started');
                return 'mfa-enrollment-started';
            });
        } catch (Throwable) {
            Logger::error('administrator MFA change failed', ['kind' => 'enable-start']);
            return 'error';
        }
    }

    /**
     * Completes turning MFA back on. Inside one transaction the account row is locked, the pending secret and its
     * expiry are re-read, the code is checked against that exact secret, and only that verified enrollment is
     * activated. If the pending secret was replaced or expired meanwhile, nothing is activated.
     * On success every session and sign-in challenge of the account ends; the caller must sign in again.
     */
    public static function enableVerify(int $adminId, string $code): string
    {
        if (!RateLimiter::hit('admin-own-mfa', (string) $adminId, self::STEPUP_LIMIT, self::STEPUP_WINDOW)) {
            return 'stepup-limited';
        }
        if (preg_match('/^\d{6}$/', $code) !== 1) {
            return 'stepup-code';
        }
        try {
            return Db::transaction(function () use ($adminId, $code): string {
                $row = self::lockedRow($adminId);
                if (!self::eligible($row) || (int) $row['admin_mfa_optout'] !== 1 || (int) $row['mfa_enabled'] !== 0) {
                    return 'mfa-account-unavailable';
                }
                if (self::lockedOut($row)) {
                    return 'mfa-locked';
                }
                $pendingCipher = $row['mfa_pending_secret_encrypted'];
                if ($pendingCipher === null || Db::ts((string) $row['mfa_pending_expires_at']) <= time()) {
                    return 'mfa-enrollment-expired';
                }
                $pendingCipher = (string) $pendingCipher;
                $step = Totp::verify(Crypto::decrypt($pendingCipher, Crypto::key()), $code, null);
                if ($step === null) {
                    return 'stepup-code';
                }
                // Activate only the enrollment that was verified above: the stored ciphertext must still be that value.
                $updated = Db::run(
                    "UPDATE users SET totp_secret_encrypted = mfa_pending_secret_encrypted, mfa_pending_secret_encrypted = NULL,
                            mfa_pending_expires_at = NULL, mfa_enabled = 1, admin_mfa_optout = 0, totp_last_used_step = ?
                     WHERE id = ? AND role = 'ADMIN' AND enrollment_status = 'APPROVED' AND access_locked = 0
                       AND mfa_enabled = 0 AND admin_mfa_optout = 1 AND mfa_pending_secret_encrypted = ?",
                    [$step, $adminId, $pendingCipher]
                )->rowCount();
                if ($updated !== 1) {
                    return 'mfa-account-unavailable';
                }
                // Protection is back on: every existing session and sign-in challenge of this account ends.
                AdminAdministrators::endSessionsAndChallenges($adminId);
                AdminAdministrators::audit($adminId, 'admin.mfa_enable', 'user:' . $adminId, 'mfa-enabled');
                return 'mfa-enabled';
            });
        } catch (Throwable) {
            Logger::error('administrator MFA change failed', ['kind' => 'enable']);
            return 'error';
        }
    }

    /** What the administrator's own screen needs: the state, and the pending enrollment if one is open. */
    public static function state(int $adminId): array
    {
        $row = self::row($adminId);
        $optOut = $row !== null && (int) $row['admin_mfa_optout'] === 1 && (int) $row['mfa_enabled'] === 0;
        return [
            'mfaOn' => $row !== null && (int) $row['mfa_enabled'] === 1,
            'optedOut' => $optOut,
            'pendingSecret' => $optOut ? Auth::pendingSecret($adminId) : null,
        ];
    }
}
