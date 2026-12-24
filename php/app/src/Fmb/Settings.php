<?php
declare(strict_types=1);

namespace Fmb;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Profile, passcode and Username / User ID (ports of `updateProfileAction`, `changePasswordAction`
 * and `setUsernameAction`). A passcode change needs the current passcode and a current authenticator
 * code, and five wrong codes lock the attempt for 15 minutes, as in the original.
 */
final class Settings
{
    public const MIN_PASSCODE = 8;
    public const MFA_MAX_FAILURES = 5;
    public const MFA_LOCK_SECONDS = 900;
    public const RESERVED_USERNAMES = [
        'admin', 'administrator', 'root', 'system', 'support', 'security', 'staff', 'service',
        'fmb', 'null', 'undefined', 'anonymous', 'postmaster', 'webmaster',
    ];

    /** @param array<string,mixed> $user */
    public static function updateProfile(array $user, string $first, string $last, string $phone): void
    {
        $first = trim($first) !== '' ? trim($first) : (string) $user['first_name'];
        $last = trim($last) !== '' ? trim($last) : (string) $user['last_name'];
        if (mb_strlen($first) > 100 || mb_strlen($last) > 100) {
            throw new PaymentException('profile-name');
        }
        $phone = trim($phone);
        if ($phone !== '' && !preg_match('/^\+?[0-9 ()\-.]{7,32}$/', $phone)) {
            throw new PaymentException('profile-phone');
        }
        Db::run('UPDATE users SET first_name = ?, last_name = ?, phone = ? WHERE id = ?', [
            $first, $last, $phone !== '' ? $phone : null, (int) $user['id'],
        ]);
    }

    /** @param array<string,mixed> $user */
    public static function changePasswordAction(array $user, string $current, string $next, string $totpCode, int $now): void
    {
        $fresh = Db::one('SELECT * FROM users WHERE id = ?', [(int) $user['id']]);
        if ($fresh === null) {
            throw new PaymentException('unavailable');
        }
        if ($fresh['mfa_locked_until'] !== null && Db::ts((string) $fresh['mfa_locked_until']) > $now) {
            throw new PaymentException('mfa-locked');
        }
        if ((int) $fresh['mfa_enabled'] !== 1 || $fresh['totp_secret_encrypted'] === null) {
            throw new PaymentException('mfa-required');
        }
        if (!password_verify($current, (string) $fresh['password_hash'])) {
            throw new PaymentException('passcode-current');
        }
        if (strlen($next) < self::MIN_PASSCODE) {
            throw new PaymentException('passcode-short');
        }
        if (password_verify($next, (string) $fresh['password_hash'])) {
            throw new PaymentException('passcode-same');
        }
        $secret = Crypto::decrypt((string) $fresh['totp_secret_encrypted'], Crypto::key());
        $afterStep = $fresh['totp_last_used_step'] !== null ? (int) $fresh['totp_last_used_step'] : null;
        $step = Totp::verify($secret, $totpCode, $afterStep, $now);
        if ($step === null) {
            $attempts = (int) $fresh['mfa_failed_attempts'] + 1;
            Db::run('UPDATE users SET mfa_failed_attempts = ?, mfa_locked_until = ? WHERE id = ?', [
                $attempts,
                $attempts >= self::MFA_MAX_FAILURES ? gmdate('Y-m-d H:i:s', $now + self::MFA_LOCK_SECONDS) : null,
                (int) $user['id'],
            ]);
            throw new PaymentException('mfa-code');
        }
        Db::run(
            'UPDATE users SET password_hash = ?, totp_last_used_step = ?, mfa_failed_attempts = 0, mfa_locked_until = NULL WHERE id = ?',
            [password_hash($next, PASSWORD_DEFAULT), $step, (int) $user['id']]
        );
    }

    /**
     * Claims a Username / User ID. Only for customers who do not have one yet; it is never assigned
     * automatically. Uniqueness is enforced by the database index on username_normalized.
     */
    public static function claimUsername(int $userId, string $raw): string
    {
        $username = trim($raw);
        if ($username === '') {
            throw new PaymentException('username-required');
        }
        if (str_contains($username, '@')) {
            throw new PaymentException('username-at');
        }
        $len = strlen($username);
        if ($len < 3 || $len > 32) {
            throw new PaymentException('username-length');
        }
        if (!preg_match('/^[A-Za-z0-9](?:[A-Za-z0-9._-]*[A-Za-z0-9])?$/', $username)) {
            throw new PaymentException('username-chars');
        }
        $normalized = strtolower($username);
        if (in_array($normalized, self::RESERVED_USERNAMES, true)) {
            throw new PaymentException('username-taken');
        }
        $current = Db::one('SELECT username_normalized FROM users WHERE id = ?', [$userId]);
        if ($current === null || $current['username_normalized'] !== null) {
            throw new PaymentException('username-exists');
        }
        try {
            Db::run('UPDATE users SET username = ?, username_normalized = ? WHERE id = ? AND username_normalized IS NULL', [$username, $normalized, $userId]);
        } catch (\PDOException) {
            throw new PaymentException('username-taken');
        }
        return $username;
    }
}
