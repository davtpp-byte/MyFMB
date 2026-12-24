<?php
// CI ONLY (PHP 8.2 job). Emulates the cPanel subfolder layout for PHP's built-in server.
// It does not enforce .htaccess; the Apache job checks those rules. Never shipped (see verify-release.sh).
// Environment: FMB_HOST_DIR = the host folder made by make-host.sh.
declare(strict_types=1);

// Request trace for the parity diagnosis: one line when a request starts and one when it ends (status, milliseconds).
// A start with no end is a request PHP is still running; no start at all means the request never reached PHP.
$traceT0 = microtime(true);
$tracePath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
error_log(sprintf('[trace] start pid=%d %s %s', getmypid(), $_SERVER['REQUEST_METHOD'] ?? '-', $tracePath));
register_shutdown_function(static function () use ($traceT0, $tracePath): void {
    error_log(sprintf('[trace] end pid=%d %s status=%d ms=%d', getmypid(), $tracePath, http_response_code() ?: 0, (int) ((microtime(true) - $traceT0) * 1000)));
});

$host = getenv('FMB_HOST_DIR') ?: '';
$docroot = $host . '/public_html';
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
if (str_contains($path, '..')) {
    http_response_code(400);
    return true;
}

// The application folder: the front controller, then everything under it.
if ($path === '/fmb.com') {
    header('Location: /fmb.com/', true, 301);
    return true;
}
if ($path === '/fmb.com/' || str_starts_with($path, '/fmb.com/')) {
    $file = $docroot . $path;
    // A real asset under the folder (for example assets/app.css) is served as a file. Dotfiles and PHP files are not.
    if (is_file($file) && !str_ends_with($file, '.php') && !str_starts_with(basename($file), '.')) {
        return false;
    }
    chdir($docroot . '/fmb.com');
    $_SERVER['SCRIPT_FILENAME'] = $docroot . '/fmb.com/index.php';
    require $docroot . '/fmb.com/index.php';
    return true;
}

// Root site: static files and folder index pages only. Dotfiles are never served.
$candidate = $path === '/' || str_ends_with($path, '/') ? $docroot . $path . 'index.html' : $docroot . $path;
if (!str_starts_with(basename($candidate), '.') && is_file($candidate) && !str_ends_with($candidate, '.php')) {
    header('Content-Type: ' . (str_ends_with($candidate, '.html') ? 'text/html; charset=utf-8' : 'application/octet-stream'));
    readfile($candidate);
    return true;
}
http_response_code(404);
echo 'not found';
return true;
