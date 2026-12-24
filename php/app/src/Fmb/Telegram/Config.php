<?php
declare(strict_types=1);

namespace Fmb\Telegram;

use Fmb\Env;

/**
 * Telegram settings. Delivery is OFF unless TELEGRAM_MODE is set to something else.
 *
 * Requested mode (TELEGRAM_MODE):
 *   off   (default) nothing is sent; notifications wait in the outbox
 *   mock  SIMULATED: notifications are recorded as MOCK_SENT and nothing leaves the server.
 *         Allowed only when FMB_ENVIRONMENT is development or test. Production rejects it.
 *   live  real delivery to api.telegram.org. Needs every live setting below, validated on the server.
 *
 * Effective mode (what the code acts on):
 *   An unknown value, or a requested mode whose settings are incomplete or not allowed, becomes "invalid".
 *   Invalid means nothing is sent and nothing is recorded as sent. It never falls back to mock.
 *
 * Only the configured private chat of the configured administrator is ever trusted.
 */
final class Config
{
    public const ENVIRONMENTS = ['production', 'development', 'test'];

    /** production unless explicitly set to a development or test environment. Unknown values are production. */
    public static function environment(): string
    {
        $value = strtolower(trim((string) Env::get('FMB_ENVIRONMENT', 'production')));
        return in_array($value, self::ENVIRONMENTS, true) ? $value : 'production';
    }

    public static function isDevelopment(): bool
    {
        return in_array(self::environment(), ['development', 'test'], true);
    }

    /** The setting as written, normalised. Empty means off. Unknown text is "invalid", never coerced. */
    public static function requestedMode(): string
    {
        $raw = strtolower(trim((string) Env::get('TELEGRAM_MODE', '')));
        if ($raw === '') {
            return 'off';
        }
        return in_array($raw, ['off', 'mock', 'live'], true) ? $raw : 'invalid';
    }

    /**
     * Reasons the requested mode cannot be used, as short codes (never values, never secrets).
     *
     * @return list<string>
     */
    public static function problems(): array
    {
        // Shown in every mode, so the owner sees it before enabling delivery. It never sends anything by itself.
        // APP_BASE_URL is the site origin only. The application folder belongs in FMB_BASE_PATH.
        $appPath = parse_url((string) Env::get('APP_BASE_URL', ''), PHP_URL_PATH);
        $folderProblem = is_string($appPath) && $appPath !== '' && $appPath !== '/' ? ['base-url-has-path'] : [];

        $requested = self::requestedMode();
        if ($requested === 'off') {
            return $folderProblem;
        }
        if ($requested === 'invalid') {
            return array_merge(['mode-unknown'], $folderProblem);
        }
        $problems = [];
        if ($requested === 'mock' && !self::isDevelopment()) {
            $problems[] = 'mock-requires-development-environment';
        }
        if (self::adminUserId() === '') {
            $problems[] = 'admin-user-missing';
        }
        if (self::adminChatId() === '') {
            $problems[] = 'admin-chat-missing';
        }
        if (self::adminDbUserId() <= 0) {
            $problems[] = 'admin-db-user-missing';
        }
        if (strlen((string) Env::get('TELEGRAM_WEBHOOK_SECRET', '')) < 32) {
            $problems[] = 'webhook-secret-too-short';
        }
        if ($requested === 'live') {
            if (self::botToken() === '') {
                $problems[] = 'bot-token-missing';
            }
            if (!str_starts_with(strtolower((string) Env::get('APP_BASE_URL', '')), 'https://')) {
                $problems[] = 'base-url-not-https';
            }
            if (!ctype_digit(self::adminUserId()) || !ctype_digit(self::adminChatId())) {
                $problems[] = 'admin-identity-not-numeric';
            }
        }
        return array_merge($problems, $folderProblem);
    }

    /** The effective mode: off, mock, live, or invalid. */
    public static function mode(): string
    {
        $requested = self::requestedMode();
        if ($requested === 'off') {
            return 'off';
        }
        return self::problems() === [] ? $requested : 'invalid';
    }

    /** True only when notifications may be queued for delivery (mock or live, fully configured). */
    public static function ready(): bool
    {
        return in_array(self::mode(), ['mock', 'live'], true);
    }

    public static function adminUserId(): string
    {
        return trim((string) Env::get('TELEGRAM_ADMIN_USER_ID', ''));
    }

    public static function adminChatId(): string
    {
        return trim((string) Env::get('TELEGRAM_ADMIN_CHAT_ID', ''));
    }

    public static function adminDbUserId(): int
    {
        return (int) Env::get('TELEGRAM_ADMIN_DB_USER_ID', '0');
    }

    public static function botToken(): string
    {
        return (string) Env::get('TELEGRAM_BOT_TOKEN', '');
    }

    /** Dashboard links are built only from configuration, never from request headers. */
    public static function dashboardUrl(string $view = 'approvals'): string
    {
        $origin = rtrim((string) Env::get('APP_BASE_URL', 'http://localhost'), '/');
        return $origin . \Fmb\Http::url('/admin') . '?view=' . rawurlencode($view);
    }

    /** The webhook secret header must match exactly, and the configured secret must be at least 32 characters. */
    public static function webhookSecretValid(?string $header): bool
    {
        $expected = (string) Env::get('TELEGRAM_WEBHOOK_SECRET', '');
        if (strlen($expected) < 32 || $header === null || $header === '') {
            return false;
        }
        return hash_equals($expected, $header);
    }

    /** True only for the configured administrator, in their configured private chat, while delivery is mock or live. */
    public static function senderAuthorized(string $fromId, string $chatId, string $chatType): bool
    {
        return self::ready()
            && $chatType === 'private'
            && self::adminUserId() !== ''
            && hash_equals(self::adminUserId(), $fromId)
            && hash_equals(self::adminChatId(), $chatId);
    }
}
