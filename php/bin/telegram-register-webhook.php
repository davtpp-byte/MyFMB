<?php
declare(strict_types=1);

/*
 * Telegram webhook registration. A one-time, manual CLI helper. Never run during installation, migration or setup.
 *
 *   php bin/telegram-register-webhook.php --confirm                 keeps queued updates (default)
 *   php bin/telegram-register-webhook.php --confirm --drop-pending  discards queued updates (only if you decide to)
 *
 * It refuses HTTP execution. It accepts no values on the command line: the bot token, webhook secret and origin are read
 * from private configuration (config/.env). The endpoint is derived from APP_BASE_URL + FMB_BASE_PATH + /telegram/webhook.
 * Output is a sanitized status report. It never shows the token, the secret, a token-bearing URL or a response body.
 * Exit status: 0 only when getWebhookInfo confirms the expected URL; 1 for any refusal or failure; 2 for bad arguments.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require __DIR__ . '/../app/bootstrap.php';

use Fmb\Env;
use Fmb\Telegram\CurlBotApi;
use Fmb\Telegram\WebhookRegistration;

$args = array_slice($argv, 1);
foreach ($args as $arg) {
    if (!in_array($arg, ['--confirm', '--drop-pending'], true)) {
        fwrite(STDERR, "refused: unknown argument. Values are never accepted on the command line; configure them in config/.env\n");
        exit(2);
    }
}
if (!in_array('--confirm', $args, true)) {
    fwrite(STDERR, "refused: pass --confirm to register. Nothing was contacted.\n");
    exit(2);
}

$problems = WebhookRegistration::preflight();
if ($problems !== []) {
    echo 'refused: configuration problems: ' . implode(', ', $problems) . "\n";
    exit(1);
}

$token = trim((string) Env::get('TELEGRAM_BOT_TOKEN', ''));
$secret = trim((string) Env::get('TELEGRAM_WEBHOOK_SECRET', ''));
$endpoint = WebhookRegistration::endpoint();
$dropPending = in_array('--drop-pending', $args, true);

$report = WebhookRegistration::run(new CurlBotApi($token), $endpoint, $secret, $dropPending);
echo WebhookRegistration::lines($report);
exit($report['outcome'] === 'verified' ? 0 : 1);
