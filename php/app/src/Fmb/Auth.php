<?php
declare(strict_types=1);

namespace Fmb;

/**
 * Sign-in, authenticator setup/verification, and sign-out. Mirrors the original app's rules:
 * - password first, then (if approved) TOTP setup on first sign-in, then TOTP on every sign-in;
 * - generic failure messages; login and MFA are rate limited;
 * - 5 wrong authenticator codes lock MFA for 15 minutes; codes cannot be replayed.
 */
final class Auth
{
    public const MFA_COOKIE = 'fmb_mfa';
    public const CHALLENGE_SECONDS = 900;
    public const PENDING_SECRET_SECONDS = 900;
    public const LOGIN_LIMIT = 10;
    public const LOGIN_WINDOW = 900;
    public const MFA_LIMIT = 10;
    public const MFA_WINDOW = 900;
    public const MFA_MAX_FAILURES = 5;
    public const MFA_LOCK_SECONDS = 900;
    public const GENERIC_FAILURE = 'Invalid sign-in details. Check your email or username and password.';

    /** Dummy hash so unknown accounts take roughly as long as real ones. */
    private const DUMMY_HASH = '$2y$10$abcdefghijklmnopqrstuuO3fjwOSXbkS1OaTtIhNUnBKMxOmyBtW';

    /**
     * @return array{status:string,message?:string,stage?:string}
     *   status: 'mfa_setup' | 'mfa_verify' | 'password_only' | 'pending' | 'locked' | 'rejected' | 'error' | 'rate_limited'
     */
    public static function attemptPassword(string $identifier, string $password, string $clientKey): array
    {
        if (!RateLimiter::hit('login', $clientKey, self::LOGIN_LIMIT, self::LOGIN_WINDOW)) {
            return ['status' => 'rate_limited', 'message' => 'Too many sign-in attempts. Wait a few minutes and try again.'];
        }
        $user = self::findByIdentifier($identifier);
        $hash = $user['password_hash'] ?? self::DUMMY_HASH;
        $ok = password_verify($password, $hash);
        if ($user === null || !$ok) {
            return ['status' => 'error', 'message' => self::GENERIC_FAILURE];
        }
        RateLimiter::clear('login', $clientKey);
        if ($user['access_locked']) {
            $reason = trim((string) $user['lock_reason']);
            return ['status' => 'locked', 'message' => $reason !== '' ? "This account is locked. {$reason}" : 'This account is locked. Contact support.'];
        }
        if ($user['enrollment_status'] === 'PENDING_APPROVAL') {
            return ['status' => 'pending', 'message' => 'Your enrollment is waiting for administrator approval.'];
        }
        if ($user['enrollment_status'] !== 'APPROVED') {
            return ['status' => 'rejected', 'message' => 'This enrollment was not approved.'];
        }
        if ($user['role'] === 'ADMIN' && (int) $user['admin_mfa_optout'] === 1 && (int) $user['mfa_enabled'] === 0) {
            // The administrator's explicit choice for their own account. Promotion never sets it, and incomplete enrollment
            // never matches it, because enrollment does not change this flag.
            Session::start((int) $user['id']);
            return ['status' => 'password_only'];
        }
        $stage = $user['mfa_enabled'] ? 'verify' : 'setup';
        self::issueChallenge((int) $user['id'], $stage);
        return ['status' => $stage === 'setup' ? 'mfa_setup' : 'mfa_verify', 'stage' => $stage];
    }

    /** @return array{user_id:int,stage:string}|null the challenge bound to the MFA cookie, if still valid */
    public static function currentChallenge(): ?array
    {
        $token = $_COOKIE[self::MFA_COOKIE] ?? '';
        if (!is_string($token) || !preg_match('/^[A-Za-z0-9_-]{43}$/', $token)) {
            return null;
        }
        $row = Db::one('SELECT user_id, stage FROM auth_challenges WHERE token_hash = ? AND expires_at > UTC_TIMESTAMP(6)', [hash('sha256', $token)]);
        return $row === null ? null : ['user_id' => (int) $row['user_id'], 'stage' => (string) $row['stage']];
    }

    /** Completes sign-in with a TOTP code. Returns a status and, on success, starts a session. */
    public static function verifyMfa(string $code, string $stage): array
    {
        $challenge = self::currentChallenge();
        if ($challenge === null || $challenge['stage'] !== $stage) {
            return ['status' => 'expired', 'message' => 'Your sign-in expired. Start again.'];
        }
        $userId = $challenge['user_id'];
        if (!RateLimiter::hit('mfa', (string) $userId, self::MFA_LIMIT, self::MFA_WINDOW)) {
            return ['status' => 'rate_limited', 'message' => 'Too many attempts. Wait a few minutes and try again.'];
        }
        $user = Db::one('SELECT * FROM users WHERE id = ?', [$userId]);
        if ($user === null || $user['access_locked']) {
            return ['status' => 'expired', 'message' => 'Your sign-in expired. Start again.'];
        }
        if ($user['mfa_locked_until'] !== null && Db::ts((string) $user['mfa_locked_until']) > time()) {
            return ['status' => 'locked', 'message' => 'Too many incorrect codes. Try again in a few minutes.'];
        }
        $secretCipher = $stage === 'setup' ? $user['mfa_pending_secret_encrypted'] : $user['totp_secret_encrypted'];
        if ($secretCipher === null || ($stage === 'setup' && !self::pendingSecretFresh($user))) {
            return ['status' => 'expired', 'message' => 'Your authenticator setup expired. Reload the page to start again.'];
        }
        $secret = Crypto::decrypt((string) $secretCipher, Crypto::key());
        $afterStep = $stage === 'verify' && $user['totp_last_used_step'] !== null ? (int) $user['totp_last_used_step'] : null;
        $step = Totp::verify($secret, $code, $afterStep);
        if ($step === null) {
            $attempts = (int) $user['mfa_failed_attempts'] + 1;
            Db::run('UPDATE users SET mfa_failed_attempts = ?, mfa_locked_until = ? WHERE id = ?', [
                $attempts,
                $attempts >= self::MFA_MAX_FAILURES ? gmdate('Y-m-d H:i:s', time() + self::MFA_LOCK_SECONDS) : null,
                $userId,
            ]);
            return ['status' => 'error', 'message' => "That code didn't match. Enter the current six-digit code from Google Authenticator."];
        }
        RateLimiter::clear('mfa', (string) $userId);
        if ($stage === 'setup') {
            Db::run('UPDATE users SET totp_secret_encrypted = mfa_pending_secret_encrypted, mfa_pending_secret_encrypted = NULL,
                mfa_pending_expires_at = NULL, mfa_enabled = 1, totp_last_used_step = ?, mfa_failed_attempts = 0, mfa_locked_until = NULL
                WHERE id = ?', [$step, $userId]);
        } else {
            Db::run('UPDATE users SET totp_last_used_step = ?, mfa_failed_attempts = 0, mfa_locked_until = NULL WHERE id = ?', [$step, $userId]);
        }
        self::consumeChallenge();
        Session::start($userId);
        return ['status' => 'ok'];
    }

    /** Creates (or refreshes) the pending authenticator secret shown during setup. */
    public static function beginSetup(int $userId): string
    {
        $secret = Totp::generateSecret();
        Db::run('UPDATE users SET mfa_pending_secret_encrypted = ?, mfa_pending_expires_at = ? WHERE id = ?', [
            Crypto::encrypt($secret, Crypto::key()),
            gmdate('Y-m-d H:i:s', time() + self::PENDING_SECRET_SECONDS),
            $userId,
        ]);
        return $secret;
    }

    public static function pendingSecret(int $userId): ?string
    {
        $row = Db::one('SELECT mfa_pending_secret_encrypted, mfa_pending_expires_at FROM users WHERE id = ?', [$userId]);
        if ($row === null || $row['mfa_pending_secret_encrypted'] === null || !self::pendingSecretFresh($row)) {
            return null;
        }
        return Crypto::decrypt((string) $row['mfa_pending_secret_encrypted'], Crypto::key());
    }

    public static function issueChallenge(int $userId, string $stage): void
    {
        $token = Session::randomToken();
        Db::run('DELETE FROM auth_challenges WHERE user_id = ? OR expires_at <= UTC_TIMESTAMP(6)', [$userId]);
        Db::run('INSERT INTO auth_challenges (token_hash, user_id, stage, expires_at) VALUES (?, ?, ?, DATE_ADD(UTC_TIMESTAMP(6), INTERVAL ? SECOND))', [
            hash('sha256', $token), $userId, $stage, self::CHALLENGE_SECONDS,
        ]);
        Session::setCookie(self::MFA_COOKIE, $token, self::CHALLENGE_SECONDS);
        $_COOKIE[self::MFA_COOKIE] = $token;
    }

    public static function consumeChallenge(): void
    {
        $token = $_COOKIE[self::MFA_COOKIE] ?? '';
        if (is_string($token) && $token !== '') {
            Db::run('DELETE FROM auth_challenges WHERE token_hash = ?', [hash('sha256', $token)]);
        }
        Session::setCookie(self::MFA_COOKIE, '', -3600);
        unset($_COOKIE[self::MFA_COOKIE]);
    }

    /** @return array<string,mixed>|null */
    public static function findByIdentifier(string $identifier): ?array
    {
        $raw = trim($identifier);
        if ($raw === '' || strlen($raw) > 190) {
            return null;
        }
        return Db::one('SELECT * FROM users WHERE email = ? OR username_normalized = ? LIMIT 1', [
            strtolower($raw), strtolower($raw),
        ]);
    }

    /** @param array<string,mixed> $user */
    private static function pendingSecretFresh(array $user): bool
    {
        return $user['mfa_pending_expires_at'] !== null && Db::ts((string) $user['mfa_pending_expires_at']) > time();
    }
}
