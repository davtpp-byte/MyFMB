<?php
declare(strict_types=1);

namespace Fmb;

use DateTimeImmutable;

/**
 * External (linked) destinations: port of addExternalAccountAction, verifyExternalAccountAction,
 * reviewExternalAccountAction and withdrawAction in src/lib/actions.ts and admin-actions.ts.
 *
 * - Only the last four digits of an account number are stored. The routing number is checked, never stored.
 * - Microdeposits are SIMULATED. Two amounts are generated here and shown to the administrator, who shares
 *   them with the customer. No deposit is sent to any bank. Amounts are never written to logs, audit detail
 *   or Telegram.
 * - A destination can be used for a withdrawal only once it is VERIFIED. A withdrawal is never posted here:
 *   it waits for administrator approval, like every other payment.
 * - Five wrong attempts end a challenge. The administrator can issue a new one; the old amounts are discarded.
 */
final class LinkedAccounts
{
    public const MAX_PER_USER = 5;
    public const MAX_ATTEMPTS = 5;
    public const CHALLENGE_DAYS = 7;
    /** Amounts are whole cents between $0.01 and $0.99, as the customer page states. */
    public const AMOUNT_MIN = 1;
    public const AMOUNT_MAX = 99;

    /** @return array{id:int} */
    public static function add(int $userId, string $institution, string $nickname, string $accountType, string $accountNumber, string $routingNumber): array
    {
        $institution = self::clean($institution);
        $nickname = self::clean($nickname);
        if (mb_strlen($institution) < 2 || mb_strlen($institution) > 80 || self::longNumber($institution)) {
            throw new PaymentException('external-institution');
        }
        if (mb_strlen($nickname) < 2 || mb_strlen($nickname) > 60 || self::longNumber($nickname)) {
            throw new PaymentException('external-nickname');
        }
        if (!in_array($accountType, ['CHECKING', 'SAVINGS'], true)) {
            throw new PaymentException('external-type');
        }
        if (!preg_match('/^\d{4,17}$/', $accountNumber)) {
            throw new PaymentException('external-account');
        }
        if (!preg_match('/^\d{9}$/', $routingNumber)) {
            throw new PaymentException('external-routing');
        }
        $count = (int) (Db::one('SELECT COUNT(*) AS n FROM external_accounts WHERE user_id = ?', [$userId])['n'] ?? 0);
        if ($count >= self::MAX_PER_USER) {
            throw new PaymentException('external-limit');
        }
        $mask = substr($accountNumber, -4);
        $duplicate = Db::one(
            'SELECT id FROM external_accounts WHERE user_id = ? AND institution_name = ? AND nickname = ? AND account_mask = ? LIMIT 1',
            [$userId, $institution, $nickname, $mask]
        );
        if ($duplicate !== null) {
            throw new PaymentException('external-duplicate');
        }
        Db::run(
            "INSERT INTO external_accounts (user_id, institution_name, nickname, account_type, account_mask, status) VALUES (?, ?, ?, ?, ?, 'PENDING_APPROVAL')",
            [$userId, $institution, $nickname, $accountType, $mask]
        );
        return ['id' => (int) Db::pdo()->lastInsertId()];
    }

    /**
     * Administrator starts a verification challenge. Allowed for a pending destination, or to issue a new
     * challenge after the previous one expired or used up its attempts.
     *
     * @return string notice code
     */
    public static function issueChallenge(int $actorId, int $externalId, DateTimeImmutable $now): string
    {
        $first = random_int(self::AMOUNT_MIN, self::AMOUNT_MAX);
        do {
            $second = random_int(self::AMOUNT_MIN, self::AMOUNT_MAX);
        } while ($second === $first);
        $when = $now->format('Y-m-d H:i:s.u');
        $expires = $now->modify('+' . self::CHALLENGE_DAYS . ' days')->format('Y-m-d H:i:s.u');
        $updated = Db::run(
            "UPDATE external_accounts SET status = 'CHALLENGE_ACTIVE', microdeposit_amount1 = ?, microdeposit_amount2 = ?,
                    microdeposit_expires_at = ?, microdeposit_attempts = 0, reviewed_by_id = ?, reviewed_at = ?
             WHERE id = ? AND (status = 'PENDING_APPROVAL'
                    OR (status = 'CHALLENGE_ACTIVE' AND (microdeposit_expires_at < ? OR microdeposit_attempts >= ?)))",
            [$first, $second, $expires, $actorId, $when, $externalId, $when, self::MAX_ATTEMPTS]
        )->rowCount();
        return $updated === 1 ? 'challenge-issued' : 'external-unavailable';
    }

    /** @return string notice code */
    public static function reject(int $actorId, int $externalId, DateTimeImmutable $now): string
    {
        $updated = Db::run(
            "UPDATE external_accounts SET status = 'REJECTED', microdeposit_amount1 = NULL, microdeposit_amount2 = NULL,
                    reviewed_by_id = ?, reviewed_at = ?
             WHERE id = ? AND status IN ('PENDING_APPROVAL', 'CHALLENGE_ACTIVE')",
            [$actorId, $now->format('Y-m-d H:i:s.u'), $externalId]
        )->rowCount();
        return $updated === 1 ? 'external-rejected' : 'external-unavailable';
    }

    /**
     * Customer enters the two amounts. Verified only on an exact match, in either order.
     * A wrong answer is recorded even though the response is an error, so the attempt count survives.
     *
     * @return string 'verified' | 'microdeposit-mismatch' | 'microdeposit-attempts'
     * @throws PaymentException for refusals that change nothing (unavailable, expired, malformed input)
     */
    public static function verify(int $userId, int $externalId, string $first, string $second, DateTimeImmutable $now): string
    {
        $a1 = Money::parse($first);
        $a2 = Money::parse($second);
        $code = Db::transaction(function () use ($userId, $externalId, $a1, $a2, $now): string {
            $row = Db::one(
                "SELECT id, microdeposit_amount1, microdeposit_amount2, microdeposit_expires_at, microdeposit_attempts
                 FROM external_accounts WHERE id = ? AND user_id = ? AND status = 'CHALLENGE_ACTIVE' FOR UPDATE",
                [$externalId, $userId]
            );
            if ($row === null) {
                throw new PaymentException('external-unavailable');
            }
            if (Db::ts((string) $row['microdeposit_expires_at']) <= $now->getTimestamp()) {
                throw new PaymentException('microdeposit-expired');
            }
            if ((int) $row['microdeposit_attempts'] >= self::MAX_ATTEMPTS) {
                return 'microdeposit-attempts';
            }
            if ($a1 === null || $a2 === null || !self::inRange($a1) || !self::inRange($a2)) {
                throw new PaymentException('microdeposit-format');
            }
            $expected1 = (int) $row['microdeposit_amount1'];
            $expected2 = (int) $row['microdeposit_amount2'];
            if (self::amountsMatch($a1, $a2, $expected1, $expected2)) {
                Db::run(
                    "UPDATE external_accounts SET status = 'VERIFIED', verified_at = ?, microdeposit_amount1 = NULL, microdeposit_amount2 = NULL WHERE id = ?",
                    [$now->format('Y-m-d H:i:s.u'), $externalId]
                );
                return 'verified';
            }
            $attempts = (int) $row['microdeposit_attempts'] + 1;
            Db::run('UPDATE external_accounts SET microdeposit_attempts = ? WHERE id = ?', [$attempts, $externalId]);
            return $attempts >= self::MAX_ATTEMPTS ? 'microdeposit-attempts' : 'microdeposit-mismatch';
        });
        return $code;
    }

    /**
     * Customer withdraws to one of their verified destinations. Creates a PENDING_APPROVAL withdrawal.
     *
     * @return string the payment reference
     */
    public static function withdraw(int $userId, string $accountId, string $destinationId, string $amountText, string $method, DateTimeImmutable $now): string
    {
        if (!ctype_digit($accountId)) {
            throw new PaymentException('account');
        }
        if (!ctype_digit($destinationId)) {
            throw new PaymentException('destination');
        }
        if (!in_array($method, ['ACH', 'WIRE'], true)) {
            throw new PaymentException('withdraw-method');
        }
        $amount = Money::parse($amountText);
        if ($amount === null || $amount <= 0) {
            throw new PaymentException('amount');
        }
        $reference = 'ext_' . bin2hex(random_bytes(8));
        return Db::transaction(function () use ($userId, $accountId, $destinationId, $amount, $method, $reference): string {
            $account = Db::one(
                "SELECT a.id, a.status FROM accounts a JOIN users u ON u.id = a.user_id
                 WHERE a.id = ? AND a.user_id = ? AND u.enrollment_status = 'APPROVED' FOR UPDATE",
                [(int) $accountId, $userId]
            );
            if ($account === null || $account['status'] !== 'ACTIVE') {
                throw new PaymentException('account');
            }
            AccountHolds::assertNotHeld((int) $account['id']);
            $destination = Db::one(
                "SELECT institution_name, account_mask FROM external_accounts WHERE id = ? AND user_id = ? AND status = 'VERIFIED'",
                [(int) $destinationId, $userId]
            );
            if ($destination === null) {
                throw new PaymentException('destination');
            }
            if (Payments::availableCents((int) $account['id']) < $amount) {
                throw new PaymentException('insufficient');
            }
            $counterparty = $destination['institution_name'] . ' · •••• ' . $destination['account_mask'];
            Db::run(
                "INSERT INTO transactions (account_id, amount, type, category, description, counterparty, payment_method, status, reference)
                 VALUES (?, ?, 'WITHDRAWAL', 'TRANSFER', 'External transfer', ?, ?, 'PENDING_APPROVAL', ?)",
                [(int) $account['id'], -$amount, $counterparty, $method, $reference]
            );
            return $reference;
        });
    }

    /** @return list<array<string,mixed>> */
    public static function listFor(int $userId): array
    {
        return Db::all(
            'SELECT id, institution_name, nickname, account_type, account_mask, status, microdeposit_expires_at, microdeposit_attempts, created_at
             FROM external_accounts WHERE user_id = ? ORDER BY created_at DESC, id DESC LIMIT 50',
            [$userId]
        );
    }

    /** Pure: the two entered amounts match the two issued amounts in either order. */
    public static function amountsMatch(int $entered1, int $entered2, int $issued1, int $issued2): bool
    {
        return ($entered1 === $issued1 && $entered2 === $issued2) || ($entered1 === $issued2 && $entered2 === $issued1);
    }

    public static function inRange(int $cents): bool
    {
        return $cents >= self::AMOUNT_MIN && $cents <= self::AMOUNT_MAX;
    }

    /** Collapses whitespace and trims. */
    private static function clean(string $value): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $value));
    }

    /** Matches a run of seven or more digits once spaces and hyphens are removed (not allowed in names). */
    private static function longNumber(string $value): bool
    {
        return (bool) preg_match('/\d{7,}/', str_replace([' ', '-'], '', $value));
    }
}
