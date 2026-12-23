<?php
declare(strict_types=1);

/**
 * Child process for AccountHoldsConcurrencyTest: runs one hold action on its own database connection, so that it can
 * block on a row lock the parent holds. argv[1] is JSON: {"op": "place|release", "admin": int, "customer": int,
 * "account": int, "text": string, "password": string, "overdueSet": string, "overdueAck": bool}.
 * Prints RESULT:<code> and CHILD-END.
 */
require __DIR__ . '/../../app/bootstrap.php';

use Fmb\AccountHolds;
use Fmb\Db;

register_shutdown_function(static function (): void {
    echo "\nCHILD-END\n";
});

$spec = json_decode((string) ($argv[1] ?? ''), true, 512, JSON_THROW_ON_ERROR);
Db::setConnection(Db::open((string) getenv('FMB_TEST_DSN'), (string) getenv('FMB_TEST_USER'), (string) getenv('FMB_TEST_PASSWORD')));

$code = $spec['op'] === 'place'
    ? AccountHolds::place((int) $spec['admin'], (int) $spec['customer'], 'single', (int) $spec['account'], (string) $spec['text'], (string) $spec['password'], '')
    : AccountHolds::release((int) $spec['admin'], (int) $spec['customer'], (int) $spec['account'], (string) $spec['text'], (string) $spec['password'], '', (string) ($spec['overdueSet'] ?? ''), (bool) ($spec['overdueAck'] ?? false));
echo "\nRESULT:" . $code . "\n";
