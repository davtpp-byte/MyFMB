<?php
declare(strict_types=1);

/**
 * Child process for the two-process tests (AccountHoldsConcurrencyTest, PostingRaceTest): runs one action on its own
 * database connection, so that it can block on a row lock the parent holds. argv[1] is JSON with "op" and the
 * arguments of that action:
 *   place    {admin, customer, account, text, password}
 *   release  {admin, customer, account, text, password, overdueSet, overdueAck}
 *   approve  {admin, key}                       Payments::approve, NORMAL mode (posts immediately when allowed)
 *   delete   {admin, customer, account, ids}    AdminOps::deleteActivities
 * Prints RESULT:<code> and CHILD-END. A refusal thrown as PaymentException is printed by its code name.
 */
require __DIR__ . '/../../app/bootstrap.php';

use Fmb\AccountHolds;
use Fmb\AdminOps;
use Fmb\Db;
use Fmb\PaymentException;
use Fmb\Payments;

register_shutdown_function(static function (): void {
    echo "\nCHILD-END\n";
});

$spec = json_decode((string) ($argv[1] ?? ''), true, 512, JSON_THROW_ON_ERROR);
Db::setConnection(Db::open((string) getenv('FMB_TEST_DSN'), (string) getenv('FMB_TEST_USER'), (string) getenv('FMB_TEST_PASSWORD')));

try {
    $code = match ((string) $spec['op']) {
        'place' => AccountHolds::place((int) $spec['admin'], (int) $spec['customer'], 'single', (int) $spec['account'], (string) $spec['text'], (string) $spec['password'], ''),
        'release' => AccountHolds::release((int) $spec['admin'], (int) $spec['customer'], (int) $spec['account'], (string) $spec['text'], (string) $spec['password'], '', (string) ($spec['overdueSet'] ?? ''), (bool) ($spec['overdueAck'] ?? false)),
        'approve' => (string) Payments::approve((int) $spec['admin'], (string) $spec['key'], '', 'race test', new DateTimeImmutable('now'), 'NORMAL')['status'],
        'delete' => AdminOps::deleteActivities((int) $spec['admin'], (int) $spec['customer'], (int) $spec['account'], array_map('intval', $spec['ids'])),
        default => 'unknown-op',
    };
} catch (PaymentException $e) {
    $code = $e->codeName;
}
echo "\nRESULT:" . $code . "\n";
