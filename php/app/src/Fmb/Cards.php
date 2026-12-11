<?php
declare(strict_types=1);

namespace Fmb;

/**
 * Debit and credit cards (port of `toggleCardAction` and `updateCardLimitAction`).
 * Every operation checks that the card belongs to an account owned by the signed-in customer.
 */
final class Cards
{
    /** @return list<array<string,mixed>> */
    public static function forUser(int $userId): array
    {
        return Db::all(
            "SELECT c.id, c.last4, c.brand, c.kind, c.status, c.daily_limit, c.spent_today, c.credit_limit,
                    a.id AS account_id, a.name AS account_name, a.type AS account_type, a.balance AS account_balance
             FROM cards c JOIN accounts a ON a.id = c.account_id
             WHERE a.user_id = ? AND c.status <> 'CLOSED' ORDER BY c.created_at, c.id",
            [$userId]
        );
    }

    /** Freezes an active card, or unfreezes a frozen one. @return string the new status */
    public static function toggle(int $userId, string $cardId): string
    {
        $card = self::owned($userId, $cardId);
        $next = $card['status'] === 'FROZEN' ? 'ACTIVE' : 'FROZEN';
        Db::run('UPDATE cards SET status = ? WHERE id = ?', [$next, (int) $card['id']]);
        return $next;
    }

    /** Sets the daily spending limit, in cents. */
    public static function setDailyLimit(int $userId, string $cardId, string $amountText): int
    {
        $card = self::owned($userId, $cardId);
        $limit = Money::parse($amountText);
        if ($limit === null || $limit <= 0) {
            throw new PaymentException('card-limit');
        }
        Db::run('UPDATE cards SET daily_limit = ? WHERE id = ?', [$limit, (int) $card['id']]);
        return $limit;
    }

    /** @return array<string,mixed> */
    private static function owned(int $userId, string $cardId): array
    {
        if (!ctype_digit($cardId)) {
            throw new PaymentException('card-not-found');
        }
        $card = Db::one(
            "SELECT c.id, c.status FROM cards c JOIN accounts a ON a.id = c.account_id
             WHERE c.id = ? AND a.user_id = ? AND c.status <> 'CLOSED'",
            [(int) $cardId, $userId]
        );
        if ($card === null) {
            throw new PaymentException('card-not-found');
        }
        return $card;
    }
}
