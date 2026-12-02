<?php
declare(strict_types=1);

namespace Fmb;

use DateTimeImmutable;
use RuntimeException;

/**
 * Transfers between one customer's own accounts (port of `transferAction`).
 *
 * A transfer posts immediately and needs no approval, in both modes. Both legs are written in one
 * database transaction after both accounts are locked, and the source's available balance (posted
 * balance minus scheduled debits still held) must cover the amount.
 */
final class Transfers
{
    /** @return array{reference:string,amount:int} */
    public static function internal(int $userId, string $fromId, string $toId, string $amountText, DateTimeImmutable $now): array
    {
        $amount = Money::parse($amountText);
        if (!ctype_digit($fromId) || !ctype_digit($toId) || $fromId === $toId) {
            throw new PaymentException('transfer-accounts');
        }
        if ($amount === null || $amount <= 0) {
            throw new PaymentException('transfer-amount');
        }
        $reference = 'trf_' . bin2hex(random_bytes(8));

        return Db::transaction(function () use ($userId, $fromId, $toId, $amount, $now, $reference): array {
            // Lock both accounts in id order so two opposite transfers cannot deadlock.
            $ids = [(int) $fromId, (int) $toId];
            sort($ids);
            $locked = [];
            foreach ($ids as $id) {
                $row = Db::one(
                    "SELECT a.id, a.user_id, a.balance, a.status, a.name FROM accounts a
                     JOIN users u ON u.id = a.user_id
                     WHERE a.id = ? AND a.user_id = ? AND u.role = 'CUSTOMER' AND u.enrollment_status = 'APPROVED' FOR UPDATE",
                    [$id, $userId]
                );
                if ($row === null) {
                    throw new PaymentException('transfer-accounts');
                }
                $locked[$id] = $row;
            }
            $from = $locked[(int) $fromId];
            $to = $locked[(int) $toId];
            if ($from['status'] !== 'ACTIVE' || $to['status'] !== 'ACTIVE') {
                throw new PaymentException('account');
            }
            $available = (int) $from['balance'] - Payments::reservedCents((int) $from['id']);
            if ($available < $amount) {
                throw new PaymentException('insufficient');
            }
            if (!Money::fitsBalance((int) $to['balance'] + $amount)) {
                throw new PaymentException('balance-capacity');
            }

            $postedAt = $now->format('Y-m-d H:i:s.u');
            $fromBalance = (int) $from['balance'] - $amount;
            $toBalance = (int) $to['balance'] + $amount;
            Db::run('UPDATE accounts SET balance = ? WHERE id = ?', [$fromBalance, $from['id']]);
            Db::run('UPDATE accounts SET balance = ? WHERE id = ?', [$toBalance, $to['id']]);
            Db::run(
                "INSERT INTO transactions (account_id, amount, type, category, description, counterparty, payment_method, status, reference, posted_at, balance_after, created_at)
                 VALUES (?, ?, 'TRANSFER_OUT', 'TRANSFER', ?, ?, 'INTERNAL', 'COMPLETED', ?, ?, ?, ?)",
                [$from['id'], -$amount, 'Transfer to ' . $to['name'], 'To ' . $to['name'], $reference, $postedAt, $fromBalance, $postedAt]
            );
            Db::run(
                "INSERT INTO transactions (account_id, amount, type, category, description, counterparty, payment_method, status, reference, posted_at, balance_after, created_at)
                 VALUES (?, ?, 'TRANSFER_IN', 'TRANSFER', ?, ?, 'INTERNAL', 'COMPLETED', ?, ?, ?, ?)",
                [$to['id'], $amount, 'Transfer from ' . $from['name'], 'From ' . $from['name'], $reference, $postedAt, $toBalance, $postedAt]
            );
            return ['reference' => $reference, 'amount' => $amount];
        });
    }

    /**
     * Deposit request (port of `depositAction`): a DEPOSIT waiting for administrator approval. It does not
     * change the balance until approved. Source is one of the three options the form offers.
     */
    public static function depositRequest(int $userId, string $accountId, string $amountText, string $source, DateTimeImmutable $now): string
    {
        if (!ctype_digit($accountId)) {
            throw new PaymentException('account');
        }
        $amount = Money::parse($amountText);
        if ($amount === null || $amount <= 0) {
            throw new PaymentException('deposit-positive');
        }
        $sources = ['External bank ••1234', 'External bank ••5678', 'Payroll / Direct deposit'];
        $counterparty = in_array($source, $sources, true) ? $source : 'External bank ••1234';
        $reference = 'dep_' . bin2hex(random_bytes(8));

        return Db::transaction(function () use ($userId, $accountId, $amount, $counterparty, $reference): string {
            $account = Db::one(
                "SELECT a.id, a.status FROM accounts a JOIN users u ON u.id = a.user_id
                 WHERE a.id = ? AND a.user_id = ? AND u.enrollment_status = 'APPROVED' FOR UPDATE",
                [(int) $accountId, $userId]
            );
            if ($account === null || $account['status'] !== 'ACTIVE') {
                throw new PaymentException('account');
            }
            Db::run(
                "INSERT INTO transactions (account_id, amount, type, category, description, counterparty, payment_method, status, reference)
                 VALUES (?, ?, 'DEPOSIT', 'TRANSFER', 'Deposit', ?, 'ACH', 'PENDING_APPROVAL', ?)",
                [(int) $account['id'], $amount, $counterparty, $reference]
            );
            return $reference;
        });
    }

    /**
     * Quick Pay (port of `sendMoneyAction`): two legs, both PENDING_APPROVAL, sharing one reference. The
     * recipient must be another FMB customer with an active checking account. The sender's available balance
     * (posted minus scheduled debits still held) must cover the amount.
     */
    public static function quickPay(int $userId, string $fromId, string $recipientEmail, string $amountText, DateTimeImmutable $now): string
    {
        if (!ctype_digit($fromId)) {
            throw new PaymentException('transfer-accounts');
        }
        $amount = Money::parse($amountText);
        if ($amount === null || $amount <= 0) {
            throw new PaymentException('transfer-amount');
        }
        $email = strtolower(trim($recipientEmail));
        $reference = 'pay_' . bin2hex(random_bytes(8));

        return Db::transaction(function () use ($userId, $fromId, $email, $amount, $reference): string {
            $from = Db::one(
                "SELECT a.id, a.status FROM accounts a JOIN users u ON u.id = a.user_id
                 WHERE a.id = ? AND a.user_id = ? AND u.enrollment_status = 'APPROVED' FOR UPDATE",
                [(int) $fromId, $userId]
            );
            if ($from === null || $from['status'] !== 'ACTIVE') {
                throw new PaymentException('account');
            }
            if (Payments::availableCents((int) $from['id']) < $amount) {
                throw new PaymentException('insufficient');
            }
            $me = Db::one('SELECT first_name, last_name, email FROM users WHERE id = ?', [$userId]);
            $recipient = $email === '' ? null : Db::one(
                "SELECT id, first_name, last_name, email FROM users WHERE LOWER(email) = ? AND role = 'CUSTOMER' AND enrollment_status = 'APPROVED'",
                [$email]
            );
            if ($recipient === null || (int) $recipient['id'] === $userId || $me === null) {
                throw new PaymentException('recipient');
            }
            $target = Db::one(
                "SELECT id FROM accounts WHERE user_id = ? AND type = 'CHECKING' AND status = 'ACTIVE' ORDER BY created_at ASC, id ASC LIMIT 1",
                [(int) $recipient['id']]
            );
            if ($target === null) {
                throw new PaymentException('recipient-account');
            }
            Db::run(
                "INSERT INTO transactions (account_id, amount, type, category, description, counterparty, payment_method, status, reference)
                 VALUES (?, ?, 'TRANSFER_OUT', 'TRANSFER', ?, ?, 'QUICK_PAY', 'PENDING_APPROVAL', ?)",
                [(int) $from['id'], -$amount, 'Quick Pay to ' . $recipient['first_name'] . ' ' . $recipient['last_name'], $recipient['email'], $reference]
            );
            Db::run(
                "INSERT INTO transactions (account_id, amount, type, category, description, counterparty, payment_method, status, reference)
                 VALUES (?, ?, 'TRANSFER_IN', 'TRANSFER', ?, ?, 'QUICK_PAY', 'PENDING_APPROVAL', ?)",
                [(int) $target['id'], $amount, 'Quick Pay from ' . $me['first_name'] . ' ' . $me['last_name'], $me['email'], $reference]
            );
            return $reference;
        });
    }
}
