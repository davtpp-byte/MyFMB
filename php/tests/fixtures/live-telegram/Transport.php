<?php
declare(strict_types=1);

namespace Fmb\Telegram;

use RuntimeException;

/** Delivers one message to the administrator's chat. Throws RuntimeException on failure. */
interface Transport
{
    /** @param list<list<array<string,string>>> $buttons inline keyboard rows */
    public function send(string $chatId, string $text, array $buttons): void;
}

/**
 * Live delivery through the existing HTTPS cURL Bot API client.
 * Does not depend on allow_url_fopen. TLS verification remains enabled.
 * Tokens, response bodies and transport error messages are never included in exceptions.
 */
final class HttpTransport implements Transport
{
    public function __construct(private readonly string $token)
    {
    }

    public function send(string $chatId, string $text, array $buttons): void
    {
        try {
            $response = (new CurlBotApi($this->token))->call('sendMessage', [
                'chat_id' => $chatId,
                'text' => $text,
                'reply_markup' => json_encode(
                    ['inline_keyboard' => $buttons],
                    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
                ),
            ]);
            if (($response['ok'] ?? false) !== true) {
                throw new RuntimeException('Telegram delivery failed');
            }
        } catch (\Throwable) {
            // No previous exception: even a chained exception must not expose secrets.
            throw new RuntimeException('Telegram delivery failed');
        }
    }
}