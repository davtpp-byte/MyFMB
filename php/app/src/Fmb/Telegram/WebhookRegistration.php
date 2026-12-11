<?php
declare(strict_types=1);

namespace Fmb\Telegram;

use Fmb\Env;
use Fmb\Http;
use RuntimeException;

/**
 * Registers the Telegram webhook (used only by bin/telegram-register-webhook.php, run by hand).
 *
 * - The endpoint is derived from configuration: APP_BASE_URL (origin only) + FMB_BASE_PATH + /telegram/webhook.
 * - The bot token and webhook secret are read from private configuration only. They are never returned in a report,
 *   never placed in an error message and never printed.
 * - Queued updates are preserved unless the caller explicitly asks to drop them.
 * - Verification is getWebhookInfo: the registration counts as verified only when Telegram reports the expected URL.
 * - Reports contain fixed status words and counts only. Telegram's error text and response bodies are never copied.
 */
final class WebhookRegistration
{
    public const PATH = '/telegram/webhook';
    public const ALLOWED_UPDATES = ['callback_query'];

    /** Configuration problems as short codes. Values are never included. @return list<string> */
    public static function preflight(): array
    {
        $problems = [];
        if (trim((string) Env::get('TELEGRAM_BOT_TOKEN', '')) === '') {
            $problems[] = 'bot-token-missing';
        }
        if (strlen(trim((string) Env::get('TELEGRAM_WEBHOOK_SECRET', ''))) < 32) {
            $problems[] = 'webhook-secret-too-short';
        }
        try {
            self::endpoint();
        } catch (RuntimeException $e) {
            $problems[] = $e->getMessage();
        }
        return $problems;
    }

    /**
     * The public webhook URL, from configuration. HTTPS origin only; the folder comes from FMB_BASE_PATH.
     *
     * @throws RuntimeException with the code 'origin-invalid' or 'base-path-invalid'
     */
    public static function endpoint(): string
    {
        $origin = rtrim(trim((string) Env::get('APP_BASE_URL', '')), '/');
        if (preg_match('#^https://[a-z0-9-]+(?:\.[a-z0-9-]+)*(?::[0-9]{1,5})?$#', $origin) !== 1) {
            throw new RuntimeException('origin-invalid');
        }
        try {
            $base = Http::basePath();
        } catch (RuntimeException) {
            throw new RuntimeException('base-path-invalid');
        }
        return $origin . $base . self::PATH;
    }

    /** @return array<string,string> form parameters for setWebhook */
    public static function setWebhookParams(string $endpoint, string $secret, bool $dropPending): array
    {
        return [
            'url' => $endpoint,
            'secret_token' => $secret,
            'allowed_updates' => json_encode(self::ALLOWED_UPDATES, JSON_THROW_ON_ERROR),
            'drop_pending_updates' => $dropPending ? 'true' : 'false',
        ];
    }

    /**
     * A sanitized summary of getWebhookInfo. Telegram's last_error_message is not copied (it is free text);
     * only whether an error exists is reported.
     *
     * @param array<string,mixed> $info
     * @return array<string,mixed>
     */
    public static function summarize(array $info, string $endpoint): array
    {
        $url = $info['url'] ?? '';
        $allowed = [];
        foreach ((array) ($info['allowed_updates'] ?? []) as $item) {
            if (is_string($item) && preg_match('/^[a-z_]{1,32}$/', $item) === 1) {
                $allowed[] = $item;
            }
        }
        return [
            'url_matches' => is_string($url) && hash_equals($endpoint, $url),
            'pending_update_count' => max(-1, (int) ($info['pending_update_count'] ?? -1)),
            'custom_certificate' => !empty($info['has_custom_certificate']) ? 'yes' : 'no',
            'last_error' => isset($info['last_error_date']) ? 'present' : 'none',
            'allowed_updates' => implode(',', $allowed),
        ];
    }

    /**
     * Runs setWebhook, then getWebhookInfo. Never throws. Exceptions are reduced to a fixed category; anything else
     * a transport reports is replaced by 'api-error' so that no token, URL or body can reach the report.
     *
     * @return array<string,mixed>
     */
    public static function run(BotApi $api, string $endpoint, string $secret, bool $dropPending): array
    {
        $report = [
            'endpoint' => $endpoint,
            'queued_updates' => $dropPending ? 'dropped-by-request' : 'preserved',
        ];
        try {
            $set = $api->call('setWebhook', self::setWebhookParams($endpoint, $secret, $dropPending));
            $report['set_webhook'] = $set['ok'] ? 'accepted' : 'rejected';
            $report['set_webhook_http_status'] = $set['http_status'];
            if (!$set['ok']) {
                $report['outcome'] = 'failed';
                return $report;
            }
            $info = $api->call('getWebhookInfo', []);
            $report['get_webhook_info_http_status'] = $info['http_status'];
            $summary = is_array($info['result']) ? self::summarize($info['result'], $endpoint) : ['url_matches' => false];
            $report = array_merge($report, $summary);
            $report['outcome'] = ($info['ok'] && ($summary['url_matches'] ?? false) === true) ? 'verified' : 'unverified';
        } catch (RuntimeException $e) {
            $message = $e->getMessage();
            // Only the fixed categories produced by this code are shown; anything else is replaced.
            $report['outcome'] = 'error';
            $report['error'] = preg_match('/^[a-z-]{3,40}( [a-z-]{3,20}=[0-9]{1,5})?$/', $message) === 1 ? $message : 'api-error';
        }
        return $report;
    }

    /** @param array<string,mixed> $report */
    public static function lines(array $report): string
    {
        $out = '';
        foreach ($report as $key => $value) {
            $out .= $key . '=' . (is_bool($value) ? ($value ? 'yes' : 'no') : (string) $value) . "\n";
        }
        return $out;
    }
}
