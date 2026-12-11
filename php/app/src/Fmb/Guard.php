<?php
declare(strict_types=1);

namespace Fmb;

/** Server-side authorization for every protected request. Client-side hiding is never relied on. */
final class Guard
{
    /** @var array<string,mixed>|null */
    private static ?array $user = null;
    /** @var array{user_id:int,admin_mode:string,csrf_token:string,token_hash:string}|null */
    private static ?array $session = null;
    private static bool $resolved = false;

    /** @return array<string,mixed>|null the signed-in, approved, unlocked user (never includes secrets) */
    public static function user(): ?array
    {
        if (!self::$resolved) {
            self::$resolved = true;
            $session = Session::current();
            if ($session === null) {
                return null;
            }
            $user = Db::one('SELECT id, email, username, first_name, last_name, role, enrollment_status, access_locked, lock_reason, mfa_enabled, admin_mfa_optout FROM users WHERE id = ?', [$session['user_id']]);
            if ($user === null || $user['enrollment_status'] !== 'APPROVED' || (bool) $user['access_locked']) {
                Session::destroy();
                return null;
            }
            self::$session = $session;
            self::$user = $user;
        }
        return self::$user;
    }

    /** @return array{user_id:int,admin_mode:string,csrf_token:string,token_hash:string}|null */
    public static function session(): ?array
    {
        self::user();
        return self::$session;
    }

    public static function requireUser(): array
    {
        $user = self::user();
        if ($user === null) {
            Http::redirect(Session::endedBy() === 'idle' ? '/login?notice=idle' : '/login');
        }
        // Customers always need MFA. An administrator may sign in with a password only when they chose that for their
        // own account (admin_mfa_optout = 1 with mfa_enabled = 0). Incomplete enrollment never qualifies.
        $passwordOnlyAdmin = $user['role'] === 'ADMIN' && (int) $user['admin_mfa_optout'] === 1 && (int) $user['mfa_enabled'] === 0;
        if ((int) $user['mfa_enabled'] !== 1 && !$passwordOnlyAdmin) {
            Http::redirect('/login');
        }
        return $user;
    }

    public static function requireAdmin(): array
    {
        $user = self::requireUser();
        if ($user['role'] !== 'ADMIN') {
            Http::abort(403);
        }
        return $user;
    }

    /** Aborts with 403 unless the submitted token matches the session (or anonymous) CSRF token. */
    public static function requireCsrf(): void
    {
        if (!Csrf::verify(Http::post('_csrf'))) {
            Http::abort(403, 'Your form expired. Go back, refresh the page and try again.');
        }
    }

    /** Test hook: forget any cached identity between requests in one process. */
    public static function reset(): void
    {
        self::$user = null;
        self::$session = null;
        self::$resolved = false;
    }
}
