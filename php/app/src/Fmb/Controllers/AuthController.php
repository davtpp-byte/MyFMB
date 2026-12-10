<?php
declare(strict_types=1);

namespace Fmb\Controllers;

use Fmb\Auth;
use Fmb\Db;
use Fmb\Guard;
use Fmb\Http;
use Fmb\Qr;
use Fmb\QrProbe;
use Fmb\TouchTrace;
use Fmb\Session;
use Fmb\Totp;
use Fmb\View;

final class AuthController
{
    public static function loginForm(): void
    {
        if (Guard::user() !== null) {
            Http::redirect('/dashboard');
        }
        // The original sends idle sign-outs to /login?notice=idle; an idle-ended session shows the same notice.
        $notice = (Http::query('notice') === 'idle' || Session::endedBy() === 'idle') ? 'idle' : null;
        self::send('auth/login', 'Sign In to Online Banking — FMB', ['notice' => $notice], 200);
    }

    public static function login(): void
    {
        Guard::requireCsrf();
        $identifier = (string) Http::post('identifier');
        $password = (string) ($_POST['password'] ?? '');
        $result = Auth::attemptPassword($identifier, $password, Http::clientKey());
        match ($result['status']) {
            'mfa_setup' => Http::redirect('/mfa/setup'),
            'mfa_verify' => Http::redirect('/mfa/verify'),
            'rate_limited' => self::send('auth/login', 'Sign In to Online Banking — FMB', ['error' => $result['message'], 'identifier' => $identifier], 429),
            default => self::send('auth/login', 'Sign In to Online Banking — FMB', ['error' => $result['message'] ?? Auth::GENERIC_FAILURE, 'identifier' => $identifier], 200),
        };
    }

    public static function mfaSetupForm(): void
    {
        $challenge = Auth::currentChallenge();
        if ($challenge === null || $challenge['stage'] !== 'setup') {
            Http::redirect('/login');
        }
        $pending = Auth::pendingSecret($challenge['user_id']);
        $secret = $pending ?? Auth::beginSetup($challenge['user_id']);
        $origin = $pending === null ? 'begin' : 'pending';
        $account = self::label($challenge['user_id']);
        $uri = Totp::provisioningUri($account, $secret);
        $qrDataUrl = Qr::dataUri($uri, 'mfa-setup-form', $origin);
        if (QrProbe::captureEnabled()) {
            // CI only, private: the same URI encoded twice more in this request, captured for replay. The served
            // image is the first result above and is not changed by these calls.
            Qr::dataUri($uri, 'mfa-setup-repeat-1', $origin);
            Qr::dataUri($uri, 'mfa-setup-repeat-2', $origin);
        }
        self::send('auth/mfa_setup', 'Set up authenticator — FMB', [
            'secret' => $secret,
            'secretGroups' => trim(chunk_split($secret, 4, ' ')),
            'email' => $account,
            'uri' => $uri,
            'qrDataUrl' => $qrDataUrl,
        ], 200);
    }

    public static function mfaSetup(): void
    {
        Guard::requireCsrf();
        $result = Auth::verifyMfa((string) Http::post('code'), 'setup');
        if ($result['status'] === 'ok') {
            Http::redirect('/dashboard');
        }
        $challenge = Auth::currentChallenge();
        if ($challenge === null) {
            Http::redirect('/login');
        }
        $pending = Auth::pendingSecret($challenge['user_id']);
        $secret = $pending ?? Auth::beginSetup($challenge['user_id']);
        $origin = $pending === null ? 'begin' : 'pending';
        $account = self::label($challenge['user_id']);
        self::send('auth/mfa_setup', 'Set up authenticator — FMB', [
            'error' => $result['message'] ?? 'That code is not valid.',
            'secret' => $secret,
            'secretGroups' => trim(chunk_split($secret, 4, ' ')),
            'email' => $account,
            'uri' => Totp::provisioningUri($account, $secret),
            'qrDataUrl' => Qr::dataUri(Totp::provisioningUri($account, $secret), 'mfa-setup-post', $origin),
        ], $result['status'] === 'locked' || $result['status'] === 'rate_limited' ? 429 : 200);
    }

    public static function mfaVerifyForm(): void
    {
        $challenge = Auth::currentChallenge();
        if ($challenge === null || $challenge['stage'] !== 'verify') {
            Http::redirect('/login');
        }
        self::send('auth/mfa_verify', 'Choose verification method — FMB', ['contact' => self::contactHints($challenge['user_id'])], 200);
    }

    public static function mfaVerify(): void
    {
        Guard::requireCsrf();
        $result = Auth::verifyMfa((string) Http::post('code'), 'verify');
        if ($result['status'] === 'ok') {
            Http::redirect('/dashboard');
        }
        if ($result['status'] === 'expired') {
            Http::redirect('/login');
        }
        $challenge = Auth::currentChallenge();
        $contact = self::contactHints($challenge['user_id'] ?? 0);
        self::send('auth/mfa_verify', 'Choose verification method — FMB', ['error' => $result['message'] ?? 'That code is not valid.', 'contact' => $contact], $result['status'] === 'locked' || $result['status'] === 'rate_limited' ? 429 : 200);
    }

    /**
     * Original touchSessionAction: a signed-in member's activity refreshes the session. The request itself
     * refreshes last_activity_at (Session::current). A stale session or a bad token answers ok:false.
     */
    public static function sessionTouch(): void
    {
        $rid = TouchTrace::requestId();
        TouchTrace::event('recv', ['rid' => $rid, 'ref' => TouchTrace::refererPath(), 'ua' => self::uaFamily()]);
        $user = Guard::user();
        TouchTrace::event('db', ['rid' => $rid]);
        $csrfOk = \Fmb\Csrf::verify(Http::post('_csrf'));
        $status = $user !== null && $csrfOk ? 200 : 401;
        if ($rid !== '') {
            // Echoed so the browser can check that the response it read is the one for the request it sent.
            header('X-Request-Id: ' . $rid);
        }
        self::json($status, ['ok' => $user !== null && $csrfOk]);
        TouchTrace::event('done', ['rid' => $rid, 'status' => $status]);
    }

    /** Browser family only (no version, no string that could identify a user). */
    private static function uaFamily(): string
    {
        $ua = (string) ($_SERVER['HTTP_USER_AGENT'] ?? '');
        foreach (['HeadlessChrome', 'Chrome', 'Firefox', 'Safari'] as $family) {
            if (str_contains($ua, $family)) {
                return $family;
            }
        }
        return $ua === '' ? '' : 'other';
    }

    /** Original expireIdleSessionAction: clears the session when the in-page watchdog fires. */
    public static function sessionExpire(): void
    {
        Session::destroy();
        Guard::reset();
        self::json(200, ['ok' => true]);
    }

    private static function json(int $status, array $body): void
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode($body, JSON_THROW_ON_ERROR);
    }

    public static function logout(): void
    {
        Guard::requireCsrf();
        Session::destroy();
        Guard::reset();
        Http::redirect('/login');
    }

    /** The account's sign-in email, used as the authenticator label (never shown elsewhere). */
    private static function label(int $userId): string
    {
        $row = \Fmb\Db::one('SELECT email FROM users WHERE id = ?', [$userId]);
        return (string) ($row['email'] ?? 'account');
    }

    /** @param array<string,mixed> $data */
    public static function signupForm(): void
    {
        if (Guard::user() !== null) {
            Http::redirect('/dashboard');
        }
        self::send('auth/signup', 'Online Enrollment — FMB', [], 200);
    }

    /** @return array{phoneLastFour: ?string, emailMasked: ?string} */
    private static function contactHints(int $userId): array
    {
        $row = Db::one('SELECT email, phone FROM users WHERE id = ?', [$userId]);
        return \Fmb\MfaContact::hints($row['email'] ?? null, $row['phone'] ?? null);
    }

    private static function send(string $template, string $title, array $data, int $status): void
    {
        http_response_code($status);
        header('Content-Type: text/html; charset=utf-8');
        echo View::page($title, $template, $data, ['user' => null, 'mode' => 'NORMAL', 'admin' => false]);
    }
}
