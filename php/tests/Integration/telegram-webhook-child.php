<?php
declare(strict_types=1);

/**
 * Child process for TelegramWebhookGateTest: runs the real webhook controller once, with the configuration and the
 * X-Telegram-Bot-Api-Secret-Token header the parent passes in. argv[1] is JSON: {"env": {...}, "header": string|null}.
 * The request body is empty (php://input is empty in the CLI), so a request that passes the header gate reaches body
 * parsing and is refused with a 400 page, while a request that fails the gate is refused with a 403 page first.
 */
require __DIR__ . '/../../app/bootstrap.php';

use Fmb\Controllers\TelegramController;

register_shutdown_function(static function (): void {
    echo "\nCHILD-END\n";
});

$spec = json_decode((string) ($argv[1] ?? ''), true, 512, JSON_THROW_ON_ERROR);
foreach ((array) ($spec['env'] ?? []) as $key => $value) {
    putenv($key . '=' . $value);
}
if (isset($spec['header']) && is_string($spec['header'])) {
    $_SERVER['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN'] = $spec['header'];
}
TelegramController::webhook();
