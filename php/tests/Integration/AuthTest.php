<?php
declare(strict_types=1);

namespace FmbTest;

require_once __DIR__ . '/Support.php';

use Fmb\Auth;
use Fmb\Db;
use Fmb\Crypto;
use Fmb\Session;
use Fmb\Totp;

/** Sign-in, MFA setup/verify, lockout, replay protection, sessions and login rate limiting. */
final class AuthTest
{
    private const PASSWORD = 'correct horse battery';

    public function setUp(): void
    {
        Support::reset();
        $_COOKIE = [];
    }

    public function testWrongPasswordGivesGenericError(): void
    {
        Support::user();
        $r = Auth::attemptPassword('nobody@example.test', 'whatever', 'ip-1');
        Assert::same('error', $r['status']);
        Assert::same(Auth::GENERIC_FAILURE, $r['message']);
    }

    public function testFirstSignInRequiresAuthenticatorSetupThenSessionStarts(): void
    {
        $user = Support::user();
        $email = (string) Db::one('SELECT email FROM users WHERE id = ?', [$user])['email'];
        $r = Auth::attemptPassword($email, self::PASSWORD, 'ip-2');
        Assert::same('mfa_setup', $r['status']);
        $secret = Auth::beginSetup($user);
        $done = Auth::verifyMfa(Totp::codeAt($secret, Totp::currentStep()), 'setup');
        Assert::same('ok', $done['status']);
        Assert::same(1, (int) Db::one('SELECT mfa_enabled FROM users WHERE id = ?', [$user])['mfa_enabled']);
        $session = Session::current();
        Assert::true($session !== null && $session['user_id'] === $user, 'session created for the user');
        Assert::same('NORMAL', $session['admin_mode'], 'admin mode defaults to Normal');
    }

    public function testStoredSecretIsEncryptedNotPlaintext(): void
    {
        $user = Support::user();
        Auth::attemptPassword((string) Db::one('SELECT email FROM users WHERE id = ?', [$user])['email'], self::PASSWORD, 'ip-3');
        $secret = Auth::beginSetup($user);
        Auth::verifyMfa(Totp::codeAt($secret, Totp::currentStep()), 'setup');
        $stored = (string) Db::one('SELECT totp_secret_encrypted FROM users WHERE id = ?', [$user])['totp_secret_encrypted'];
        Assert::false(str_contains($stored, $secret), 'secret never stored in clear');
        Assert::same($secret, Crypto::decrypt($stored, Crypto::key()));
    }

    public function testFiveWrongCodesLockMfaAndRightCodeIsThenRefused(): void
    {
        $user = $this->enrolledUser();
        $email = (string) Db::one('SELECT email FROM users WHERE id = ?', [$user])['email'];
        $secret = (string) Crypto::decrypt((string) Db::one('SELECT totp_secret_encrypted FROM users WHERE id = ?', [$user])['totp_secret_encrypted'], Crypto::key());
        Auth::attemptPassword($email, self::PASSWORD, 'ip-4');
        for ($i = 0; $i < 5; $i++) {
            Assert::same('error', Auth::verifyMfa('000000', 'verify')['status'], 'wrong code #' . ($i + 1));
        }
        Assert::same('locked', Auth::verifyMfa(Totp::codeAt($secret, Totp::currentStep()), 'verify')['status'], 'locked even with a valid code');
    }

    public function testCodeCannotBeReusedAcrossSignIns(): void
    {
        $user = $this->enrolledUser();
        $email = (string) Db::one('SELECT email FROM users WHERE id = ?', [$user])['email'];
        $secret = (string) Crypto::decrypt((string) Db::one('SELECT totp_secret_encrypted FROM users WHERE id = ?', [$user])['totp_secret_encrypted'], Crypto::key());
        $code = Totp::codeAt($secret, Totp::currentStep());
        Auth::attemptPassword($email, self::PASSWORD, 'ip-5');
        Assert::same('ok', Auth::verifyMfa($code, 'verify')['status']);
        $_COOKIE = [];
        Auth::attemptPassword($email, self::PASSWORD, 'ip-5');
        Assert::same('error', Auth::verifyMfa($code, 'verify')['status'], 'replayed code refused');
    }

    public function testIdleSessionExpiresAfterTenMinutes(): void
    {
        $user = $this->enrolledUser();
        $email = (string) Db::one('SELECT email FROM users WHERE id = ?', [$user])['email'];
        $secret = (string) Crypto::decrypt((string) Db::one('SELECT totp_secret_encrypted FROM users WHERE id = ?', [$user])['totp_secret_encrypted'], Crypto::key());
        Auth::attemptPassword($email, self::PASSWORD, 'ip-6');
        Auth::verifyMfa(Totp::codeAt($secret, Totp::currentStep()), 'verify');
        Assert::true(Session::current() !== null, 'fresh session is valid');
        Db::run('UPDATE user_sessions SET last_activity_at = DATE_SUB(UTC_TIMESTAMP(6), INTERVAL 601 SECOND)');
        Assert::null(Session::current(), 'idle past 10 minutes is signed out');
        Assert::same('idle', Session::endedBy(), 'idle expiry is reported so sign-in can show the notice');
    }

    public function testAbsoluteExpiryIsNotReportedAsIdle(): void
    {
        $user = $this->enrolledUser();
        $email = (string) Db::one('SELECT email FROM users WHERE id = ?', [$user])['email'];
        $secret = (string) Crypto::decrypt((string) Db::one('SELECT totp_secret_encrypted FROM users WHERE id = ?', [$user])['totp_secret_encrypted'], Crypto::key());
        Auth::attemptPassword($email, self::PASSWORD, 'ip-abs');
        Auth::verifyMfa(Totp::codeAt($secret, Totp::currentStep()), 'verify');
        // Recently active, but past the 12-hour absolute lifetime.
        Db::run('UPDATE user_sessions SET absolute_expires_at = DATE_SUB(UTC_TIMESTAMP(6), INTERVAL 1 SECOND), last_activity_at = UTC_TIMESTAMP(6)');
        Assert::null(Session::current(), 'absolute lifetime ends the session');
        Assert::same('expired', Session::endedBy(), 'absolute expiry is not the idle notice');
    }

    public function testLoginRateLimitKicksInAfterRepeatedFailures(): void
    {
        Support::user();
        $last = null;
        for ($i = 0; $i < Auth::LOGIN_LIMIT + 1; $i++) {
            $last = Auth::attemptPassword('nobody@example.test', 'bad', 'ip-7');
        }
        Assert::same('rate_limited', $last['status']);
    }

    public function testSessionTokenIsStoredOnlyAsHash(): void
    {
        $user = $this->enrolledUser();
        $email = (string) Db::one('SELECT email FROM users WHERE id = ?', [$user])['email'];
        $secret = (string) Crypto::decrypt((string) Db::one('SELECT totp_secret_encrypted FROM users WHERE id = ?', [$user])['totp_secret_encrypted'], Crypto::key());
        Auth::attemptPassword($email, self::PASSWORD, 'ip-8');
        Auth::verifyMfa(Totp::codeAt($secret, Totp::currentStep()), 'verify');
        $token = (string) $_COOKIE[Session::COOKIE];
        Assert::same(0, (int) Db::one('SELECT COUNT(*) AS n FROM user_sessions WHERE token_hash = ?', [$token])['n'], 'raw token not stored');
        Assert::same(1, (int) Db::one('SELECT COUNT(*) AS n FROM user_sessions WHERE token_hash = ?', [hash('sha256', $token)])['n']);
    }

    private function enrolledUser(): int
    {
        $user = Support::user('CUSTOMER', 'APPROVED', false, self::PASSWORD);
        $email = (string) Db::one('SELECT email FROM users WHERE id = ?', [$user])['email'];
        Auth::attemptPassword($email, self::PASSWORD, 'setup-' . $user);
        $secret = Auth::beginSetup($user);
        Assert::same('ok', Auth::verifyMfa(Totp::codeAt($secret, Totp::currentStep()), 'setup')['status']);
        // Real users must wait for the next 30-second code to sign in again. Tests run within one step,
        // so clear the replay marker that the setup code just set; replay protection is tested separately.
        Db::run('UPDATE users SET totp_last_used_step = NULL WHERE id = ?', [$user]);
        $_COOKIE = [];
        Session::destroy();
        return $user;
    }
}
