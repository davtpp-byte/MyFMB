<?php
declare(strict_types=1);

namespace Fmb\Telegram;

use RuntimeException;

/**
 * Real delivery through the Bot API (live mode only), sent with the cURL client (CurlBotApi).
 *
 * The host disables allow_url_fopen, so this class never opens URLs through PHP's file or stream functions. Certificate
 * and host verification stay on (in CurlBotApi). Errors never include the token, the URL or the response body,
 * because all three can contain secrets.
 *
 * This lives in its own file so the autoloader (class name -> file name) can find it.
 */
final class HttpTransport implements Transport
{
    public function __construct(private readonly string $token)
    {
    }

    public function send(string $chatId, string $text, array $buttons): void
    {
        $params = [
            'chat_id' => $chatId,
            'text' => $text,
            'reply_markup' => json_encode(
                ['inline_keyboard' => $buttons],
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            ),
        ];
        try {
            $response = (new CurlBotApi($this->token))->call('sendMessage', $params);
        } catch (RuntimeException) {
            throw new RuntimeException('Telegram delivery failed');
        }
        if ($response['ok'] !== true) {
            throw new RuntimeException('Telegram delivery failed');
        }
    }
}
