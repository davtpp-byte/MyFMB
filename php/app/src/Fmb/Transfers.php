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
}
