<?php
declare(strict_types=1);

namespace Fmb\Controllers;

use Fmb\Db;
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
            'applications' => self::pendingApplications((int) $user['id']),
            'accounts' => Db::all('SELECT id, name, type, balance FROM accounts WHERE user_id = ? ORDER BY created_at ASC, id ASC', [(int) $user['id']]),
            'notice' => self::notice(),
            'noticeProduct' => self::noticeProduct(),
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
            Http::redirect('/products?notice=product-submitted' . self::productQuery());
        } catch (PaymentException $e) {
            Http::redirect('/products?error=' . rawurlencode($e->codeName) . self::productQuery());
        }
    }

    /**
     * The applications panel: the customer's 20 most recent applications, then only those awaiting review
     * (original: findMany take 20, then filter PENDING_APPROVAL).
     *
     * @return list<array<string,mixed>>
     */
    private static function pendingApplications(int $userId): array
    {
        $recent = Db::all(
            'SELECT id, product_code, kind, status, nickname FROM product_applications WHERE user_id = ? ORDER BY created_at DESC, id DESC LIMIT 20',
            [$userId]
        );
        return array_values(array_filter($recent, static fn (array $row): bool => $row['status'] === 'PENDING_APPROVAL'));
    }

    /** The catalogue code a notice belongs to, from the product query parameter (validated against the catalogue). */
    private static function noticeProduct(): ?string
    {
        $code = Http::query('product');
        return $code !== null && Products::byCode($code) !== null ? $code : null;
    }

    /** Adds &product=CODE to a redirect so the notice appears inside that product's card. */
    private static function productQuery(): string
    {
        $code = Http::post('productCode');
        return is_string($code) && Products::byCode($code) !== null ? '&product=' . rawurlencode($code) : '';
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
