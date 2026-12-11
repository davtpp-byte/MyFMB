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
 * Real delivery through the Bot API (live mode only). Errors never include the token, the URL or the response
 * body, because all three can contain secrets.
 */
final class HttpTransport implements Transport
{
    public function __construct(private readonly string $token)
    {
    }

    public function send(string $chatId, string $text, array $buttons): void
    {
        $body = json_encode(
            ['chat_id' => $chatId, 'text' => $text, 'reply_markup' => ['inline_keyboard' => $buttons]],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        );
        $context = stream_context_create(['http' => [
            'method' => 'POST',
            'header' => "Content-Type: application/json\r\n",
            'content' => $body,
            'timeout' => 10,
            'ignore_errors' => true,
        ]]);
        $response = @file_get_contents('https://api.telegram.org/bot' . $this->token . '/sendMessage', false, $context);
        $decoded = is_string($response) ? json_decode($response, true) : null;
        if (!is_array($decoded) || ($decoded['ok'] ?? false) !== true) {
            throw new RuntimeException('Telegram delivery failed');
        }
    }
}
