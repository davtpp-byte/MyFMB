<?php
declare(strict_types=1);

namespace Fmb;

/**
 * Mobile check deposit: port of mobileDepositAction in src/lib/actions.ts.
 *
 * SIMULATED: no check image is captured, uploaded, read or stored. The customer enters the amount and check
 * number; an administrator reviews the deposit in the approval queue, exactly like other pending credits.
 * The original page accepted images in the browser only; this port does not handle them at all.
 * The $5,000 limit is enforced on the server (the original enforced it only in the form).
 */
final class MobileDeposit
{
    public const MAX_CENTS = 500_000;

    /**
     * Shared input checks for the Review step and the submit step. Returns the amount in cents.
     *
     * @return int
     */
    public static function validate(string $accountId, string $amountText, string $checkNumber): int
    {
        if (!ctype_digit($accountId)) {
            throw new PaymentException('account');
        }
        $amount = Money::parse($amountText);
        if ($amount === null || $amount <= 0 || $amount > self::MAX_CENTS) {
            throw new PaymentException('deposit-amount');
        }
        if (!preg_match('/^[A-Za-z0-9-]{4,20}$/', trim($checkNumber))) {
            throw new PaymentException('check-number');
        }
        return $amount;
    }

    /** @return string the payment reference */
    public static function submit(int $userId, string $accountId, string $amountText, string $checkNumber): string
    {
        $amount = self::validate($accountId, $amountText, $checkNumber);
        $checkNumber = trim($checkNumber);
        $reference = 'mob_' . bin2hex(random_bytes(8));
        return Db::transaction(function () use ($userId, $accountId, $amount, $checkNumber, $reference): string {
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
                 VALUES (?, ?, 'DEPOSIT', 'TRANSFER', 'Mobile check deposit', ?, 'MOBILE_DEPOSIT', 'PENDING_APPROVAL', ?)",
                [(int) $account['id'], $amount, 'Check ' . $checkNumber, $reference]
            );
            return $reference;
        });
    }

    /** @return list<array<string,mixed>> */
    public static function activeAccounts(int $userId): array
    {
        return Db::all(
            "SELECT id, type, name, balance FROM accounts WHERE user_id = ? AND status = 'ACTIVE' ORDER BY created_at, id",
            [$userId]
        );
    }
}
