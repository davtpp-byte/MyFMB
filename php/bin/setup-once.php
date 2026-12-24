<?php
declare(strict_types=1);

/*
 * One-time first-run setup for hosts WITHOUT Terminal access. Run it with ONE cron line, then remove that line.
 *
 *   /usr/local/bin/ea-php82 $HOME/fmb-app/bin/setup-once.php
 *
 * Before the cron run, you create storage/setup/setup.json in File Manager (see the install guide):
 *   {"email":"ops@example.com","first":"Ada","last":"Lovelace","password":"...","password_repeat":"..."}
 *
 * What it does, once:
 *   1. Reads setup.json and DELETES it at once, whatever the outcome. The password is kept only in memory.
 *   2. Refuses if storage/setup/DONE exists, or if any user already exists in the database.
 *   3. Applies the schema migrations (safe to repeat; never drops anything).
 *   4. Generates APP_ENCRYPTION_KEY into config/.env, only if that value is empty. Never overwrites a key.
 *   5. Creates the first administrator (approved; must enrol an authenticator at first sign-in).
 *   6. Writes storage/setup/DONE and storage/setup/result.txt. Neither contains a secret.
 *
 * It never prints or stores the password, and never prints the encryption key (the key is in config/.env, mode 600).
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$root = dirname(__DIR__);
require $root . '/app/bootstrap.php';

use Fmb\Db;
use Fmb\Migrator;

const SETUP_MIN_PASSWORD = 12;
const SETUP_MAX_PASSWORD = 256;

$setupDir = $root . '/storage/setup';
$jsonPath = $setupDir . '/setup.json';
$donePath = $setupDir . '/DONE';
$resultPath = $setupDir . '/result.txt';
$envPath = (getenv('FMB_ENV_FILE') ?: ($_SERVER['FMB_ENV_FILE'] ?? '')) ?: $root . '/config/.env';

function setupReport(string $resultPath, string $text, int $code): never
{
    $dir = dirname($resultPath);
    if (!is_dir($dir)) {
        @mkdir($dir, 0o700, true);
    }
    $failPath = $dir . '/FAILED.txt';
    $line = gmdate('Y-m-d H:i:s') . ' UTC  ' . $text . "\n";
    if ($code !== 0 && !is_file($failPath)) {
        // Only the FIRST failure is kept. Later attempts never replace it.
        @file_put_contents($failPath, $line);
        @chmod($failPath, 0o600);
    }
    if ($code === 0 && str_starts_with($text, 'Waiting') && is_file($failPath)) {
        // Keep the first failure in result.txt; say so on the log.
        fwrite(STDOUT, 'Waiting, and a first failure is on record in FAILED.txt (kept): ' . trim((string) file_get_contents($failPath)) . "\n");
        exit(0);
    }
    @file_put_contents($resultPath, $line);
    @chmod($resultPath, 0o600);
    fwrite($code === 0 ? STDOUT : STDERR, $line);
    exit($code);
}

/** Describes an error for the record: the exception class, SQLSTATE and the numeric driver code. Never the message. */
function setupErrorDetail(Throwable $e): string
{
    $sqlstate = '-';
    $driver = '-';
    if ($e instanceof PDOException) {
        $code = $e->getCode();
        $sqlstate = is_string($code) && $code !== '' ? $code : '-';
        $info = $e->errorInfo ?? null;
        if (is_array($info) && isset($info[1]) && is_int($info[1])) {
            $driver = (string) $info[1];
        }
    }
    return 'class ' . get_class($e) . ', SQLSTATE ' . $sqlstate . ', driver error ' . $driver;
}

/** Replaces KEY=... in the env file (or appends it), writing atomically with mode 600. */
function setupSetEnvValue(string $path, string $key, string $value): void
{
    $lines = is_file($path) ? preg_split('/\r\n|\n|\r/', (string) file_get_contents($path)) : [];
    $found = false;
    foreach ($lines as $i => $line) {
        if (preg_match('/^' . preg_quote($key, '/') . '=/', $line) === 1) {
            $lines[$i] = $key . '=' . $value;
            $found = true;
        }
    }
    if (!$found) {
        $lines[] = $key . '=' . $value;
    }
    $tmp = $path . '.tmp-' . bin2hex(random_bytes(4));
    if (file_put_contents($tmp, implode("\n", $lines)) === false || !rename($tmp, $path)) {
        @unlink($tmp);
        throw new RuntimeException('config write failed');
    }
    @chmod($path, 0o600);
}

// 1. Read the one-time file and delete it at once.
if (is_file($donePath)) {
    if (is_file($jsonPath)) {
        @unlink($jsonPath);
    }
    setupReport($resultPath, 'Setup already completed. It will not run again. No change made.', 0);
}
if (!is_file($jsonPath)) {
    setupReport($resultPath, 'Waiting: storage/setup/setup.json not found. Nothing changed.', 0);
}
$raw = (string) file_get_contents($jsonPath);
@unlink($jsonPath);
$input = json_decode($raw, true);
if (!is_array($input)) {
    setupReport($resultPath, 'setup.json is not valid JSON. The file was deleted. Create it again. Nothing changed.', 1);
}
$email = strtolower(trim((string) ($input['email'] ?? '')));
$first = trim((string) ($input['first'] ?? ''));
$last = trim((string) ($input['last'] ?? ''));
$password = (string) ($input['password'] ?? '');
$repeat = (string) ($input['password_repeat'] ?? '');
unset($raw, $input);

if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 190) {
    setupReport($resultPath, 'Refused: email is not valid. setup.json was deleted. Nothing changed.', 1);
}
if ($first === '' || $last === '' || mb_strlen($first) > 100 || mb_strlen($last) > 100) {
    setupReport($resultPath, 'Refused: first and last name are required (up to 100 characters). Nothing changed.', 1);
}
if (!hash_equals($password, $repeat)) {
    setupReport($resultPath, 'Refused: the two passwords do not match. Nothing changed.', 1);
}
if (mb_strlen($password) < SETUP_MIN_PASSWORD || strlen($password) > SETUP_MAX_PASSWORD) {
    setupReport($resultPath, 'Refused: the password must be 12 to 256 characters. Nothing changed.', 1);
}
unset($repeat);

$phase = 'connect';
try {
    $pdo = Db::connect();
    $lock = $pdo->query("SELECT GET_LOCK('fmb_setup_once', 10)")->fetchColumn();
    if ((string) $lock !== '1') {
        setupReport($resultPath, 'Another setup is running. Nothing changed by this run.', 1);
    }

    // 2. Schema first (the users table must exist before the fresh-install check).
    $phase = 'migrate';
    $migrator = new Migrator($pdo, $root . '/app/migrations');
    $applied = $migrator->migrate();

    // 3. Fresh-install check: no user may exist at all.
    $phase = 'fresh-install check';
    $users = (int) Db::one('SELECT COUNT(*) AS n FROM users')['n'];
    if ($users !== 0) {
        $pdo->query("SELECT RELEASE_LOCK('fmb_setup_once')");
        setupReport($resultPath, 'Refused: users already exist, so this is not a fresh install. Only migrations ran.', 1);
    }

    // 4. Encryption key: generate only when empty. Never replace an existing key.
    $phase = 'encryption key';
    $keyInFile = '';
    if (is_file($envPath)) {
        foreach (preg_split('/\r\n|\n|\r/', (string) file_get_contents($envPath)) as $line) {
            if (str_starts_with($line, 'APP_ENCRYPTION_KEY=')) {
                $keyInFile = trim(substr($line, strlen('APP_ENCRYPTION_KEY=')), " \t\"'");
            }
        }
    } else {
        $pdo->query("SELECT RELEASE_LOCK('fmb_setup_once')");
        setupReport($resultPath, 'Refused: config/.env not found. Create it from env.example first. Nothing changed.', 1);
    }
    $keyGenerated = false;
    if ($keyInFile === '') {
        setupSetEnvValue($envPath, 'APP_ENCRYPTION_KEY', base64_encode(random_bytes(32)));
        $keyGenerated = true;
    } elseif (strlen((string) base64_decode($keyInFile, true)) !== 32) {
        $pdo->query("SELECT RELEASE_LOCK('fmb_setup_once')");
        setupReport($resultPath, 'Refused: APP_ENCRYPTION_KEY in config/.env is not a base64 32-byte key. Nothing changed.', 1);
    }

    // 5. First administrator, with its audit record, in one transaction.
    $phase = 'administrator';
    $algo = defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_BCRYPT;
    $hash = password_hash($password, $algo);
    unset($password);
    $pdo->beginTransaction();
    Db::run(
        "INSERT INTO users (email, password_hash, first_name, last_name, role, enrollment_status, enrollment_reviewed_at, mfa_enabled)
         VALUES (?, ?, ?, ?, 'ADMIN', 'APPROVED', UTC_TIMESTAMP(6), 0)",
        [$email, $hash, $first, $last]
    );
    $id = (int) $pdo->lastInsertId();
    Db::run(
        "INSERT INTO admin_audit_events (actor_id, action, target, detail) VALUES (?, 'admin.bootstrap', ?, 'first administrator created by one-time setup')",
        [$id, $email]
    );
    $pdo->commit();
    $pdo->query("SELECT RELEASE_LOCK('fmb_setup_once')");

    // 6. Mark done. The marker is permanent: this script refuses from now on.
    $phase = 'mark done';
    if (!is_dir($setupDir)) {
        @mkdir($setupDir, 0o700, true);
    }
    file_put_contents($donePath, gmdate('Y-m-d H:i:s') . " UTC\n");
    @chmod($donePath, 0o600);
    $keyNote = $keyGenerated
        ? 'The encryption key was generated into config/.env. Copy it into your password manager, then leave the file as it is.'
        : 'The existing encryption key in config/.env was kept.';
    setupReport(
        $resultPath,
        'Setup complete. Migrations applied: ' . count($applied) . '. Administrator created. ' . $keyNote
        . ' Remove the setup cron line now.',
        0
    );
} catch (Throwable $e) {
    // Print only the class: messages can contain connection details.
    $detail = setupErrorDetail($e);
    \Fmb\Logger::error('setup-once failed', ['phase' => $phase, 'class' => get_class($e)]);
    setupReport(
        $resultPath,
        'Setup failed at phase: ' . $phase . '. ' . $detail . '. setup.json was already deleted. Nothing else is shown here, by design.',
        1
    );
}
