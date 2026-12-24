<?php
declare(strict_types=1);

/**
 * Child process for AdminEnrollmentConcurrencyTest: runs one enrollment step on its own database connection, so two
 * such processes really race for the account row lock. argv[1] is JSON:
 *   {"action": "start"|"verify", "admin": int, "password": string, "code": string, "barrier": string}
 * When "barrier" names a file, the child waits (up to 10 seconds) for that file before it starts, so two children are
 * released together. Prints RESULT:<status> and CHILD-END.
 */
require __DIR__ . '/../../app/bootstrap.php';

use Fmb\AdminAccountMfa;
use Fmb\Db;

register_shutdown_function(static function (): void {
    echo "\nCHILD-END\n";
});

$spec = json_decode((string) ($argv[1] ?? ''), true, 512, JSON_THROW_ON_ERROR);
Db::setConnection(Db::open((string) getenv('FMB_TEST_DSN'), (string) getenv('FMB_TEST_USER'), (string) getenv('FMB_TEST_PASSWORD')));

$barrier = (string) ($spec['barrier'] ?? '');
if ($barrier !== '') {
    $deadline = microtime(true) + 10;
    while (!is_file($barrier) && microtime(true) < $deadline) {
        usleep(5000);
    }
}

$admin = (int) $spec['admin'];
$result = $spec['action'] === 'start'
    ? AdminAccountMfa::enableStart($admin, (string) $spec['password'])
    : AdminAccountMfa::enableVerify($admin, (string) $spec['code']);
echo "\nRESULT:" . $result . "\n";
