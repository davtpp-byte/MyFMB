<?php
declare(strict_types=1);

namespace FmbTest;

use Fmb\AdminAccountMfa;
use Fmb\AdminAdministrators;
use Fmb\Auth;
use Fmb\Crypto;
use Fmb\Db;
use Fmb\Totp;

require_once __DIR__ . '/Support.php';

/**
 * An administrator's own MFA opt-out and re-enable, and everything it must not change: sign-in, the last-usable rule,
 * demotion, promotion and customer MFA. Every test starts from a fresh database, so the per-administrator rate limits
 * start from zero in each test.
 */
final class AdminOwnMfaTest
{
    private const PASSWORD = 'correct horse battery';

    private static function enrol(int $userId): string
    {
        $secret = Totp::generateSecret();
        Db::run('UPDATE users SET totp_secret_encrypted = ?, mfa_enabled = 1 WHERE id = ?', [Crypto::encrypt($secret, Crypto::key()), $userId]);
        return $secret;
    }

    /** A code for the current step. The last used step is cleared first, so the code is accepted. */
    private static function code(int $userId, string $secret): string
    {
        Db::run('UPDATE users SET totp_last_used_step = NULL WHERE id = ?', [$userId]);
        return Totp::codeAt($secret, Totp::currentStep());
    }

    /** @return array<string,mixed> */
    private static function row(int $userId): array
    {
        return Db::one('SELECT role, mfa_enabled, admin_mfa_optout, totp_secret_encrypted FROM users WHERE id = ?', [$userId]);
    }

    private static function addSessionAndChallenge(int $userId): void
    {
        Db::run(
            "INSERT INTO user_sessions (token_hash, user_id, admin_mode, csrf_token, absolute_expires_at)
             VALUES (?, ?, 'NORMAL', ?, DATE_ADD(UTC_TIMESTAMP(6), INTERVAL 3600 SECOND))",
            [bin2hex(random_bytes(32)), $userId, bin2hex(random_bytes(32))]
        );
        Db::run(
            "INSERT INTO auth_challenges (token_hash, user_id, stage, expires_at)
             VALUES (?, ?, 'verify', DATE_ADD(UTC_TIMESTAMP(6), INTERVAL 300 SECOND))",
            [bin2hex(random_bytes(32)), $userId]
        );
    }

    private static function sessions(int $userId): int
    {
        return (int) Db::one('SELECT COUNT(*) AS n FROM user_sessions WHERE user_id = ?', [$userId])['n'];
    }

    private static function challenges(int $userId): int
    {
        return (int) Db::one('SELECT COUNT(*) AS n FROM auth_challenges WHERE user_id = ?', [$userId])['n'];
    }

    /** Sign-in status for a user with the correct password, from a fresh client key. */
    private static function signIn(int $userId): string
    {
        $email = (string) Db::one('SELECT email FROM users WHERE id = ?', [$userId])['email'];
        return Auth::attemptPassword($email, self::PASSWORD, 'own-mfa-' . bin2hex(random_bytes(4)))['status'];
    }

    /** An administrator who has turned MFA off for their own account (opt-out set, no authenticator). */
    private static function optedOutAdmin(): int
    {
        $id = Support::user('ADMIN', 'APPROVED', true);
        $secret = self::enrol($id);
        Assert::same('mfa-disabled', AdminAccountMfa::disable($id, self::PASSWORD, self::code($id, $secret)), 'setup: disable');
        return $id;
    }

    public function testOnlyAnAdministratorWithMfaCanTurnItOff(): void
    {
        Support::reset();
        $customer = Support::user('CUSTOMER', 'APPROVED', true);
        $customerSecret = self::enrol($customer);
        Assert::same('mfa-account-unavailable', AdminAccountMfa::disable($customer, self::PASSWORD, self::code($customer, $customerSecret)), 'customers cannot opt out');
        Assert::same(1, (int) self::row($customer)['mfa_enabled'], 'customer MFA untouched');
        Assert::same(0, (int) self::row($customer)['admin_mfa_optout'], 'customer has no opt-out');

        $admin = Support::user('ADMIN', 'APPROVED', false);
        Assert::same('mfa-not-enabled', AdminAccountMfa::disable($admin, self::PASSWORD, ''), 'an administrator without MFA has nothing to turn off');
        Assert::same(0, (int) self::row($admin)['admin_mfa_optout'], 'an incomplete administrator is not an opt-out');
    }

    public function testTurningMfaOffNeedsThePasswordAndAFreshCodeAndEndsSessions(): void
    {
        Support::reset();
        $admin = Support::user('ADMIN', 'APPROVED', true);
        $secret = self::enrol($admin);
        self::addSessionAndChallenge($admin);

        Assert::same('stepup-password', AdminAccountMfa::disable($admin, 'wrong password', self::code($admin, $secret)), 'wrong password refused');
        Assert::same(1, (int) self::row($admin)['mfa_enabled'], 'wrong password changes nothing');
        Assert::same('stepup-code', AdminAccountMfa::disable($admin, self::PASSWORD, '000000'), 'a wrong code is refused');
        Assert::same(1, (int) self::row($admin)['mfa_enabled'], 'a wrong code changes nothing');

        Assert::same('mfa-disabled', AdminAccountMfa::disable($admin, self::PASSWORD, self::code($admin, $secret)), 'password and code accepted');
        $row = self::row($admin);
        Assert::same(0, (int) $row['mfa_enabled'], 'MFA is off');
        Assert::same(1, (int) $row['admin_mfa_optout'], 'the explicit opt-out is recorded');
        Assert::null($row['totp_secret_encrypted'], 'the authenticator secret is removed');
        Assert::same(0, self::sessions($admin), 'every session of the account is ended');
        Assert::same(0, self::challenges($admin), 'every sign-in challenge is ended');
        $audit = Db::one("SELECT COUNT(*) AS n FROM admin_audit_events WHERE action = 'admin.mfa_disable' AND target = ?", ['user:' . $admin])['n'];
        Assert::same(1, (int) $audit, 'the change is audited once');
    }

    public function testAReplayedCodeIsRefusedForTheOwnAccount(): void
    {
        Support::reset();
        $admin = Support::user('ADMIN', 'APPROVED', true);
        $secret = self::enrol($admin);
        $other = Support::user('ADMIN', 'APPROVED', true);
        $otherSecret = self::enrol($other);
        $code = self::code($admin, $secret);
        // A first use of the same code in another administrator action claims its time step.
        Assert::same('admin-revoked', AdminAdministrators::revoke($admin, $other, self::PASSWORD, self::code($admin, $secret)), 'setup: a first use');
        Assert::same('stepup-code', AdminAccountMfa::disable($admin, self::PASSWORD, $code), 'the same code cannot be replayed');
        Assert::same(1, (int) self::row($admin)['mfa_enabled'], 'the replay changes nothing');
    }

    public function testPasswordOnlySignInIsGrantedOnlyToTheOptedOutAdministrator(): void
    {
        Support::reset();
        $admin = self::optedOutAdmin();
        Assert::same('password_only', self::signIn($admin), 'the opted-out administrator signs in with the password');
        Assert::same(1, self::sessions($admin), 'the password-only sign-in starts a session');

        $customer = Support::user('CUSTOMER', 'APPROVED', false);
        Assert::same('mfa_setup', self::signIn($customer), 'a customer without MFA must set it up');
        $incomplete = Support::user('ADMIN', 'APPROVED', false);
        Assert::same('mfa_setup', self::signIn($incomplete), 'an incomplete administrator enrollment is not an opt-out');
        $enrolled = Support::user('ADMIN', 'APPROVED', true);
        self::enrol($enrolled);
        Assert::same('mfa_verify', self::signIn($enrolled), 'an enrolled administrator still needs a code');
    }

    public function testStartingAndAbandoningReEnrollmentKeepsThePreference(): void
    {
        Support::reset();
        $admin = self::optedOutAdmin();
        Assert::same('stepup-password', AdminAccountMfa::enableStart($admin, 'wrong password'), 'starting re-enable needs the password');
        Assert::same(1, (int) self::row($admin)['admin_mfa_optout'], 'a refused start keeps the opt-out');
        Assert::same('mfa-enrollment-started', AdminAccountMfa::enableStart($admin, self::PASSWORD), 'the password starts an enrollment');
        $row = self::row($admin);
        Assert::same(1, (int) $row['admin_mfa_optout'], 'starting does not clear the opt-out');
        Assert::same(0, (int) $row['mfa_enabled'], 'starting does not turn MFA on');
        // The enrollment is abandoned: the account still signs in with the password only.
        Assert::same('password_only', self::signIn($admin), 'an abandoned enrollment changes nothing');
    }

    public function testReEnablingNeedsAVerifiedCodeBeforeMfaIsRequiredAgain(): void
    {
        Support::reset();
        $admin = self::optedOutAdmin();
        Assert::same('mfa-enrollment-started', AdminAccountMfa::enableStart($admin, self::PASSWORD), 'enrollment started');
        $pending = Auth::pendingSecret($admin);
        Assert::true($pending !== null, 'a pending secret exists');
        Assert::same('stepup-code', AdminAccountMfa::enableVerify($admin, '000000'), 'a wrong code is refused');
        Assert::same(1, (int) self::row($admin)['admin_mfa_optout'], 'a wrong code keeps the opt-out');

        Assert::same('mfa-enabled', AdminAccountMfa::enableVerify($admin, Totp::codeAt((string) $pending, Totp::currentStep())), 'the verified code turns MFA on');
        $row = self::row($admin);
        Assert::same(1, (int) $row['mfa_enabled'], 'MFA is required again');
        Assert::same(0, (int) $row['admin_mfa_optout'], 'the opt-out is cleared');
        Assert::same('mfa_verify', self::signIn($admin), 'password-only sign-in is gone; a code is required');
        Assert::same(0, self::sessions($admin), 're-enabling ends every session of the account');
        Assert::same('mfa-account-unavailable', AdminAccountMfa::enableVerify($admin, '000000'), 'there is nothing left to enable');
    }

    public function testDemotionClearsTheOptOutAndCustomerMfaIsMandatory(): void
    {
        Support::reset();
        $actor = Support::user('ADMIN', 'APPROVED', true);
        $actorSecret = self::enrol($actor);
        $optedOut = self::optedOutAdmin();
        Assert::same('password_only', self::signIn($optedOut), 'before demotion: password only');

        Assert::same('admin-revoked', AdminAdministrators::revoke($actor, $optedOut, self::PASSWORD, self::code($actor, $actorSecret)), 'demotion');
        $row = self::row($optedOut);
        Assert::same('CUSTOMER', $row['role'], 'now a customer');
        Assert::same(0, (int) $row['admin_mfa_optout'], 'the opt-out is cleared');
        Assert::same('mfa_setup', self::signIn($optedOut), 'the customer MFA requirement applies from now on');
    }

    public function testPromotionNeverGrantsTheOptOut(): void
    {
        Support::reset();
        $actor = Support::user('ADMIN', 'APPROVED', true);
        $actorSecret = self::enrol($actor);
        $customer = Support::user('CUSTOMER', 'APPROVED', true);
        self::enrol($customer);
        Assert::same('admin-granted', AdminAdministrators::grant($actor, $customer, self::PASSWORD, self::code($actor, $actorSecret)), 'promotion');
        Assert::same(0, (int) self::row($customer)['admin_mfa_optout'], 'promotion does not grant an opt-out');
        Assert::same('mfa_verify', self::signIn($customer), 'the promoted administrator needs a code');
    }

    public function testAnOptedOutAdministratorCountsAsUsableButIncompleteEnrollmentDoesNot(): void
    {
        Support::reset();
        $withMfa = Support::user('ADMIN', 'APPROVED', true);
        self::enrol($withMfa);
        $optedOut = self::optedOutAdmin();
        Support::user('ADMIN', 'APPROVED', false); // incomplete enrollment: not usable, not an opt-out
        Assert::same(2, AdminAdministrators::listing()['usable'], 'an enrolled and an opted-out administrator are usable; incomplete enrollment is not');

        // The opted-out administrator confirms with the password only, and can remove the other usable administrator.
        Assert::same('admin-revoked', AdminAdministrators::revoke($optedOut, $withMfa, self::PASSWORD, ''), 'password-only confirmation for an opted-out administrator');
        Assert::same(1, AdminAdministrators::listing()['usable'], 'one usable administrator remains');
        Assert::same('admin-last-usable', AdminAdministrators::revoke($optedOut, $optedOut, self::PASSWORD, ''), 'the last usable administrator, even opted out, cannot be removed');
        Assert::same('ADMIN', self::row($optedOut)['role'], 'the last usable administrator keeps access');
    }

    public function testAnEnrolledAdministratorStillConfirmsWithACode(): void
    {
        Support::reset();
        $actor = Support::user('ADMIN', 'APPROVED', true);
        self::enrol($actor);
        $target = Support::user('ADMIN', 'APPROVED', true);
        self::enrol($target);
        Assert::same('stepup-code', AdminAdministrators::revoke($actor, $target, self::PASSWORD, ''), 'an enrolled administrator must give a code');
        Assert::same('ADMIN', self::row($target)['role'], 'nothing changed');
    }

    public function testAnOptedOutAdministratorCannotChangeAnotherAdministratorsMfa(): void
    {
        Support::reset();
        $other = Support::user('ADMIN', 'APPROVED', true);
        $otherSecret = self::enrol($other);
        $optedOut = self::optedOutAdmin();
        // The action has no target. The acting administrator's own (already off) account is the only one it can reach.
        Assert::same('mfa-not-enabled', AdminAccountMfa::disable($optedOut, self::PASSWORD, ''), 'the opted-out administrator has nothing to turn off');
        Assert::same(1, (int) self::row($other)['mfa_enabled'], "another administrator's MFA is untouched");
        Assert::same(0, (int) self::row($other)['admin_mfa_optout'], "another administrator gets no opt-out");
        Assert::same('stepup-code', AdminAccountMfa::disable($other, self::PASSWORD, '000000'), 'the other administrator still needs a code for their own change');
        Assert::same(1, (int) self::row($other)['mfa_enabled'], 'the other administrator is still enrolled');
        Assert::true($otherSecret !== '', 'fixture check');
    }

    public function testCustomerMfaRemainsMandatory(): void
    {
        Support::reset();
        $enrolled = Support::user('CUSTOMER', 'APPROVED', true);
        self::enrol($enrolled);
        Assert::same('mfa_verify', self::signIn($enrolled), 'an enrolled customer must enter a code');
        $plain = Support::user('CUSTOMER', 'APPROVED', false);
        Assert::same('mfa_setup', self::signIn($plain), 'a customer without MFA must set it up');
        Assert::same(0, (int) self::row($plain)['admin_mfa_optout'], 'a customer never has the opt-out');
    }
}
