<?php
declare(strict_types=1);

/*
 * TEMPORARY setup diagnostic. Read-only. Delete the folder ~/fmb-diag when you are finished.
 *
 * It uses the SAME configuration loader (app/bootstrap.php -> Env) and the SAME connection code (Db::open)
 * as the setup runner. It writes no data, runs no migration and creates no user.
 * It prints only: phase names, yes/no answers, counts, SQLSTATE and numeric driver error codes.
 * It never prints a host, user, database name, password, key, path, or SQL text.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$home = dirname(__DIR__);          // this file is ~/fmb-diag/diagnose.php
$app = $home . '/fmb-app';
$outFile = __DIR__ . '/result.txt';
$lines = [];
$say = static function (string $text) use (&$lines): void {
    $lines[] = $text;
};

/** SQLSTATE and numeric driver code of a failure. Never the message. */
$describe = static function (Throwable $e): string {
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
    return 'SQLSTATE ' . $sqlstate . ', driver error ' . $driver;
};

$finish = static function (array $lines, string $outFile): never {
    $text = implode("\n", $lines) . "\n";
    @file_put_contents($outFile, $text);
    @chmod($outFile, 0o600);
    echo $text;
    exit(0);
};

$say('FMB setup diagnostic (read-only), ' . gmdate('Y-m-d H:i:s') . ' UTC');
$say('PHP ' . PHP_VERSION . ', SAPI ' . PHP_SAPI);
$say('pdo_mysql loaded: ' . (extension_loaded('pdo_mysql') ? 'yes' : 'NO'));

$env = $app . '/config/.env';
if (!is_file($app . '/app/bootstrap.php') || !is_file($env)) {
    $say('STOP config: the application folder or config/.env was not found.');
    $finish($lines, $outFile);
}

// The same bootstrap as the setup runner: same file, same loader, same precedence.
require $app . '/app/bootstrap.php';

// 1. Configuration. Compare the app's parser with the web preflight's parser, key by key.
$say('-- phase: configuration');
$raw = (string) file_get_contents($env);
$appValues = \Fmb\Env::parse($raw);
$preflightValues = [];
foreach (preg_split('/\r\n|\n|\r/', $raw) ?: [] as $rawLine) {
    $t = trim($rawLine);
    if ($t === '' || $t[0] === '#' || !str_contains($t, '=')) {
        continue;
    }
    [$k, $val] = explode('=', $t, 2);
    $preflightValues[trim($k)] = trim($val, " \t\"'");
}
foreach (['DB_DSN', 'DB_HOST', 'DB_PORT', 'DB_NAME', 'DB_USER', 'DB_PASSWORD', 'APP_ENCRYPTION_KEY'] as $key) {
    $count = 0;
    foreach (preg_split('/\r\n|\n|\r/', $raw) ?: [] as $rawLine) {
        if (str_starts_with(trim($rawLine), $key . '=')) {
            $count++;
        }
    }
    $set = array_key_exists($key, $appValues) && $appValues[$key] !== '';
    $agree = ($appValues[$key] ?? null) === ($preflightValues[$key] ?? null);
    $envOverride = getenv($key) !== false && getenv($key) !== '';
    $edge = false;
    if ($key === 'DB_PASSWORD') {
        foreach (preg_split('/\r\n|\n|\r/', $raw) ?: [] as $rawLine) {
            $t = trim($rawLine);
            if (str_starts_with($t, 'DB_PASSWORD=')) {
                $value = substr($t, strlen('DB_PASSWORD='));
                $edge = $value !== trim($value, " \t\"'");
            }
        }
    }
    $say(sprintf(
        '%s: lines %d, set %s, app parser and preflight parser agree %s, environment variable overrides %s%s',
        $key,
        $count,
        $set ? 'yes' : 'no',
        $agree ? 'yes' : 'NO',
        $envOverride ? 'yes' : 'no',
        $key === 'DB_PASSWORD' ? ', spaces or quote marks at its edges ' . ($edge ? 'yes' : 'no') : ''
    ));
}
if (($appValues['APP_ENCRYPTION_KEY'] ?? '') !== '') {
    $say('APP_ENCRYPTION_KEY decodes to 32 bytes: ' . (strlen((string) base64_decode((string) $appValues['APP_ENCRYPTION_KEY'], true)) === 32 ? 'yes' : 'NO'));
}

// 2. Connection. The same DSN rules and the same opener as Db::connect().
$say('-- phase: connection');
try {
    $dsn = \Fmb\Env::get('DB_DSN');
    $user = \Fmb\Env::get('DB_USER', '') ?? '';
    $pass = \Fmb\Env::get('DB_PASSWORD', '') ?? '';
    if ($dsn === null || $dsn === '') {
        $dsn = 'mysql:host=' . (\Fmb\Env::get('DB_HOST', 'localhost') ?? 'localhost')
            . ';port=' . (\Fmb\Env::get('DB_PORT', '3306') ?? '3306')
            . ';dbname=' . (\Fmb\Env::get('DB_NAME', '') ?? '') . ';charset=utf8mb4';
    }
    $pdo = \Fmb\Db::open($dsn, $user, $pass);
    unset($dsn, $user, $pass);
    $say('connection: OK');
} catch (Throwable $e) {
    $say('connection: FAILED, ' . $describe($e));
    $say('Result: the setup runner fails in the connection phase with the same settings.');
    $finish($lines, $outFile);
}

// 3. Read-only state of the database (counts only).
$say('-- phase: database state (read only, nothing changed)');
try {
    $say('server version: ' . (string) $pdo->query('SELECT VERSION()')->fetchColumn());
    $tables = (int) $pdo->query('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()')->fetchColumn();
    $say('tables in the database: ' . $tables);
    $hasMigrations = (int) $pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'schema_migrations'")->fetchColumn() === 1;
    $say('schema_migrations table: ' . ($hasMigrations ? 'yes, rows ' . (int) $pdo->query('SELECT COUNT(*) FROM schema_migrations')->fetchColumn() : 'no'));
    $hasUsers = (int) $pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'users'")->fetchColumn() === 1;
    $say('users table: ' . ($hasUsers ? 'yes, rows ' . (int) $pdo->query('SELECT COUNT(*) FROM users')->fetchColumn() : 'no'));

    // Privileges, checked as booleans. The grant text itself is never printed.
    $dbName = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
    $grants = '';
    foreach ($pdo->query('SHOW GRANTS FOR CURRENT_USER()')->fetchAll(PDO::FETCH_COLUMN) as $g) {
        $grants .= $g . "\n";
    }
    $escaped = str_replace('_', '\\_', $dbName);
    $allOnDb = str_contains($grants, 'ALL PRIVILEGES ON `' . $dbName . '`') || str_contains($grants, 'ALL PRIVILEGES ON `' . $escaped . '`');
    $say('ALL PRIVILEGES on this database: ' . ($allOnDb ? 'yes' : 'NO'));
} catch (Throwable $e) {
    $say('database state: FAILED, ' . $describe($e));
}

// 4. Migrations and the administrator insert change the database, so they are not run here.
$say('-- phases not tested here: migrations, administrator insert');
$say('They change the database, so the diagnostic does not run them. The setup runner now records the');
$say('phase, SQLSTATE and driver code of any failure in storage/setup/FAILED.txt, and keeps the first one.');

$finish($lines, $outFile);
