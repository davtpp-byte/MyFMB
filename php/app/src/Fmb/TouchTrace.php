<?php
declare(strict_types=1);

namespace Fmb;

/**
 * CI-only trace of POST /session/touch on the server. Active only when FMB_TOUCH_TRACE_LOG is set (the visual-parity
 * job sets it; production never does). Appends one JSON line per event: 'recv' when the handler starts, 'db' after
 * the session and user lookups, 'done' after the response body is written to the output buffer. 'rid' is the browser's X-Request-Id. Times are Unix milliseconds with
 * microseconds. No user, token, cookie or CSRF value is written.
 */
final class TouchTrace
{
    /** The browser's X-Request-Id for this request, if it is a plain token; otherwise ''. Never a cookie or CSRF value. */
    public static function requestId(): string
    {
        $rid = $_SERVER['HTTP_X_REQUEST_ID'] ?? '';
        return is_string($rid) && preg_match('/^[A-Za-z0-9-]{1,64}$/', $rid) === 1 ? $rid : '';
    }

    /** The page the request came from, as a path only (no query, no host). Used to attribute a touch without an id. */
    public static function refererPath(): string
    {
        $ref = $_SERVER['HTTP_REFERER'] ?? '';
        $path = is_string($ref) && $ref !== '' ? parse_url($ref, PHP_URL_PATH) : null;
        return is_string($path) ? substr($path, 0, 200) : '';
    }

    public static function event(string $event, array $extra = []): void
    {
        $log = getenv('FMB_TOUCH_TRACE_LOG');
        if (!is_string($log) || $log === '') {
            return;
        }
        $line = ['ev' => $event, 'ms' => round(microtime(true) * 1000, 3), 'pid' => getmypid()] + $extra;
        file_put_contents($log, json_encode($line) . "\n", FILE_APPEND | LOCK_EX);
    }
}
