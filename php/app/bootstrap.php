<?php
declare(strict_types=1);

/*
 * Application bootstrap. Loaded by public/index.php and bin/*.php.
 * Nothing in this tree is web-accessible when the host's document root is public/ only.
 */

const FMB_APP_ROOT = __DIR__;

spl_autoload_register(static function (string $class): void {
    if (!str_starts_with($class, 'Fmb\\')) {
        return;
    }
    $file = __DIR__ . '/src/' . str_replace('\\', '/', $class) . '.php';
    if (is_file($file)) {
        require $file;
    }
});

// Vendored, pinned third-party libraries (no Composer on the host). Each prefix maps to one source tree.
// BaconQrCode 3.1.1 (BSD-2-Clause) and its dependency DASPRiD\Enum 1.0.3 (MIT). See php/app/lib/bacon/ and php/app/lib/dasprid/.
spl_autoload_register(static function (string $class): void {
    foreach (['BaconQrCode\\' => 'bacon/bacon-qr-code/src/', 'DASPRiD\\Enum\\' => 'dasprid/enum/src/'] as $prefix => $dir) {
        if (str_starts_with($class, $prefix)) {
            $file = __DIR__ . '/lib/' . $dir . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
            if (is_file($file)) {
                require $file;
            }
            return;
        }
    }
});
// php-qrcode 6.0.1 (Apache-2.0 / MIT) and php-settings-container 3.3.0 (MIT). See php/app/lib/chillerlan/.
spl_autoload_register(static function (string $class): void {
    foreach (['chillerlan\\QRCode\\' => 'php-qrcode', 'chillerlan\\Settings\\' => 'php-settings-container'] as $prefix => $dir) {
        if (str_starts_with($class, $prefix)) {
            $file = __DIR__ . '/lib/chillerlan/' . $dir . '/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
            if (is_file($file)) {
                require $file;
            }
            return;
        }
    }
});

date_default_timezone_set('UTC');
ini_set('display_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);

require __DIR__ . '/src/Fmb/Env.php';
require __DIR__ . '/src/Fmb/Money.php';
require __DIR__ . '/src/Fmb/Logger.php';
require __DIR__ . '/src/Fmb/Http.php';
require __DIR__ . '/src/Fmb/View.php';

// SetEnv values are visible in $_SERVER under mod_php even where getenv() is not populated.
$envFile = getenv('FMB_ENV_FILE') ?: (($_SERVER['FMB_ENV_FILE'] ?? '') ?: (dirname(__DIR__) . '/config/.env'));
\Fmb\Env::load($envFile);

/** Site URL for an application path, with the application folder (FMB_BASE_PATH) added. Use e(url('/x')) in HTML. */
if (!function_exists('url')) {
    function url(string $path): string
    {
        return \Fmb\Http::url($path);
    }
}

/** HTML-escape a value for output. Global so templates can call e() directly. */
if (!function_exists('e')) {
    function e(mixed $value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}

set_exception_handler(static function (Throwable $e): void {
    \Fmb\Logger::error('unhandled exception', ['class' => get_class($e), 'file' => basename($e->getFile()), 'line' => $e->getLine()]);
    if (PHP_SAPI === 'cli') {
        fwrite(STDERR, 'Failed (' . get_class($e) . "). See the application log for details.\n");
        exit(1);
    }
    if (!headers_sent()) {
        \Fmb\Http::abort(500);
    }
    echo 'Something went wrong.';
});
