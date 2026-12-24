<?php
declare(strict_types=1);

namespace FmbTest;

use Fmb\AdminAccountMfa;
use Fmb\Crypto;
use Fmb\Db;
use Fmb\Totp;

require_once __DIR__ . '/Support.php';

/**
 * Temporary MFA lockouts apply to the administrator's own MFA settings actions. While a lockout is in force, turning
 * MFA off and starting or completing a re-enable are refused before any password or code is checked. A refused action
 * changes nothing: the session survives, the lockout and the failed-attempt count are kept, and no secret moves. When
 * the lockout time has passed, the same actions work again, and the lockout and counters are still not cleared by them.
 */
final class AdminMfaLockoutTest
{
    private const PASSWORD = 'correct horse battery';

    private static function enrol(int $userId): string
    {
        $secret = Totp::generateSecret();
        Db::run('UPDATE users SET totp_secret_encrypted = ?, mfa_enabled = 1 WHERE id = ?', [Crypto::encrypt($secret, Crypto::key()), $userId]);
        return $secret;
    }

    private static function code(int $userId, string $secret): string
    {
        Db::run('UPDATE users SET totp_last_used_step = NULL WHERE id = ?', [$userId]);
        return Totp::codeAt($secret, Totp::currentStep());
    }

    /** An existing, live administrator session (the row the browser holds), as the app creates it. */
    private static function existingSession(int $userId): void
    {
        Db::run(
            "INSERT INTO user_sessions (token_hash, user_id, admin_mode, csrf_token, absolute_expires_at)
             VALUES (?, ?, 'NORMAL', ?, DATE_ADD(UTC_TIMESTAMP(6), INTERVAL 3600 SECOND))",
            [bin2hex(random_bytes(32)), $userId, bin2hex(random_bytes(32))]
        );
    }

    private static function sessions(int $userId): int
    {
        return (int) Db::one('SELECT COUNT(*) AS n FROM user_sessions WHERE user_id = ?', [$userId])['n'];
    }

    /** @return array<string,mixed> */
    private static function state(int $userId): array
    {
        return Db::one('SELECT mfa_enabled, admin_mfa_optout, mfa_failed_attempts, mfa_locked_until,
                               totp_secret_encrypted, mfa_pending_secret_encrypted FROM users WHERE id = ?', [$userId]);
    }

    /** Sets a lockout (or a past one) and a failed-attempt count, the way the sign-in lockout stores them. */
    private static function lock(int $userId, int $secondsFromNow, int $failures): void
    {
        Db::run('UPDATE users SET mfa_locked_until = ?, mfa_failed_attempts = ? WHERE id = ?', [
            gmdate('Y-m-d H:i:s', time() + $secondsFromNow), $failures, $userId,
        ]);
    }

    public function testALockedAdministratorCannotTurnMfaOffAndNothingChanges(): void
    {
        Support::reset();
        $admin = Support::user('ADMIN', 'APPROVED', true);
        $secret = self::enrol($admin);
        self::existingSession($admin);
        self::lock($admin, 600, 5);
        $before = self::state($admin);

        Assert::same('mfa-locked', AdminAccountMfa::disable($admin, self::PASSWORD, self::code($admin, $secret)), 'the lockout refuses turning MFA off');
        $after = self::state($admin);
        Assert::same(1, (int) $after['mfa_enabled'], 'MFA stays on');
        Assert::same(0, (int) $after['admin_mfa_optout'], 'no opt-out was set');
        Assert::same(1, self::sessions($admin), 'the existing session survives the refused change');
        Assert::same($before['mfa_locked_until'], $after['mfa_locked_until'], 'the lockout is preserved');
        Assert::same(5, (int) $after['mfa_failed_attempts'], 'the failed-attempt count is preserved');
        Assert::same((string) $before['totp_secret_encrypted'], (string) $after['totp_secret_encrypted'], 'the authenticator is unchanged');
    }

    public function testALockedAdministratorCannotStartOrCompleteAReEnableAndNothingChanges(): void
    {
        Support::reset();
        $admin = Support::user('ADMIN', 'APPROVED', true);
        $secret = self::enrol($admin);
        Assert::same('mfa-disabled', AdminAccountMfa::disable($admin, self::PASSWORD, self::code($admin, $secret)), 'setup: opt out');
        Assert::same('mfa-enrollment-started', AdminAccountMfa::enableStart($admin, self::PASSWORD), 'setup: enrollment started before the lock');
        $pending = (string) Db::one('SELECT mfa_pending_secret_encrypted FROM users WHERE id = ?', [$admin])['mfa_pending_secret_encrypted'];
        $pendingSecret = Crypto::decrypt($pending, Crypto::key());
        self::existingSession($admin);
        self::lock($admin, 600, 4);
        $before = self::state($admin);

        Assert::same('mfa-locked', AdminAccountMfa::enableVerify($admin, Totp::codeAt($pendingSecret, Totp::currentStep())), 'a locked completion is refused, even with a correct code');
        Assert::same(0, (int) self::state($admin)['mfa_enabled'], 'MFA stays off');
        Assert::same(1, (int) self::state($admin)['admin_mfa_optout'], 'the opt-out is kept');
        Assert::same((string) $before['mfa_pending_secret_encrypted'], (string) self::state($admin)['mfa_pending_secret_encrypted'], 'the pending enrollment is kept');

        Assert::same('mfa-locked', AdminAccountMfa::enableStart($admin, self::PASSWORD), 'a locked start is refused');
        Assert::same((string) $before['mfa_pending_secret_encrypted'], (string) self::state($admin)['mfa_pending_secret_encrypted'], 'a refused start writes no new secret');
        Assert::same(1, self::sessions($admin), 'the session survives');
        Assert::same($before['mfa_locked_until'], self::state($admin)['mfa_locked_until'], 'the lockout is preserved');
        Assert::same(4, (int) self::state($admin)['mfa_failed_attempts'], 'the failed-attempt count is preserved');
    }

    public function testAnExpiredLockoutNoLongerBlocksAndCountersAreStillNotCleared(): void
    {
        Support::reset();
        $admin = Support::user('ADMIN', 'APPROVED', true);
        $secret = self::enrol($admin);
        self::lock($admin, -60, 3); // the lockout time has passed; the counter is kept

        Assert::same('mfa-disabled', AdminAccountMfa::disable($admin, self::PASSWORD, self::code($admin, $secret)), 'after the lockout time, turning MFA off works');
        $row = self::state($admin);
        Assert::same(0, (int) $row['mfa_enabled'], 'MFA is off');
        Assert::same(3, (int) $row['mfa_failed_attempts'], 'the success did not clear the failed-attempt count');
        Assert::true($row['mfa_locked_until'] !== null, 'the past lockout time was not cleared by the action');
        Assert::same(0, self::sessions($admin), 'the change ended the sessions as before');
    }

    public function testAFutureLockoutAppliesEvenWhenTheCodeWouldBeRightAndThePasswordWrong(): void
    {
        Support::reset();
        $admin = Support::user('ADMIN', 'APPROVED', true);
        $secret = self::enrol($admin);
        self::lock($admin, 600, 5);
        // The lockout is checked before the password, so a locked account gives no password feedback.
        Assert::same('mfa-locked', AdminAccountMfa::disable($admin, 'wrong password entirely', self::code($admin, $secret)), 'locked wins over a wrong password');
        Assert::same(1, (int) self::state($admin)['mfa_enabled'], 'MFA stays on');
    }
}
