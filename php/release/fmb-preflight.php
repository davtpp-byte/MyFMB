<?php
/*
 * TEMPORARY installation preflight for FMB (acctfolder.click/fmb.com). DELETE IT when the installation is finished.
 *
 * It reports only: the PHP version, the required PHP extensions, a few PHP settings, whether the private application
 * folder and its settings file were found, and the database SERVER VERSION with a connection check.
 * It never shows credentials, host names, database names, file paths, environment variables, or phpinfo().
 *
 * 1. Replace the token below with a long random value of your own (24+ characters). Keep it private.
 * 2. Open https://acctfolder.click/fmb-preflight-TEMP/fmb-preflight.php (no token in the address).
 *    Type the token into the form and press Run. The token is sent in the form, never in the address.
 * 3. To remove it: use the delete form on the same page, or delete the folder fmb-preflight-TEMP in File Manager.
 */

const PREFLIGHT_TOKEN = 'REPLACE-WITH-YOUR-OWN-LONG-RANDOM-TOKEN';

$tokenReady = strlen(PREFLIGHT_TOKEN) >= 24 && !str_starts_with(PREFLIGHT_TOKEN, 'REPLACE-');
if (!$tokenReady) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo "Not found.\n";
    exit;
}

// The token is typed into a form and sent in the POST body. It never goes in the address bar, the logs' URL, or history.
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store, private');
    header('X-Robots-Tag: noindex, nofollow');
    echo '<!doctype html><html lang="en"><meta charset="utf-8"><meta name="robots" content="noindex,nofollow"><title>FMB preflight (temporary)</title>'
        . '<body style="font-family:sans-serif;max-width:40em;margin:2em auto">'
        . '<h1>FMB preflight (temporary)</h1>'
        . '<form method="post" action="" autocomplete="off"><p>Enter your preflight token, then press Run:</p>'
        . '<p><input type="password" name="k" required minlength="24" size="40"> <button type="submit" name="action" value="run">Run preflight</button></p></form>'
        . '<hr><form method="post" action="" autocomplete="off"><p>When the installation is finished, remove this page with the same token:</p>'
        . '<p><input type="password" name="k" required size="40"> <button type="submit" name="action" value="delete">Delete this preflight file</button></p></form>'
        . '</body></html>';
    exit;
}

header('Content-Type: text/plain; charset=utf-8');
header('Cache-Control: no-store, private');
header('X-Robots-Tag: noindex, nofollow');
header('X-Content-Type-Options: nosniff');

$given = (string) ($_POST['k'] ?? '');
if (!hash_equals(PREFLIGHT_TOKEN, $given)) {
    http_response_code(404);
    echo "Not found.\n";
    exit;
}

if (($_POST['action'] ?? '') === 'delete') {
    $deleted = @unlink(__FILE__);
    echo $deleted
        ? "This preflight file has been deleted. Now delete the folder fmb-preflight-TEMP in File Manager.\n"
        : "Could not delete this file. Delete the folder fmb-preflight-TEMP in File Manager.\n";
    exit;
}

$stop = 0;
$attention = 0;
$line = static function (string $status, string $text) use (&$stop, &$attention): void {
    if ($status === 'STOP') {
        $GLOBALS['stop']++;
    } elseif ($status === 'CHECK') {
        $GLOBALS['attention']++;
    }
    echo str_pad($status, 6) . $text . "\n";
};

echo "FMB installation preflight (temporary)\n";
echo str_repeat('-', 60) . "\n";

// PHP version: the domain runs PHP 8.2 (tested: 8.2 and 8.3).
$v = PHP_VERSION;
if (version_compare($v, '8.2.0', '>=') && version_compare($v, '8.4.0', '<')) {
    $line('OK', "PHP version $v (required: 8.2 or 8.3)");
} else {
    $line('STOP', "PHP version $v is not supported. Required: 8.2 (set PHP 8.2 for this domain in MultiPHP Manager).");
}

// Required extensions.
foreach (['pdo', 'pdo_mysql', 'mbstring', 'openssl', 'ctype', 'json', 'hash'] as $ext) {
    if (extension_loaded($ext)) {
        $line('OK', "extension $ext");
    } else {
        $line('STOP', "extension $ext is NOT loaded (enable it in MultiPHP INI Editor or Select PHP Version)");
    }
}

// Settings that matter.
$display = strtolower((string) ini_get('display_errors'));
if (in_array($display, ['', '0', 'off', 'stderr'], true)) {
    $line('OK', 'display_errors is off (errors are not shown to visitors)');
} else {
    $line('CHECK', 'display_errors is on: visitors could see error text. Turn it off in the PHP settings.');
}
$mem = (string) ini_get('memory_limit');
$line(in_array($mem, ['-1'], true) || (int) $mem >= 128 ? 'OK' : 'CHECK', "memory_limit = $mem (128M or more is advised; history generation needs about 4M per customer)");
$exec = (int) ini_get('max_execution_time');
$line($exec === 0 || $exec >= 30 ? 'OK' : 'CHECK', "max_execution_time = $exec seconds (30 or more is advised for backfill)");
$line(function_exists('random_bytes') ? 'OK' : 'STOP', 'random_bytes is available (needed for secrets)');
$line(ini_get('allow_url_fopen') ? 'OK' : 'CHECK', 'allow_url_fopen is ' . (ini_get('allow_url_fopen') ? 'on' : 'off') . ' (needed only for live Telegram, which is off)');

// The private application folder and its settings file: found or not, never where.
$home = dirname(__DIR__, 2);
$appFound = is_file($home . '/fmb-app/app/bootstrap.php');
$line($appFound ? 'OK' : 'CHECK', $appFound ? 'private application folder is in place' : 'private application folder not found yet (expected before the upload)');
$envPath = $home . '/fmb-app/config/.env';
$envFound = is_file($envPath);
if ($envFound) {
    $perms = @fileperms($envPath);
    $groupOrWorld = $perms !== false && ($perms & 0o077) !== 0;
    $line($groupOrWorld ? 'CHECK' : 'OK', 'settings file found' . ($groupOrWorld ? ': permissions are too open, set them to 600' : ' (permissions 600)'));
} else {
    $line('CHECK', 'settings file config/.env not found yet (create it from env.example first)');
}

// Database: connection and server version only. Credentials and names are read here and never printed.
if ($envFound) {
    $cfg = [];
    foreach (preg_split('/\r\n|\n|\r/', (string) file_get_contents($envPath)) as $raw) {
        $t = trim($raw);
        if ($t === '' || $t[0] === '#' || !str_contains($t, '=')) {
            continue;
        }
        [$k, $val] = explode('=', $t, 2);
        $cfg[trim($k)] = trim($val, " \t\"'");
    }
    $host = $cfg['DB_HOST'] ?? 'localhost';
    $port = $cfg['DB_PORT'] ?? '3306';
    $name = $cfg['DB_NAME'] ?? '';
    $user = $cfg['DB_USER'] ?? '';
    $pass = $cfg['DB_PASSWORD'] ?? '';
    if ($name === '' || $user === '') {
        $line('CHECK', 'database settings are incomplete in config/.env (DB_NAME, DB_USER)');
    } else {
        try {
            $pdo = new PDO("mysql:host=$host;port=$port;dbname=$name;charset=utf8mb4", $user, $pass, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            ]);
            $version = (string) $pdo->query('SELECT VERSION()')->fetchColumn();
            $line('OK', "database connection works. Server version: $version");
            $isMaria = stripos($version, 'mariadb') !== false;
            $numeric = (string) preg_replace('/-.*/', '', $version);
            $minimum = $isMaria ? '10.2.1' : '8.0.16';
            if (version_compare($numeric, $minimum, '>=')) {
                $line('OK', 'server version meets the minimum (' . ($isMaria ? 'MariaDB' : 'MySQL') . " $minimum, CHECK constraints)");
            } else {
                $line('STOP', 'server version is too old. Minimum: MySQL 8.0.16 or MariaDB 10.2.1.');
            }
            $tables = (int) $pdo->query('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()')->fetchColumn();
            $line($tables === 0 ? 'OK' : 'CHECK', "tables in the new database: $tables (0 is expected before setup)");
        } catch (Throwable $e) {
            // The message can contain host, user and database names, so only the numeric driver error code is shown.
            // Codes are not secrets: 1045 access denied (user or password), 1044 no privilege on the database,
            // 1049 unknown database, 2002 or 2003 cannot reach the server (host, port or socket).
            $code = $e instanceof PDOException && is_int($e->errorInfo[1] ?? null) ? (int) $e->errorInfo[1]
                : (is_int($e->getCode()) && $e->getCode() > 0 ? (int) $e->getCode() : 0);
            $hint = match ($code) {
                1045 => 'the user name or password is wrong, or the database user does not exist',
                1044 => 'the database user has no privileges on this database (cPanel > MySQL Databases > Add User To Database > ALL PRIVILEGES)',
                1049 => 'the database name does not exist',
                2002, 2003, 2005 => 'the server cannot be reached with DB_HOST and DB_PORT',
                default => 'see the code above',
            };
            $line('STOP', "database connection failed, driver error code $code: $hint.");
            // Whether the password line has stray spaces or quote marks at its edges (the value itself is not shown).
            $rawPass = $cfg['DB_PASSWORD'] ?? '';
            $edge = preg_match('/^\\s|\\s$|^[\'"]|[\'"]$/', $rawPass) === 1;
            $line($edge ? 'CHECK' : 'OK', 'DB_PASSWORD line: ' . ($edge ? 'has spaces or quote marks at its start or end; retype it without them' : 'no stray spaces or quote marks at its edges'));
        }
    }
}

echo str_repeat('-', 60) . "\n";
if ($stop > 0) {
    echo "RESULT: $stop item(s) must be fixed before installing.\n";
} elseif ($attention > 0) {
    echo "RESULT: no blocking problems. $attention item(s) to review (CHECK).\n";
} else {
    echo "RESULT: all checks passed.\n";
}
echo "Remember: delete this preflight file and its folder when you are finished.\n";
