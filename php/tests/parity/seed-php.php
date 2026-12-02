<?php
declare(strict_types=1);

/*
 * CI-only: loads php/tests/parity/fixture.json into the PHP app's database so both apps show the
 * same customer. Run from the CI checkout with FMB_ENV_FILE pointing at the CI configuration:
 *
 *   php php/tests/parity/seed-php.php php/tests/parity/fixture.json
 *
 * Refuses to run unless the connected database is the disposable CI database fmb_parity_ci.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require __DIR__ . '/../../app/bootstrap.php';

use Fmb\Db;

$fixture = json_decode((string) file_get_contents($argv[1] ?? ''), true, 512, JSON_THROW_ON_ERROR);
$pdo = Db::connect();
$name = Db::one('SELECT DATABASE() AS n')['n'] ?? '';
if ($name !== 'fmb_parity_ci') {
    fwrite(STDERR, "Refusing to seed: database is not the disposable CI parity database.\n");
    exit(2);
}

$utc = new DateTimeZone('UTC');
// One anchor for both apps: the workflow sets FIXTURE_ANCHOR once, so both show the same times.
$anchorEnv = getenv('FIXTURE_ANCHOR');
$anchorTime = $anchorEnv !== false && $anchorEnv !== '' ? $anchorEnv : 'now';
if (strtotime($anchorTime) === false) { fwrite(STDERR, "FIXTURE_ANCHOR is not a valid time\n"); exit(2); }
$at = static fn (int $minutesAgo): string => (new DateTimeImmutable($anchorTime, $utc))
    ->modify('-' . $minutesAgo . ' minutes')->format('Y-m-d H:i:s');

Db::transaction(static function () use ($fixture, $at, $utc, $anchorTime): void {
    $userIds = [];
    foreach ($fixture['users'] as $c) {
        Db::run('DELETE FROM users WHERE email = ?', [$c['email']]);
        Db::run(
            'INSERT INTO users (email, username, username_normalized, password_hash, first_name, last_name, role, enrollment_status, mfa_enabled, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, 0, ?)',
            [
                $c['email'],
                $c['username'],
                $c['username'] !== null ? strtolower($c['username']) : null,
                password_hash($c['password'], PASSWORD_BCRYPT, ['cost' => 10]),
                $c['firstName'],
                $c['lastName'],
                $c['role'],
                $c['enrollmentStatus'],
                $at(60 * 24 * 60),
            ]
        );
        $userIds[$c['key']] = (int) Db::pdo()->lastInsertId();
    }
    $userId = $userIds['customer'];

    $accountIds = [];
    foreach ($fixture['accounts'] as $a) {
        Db::run(
            'INSERT INTO accounts (user_id, type, name, account_number, routing_number, balance, status, apy_bps, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$userId, $a['type'], $a['name'], $a['accountNumber'], $a['routingNumber'], $a['balance'], $a['status'], $a['apyBps'], $at(60 * 24 * 60)]
        );
        $accountIds[$a['key']] = (int) Db::pdo()->lastInsertId();
    }

    foreach ($fixture['cards'] as $card) {
        Db::run(
            'INSERT INTO cards (account_id, last4, brand, kind, status, daily_limit, spent_today, credit_limit, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$accountIds[$card['account']], $card['last4'], $card['brand'], $card['kind'], $card['status'], $card['dailyLimit'], $card['spentToday'], $card['creditLimit'], $at(60 * 24 * 60)]
        );
    }

    foreach ($fixture['transactions'] as $t) {
        $createdAt = $at((int) $t['minutesAgo']);
        $scheduled = isset($t['scheduledDaysAhead'])
            ? (new DateTimeImmutable($anchorTime, $utc))->modify('+' . (int) $t['scheduledDaysAhead'] . ' days')->format('Y-m-d H:i:s')
            : null;
        Db::run(
            'INSERT INTO transactions (account_id, amount, type, category, description, counterparty, payment_method, status, reference, scheduled_for, posted_at, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [
                $accountIds[$t['account']],
                $t['amount'],
                $t['type'],
                $t['category'],
                $t['description'],
                $t['counterparty'],
                $t['paymentMethod'],
                $t['status'],
                $t['reference'] ?? null,
                $scheduled,
                $t['status'] === 'COMPLETED' ? $createdAt : null,
                $createdAt,
            ]
        );
    }
});

echo 'seeded php: ' . count($fixture['users']) . ' users, ' . count($fixture['accounts']) . ' accounts, ' . count($fixture['transactions']) . " transactions\n";
