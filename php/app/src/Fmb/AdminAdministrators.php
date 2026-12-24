<?php
declare(strict_types=1);

namespace Fmb;

use RuntimeException;
use Throwable;

/**
 * Administrator management (the Administrators section of the admin workspace).
 *
 * - Listing: every administrator, and every approved customer with a status that says whether they can be promoted.
 * - Promotion: an approved, unlocked customer with an enrolled authenticator becomes an administrator.
 * - Revocation: an administrator becomes a customer. The last usable administrator can never be revoked.
 * - Step-up: every change needs the acting administrator's current password AND a current authenticator code. The code
 *   is consumed (it cannot be replayed), and attempts are rate-limited per administrator.
 * - Invalidation: the target's sessions and sign-in challenges are deleted in the same transaction as the change.
 * - Audit: each success is written to admin_audit_events inside the same transaction, so a change never happens
 *   without its audit row. Refusals are audited by the controller. Passwords and codes are never stored or logged.
 *
 * "Usable" means: role ADMIN, enrollment APPROVED, not locked, authenticator enrolled. Only usable administrators count
 * toward the last-administrator rule, so a locked administrator cannot keep the last working one in place.
 */
final class AdminAdministrators
{
    /** Step-up attempts allowed per administrator in the window (password and code checks together). */
    public const STEPUP_LIMIT = 5;
    public const STEPUP_WINDOW = 900;

    /** @return array{admins: list<array<string,mixed>>, customers: list<array<string,mixed>>, usable: int} */
    public static function listing(): array
    {
        $admins = Db::all(
            "SELECT id, email, first_name, last_name, role, enrollment_status, access_locked, mfa_enabled, admin_mfa_optout
             FROM users WHERE role = 'ADMIN' ORDER BY last_name, first_name, id LIMIT 200"
        );
        $customers = Db::all(
            "SELECT id, email, first_name, last_name, role, enrollment_status, access_locked, mfa_enabled
             FROM users WHERE role = 'CUSTOMER' AND enrollment_status = 'APPROVED' ORDER BY last_name, first_name, id LIMIT 200"
        );
        $usable = Db::one("SELECT COUNT(*) AS n FROM users WHERE role = 'ADMIN' AND enrollment_status = 'APPROVED' AND access_locked = 0 AND (mfa_enabled = 1 OR admin_mfa_optout = 1)");
        return ['admins' => $admins, 'customers' => $customers, 'usable' => (int) ($usable['n'] ?? 0)];
    }

    /** True when a customer can be promoted now: approved, unlocked and with an enrolled authenticator. */
    public static function promotable(array $customer): bool
    {
        return (int) $customer['access_locked'] === 0 && (int) $customer['mfa_enabled'] === 1;
    }

    /** @param array<string,mixed> $row a users row with role, enrollment_status, access_locked and mfa_enabled */
    public static function isUsable(array $row): bool
    {
        return $row['role'] === 'ADMIN' && $row['enrollment_status'] === 'APPROVED'
            && (int) $row['access_locked'] === 0 && ((int) $row['mfa_enabled'] === 1 || (int) $row['admin_mfa_optout'] === 1);
    }

    /**
     * Step-up: the acting administrator's password, then a current authenticator code. Returns null when both pass,
     * otherwise a notice code. The code's time step is claimed atomically, so the same code cannot be used twice.
     */
    public static function stepUp(int $adminId, string $password, string $code): ?string
    {
        if (!RateLimiter::hit('admin-stepup', (string) $adminId, self::STEPUP_LIMIT, self::STEPUP_WINDOW)) {
            return 'stepup-limited';
        }
        $user = Db::one('SELECT password_hash, totp_secret_encrypted, totp_last_used_step, mfa_enabled, admin_mfa_optout FROM users WHERE id = ?', [$adminId]);
        if ($user === null || $password === '' || !password_verify($password, (string) $user['password_hash'])) {
            return 'stepup-password';
        }
        if ((int) $user['mfa_enabled'] !== 1) {
            // Explicit opt-out: the password is the confirmation. Incomplete enrollment (no opt-out) cannot confirm changes.
            return (int) $user['admin_mfa_optout'] === 1 ? null : 'stepup-code';
        }
        if ($user['totp_secret_encrypted'] === null || !preg_match('/^\\d{6}$/', $code)) {
            return 'stepup-code';
        }
        $secret = Crypto::decrypt((string) $user['totp_secret_encrypted'], Crypto::key());
        $afterStep = $user['totp_last_used_step'] !== null ? (int) $user['totp_last_used_step'] : null;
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

    /** Promotes an approved, unlocked customer with an enrolled authenticator. */
    public static function grant(int $adminId, int $targetId, string $password, string $code): string
    {
        $refused = self::stepUp($adminId, $password, $code);
        if ($refused !== null) {
            return $refused;
        }
        return self::change($adminId, $targetId, 'grant');
    }

    /** Removes administrator access. Refused when it would leave no usable administrator. */
    public static function revoke(int $adminId, int $targetId, string $password, string $code): string
    {
        $refused = self::stepUp($adminId, $password, $code);
        if ($refused !== null) {
            return $refused;
        }
        return self::change($adminId, $targetId, 'revoke');
    }

    /**
     * The state change. Every administrator row is locked in id order (FOR UPDATE), so two concurrent revocations
     * cannot both see the other administrator as usable and both succeed.
     */
    private static function change(int $adminId, int $targetId, string $kind): string
    {
        try {
            return Db::transaction(function () use ($adminId, $targetId, $kind): string {
                $rows = Db::all(
                    "SELECT id, role, enrollment_status, access_locked, mfa_enabled, admin_mfa_optout FROM users
                     WHERE role = 'ADMIN' OR id = ? ORDER BY id FOR UPDATE",
                    [$targetId]
                );
                $byId = [];
                foreach ($rows as $row) {
                    $byId[(int) $row['id']] = $row;
                }
                $actor = $byId[$adminId] ?? null;
                if ($actor === null || !self::isUsable($actor)) {
                    return 'admin-actor-unavailable';
                }

                if ($kind === 'grant') {
                    $target = Db::one(
                        "SELECT id, role, enrollment_status, access_locked, mfa_enabled FROM users WHERE id = ? FOR UPDATE",
                        [$targetId]
                    );
                    if ($target === null || $target['role'] !== 'CUSTOMER' || $target['enrollment_status'] !== 'APPROVED'
                        || (int) $target['access_locked'] === 1 || (int) $target['mfa_enabled'] !== 1) {
                        return 'admin-target-unavailable';
                    }
                    Db::run("UPDATE users SET role = 'ADMIN', admin_mfa_optout = 0 WHERE id = ?", [$targetId]);
                    $action = 'admin.grant';
                    $result = 'admin-granted';
                } else {
                    $target = $byId[$targetId] ?? null;
                    if ($target === null || $target['role'] !== 'ADMIN') {
                        return 'admin-target-unavailable';
                    }
                    $usable = count(array_filter($rows, static fn (array $r): bool => self::isUsable($r)));
                    if (self::isUsable($target) && $usable <= 1) {
                        return 'admin-last-usable';
                    }
                    // Demotion clears the administrator-only opt-out; the customer MFA requirement applies from now on.
                    Db::run("UPDATE users SET role = 'CUSTOMER', admin_mfa_optout = 0 WHERE id = ?", [$targetId]);
                    $action = 'admin.revoke';
                    $result = 'admin-revoked';
                }

                self::endSessionsAndChallenges($targetId);
                self::audit($adminId, $action, 'user:' . $targetId, $result);
                return $result;
            });
        } catch (Throwable $e) {
            Logger::error('administrator change failed', ['kind' => $kind]);
            return 'error';
        }
    }

    /** Deletes every session and sign-in challenge of the user, so an access change takes effect at once. */
    public static function endSessionsAndChallenges(int $userId): void
    {
        Db::run('DELETE FROM user_sessions WHERE user_id = ?', [$userId]);
        Db::run('DELETE FROM auth_challenges WHERE user_id = ?', [$userId]);
    }

    /** Writes an audit row. Inside a transaction a failure throws, so the change is rolled back with it. */
    public static function audit(int $actorId, string $action, string $target, string $detail): void
    {
        $inserted = Db::run(
            'INSERT INTO admin_audit_events (actor_id, action, target, detail) VALUES (?, ?, ?, ?)',
            [$actorId, $action, substr($target, 0, 190), substr($detail, 0, 500)]
        );
        if ($inserted->rowCount() !== 1) {
            throw new RuntimeException('audit row not written');
        }
    }
}
