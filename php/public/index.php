<?php
declare(strict_types=1);

/*
 * Front controller. The ONLY PHP file that is web-accessible. Every non-file request is routed here
 * by .htaccess, so nested URLs such as /accounts/12 or /admin refresh correctly under Apache.
 *
 * Application code lives OUTSIDE the document root. The first existing bootstrap wins:
 *   1. ../app/bootstrap.php          (repository layout: php/public + php/app)
 *   2. ../fmb-app/app/bootstrap.php  (cPanel layout: ~/public_html + ~/fmb-app)
 */
$candidates = [
    __DIR__ . '/../app/bootstrap.php',
    __DIR__ . '/../fmb-app/app/bootstrap.php',
];
$bootstrap = null;
foreach ($candidates as $candidate) {
    if (is_file($candidate)) {
        $bootstrap = $candidate;
        break;
    }
}
if ($bootstrap === null) {
    http_response_code(500);
    header('Content-Type: text/plain; charset=utf-8');
    echo "Application is not installed.\n";
    exit;
}
require $bootstrap;

\Fmb\Http::securityHeaders();

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if ($method === 'HEAD') {
    $method = 'GET';
}
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$path = '/' . trim($path, '/');
if ($path !== '/' && str_ends_with($path, '/')) {
    $path = rtrim($path, '/');
}

$router = require \FMB_APP_ROOT . '/routes.php';
$router->dispatch($method, $path === '' ? '/' : $path);
