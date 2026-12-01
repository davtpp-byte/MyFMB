<?php
declare(strict_types=1);

namespace Fmb;

/**
 * CSRF protection. Signed-in forms use the session's CSRF token; pre-login forms use the
 * anonymous double-submit cookie. Every state-changing request must present a matching token.
 */
final class Csrf
{
    public static function token(): string
    {
        $session = Session::current();
        return $session !== null ? $session['csrf_token'] : Session::anonCsrf();
    }

    public static function verify(?string $submitted): bool
    {
        if (!is_string($submitted) || $submitted === '') {
            return false;
        }
        $session = Session::current();
        $expected = $session !== null ? $session['csrf_token'] : (string) ($_COOKIE[Session::ANON_CSRF_COOKIE] ?? '');
        return $expected !== '' && hash_equals($expected, $submitted);
    }
}
