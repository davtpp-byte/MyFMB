<?php
declare(strict_types=1);

/*
 * CI-only fixtures for the browser flows. Never deployed: this folder is not part of the release.
 * Refuses to run unless FMB_E2E_SEED=1 and the configured database name ends in _ci.
 * Creates four pending customers (all with the same fictional password) and writes their ids to
 * php/tests/browser/out/seed.json for the flows. Prints nothing secret.
 *
 *   FMB_E2E_SEED=1 php php/tests/browser/seed.php
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require __DIR__ . '/../../app/bootstrap.php';

use Fmb\Db;

if (getenv('FMB_E2E_SEED') !== '1') {
    fwrite(STDERR, "Refusing: set FMB_E2E_SEED=1 (CI fixtures only).\n");
    exit(1);
}
$name = (string) Db::one('SELECT DATABASE() AS n')['n'];
if (!str_ends_with($name, '_ci')) {
    fwrite(STDERR, "Refusing: database '{$name}' is not a CI database.\n");
    exit(1);
}

const PASSWORD = 'Customer-password-1';
$people = [
    // Uses the original golden identity so its September 2026 statement can be reconciled against the TypeScript output.
    'include' => ['golden.one@example.test', 'Ivy', 'Include'],
    'none' => ['pending-none@example.test', 'Nina', 'None'],
    'reject' => ['pending-reject@example.test', 'Rita', 'Reject'],
    'nochoice' => ['pending-nochoice@example.test', 'Noel', 'NoChoice'],
];
$ids = [];
foreach ($people as $key => [$email, $first, $last]) {
    Db::run("DELETE FROM users WHERE email = ?", [$email]);
    Db::run("INSERT INTO users (email, password_hash, first_name, last_name, role, enrollment_status, mfa_enabled)
             VALUES (?, ?, ?, ?, 'CUSTOMER', 'PENDING_APPROVAL', 0)", [$email, password_hash(PASSWORD, PASSWORD_DEFAULT), $first, $last]);
    $ids[$key] = (int) Db::pdo()->lastInsertId();
}
$dir = __DIR__ . '/out';
if (!is_dir($dir)) {
    mkdir($dir, 0o750, true);
}
file_put_contents($dir . '/seed.json', json_encode(['ids' => $ids, 'password' => PASSWORD, 'people' => array_values(array_map(static fn ($p) => $p[0], $people))], JSON_PRETTY_PRINT));
echo "seeded " . count($ids) . " pending customers\n";
