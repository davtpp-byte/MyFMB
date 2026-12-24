<?php
declare(strict_types=1);

namespace Fmb\Controllers;

use DateTimeImmutable;
use DateTimeZone;
use Fmb\Db;
use Fmb\Guard;
use Fmb\Http;
use Fmb\Logger;
use Fmb\Telegram\Config;
use Fmb\Telegram\Outbox;
use Fmb\Telegram\Webhook;
use Fmb\View;

/**
 * Telegram endpoints:
 * - POST /telegram/webhook: live mode, protected by the exact secret header.
 * - GET /admin/telegram: administrator outbox and configuration status.
 * - GET|POST /dev/telegram: development/test simulator in mock mode only.
 */
final class TelegramController
{
    public static function webhook(): void
    {
        if (Config::mode() !== 'live') {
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

        // Notifications-only policy: acknowledge updates without executing any Telegram action.
        $result = ['ok' => true];

        http_response_code(200);
        header('Content-Type: application/json; charset=utf-8');

        // Telegram requires the reply's method and parameters at the top level.
        echo json_encode(
            $result['reply'] ?? $result,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        );
    }

    /** Administrator screen: mode, problem codes, and latest outbox rows. */
    public static function outbox(): void
    {
        $admin = Guard::requireAdmin();

        http_response_code(200);
        header('Content-Type: text/html; charset=utf-8');

        echo View::page('Telegram outbox — FMB', 'admin/telegram', [
            'mode' => Config::mode(),
            'requested' => Config::requestedMode(),
            'environment' => Config::environment(),
            'problems' => Config::problems(),
            'rows' => Outbox::recent(100),
        ], [
            'user' => $admin,
            'mode' => 'NORMAL',
            'admin' => true,
        ]);
    }

    /** Simulator page, available only in mock mode. */
    public static function simulator(): void
    {
        $admin = Guard::requireAdmin();
        self::requireSimulator();

        $message = null;
        $notFound = false;
        $item = Http::query('item');

        if ($item !== null && preg_match('/^[a-f0-9]{40}$/', $item) === 1) {
            $row = Db::one(
                'SELECT id, kind, target, text FROM admin_notifications WHERE id = ?',
                [$item]
            );

            if ($row !== null) {
                $message = Outbox::message(
                    (string) $row['kind'],
                    (string) $row['target'],
                    (string) $row['text'],
                    self::now()
                );
            } else {
                $notFound = true;
            }
        } elseif ($item !== null) {
            $notFound = true;
        }

        $reply = $notFound
            ? [
                'text' => 'No notification matches that link. Run the worker, then open the item again.',
                'reply_markup' => ['inline_keyboard' => []],
            ]
            : null;

        self::render($admin, $message, $reply);
    }

    /** Simulated button press, using the same webhook handling path. */
    public static function press(): void
    {
        $admin = Guard::requireAdmin();
        Guard::requireCsrf();
        self::requireSimulator();

        $data = (string) Http::post('callback');

        if (preg_match('/^[A-Za-z0-9_-]{43}$/', $data) !== 1) {
            Http::abort(400);
        }

        $update = [
            'update_id' => random_int(1, 2_000_000_000),
            'callback_query' => [
                'id' => 'simulated',
                'from' => [
                    'id' => Config::adminUserId(),
                ],
                'message' => [
                    'chat' => [
                        'id' => Config::adminChatId(),
                        'type' => 'private',
                    ],
                ],
                'data' => $data,
            ],
        ];

        $result = Webhook::handle($update, self::now());

        self::render(
            $admin,
            null,
            $result['reply'] ?? [
                'text' => 'No reply.',
                'reply_markup' => ['inline_keyboard' => []],
            ]
        );
    }

    /**
     * @param array<string,mixed>|null $message
     * @param array<string,mixed>|null $reply
     */
    private static function render(
        array $admin,
        ?array $message,
        ?array $reply
    ): void {
        http_response_code(200);
        header('Content-Type: text/html; charset=utf-8');

        echo View::page('Telegram simulator — FMB', 'dev/telegram', [
            'rows' => Outbox::recent(20),
            'message' => $message,
            'reply' => $reply,
        ], [
            'user' => $admin,
            'mode' => 'NORMAL',
            'admin' => true,
        ]);
    }

    private static function requireSimulator(): void
    {
        // Production cannot enable the simulator through a request parameter.
        if (
            Config::mode() !== 'mock'
            || !is_file(dirname(__DIR__, 3) . '/views/dev/telegram.php')
        ) {
            Http::abort(404);
        }
    }

    private static function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }
}