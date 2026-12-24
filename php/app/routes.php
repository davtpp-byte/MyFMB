<?php
declare(strict_types=1);

use Fmb\Controllers\AdminController;
use Fmb\Controllers\AuthController;
use Fmb\Controllers\DashboardController;
use Fmb\Controllers\HomeController;
use Fmb\Controllers\MoneyController;
use Fmb\Controllers\PagesController;
use Fmb\Controllers\ProductsController;
use Fmb\Controllers\TelegramController;
use Fmb\Controllers\PaymentsCustomerController;
use Fmb\Controllers\ReceiveController;
use Fmb\Controllers\ServicesController;
use Fmb\Router;

/**
 * Every route is explicit. There are no install, seed, migration, worker or debug endpoints
 * reachable over HTTP. Administrative and posting jobs run only from the CLI (bin/).
 */
$router = new Router();

$router->add('GET', '/', [HomeController::class, 'landing']);
$router->add('GET', '/login', [AuthController::class, 'loginForm']);
$router->add('POST', '/login', [AuthController::class, 'login']);
$router->add('GET', '/signup', [AuthController::class, 'signupForm']);
$router->add('GET', '/mfa/setup', [AuthController::class, 'mfaSetupForm']);
$router->add('POST', '/mfa/setup', [AuthController::class, 'mfaSetup']);
$router->add('GET', '/mfa/verify', [AuthController::class, 'mfaVerifyForm']);
$router->add('POST', '/mfa/verify', [AuthController::class, 'mfaVerify']);
$router->add('POST', '/logout', [AuthController::class, 'logout']);
$router->add('POST', '/session/touch', [AuthController::class, 'sessionTouch']);
$router->add('POST', '/session/expire', [AuthController::class, 'sessionExpire']);

$router->add('GET', '/dashboard', [DashboardController::class, 'dashboard']);
$router->add('GET', '/accounts/{id}', [DashboardController::class, 'accountDetail']);
$router->add('GET', '/transactions', [DashboardController::class, 'transactions']);
$router->add('GET', '/statements', [DashboardController::class, 'statements']);
$router->add('GET', '/statements/{month}', [DashboardController::class, 'statement']);
$router->add('GET', '/transfers', [PaymentsCustomerController::class, 'transfers']);
$router->add('GET', '/transfer', [PaymentsCustomerController::class, 'transfers']);
$router->add('GET', '/help', [PagesController::class, 'help']);
$router->add('GET', '/services', [PagesController::class, 'services']);
$router->add('GET', '/enrollment/pending', [PagesController::class, 'enrollmentPending']);
$router->add('POST', '/transfers', [PaymentsCustomerController::class, 'transfer']);
$router->add('POST', '/transfer/action', [PaymentsCustomerController::class, 'transferAction']);
$router->add('GET', '/receive', [ReceiveController::class, 'show']);
$router->add('POST', '/receive/action', [ReceiveController::class, 'action']);
$router->add('GET', '/bill-pay', [PaymentsCustomerController::class, 'billPay']);
$router->add('POST', '/bill-pay', [PaymentsCustomerController::class, 'pay']);
$router->add('POST', '/bill-pay/review', [PaymentsCustomerController::class, 'billReview']);
$router->add('POST', '/bill-pay/edit', [PaymentsCustomerController::class, 'billEdit']);
$router->add('POST', '/bill-pay/payees', [PaymentsCustomerController::class, 'addPayee']);
$router->add('GET', '/cards', [ServicesController::class, 'cards']);
$router->add('POST', '/cards/{id}/toggle', [ServicesController::class, 'toggleCard']);
$router->add('POST', '/cards/{id}/limit', [ServicesController::class, 'cardLimit']);
$router->add('GET', '/settings', [ServicesController::class, 'settings']);
$router->add('POST', '/settings/profile', [ServicesController::class, 'profile']);
$router->add('POST', '/settings/passcode', [ServicesController::class, 'passcode']);
$router->add('POST', '/settings/username', [ServicesController::class, 'username']);
$router->add('GET', '/transactions/{id}', [ServicesController::class, 'receipt']);

$router->add('GET', '/linked-accounts', [MoneyController::class, 'linked']);
$router->add('POST', '/linked-accounts', [MoneyController::class, 'addLinked']);
$router->add('POST', '/linked-accounts/{id}/verify', [MoneyController::class, 'verifyLinked']);
$router->add('GET', '/mobile-deposit', [MoneyController::class, 'deposit']);
$router->add('POST', '/mobile-deposit', [MoneyController::class, 'submitDeposit']);
$router->add('GET', '/products', [ProductsController::class, 'index']);
$router->add('POST', '/products/apply', [ProductsController::class, 'apply']);

$router->add('GET', '/admin', [AdminController::class, 'queue']);
$router->add('POST', '/admin/mode', [AdminController::class, 'setMode']);
$router->add('POST', '/admin/payments/review', [AdminController::class, 'review']);
$router->add('POST', '/admin/enrollment', [AdminController::class, 'enrollment']);
$router->add('POST', '/admin/credits', [AdminController::class, 'credit']);
$router->add('POST', '/admin/payments/bulk', [AdminController::class, 'bulkReview']);
$router->add('POST', '/admin/customers/history', [AdminController::class, 'historyPause']);
$router->add('POST', '/admin/customers/lock', [AdminController::class, 'lock']);
$router->add('POST', '/admin/customers/unlock', [AdminController::class, 'unlock']);
$router->add('POST', '/admin/customers/enroll', [AdminController::class, 'enrollCustomer']);
$router->add('POST', '/admin/authenticator/reset', [AdminController::class, 'resetAuthenticator']);
$router->add('POST', '/admin/activity/delete', [AdminController::class, 'deleteActivity']);
$router->add('POST', '/admin/holds/place', [AdminController::class, 'placeHold']);
$router->add('POST', '/admin/holds/release', [AdminController::class, 'releaseHold']);
$router->add('POST', '/admin/external', [AdminController::class, 'external']);
$router->add('POST', '/admin/products', [AdminController::class, 'product']);
$router->add('POST', '/admin/administrators/grant', [AdminController::class, 'grantAdministrator']);
$router->add('POST', '/admin/administrators/revoke', [AdminController::class, 'revokeAdministrator']);
$router->add('POST', '/admin/account/mfa/disable', [AdminController::class, 'accountMfaDisable']);
$router->add('POST', '/admin/account/mfa/enable/start', [AdminController::class, 'accountMfaEnableStart']);
$router->add('POST', '/admin/account/mfa/enable/verify', [AdminController::class, 'accountMfaEnableVerify']);
$router->add('GET', '/admin/telegram', [TelegramController::class, 'outbox']);
// Simulator: exists only in mock mode (development or test environment). Admin only.
$router->add('GET', '/dev/telegram', [TelegramController::class, 'simulator']);
$router->add('POST', '/dev/telegram/press', [TelegramController::class, 'press']);

// Telegram webhook: no session or CSRF; the secret token header is checked inside the controller.
$router->add('POST', '/telegram/webhook', [TelegramController::class, 'webhook']);

return $router;
