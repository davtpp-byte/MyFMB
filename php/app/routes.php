<?php
declare(strict_types=1);

use Fmb\Controllers\AdminController;
use Fmb\Controllers\AuthController;
use Fmb\Controllers\DashboardController;
use Fmb\Controllers\PaymentsCustomerController;
use Fmb\Router;

/**
 * Every route is explicit. There are no install, seed, migration, worker or debug endpoints
 * reachable over HTTP. Administrative and posting jobs run only from the CLI (bin/).
 */
$router = new Router();

$router->add('GET', '/', static function (): void {
    \Fmb\Http::redirect(\Fmb\Guard::user() !== null ? '/dashboard' : '/login');
});
$router->add('GET', '/login', [AuthController::class, 'loginForm']);
$router->add('POST', '/login', [AuthController::class, 'login']);
$router->add('GET', '/mfa/setup', [AuthController::class, 'mfaSetupForm']);
$router->add('POST', '/mfa/setup', [AuthController::class, 'mfaSetup']);
$router->add('GET', '/mfa/verify', [AuthController::class, 'mfaVerifyForm']);
$router->add('POST', '/mfa/verify', [AuthController::class, 'mfaVerify']);
$router->add('POST', '/logout', [AuthController::class, 'logout']);

$router->add('GET', '/dashboard', [DashboardController::class, 'dashboard']);
$router->add('GET', '/accounts/{id}', [DashboardController::class, 'accountDetail']);
$router->add('GET', '/transactions', [DashboardController::class, 'transactions']);
$router->add('GET', '/statements', [DashboardController::class, 'statements']);
$router->add('GET', '/statements/{id}/{period}', [DashboardController::class, 'statement']);
$router->add('GET', '/transfers', [PaymentsCustomerController::class, 'transfers']);
$router->add('POST', '/transfers', [PaymentsCustomerController::class, 'transfer']);
$router->add('GET', '/bill-pay', [PaymentsCustomerController::class, 'billPay']);
$router->add('POST', '/bill-pay', [PaymentsCustomerController::class, 'pay']);
$router->add('POST', '/bill-pay/payees', [PaymentsCustomerController::class, 'addPayee']);

$router->add('GET', '/admin', [AdminController::class, 'queue']);
$router->add('POST', '/admin/mode', [AdminController::class, 'setMode']);
$router->add('POST', '/admin/payments/review', [AdminController::class, 'review']);
$router->add('POST', '/admin/enrollment', [AdminController::class, 'enrollment']);
$router->add('POST', '/admin/credits', [AdminController::class, 'credit']);
$router->add('POST', '/admin/payments/bulk', [AdminController::class, 'bulkReview']);
$router->add('POST', '/admin/customers/history', [AdminController::class, 'historyPause']);

return $router;
