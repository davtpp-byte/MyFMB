<?php
declare(strict_types=1);

namespace Fmb\Controllers;

use DateTimeImmutable;
use DateTimeZone;
use Fmb\Http;
use Fmb\Guard;
use Fmb\Logger;
use Fmb\Telegram\Config;
use Fmb\Telegram\Outbox;
use Fmb\Telegram\Webhook;
use Fmb\View;

/**
 * Telegram webhook (POST /telegram/webhook, no session, no CSRF: authenticated by the secret token header)
 * and the administrator's outbox screen.
 */
final class TelegramController
{
    public static function webhook(): void
    {
        if (Config::mode() === 'off') {
            Http::abort(404);
        }
        $header = $_SERVER['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN'] ?? null;
        if (!Config::webhookSecretValid(is_string($header) ? $header : null)) {
            Logger::error('telegram webhook rejected: bad secret');
            Http::abort(403);
        }
        $raw = (string) file_get_contents('php://input', false, null, 0, 65536);
        $update = json_decode($raw, true);
        if (!is_array($update)) {
            Http::abort(400);
        }
        $result = Webhook::handle($update, new DateTimeImmutable('now', new DateTimeZone('UTC')));
        http_response_code(200);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** Administrator screen: delivery mode and the latest outbox rows. Simulated rows are labelled as such. */
    public static function outbox(): void
    {
        $admin = Guard::requireAdmin();
        http_response_code(200);
        header('Content-Type: text/html; charset=utf-8');
        echo View::page('Telegram outbox — FMB', 'admin/telegram', [
            'user' => $admin,
            'mode' => Config::mode(),
            'ready' => Config::ready(),
            'rows' => Outbox::recent(100),
        ], ['user' => $admin, 'mode' => 'NORMAL', 'admin' => true]);
    }
}
