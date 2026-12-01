<?php
declare(strict_types=1);

namespace Fmb\Telegram;

use Fmb\Env;

/**
 * Telegram settings. Delivery is OFF unless TELEGRAM_MODE is set.
 *
 *   off   (default) nothing is sent; notifications wait in the outbox
 *   mock  SIMULATED: notifications are recorded as MOCK_SENT and nothing leaves the server
 *   live  real delivery to api.telegram.org; needs a bot token, a 32+ character webhook secret and an https APP_BASE_URL
 *
 * Only the configured private chat of the configured administrator is ever trusted.
 */
final class Config
{
    public static function mode(): string
    {
        $mode = strtolower(trim((string) Env::get('TELEGRAM_MODE', 'off')));
        return in_array($mode, ['off', 'mock', 'live'], true) ? $mode : 'off';
    }

    public static function ready(): bool
    {
        $mode = self::mode();
        if ($mode === 'off' || self::adminUserId() === '' || self::adminChatId() === '' || self::adminDbUserId() <= 0) {
            return false;
        }
        if ($mode === 'live') {
            $secret = (string) Env::get('TELEGRAM_WEBHOOK_SECRET', '');
            return (string) Env::get('TELEGRAM_BOT_TOKEN', '') !== ''
                && strlen($secret) >= 32
                && str_starts_with(strtolower((string) Env::get('APP_BASE_URL', '')), 'https://');
        }
        return true;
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
        $base = rtrim((string) Env::get('APP_BASE_URL', 'http://localhost'), '/');
        return $base . '/admin?view=' . rawurlencode($view);
    }

    public static function webhookSecretValid(?string $header): bool
    {
        $expected = (string) Env::get('TELEGRAM_WEBHOOK_SECRET', '');
        if (strlen($expected) < 32 || $header === null || $header === '') {
            return false;
        }
        return hash_equals($expected, $header);
    }

    /** True only for the configured administrator, in their configured private chat. */
    public static function senderAuthorized(string $fromId, string $chatId, string $chatType): bool
    {
        return self::mode() !== 'off'
            && $chatType === 'private'
            && self::adminUserId() !== ''
            && hash_equals(self::adminUserId(), $fromId)
            && hash_equals(self::adminChatId(), $chatId);
    }
}
