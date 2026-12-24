<?php
declare(strict_types=1);

namespace Fmb;

/**
 * Database-backed server-side sessions.
 * - The cookie carries a random 256-bit token; only its SHA-256 hash is stored.
 * - A new token is issued on every sign-in (session-ID regeneration), and the old row is deleted.
 * - Idle timeout 10 minutes (as in the original app) and an absolute lifetime of 12 hours.
 * - Cookies are HttpOnly, SameSite=Lax, and Secure when served over HTTPS (FMB_COOKIE_SECURE).
 * - Names are specific to this application and the path is the application folder (FMB_BASE_PATH).
 */
final class Session
{
    public const COOKIE = 'fmb_bank_session';
    public const ANON_CSRF_COOKIE = 'fmb_bank_csrf';
    public const IDLE_SECONDS = 600;
    public const ABSOLUTE_SECONDS = 43200;

    /** Why the last request's session ended: 'idle' or 'expired', or null when no session was ended. */
    private static ?string $endedBy = null;

    public static function endedBy(): ?string
    {
        return self::$endedBy;
    }

    /** @return array{user_id:int,admin_mode:string,csrf_token:string,token_hash:string}|null */
    public static function current(): ?array
    {
        $token = $_COOKIE[self::COOKIE] ?? '';
        if (!is_string($token) || !preg_match('/^[A-Za-z0-9_-]{43}$/', $token)) {
            return null;
        }
        $hash = hash('sha256', $token);
        $row = Db::one('SELECT token_hash, user_id, admin_mode, csrf_token, last_activity_at, absolute_expires_at,
                UTC_TIMESTAMP(6) AS now_utc FROM user_sessions WHERE token_hash = ?', [$hash]);
        if ($row === null) {
            return null;
        }
        $now = Db::ts((string) $row['now_utc']);
        $idleSince = Db::ts((string) $row['last_activity_at']);
        $absolute = Db::ts((string) $row['absolute_expires_at']);
        if ($now - $idleSince > self::IDLE_SECONDS || $now >= $absolute) {
            Db::run('DELETE FROM user_sessions WHERE token_hash = ?', [$hash]);
            // Only an idle expiry shows the sign-in notice (as in the original); an absolute expiry does not.
            self::$endedBy = $now - $idleSince > self::IDLE_SECONDS ? 'idle' : 'expired';
            return null;
        }
        Db::run('UPDATE user_sessions SET last_activity_at = UTC_TIMESTAMP(6) WHERE token_hash = ?', [$hash]);
        return [
            'user_id' => (int) $row['user_id'],
            'admin_mode' => (string) $row['admin_mode'],
            'csrf_token' => (string) $row['csrf_token'],
            'token_hash' => $hash,
        ];
    }

    /** Creates a fresh session for a user, discarding any prior session cookie. */
    public static function start(int $userId): void
    {
        self::destroy();
        $token = self::randomToken();
        $csrf = bin2hex(random_bytes(32));
        Db::run(
            'INSERT INTO user_sessions (token_hash, user_id, admin_mode, csrf_token, created_at, last_activity_at, absolute_expires_at)
             VALUES (?, ?, ?, ?, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6), DATE_ADD(UTC_TIMESTAMP(6), INTERVAL ? SECOND))',
            [hash('sha256', $token), $userId, 'NORMAL', $csrf, self::ABSOLUTE_SECONDS]
        );
        self::setCookie(self::COOKIE, $token, self::ABSOLUTE_SECONDS);
        $_COOKIE[self::COOKIE] = $token; // visible to later reads in this same request
    }

    /** Deletes the current session row and clears the cookie. */
    public static function destroy(): void
    {
        $token = $_COOKIE[self::COOKIE] ?? '';
        if (is_string($token) && $token !== '') {
            Db::run('DELETE FROM user_sessions WHERE token_hash = ?', [hash('sha256', $token)]);
        }
        self::setCookie(self::COOKIE, '', -3600);
        unset($_COOKIE[self::COOKIE]);
    }

    public static function setAdminMode(string $tokenHash, string $mode): void
    {
        Db::run('UPDATE user_sessions SET admin_mode = ? WHERE token_hash = ?', [$mode, $tokenHash]);
    }

    /** Stateless anonymous CSRF token (double-submit cookie) for pre-login forms. */
    public static function anonCsrf(): string
    {
        $existing = $_COOKIE[self::ANON_CSRF_COOKIE] ?? '';
        if (is_string($existing) && preg_match('/^[a-f0-9]{64}$/', $existing)) {
            return $existing;
        }
        $token = bin2hex(random_bytes(32));
        self::setCookie(self::ANON_CSRF_COOKIE, $token, 7200);
        $_COOKIE[self::ANON_CSRF_COOKIE] = $token;
        return $token;
    }

    public static function randomToken(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }

    public static function setCookie(string $name, string $value, int $ttl): void
    {
        setcookie($name, $value, [
            'expires' => $ttl > 0 ? time() + $ttl : time() - 3600,
            'path' => Http::cookiePath(),
            'secure' => Env::bool('FMB_COOKIE_SECURE', true),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }
}
