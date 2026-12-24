<?php
declare(strict_types=1);

namespace Fmb\Telegram;

use DateTimeImmutable;
use Fmb\Db;
use PDOException;
use RuntimeException;

/**
 * Handles one Telegram update (port of src/app/api/telegram/webhook/route.ts).
 *
 * - The HTTP layer checks the secret token header first (TelegramController).
 * - Each update id is recorded once in processor_events, so a redelivered update does nothing.
 * - Only button presses from the configured administrator, in their private chat, are acted on. Anything else is
 *   ignored without a reply, so strangers learn nothing.
 * - The reply is returned as the webhook response body (Telegram's "method" reply), so no outbound call is needed.
 *
 * @return array<string,mixed> the JSON body to return with HTTP 200
 */
final class Webhook
{
    public static function handle(array $update, DateTimeImmutable $now): array
    {
        if (!isset($update['update_id']) || !is_int($update['update_id'])) {
            return ['ok' => false, 'error' => 'invalid'];
        }
        try {
            Db::run("INSERT INTO processor_events (id, provider, type) VALUES (?, 'telegram', 'update')", ['telegram:' . $update['update_id']]);
        } catch (PDOException $e) {
            if ((string) $e->getCode() === '23000') {
                return ['ok' => true, 'duplicate' => true];
            }
            throw $e;
        }

        $query = $update['callback_query'] ?? null;
        if (!is_array($query)) {
            return ['ok' => true, 'ignored' => true];
        }
        $chat = is_array($query['message']['chat'] ?? null) ? $query['message']['chat'] : [];
        $fromId = (string) ($query['from']['id'] ?? '');
        $chatId = (string) ($chat['id'] ?? '');
        $chatType = (string) ($chat['type'] ?? '');
        if (!Config::senderAuthorized($fromId, $chatId, $chatType)) {
            return ['ok' => true, 'ignored' => true];
        }
        $data = (string) ($query['data'] ?? '');
        if (!preg_match('/^[A-Za-z0-9_-]{43}$/', $data)) {
            return ['ok' => true, 'ignored' => true];
        }
        try {
            $message = Callbacks::handle($data, $now);
        } catch (RuntimeException) {
            $message = ['text' => 'Administrator access is no longer active. No change was made.', 'buttons' => []];
        }
        return [
            'ok' => true,
            'reply' => [
                'method' => 'sendMessage',
                'chat_id' => $chatId,
                'text' => $message['text'],
                'reply_markup' => ['inline_keyboard' => $message['buttons']],
            ],
        ];
    }
}
