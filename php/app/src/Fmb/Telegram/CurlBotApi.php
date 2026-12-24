<?php
declare(strict_types=1);

namespace Fmb\Telegram;

use RuntimeException;

/**
 * HTTPS Bot API client. Certificate and host verification are on; only HTTPS is allowed; redirects are not followed.
 * Parameters travel in the request body. The token is only in the request path, and no error text from cURL is kept.
 */
final class CurlBotApi implements BotApi
{
    public function __construct(private readonly string $token)
    {
    }

    public function call(string $method, array $params): array
    {
        if (!function_exists('curl_init')) {
            throw new RuntimeException('curl-unavailable');
        }
        $ch = curl_init('https://api.telegram.org/bot' . $this->token . '/' . $method);
        if ($ch === false) {
            throw new RuntimeException('curl-unavailable');
        }
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query($params),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 20,
        ]);
        $body = curl_exec($ch);
        $errno = curl_errno($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        if ($body === false) {
            throw new RuntimeException('network-error curl-errno=' . $errno);
        }
        $decoded = json_decode((string) $body, true);
        if (!is_array($decoded)) {
            throw new RuntimeException('invalid-response http-status=' . $status);
        }
        return [
            'http_status' => $status,
            'ok' => ($decoded['ok'] ?? false) === true,
            'result' => $decoded['result'] ?? null,
        ];
    }
}
