<?php
declare(strict_types=1);

namespace Fmb;

/** Response and request helpers: security headers, redirects, escaping and safe input reads. */
final class Http
{
    public static function securityHeaders(): void
    {
        header('X-Content-Type-Options: nosniff');
        header('X-Frame-Options: DENY');
        header('Referrer-Policy: strict-origin-when-cross-origin');
        header("Content-Security-Policy: default-src 'self'; img-src 'self' data: blob:; style-src 'self'; script-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'self'");
        header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
        header('Cache-Control: no-store, private');
        if (Env::bool('FMB_COOKIE_SECURE', true)) {
            header('Strict-Transport-Security: max-age=31536000');
        }
    }

    public static function redirect(string $path, int $status = 303): never
    {
        header('Location: ' . self::url(self::safePath($path)), true, $status);
        exit;
    }

    /**
     * The folder the application is served from, for example '/fmb.com' when the site is at
     * https://example.com/fmb.com/. Empty when the application is at the domain root.
     * Fails closed: an invalid value is an error, never a silent fallback to the root.
     */
    public static function basePath(): string
    {
        $raw = trim((string) Env::get('FMB_BASE_PATH', ''));
        if ($raw === '' || $raw === '/') {
            return '';
        }
        if (!preg_match('#^/[A-Za-z0-9._-]+(?:/[A-Za-z0-9._-]+)*$#', $raw) || str_contains($raw, '..')) {
            throw new \RuntimeException('FMB_BASE_PATH must look like /folder or /folder/sub, with no trailing slash.');
        }
        return $raw;
    }

    /** Builds a site URL path from an application path such as '/login' (base path added). */
    public static function url(string $path): string
    {
        if ($path === '' || $path[0] !== '/') {
            throw new \InvalidArgumentException('application paths start with /');
        }
        return self::basePath() . $path;
    }

    /** Session cookies are scoped to the application folder, so sibling sites on the domain never receive them. */
    public static function cookiePath(): string
    {
        $base = self::basePath();
        return $base === '' ? '/' : $base . '/';
    }

    public static function abort(int $status, string $message = ''): never
    {
        http_response_code($status);
        header('Content-Type: text/html; charset=utf-8');
        $title = match ($status) { 403 => 'Access denied', 404, 405 => 'Page not found', default => 'Something went wrong' };
        try {
            echo View::page($title, 'errors/' . match ($status) { 403 => '403', 404, 405 => '404', default => '500' }, ['message' => $message]);
        } catch (\Throwable) {
            echo 'Error.'; // Never show a partial page or a stack trace.
        }
        exit;
    }

    /** Only same-site relative paths are allowed as redirect targets. */
    public static function safePath(string $path): string
    {
        // Same-site paths only: one leading slash (not '//host', which browsers read as another site),
        // a query, and at most one fragment. Anything else falls back to the root.
        return preg_match('#^/(?!/)[A-Za-z0-9/_\-.?=&%]*(?:\#[A-Za-z0-9_\-]*)?$#', $path) ? $path : '/';
    }

    public static function post(string $key): ?string
    {
        $v = $_POST[$key] ?? null;
        return is_string($v) ? trim($v) : null;
    }

    public static function query(string $key): ?string
    {
        $v = $_GET[$key] ?? null;
        return is_string($v) ? trim($v) : null;
    }

    public static function requirePost(): void
    {
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            self::abort(405);
        }
    }

    public static function clientKey(): string
    {
        // REMOTE_ADDR only. Behind a proxy, configure the host to set it; X-Forwarded-For is not trusted.
        return (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown');
    }
}
