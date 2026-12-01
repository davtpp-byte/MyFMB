<?php
declare(strict_types=1);

namespace Fmb\Controllers;

use DateTimeImmutable;
use DateTimeZone;
use Fmb\BillPay;
use Fmb\Db;
use Fmb\Guard;
use Fmb\Http;
use Fmb\PaymentException;
use Fmb\Transfers;
use Fmb\View;

/** Customer transfers between own accounts, and bill pay (payees, payments awaiting approval). */
final class PaymentsCustomerController
{
    public static function transfers(): void
    {
        $user = Guard::requireUser();
        $accounts = self::activeAccounts((int) $user['id']);
        self::send('transfers/index', 'Transfers — FMB', $user, [
            'accounts' => $accounts,
            'notice' => self::notice(),
        ]);
    }

    public static function transfer(): void
    {
        $user = Guard::requireUser();
        Guard::requireCsrf();
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        try {
            Transfers::internal((int) $user['id'], (string) Http::post('fromId'), (string) Http::post('toId'), (string) Http::post('amount'), $now);
            Http::redirect('/transfers?notice=transfer-done');
        } catch (PaymentException $e) {
            Http::redirect('/transfers?error=' . rawurlencode($e->codeName));
        }
    }

    public static function billPay(): void
    {
        $user = Guard::requireUser();
        $uid = (int) $user['id'];
        $payees = Db::all(
            'SELECT id, name, category, account_mask, created_at FROM bill_payees WHERE user_id = ? ORDER BY created_at DESC, id DESC LIMIT 100',
            [$uid]
        );
        $payments = Db::all(
            'SELECT b.id, b.amount, b.scheduled_for, b.frequency, b.status, b.confirmation_number, b.created_at, p.name AS payee_name, a.name AS account_name,
                    (SELECT t.status FROM transactions t WHERE t.reference = b.confirmation_number ORDER BY t.id LIMIT 1) AS txn_status,
                    (SELECT t.scheduled_for FROM transactions t WHERE t.reference = b.confirmation_number ORDER BY t.id LIMIT 1) AS txn_scheduled_for
             FROM bill_payments b JOIN bill_payees p ON p.id = b.payee_id JOIN accounts a ON a.id = b.account_id
             WHERE b.user_id = ? ORDER BY b.created_at DESC, b.id DESC LIMIT 100',
            [$uid]
        );
        self::send('bill-pay/index', 'Bill pay — FMB', $user, [
            'payees' => $payees,
            'payments' => $payments,
            'accounts' => self::activeAccounts($uid),
            'categories' => BillPay::CATEGORIES,
            'today' => (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d'),
            'notice' => self::notice(),
            'confirmation' => Http::query('confirmation'),
        ]);
    }

    public static function addPayee(): void
    {
        $user = Guard::requireUser();
        Guard::requireCsrf();
        try {
            BillPay::addPayee((int) $user['id'], (string) Http::post('name'), (string) Http::post('category'), (string) Http::post('accountNumber'));
            Http::redirect('/bill-pay?notice=payee-added');
        } catch (PaymentException $e) {
            Http::redirect('/bill-pay?error=' . rawurlencode($e->codeName));
        }
    }

    public static function pay(): void
    {
        $user = Guard::requireUser();
        Guard::requireCsrf();
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        try {
            $result = BillPay::pay(
                (int) $user['id'],
                (string) Http::post('payeeId'),
                (string) Http::post('accountId'),
                (string) Http::post('amount'),
                (string) Http::post('scheduledFor'),
                (string) Http::post('frequency'),
                (string) Http::post('memo'),
                $now
            );
            Http::redirect('/bill-pay?notice=bill-submitted&confirmation=' . rawurlencode($result['confirmation']));
        } catch (PaymentException $e) {
            Http::redirect('/bill-pay?error=' . rawurlencode($e->codeName));
        }
    }

    /** @return list<array<string,mixed>> */
    private static function activeAccounts(int $userId): array
    {
        return Db::all(
            "SELECT id, type, name, account_number, balance FROM accounts WHERE user_id = ? AND status = 'ACTIVE' ORDER BY created_at, id",
            [$userId]
        );
    }

    /** @return array{text:string,error:bool}|null */
    private static function notice(): ?array
    {
        $notice = Http::query('notice');
        $error = Http::query('error');
        if ($notice !== null) {
            return match ($notice) {
                'transfer-done' => ['text' => 'Transfer complete. Both balances are updated.', 'error' => false],
                'payee-added' => ['text' => 'Biller saved.', 'error' => false],
                'bill-submitted' => ['text' => 'Bill payment submitted for approval. It posts only after an administrator approves it.', 'error' => false],
                default => null,
            };
        }
        if ($error !== null) {
            return match ($error) {
                'transfer-accounts' => ['text' => 'Choose two different accounts that you own.', 'error' => true],
                'transfer-amount' => ['text' => 'Enter an amount greater than $0.00.', 'error' => true],
                'insufficient' => ['text' => 'Insufficient funds for this payment. Nothing was changed.', 'error' => true],
                'balance-capacity' => ['text' => 'This would exceed the account balance limit.', 'error' => true],
                'account' => ['text' => 'That account is not active.', 'error' => true],
                'payee-name' => ['text' => 'Enter the biller name (2–120 characters).', 'error' => true],
                'payee-account' => ['text' => 'Enter the biller account number (4–34 digits).', 'error' => true],
                'payee' => ['text' => 'Choose a saved biller.', 'error' => true],
                'amount' => ['text' => 'Enter an amount greater than $0.00.', 'error' => true],
                'bill-date' => ['text' => 'Choose today or a later date.', 'error' => true],
                default => ['text' => 'That could not be completed. Nothing was changed.', 'error' => true],
            };
        }
        return null;
    }

    /** @param array<string,mixed> $user */
    private static function send(string $template, string $title, array $user, array $data): void
    {
        http_response_code(200);
        header('Content-Type: text/html; charset=utf-8');
        echo View::page($title, $template, $data + ['user' => $user, 'statusLabels' => DashboardController::STATUS_LABELS], [
            'user' => $user,
            'mode' => 'NORMAL',
            'admin' => $user['role'] === 'ADMIN',
        ]);
    }
}
