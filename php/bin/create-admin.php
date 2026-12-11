<?php
declare(strict_types=1);

/*
 * One-time creation of the first administrator. Run over SSH, never over HTTP.
 *
 *   php bin/create-admin.php --email=ops@example.com --first=Ada --last=Lovelace
 *
 * The password is read from the terminal with echo disabled (twice), never from arguments,
 * environment variables or shell history. Refuses to run once an administrator exists.
 * The new administrator is approved and must enroll an authenticator app at first sign-in.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require __DIR__ . '/../app/bootstrap.php';

use Fmb\Db;

const MIN_PASSWORD = 12;

function fail(string $message): never
{
    fwrite(STDERR, $message . "\n");
    exit(1);
}

function readSecret(string $prompt): string
{
    fwrite(STDOUT, $prompt);
    $tty = PHP_OS_FAMILY !== 'Windows' && function_exists('shell_exec');
    if ($tty) {
        @shell_exec('stty -echo 2>/dev/null');
    }
    $line = fgets(STDIN);
    if ($tty) {
        @shell_exec('stty echo 2>/dev/null');
        fwrite(STDOUT, "\n");
    }
    return rtrim((string) $line, "\r\n");
}

$opts = getopt('', ['email:', 'first:', 'last:']);
$email = strtolower(trim((string) ($opts['email'] ?? '')));
$first = trim((string) ($opts['first'] ?? ''));
$last = trim((string) ($opts['last'] ?? ''));
if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 190) {
    fail('Provide a valid --email.');
}
if ($first === '' || $last === '' || mb_strlen($first) > 100 || mb_strlen($last) > 100) {
    fail('Provide --first and --last (1–100 characters each).');
}

try {
    $pdo = Db::connect();
    $lock = $pdo->query("SELECT GET_LOCK('fmb_create_admin', 10)")->fetchColumn();
    if ((string) $lock !== '1') {
        fail('Another setup is running. Try again in a moment.');
    }
    $exists = Db::one("SELECT id FROM users WHERE role = 'ADMIN' LIMIT 1");
    if ($exists !== null) {
        $pdo->query("SELECT RELEASE_LOCK('fmb_create_admin')");
        fail('An administrator already exists. This one-time setup will not run again.');
    }
    $password = readSecret('Password (min ' . MIN_PASSWORD . ' characters, typing hidden): ');
    $confirm = readSecret('Repeat password: ');
    if (!hash_equals($password, $confirm)) {
        $pdo->query("SELECT RELEASE_LOCK('fmb_create_admin')");
        fail('Passwords do not match. Nothing was created.');
    }
    if (mb_strlen($password) < MIN_PASSWORD || strlen($password) > 256) {
        $pdo->query("SELECT RELEASE_LOCK('fmb_create_admin')");
        fail('Use a password of ' . MIN_PASSWORD . ' to 256 characters.');
    }
    $algo = defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_BCRYPT;
    $hash = password_hash($password, $algo);
    Db::run(
        "INSERT INTO users (email, password_hash, first_name, last_name, role, enrollment_status, enrollment_reviewed_at, mfa_enabled)
         VALUES (?, ?, ?, ?, 'ADMIN', 'APPROVED', UTC_TIMESTAMP(6), 0)",
        [$email, $hash, $first, $last]
    );
    $id = (int) $pdo->lastInsertId();
    Db::run("INSERT INTO admin_audit_events (actor_id, action, target, detail) VALUES (?, 'admin.bootstrap', ?, 'first administrator created via CLI')", [$id, $email]);
    $pdo->query("SELECT RELEASE_LOCK('fmb_create_admin')");
    echo "Administrator created. Sign in at your site's /login page; you will be asked to set up an authenticator app.\n";
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, 'Setup failed (' . get_class($e) . "). Confirm migrations have run: php bin/migrate.php\n");
    \Fmb\Logger::error('create-admin failed', ['class' => get_class($e)]);
    exit(1);
}
