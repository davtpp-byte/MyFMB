<?php
declare(strict_types=1);

/**
 * Child process for AdminGuardsTest: runs one admin controller action as a real signed-in session, with the POST body
 * and CSRF token the parent passes in. Guards end the request with exit, so the action must run in its own process.
 * argv[1] is JSON: {"actorId": int, "action": "resetAuthenticator|enrollCustomer|deleteActivity", "post": {...},
 *                   "csrf": "use-session|bogus"}.
 */
require __DIR__ . '/../../app/bootstrap.php';

use Fmb\Controllers\AdminController;
use Fmb\Controllers\AuthController;
use Fmb\Db;
use Fmb\Session;

register_shutdown_function(static function (): void {
    echo "\nCHILD-END\n";
});

$spec = json_decode((string) ($argv[1] ?? ''), true, 512, JSON_THROW_ON_ERROR);
Db::setConnection(Db::open((string) getenv('FMB_TEST_DSN'), (string) getenv('FMB_TEST_USER'), (string) getenv('FMB_TEST_PASSWORD')));

// A child with session: false sends the request as a visitor whose session has ended.
if (($spec['session'] ?? true) === true) {
    Session::start((int) $spec['actorId']);
}
$session = Session::current();
// A real request carries strings only: Http::post() returns null for anything else, so the values are cast here.
$post = array_map(static fn ($v): string => (string) $v, (array) $spec['post']);
$post['_csrf'] = $spec['csrf'] === 'bogus' || $session === null ? 'not-the-token' : $session['csrf_token'];
$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['REQUEST_URI'] = '/admin/' . $spec['action'];
$_POST = $post;

match ($spec['action']) {
    'resetAuthenticator' => AdminController::resetAuthenticator(),
    'enrollCustomer' => AdminController::enrollCustomer(),
    'deleteActivity' => AdminController::deleteActivity(),
    'sessionTouch' => AuthController::sessionTouch(),
};
