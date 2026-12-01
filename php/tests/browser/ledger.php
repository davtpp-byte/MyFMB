<?php
declare(strict_types=1);

/*
 * CI-only helper for the browser flows: prints ledger state as JSON so the browser checks can compare real balances.
 * Never deployed (this folder is not part of the release). Refuses unless FMB_E2E_SEED=1 and the database is a CI database.
 *
 *   php ledger.php pending <email> <cents>      -> {"reference":..., "notificationId":...} for one pending mobile deposit
 *   php ledger.php state <email> <reference>    -> {"total":cents of all the customer's accounts, "legs":[...]}
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require __DIR__ . '/../../app/bootstrap.php';

use Fmb\Db;
use Fmb\Telegram\Outbox;

if (getenv('FMB_E2E_SEED') !== '1') {
    fwrite(STDERR, "Refusing: set FMB_E2E_SEED=1 (CI fixtures only).\n");
    exit(1);
}
$name = (string) Db::one('SELECT DATABASE() AS n')['n'];
if (!str_ends_with($name, '_ci')) {
    fwrite(STDERR, "Refusing: database '{$name}' is not a CI database.\n");
    exit(1);
}

$command = $argv[1] ?? '';
$email = strtolower(trim((string) ($argv[2] ?? '')));

if ($command === 'pending') {
    $cents = (int) ($argv[3] ?? 0);
    $rows = Db::all(
        "SELECT t.reference FROM transactions t JOIN accounts a ON a.id = t.account_id JOIN users u ON u.id = a.user_id
         WHERE u.email = ? AND t.status = 'PENDING_APPROVAL' AND t.payment_method = 'MOBILE_DEPOSIT'
           AND t.amount = ? AND t.reference IS NOT NULL",
        [$email, $cents]
    );
    $refs = array_values(array_unique(array_column($rows, 'reference')));
    if (count($refs) !== 1) {
        fwrite(STDERR, 'expected exactly one pending deposit reference, found ' . count($refs) . "\n");
        exit(1);
    }
    echo json_encode(['reference' => $refs[0], 'notificationId' => Outbox::id('payment', 'ref:' . $refs[0])]), "\n";
    exit(0);
}

if ($command === 'notification') {
    $id = (string) ($argv[2] ?? '');
    $row = Db::one('SELECT id, kind, status, LEFT(target, 40) AS target FROM admin_notifications WHERE id = ?', [$id]);
    $count = Db::one('SELECT COUNT(*) AS n FROM admin_notifications');
    echo json_encode(['row' => $row ?: null, 'notifications' => (int) ($count['n'] ?? 0)]), "\n";
    exit(0);
}

if ($command === 'state') {
    $reference = (string) ($argv[3] ?? '');
    $total = Db::one(
        'SELECT COALESCE(SUM(a.balance), 0) AS total FROM accounts a JOIN users u ON u.id = a.user_id WHERE u.email = ?',
        [$email]
    );
    $legs = Db::all(
        'SELECT t.amount, t.status, (t.scheduled_for IS NOT NULL) AS scheduled, (t.posted_at IS NOT NULL) AS posted
         FROM transactions t WHERE t.reference = ? ORDER BY t.id',
        [$reference]
    );
    echo json_encode(['total' => (int) $total['total'], 'legs' => array_map(static fn (array $l): array => [
        'amount' => (int) $l['amount'],
        'status' => (string) $l['status'],
        'scheduled' => (int) $l['scheduled'],
        'posted' => (int) $l['posted'],
    ], $legs)]), "\n";
    exit(0);
}

fwrite(STDERR, "usage: ledger.php pending <email> <cents> | state <email> <reference>\n");
exit(2);
