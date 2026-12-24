<?php
declare(strict_types=1);

namespace Fmb;

use DateTimeImmutable;

/**
 * Money requests between FMB customers (port of `requestMoneyAction`, `payMoneyRequestAction` and
 * `closeMoneyRequestAction`). A request is OPEN until the recipient pays it (PENDING_APPROVAL, both legs
 * waiting for review), the recipient declines it (DECLINED) or the requester cancels it (CANCELED).
 */
final class MoneyRequests
{
    /** @return array{id:int,reference:string} */
    public static function create(int $requesterId, string $accountId, string $recipientEmail, string $amountText, string $memo, DateTimeImmutable $now): array
    {
        if (!ctype_digit($accountId)) {
            throw new PaymentException('account');
        }
        $amount = Money::parse($amountText);
        if ($amount === null || $amount <= 0) {
            throw new PaymentException('request-amount');
        }
        $email = strtolower(trim($recipientEmail));
        $account = Db::one(
            "SELECT id, status FROM accounts WHERE id = ? AND user_id = ?",
            [(int) $accountId, $requesterId]
        );
        if ($account === null || $account['status'] !== 'ACTIVE') {
            throw new PaymentException('account');
        }
        $recipient = $email === '' ? null : Db::one(
            "SELECT id FROM users WHERE LOWER(email) = ? AND role = 'CUSTOMER' AND enrollment_status = 'APPROVED'",
            [$email]
        );
        if ($recipient === null || (int) $recipient['id'] === $requesterId) {
            throw new PaymentException('request-recipient');
        }
        $reference = 'req_' . bin2hex(random_bytes(8));
        $memo = trim($memo);
        return Db::transaction(fn (): array => self::insert($requesterId, (int) $recipient['id'], $email, (int) $account['id'], $amount, $memo, $reference, $now));
    }

    /** @return array{id:int,reference:string} */
    private static function insert(int $requesterId, int $recipientId, string $email, int $accountId, int $amount, string $memo, string $reference, DateTimeImmutable $now): array
    {
        Db::run(
            "INSERT INTO money_requests (requester_id, recipient_id, recipient_email, account_id, amount, memo, reference, status, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, 'OPEN', ?, ?)",
            [$requesterId, $recipientId, $email, $accountId, $amount, $memo === '' ? null : mb_substr($memo, 0, 120), $reference, $now->format('Y-m-d H:i:s.u'), $now->format('Y-m-d H:i:s.u')]
        );
        return ['id' => (int) Db::pdo()->lastInsertId(), 'reference' => $reference];
    }

    /** Pays an open request from one of the recipient's accounts. Both legs wait for review. */
    public static function pay(int $recipientId, int $requestId, string $fromId, DateTimeImmutable $now): string
    {
        if (!ctype_digit($fromId)) {
            throw new PaymentException('account');
        }
        return Db::transaction(function () use ($recipientId, $requestId, $fromId, $now): string {
            $request = Db::one(
                "SELECT r.id, r.requester_id, r.account_id, r.amount, r.reference, r.status, r.recipient_id, u.email AS requester_email, u.first_name AS requester_first, u.last_name AS requester_last
                 FROM money_requests r JOIN users u ON u.id = r.requester_id
                 WHERE r.id = ? AND r.recipient_id = ? AND r.status = 'OPEN' FOR UPDATE",
                [$requestId, $recipientId]
            );
            if ($request === null) {
                throw new PaymentException('request-unavailable');
            }
            $from = Db::one(
                "SELECT a.id, a.status, a.balance FROM accounts a JOIN users u ON u.id = a.user_id
                 WHERE a.id = ? AND a.user_id = ? AND u.enrollment_status = 'APPROVED' FOR UPDATE",
                [(int) $fromId, $recipientId]
            );
            if ($from === null || $from['status'] !== 'ACTIVE') {
                throw new PaymentException('account');
            }
            AccountHolds::assertNotHeld((int) $from['id']);
            $amount = (int) $request['amount'];
            if (Payments::availableCents((int) $from['id']) < $amount) {
                throw new PaymentException('insufficient');
            }
            $target = Db::one("SELECT id, status FROM accounts WHERE id = ?", [(int) $request['account_id']]);
            if ($target === null || $target['status'] !== 'ACTIVE') {
                throw new PaymentException('destination');
            }
            $me = Db::one('SELECT email, first_name, last_name FROM users WHERE id = ?', [$recipientId]);
            if ($me === null) {
                throw new PaymentException('account');
            }
            $reference = (string) $request['reference'];
            Db::run(
                "INSERT INTO transactions (account_id, amount, type, category, description, counterparty, payment_method, status, reference)
                 VALUES (?, ?, 'TRANSFER_OUT', 'TRANSFER', 'Money request payment', ?, 'QUICK_PAY', 'PENDING_APPROVAL', ?)",
                [(int) $from['id'], -$amount, (string) $request['requester_email'], $reference]
            );
            Db::run(
                "INSERT INTO transactions (account_id, amount, type, category, description, counterparty, payment_method, status, reference)
                 VALUES (?, ?, 'TRANSFER_IN', 'TRANSFER', 'Money request payment', ?, 'QUICK_PAY', 'PENDING_APPROVAL', ?)",
                [(int) $target['id'], $amount, (string) $me['email'], $reference]
            );
            Db::run("UPDATE money_requests SET status = 'PENDING_APPROVAL', updated_at = ? WHERE id = ?", [$now->format('Y-m-d H:i:s.u'), $requestId]);
            return $reference;
        });
    }

    /** Declines (recipient side) or cancels (requester side) an open request. Returns false if none matched. */
    public static function close(int $userId, int $requestId, string $side, DateTimeImmutable $now): bool
    {
        return Db::transaction(function () use ($userId, $requestId, $side, $now): bool {
            $row = Db::one("SELECT id, requester_id, recipient_id FROM money_requests WHERE id = ? AND status = 'OPEN' FOR UPDATE", [$requestId]);
            if ($row === null || ((int) $row['recipient_id'] !== $userId && (int) $row['requester_id'] !== $userId)) {
                return false;
            }
            $status = $side === 'requester' ? 'CANCELED' : 'DECLINED';
            Db::run('UPDATE money_requests SET status = ?, updated_at = ? WHERE id = ?', [$status, $now->format('Y-m-d H:i:s.u'), $requestId]);
            return true;
        });
    }

    /** @return array{incoming:list<array<string,mixed>>,outgoing:list<array<string,mixed>>} */
    public static function listFor(int $userId): array
    {
        $incoming = Db::all(
            'SELECT r.id, r.reference, r.amount, r.memo, r.status, r.created_at, u.first_name, u.last_name, u.email
             FROM money_requests r JOIN users u ON u.id = r.requester_id
             WHERE r.recipient_id = ? ORDER BY r.created_at DESC, r.id DESC LIMIT 15',
            [$userId]
        );
        $outgoing = Db::all(
            'SELECT r.id, r.reference, r.amount, r.memo, r.status, r.created_at, r.recipient_email, u.first_name, u.last_name, a.name AS account_name
             FROM money_requests r JOIN users u ON u.id = r.recipient_id JOIN accounts a ON a.id = r.account_id
             WHERE r.requester_id = ? ORDER BY r.created_at DESC, r.id DESC LIMIT 15',
            [$userId]
        );
        return ['incoming' => $incoming, 'outgoing' => $outgoing];
    }
}
