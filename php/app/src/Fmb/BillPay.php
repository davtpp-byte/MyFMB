<?php
declare(strict_types=1);

namespace Fmb;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Bill payees and bill payments (port of `addBillPayeeAction` and `billPayAction`).
 *
 * A payment is never posted here. It creates a bill_payments row and one PENDING_APPROVAL payment
 * transaction, sharing the confirmation number as its reference, so it follows the same approval rules
 * as every other payment: immediate in Normal mode, scheduled in Real-life mode.
 */
final class BillPay
{
    public const CATEGORIES = ['UTILITIES', 'HOUSING', 'HEALTH', 'OTHER'];

    /** @return array{id:int} */
    public static function addPayee(int $userId, string $name, string $category, string $accountNumber): array
    {
        $name = trim((string) preg_replace('/\s+/u', ' ', $name));
        $digits = preg_replace('/\D/', '', $accountNumber) ?? '';
        if (mb_strlen($name) < 2 || mb_strlen($name) > 120) {
            throw new PaymentException('payee-name');
        }
        if (strlen($digits) < 4 || strlen($digits) > 34) {
            throw new PaymentException('payee-account');
        }
        if (!in_array($category, self::CATEGORIES, true)) {
            $category = 'OTHER';
        }
        Db::run(
            'INSERT INTO bill_payees (user_id, name, category, account_mask, encrypted_account_number) VALUES (?, ?, ?, ?, ?)',
            [$userId, $name, $category, '•••• ' . substr($digits, -4), Crypto::encrypt($digits, Crypto::key())]
        );
        return ['id' => (int) Db::pdo()->lastInsertId()];
    }

    /** @return array{confirmation:string,amount:int} */
    public static function pay(int $userId, string $payeeId, string $accountId, string $amountText, string $scheduledText, string $frequency, string $memo, DateTimeImmutable $now): array
    {
        if (!ctype_digit($payeeId)) {
            throw new PaymentException('payee');
        }
        if (!ctype_digit($accountId)) {
            throw new PaymentException('account');
        }
        $amount = Money::parse($amountText);
        if ($amount === null || $amount <= 0) {
            throw new PaymentException('amount');
        }
        $scheduled = self::parseDate($scheduledText !== '' ? $scheduledText : $now->format('Y-m-d'));
        if ($scheduled === null || $scheduled < $now->setTimezone(new DateTimeZone('UTC'))->setTime(0, 0)) {
            throw new PaymentException('bill-date');
        }
        $freq = $frequency === 'MONTHLY' ? 'MONTHLY' : 'ONCE';
        $memo = mb_substr(trim($memo), 0, 500);
        $confirmation = strtoupper('bp_' . bin2hex(random_bytes(6)));

        return Db::transaction(function () use ($userId, $payeeId, $accountId, $amount, $scheduled, $freq, $memo, $confirmation): array {
            $payee = Db::one('SELECT id, name, category FROM bill_payees WHERE id = ? AND user_id = ? FOR UPDATE', [(int) $payeeId, $userId]);
            if ($payee === null) {
                throw new PaymentException('payee');
            }
            $account = Db::one(
                "SELECT a.id, a.balance, a.status FROM accounts a JOIN users u ON u.id = a.user_id
                 WHERE a.id = ? AND a.user_id = ? AND u.enrollment_status = 'APPROVED' FOR UPDATE",
                [(int) $accountId, $userId]
            );
            if ($account === null || $account['status'] !== 'ACTIVE') {
                throw new PaymentException('account');
            }
            AccountHolds::assertNotHeld((int) $account['id']);
            if (Payments::availableCents((int) $account['id']) < $amount) {
                throw new PaymentException('insufficient');
            }
            Db::run(
                'INSERT INTO bill_payments (user_id, payee_id, account_id, amount, scheduled_for, frequency, memo, status, confirmation_number) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [$userId, $payee['id'], $account['id'], $amount, $scheduled->format('Y-m-d'), $freq, $memo !== '' ? $memo : null, 'PENDING_APPROVAL', $confirmation]
            );
            Db::run(
                "INSERT INTO transactions (account_id, amount, type, category, description, counterparty, payment_method, status, reference)
                 VALUES (?, ?, 'PAYMENT', ?, ?, ?, 'BILL_PAY', 'PENDING_APPROVAL', ?)",
                [$account['id'], -$amount, $payee['category'], $payee['name'], $payee['name'], $confirmation]
            );
            return ['confirmation' => $confirmation, 'amount' => $amount];
        });
    }

    private static function parseDate(string $value): ?DateTimeImmutable
    {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return null;
        }
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone('UTC'));
        return $d === false || $d->format('Y-m-d') !== $value ? null : $d;
    }
}
