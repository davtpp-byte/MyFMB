<?php
declare(strict_types=1);

namespace Fmb\Controllers;

use Fmb\Guard;
use Fmb\Http;
use Fmb\MobileDeposit;
use Fmb\Notices;
use Fmb\PaymentException;
use Fmb\ProductApplications;
use Fmb\Products;
use Fmb\View;

/** Product catalogue and customer applications. Cards and accounts are created only when an administrator approves. */
final class ProductsController
{
    public static function index(): void
    {
        $user = Guard::requireUser();
        http_response_code(200);
        header('Content-Type: text/html; charset=utf-8');
        echo View::page('Open an account — FMB', 'products/index', [
            'user' => $user,
            'products' => Products::CATALOG,
            'applications' => ProductApplications::pendingFor((int) $user['id']),
            'accounts' => MobileDeposit::activeAccounts((int) $user['id']),
            'notice' => self::notice(),
        ], ['user' => $user, 'mode' => 'NORMAL', 'admin' => $user['role'] === 'ADMIN']);
    }

    public static function apply(): void
    {
        $user = Guard::requireUser();
        Guard::requireCsrf();
        try {
            ProductApplications::apply(
                (int) $user['id'],
                (string) Http::post('productCode'),
                (string) Http::post('nickname'),
                (string) Http::post('linkedAccountId')
            );
            Http::redirect('/products?notice=product-submitted');
        } catch (PaymentException $e) {
            Http::redirect('/products?error=' . rawurlencode($e->codeName));
        }
    }

    /** @return array{text:string,error:bool}|null */
    private static function notice(): ?array
    {
        $notice = Http::query('notice');
        $error = Http::query('error');
        if ($notice !== null) {
            return Notices::get($notice, false);
        }
        if ($error !== null) {
            return Notices::get($error, true) ?? ['text' => 'That could not be completed. Nothing was changed.', 'error' => true];
        }
        return null;
    }
}
