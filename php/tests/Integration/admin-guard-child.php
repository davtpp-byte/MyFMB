<?php
declare(strict_types=1);

/**
 * Child process for AdminGuardsTest and AdminSecurityTest: runs one admin controller action as a real signed-in session,
 * with the request and CSRF token the parent passes in. Guards end the request with exit, so the action must run in its
 * own process. argv[1] is JSON:
 *   {"actorId": int, "action": "queue|resetAuthenticator|enrollCustomer|deleteActivity|sessionTouch|lock|unlock|setMode|review|enrollment|historyPause|credit|bulkReview|external|product",
 *    "post": {...}, "get": {...}, "csrf": "use-session|bogus", "session": false}
 * "queue" is a GET of the admin page with the query in "get"; the other actions are POSTs.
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
$post = array_map(static fn ($v): string => (string) $v, (array) ($spec['post'] ?? []));
$get = array_map(static fn ($v): string => (string) $v, (array) ($spec['get'] ?? []));
$post['_csrf'] = $spec['csrf'] === 'bogus' || $session === null ? 'not-the-token' : $session['csrf_token'];
$isQueue = $spec['action'] === 'queue';
$_SERVER['REQUEST_METHOD'] = $isQueue ? 'GET' : 'POST';
$_SERVER['REQUEST_URI'] = $isQueue ? '/admin' : '/admin/' . $spec['action'];
$_POST = $isQueue ? [] : $post;
$_GET = $get;

match ($spec['action']) {
    'queue' => AdminController::queue(),
    'resetAuthenticator' => AdminController::resetAuthenticator(),
    'enrollCustomer' => AdminController::enrollCustomer(),
    'deleteActivity' => AdminController::deleteActivity(),
    'sessionTouch' => AuthController::sessionTouch(),
    'lock' => AdminController::lock(),
    'unlock' => AdminController::unlock(),
    'setMode' => AdminController::setMode(),
    'review' => AdminController::review(),
    'enrollment' => AdminController::enrollment(),
    'historyPause' => AdminController::historyPause(),
    'credit' => AdminController::credit(),
    'bulkReview' => AdminController::bulkReview(),
    'external' => AdminController::external(),
    'product' => AdminController::product(),
    'grantAdministrator' => AdminController::grantAdministrator(),
    'revokeAdministrator' => AdminController::revokeAdministrator(),
};
