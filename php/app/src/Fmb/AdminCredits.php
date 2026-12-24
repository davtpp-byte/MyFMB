<?php
declare(strict_types=1);

namespace Fmb;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Administrator-recorded incoming payments (port of `adminCreditAction`).
 *
 * A credit is never posted by the form itself. It is written as PENDING_APPROVAL deposit rows that
 * share one reference (adminach_ / adminwire_), so the approval queue reviews, approves, or declines
 * it like any other payment group. Approval posts admin credits immediately in both modes
 * (see Payments::needsSchedule). A bulk credit writes one row per approved customer's checking account.
 */
final class AdminCredits
{
    public const ALL_CUSTOMERS = 'ALL_CUSTOMERS';

    /** @return array{count:int,reference:string} */
    public static function submit(string $recipient, array $in, DateTimeImmutable $now): array
    {
        $method = (string) ($in['paymentMethod'] ?? '');
        if (!in_array($method, ['ACH', 'WIRE'], true)) {
            throw new PaymentException('credit-error');
        }
        $sender = self::cleanText((string) ($in['senderName'] ?? ''), 2, 65);
        $source = self::cleanText((string) ($in['sourceName'] ?? ''), 0, 80);
        $last4 = trim((string) ($in['sourceLast4'] ?? ''));
        if ($sender === null || $source === null || self::hasLongNumber($sender) || self::hasLongNumber($source)
            || ($last4 !== '' && !preg_match('/^\d{4}$/', $last4))) {
            throw new PaymentException('credit-error');
        }
        if (($in['confirm'] ?? '') !== 'yes') {
            throw new PaymentException('credit-confirm');
        }
        $bulk = $recipient === self::ALL_CUSTOMERS;
        if ($bulk && ($in['bulkConfirm'] ?? '') !== 'yes') {
            throw new PaymentException('credit-confirm');
        }
        $amount = Money::parse($in['amount'] ?? null);
        $activity = self::parseDate((string) ($in['activityDate'] ?? ''));
        if ($amount === null || $amount < 100 || $activity === null) {
            throw new PaymentException('credit-error');
        }
        $maxAmount = $method === 'WIRE' ? 1_000_000_000 : 10_000_000; // $10M wire, $100k ACH
        if ($amount > $maxAmount) {
            throw new PaymentException('credit-limit');
        }

        $targets = $bulk ? self::bulkTargets() : self::singleTarget($recipient);
        if ($targets === []) {
            throw new PaymentException('account');
        }

        $reference = ($method === 'ACH' ? 'adminach_' : 'adminwire_') . bin2hex(random_bytes(8));
        $counterparty = trim(implode(' · ', array_filter([
            $source ?: null,
            $last4 !== '' ? "•••• {$last4}" : null,
        ]))) ?: null;

        Db::transaction(function () use ($targets, $amount, $sender, $counterparty, $method, $reference, $activity): void {
            foreach ($targets as $accountId) {
                Db::run(
                    "INSERT INTO transactions (account_id, amount, type, category, description, counterparty, payment_method, status, reference, created_at)
                     VALUES (?, ?, 'DEPOSIT', 'TRANSFER', ?, ?, ?, 'PENDING_APPROVAL', ?, ?)",
                    [$accountId, $amount, $sender, $counterparty, $method, $reference, $activity->format('Y-m-d H:i:s.000000')]
                );
            }
        });

        return ['count' => count($targets), 'reference' => $reference];
    }

    /** @return int[] one active account id */
    private static function singleTarget(string $recipient): array
    {
        if (!ctype_digit($recipient)) {
            return [];
        }
        $row = Db::one(
            "SELECT a.id FROM accounts a JOIN users u ON u.id = a.user_id
             WHERE a.id = ? AND a.status = 'ACTIVE' AND u.role = 'CUSTOMER' AND u.enrollment_status = 'APPROVED' LIMIT 1",
            [(int) $recipient]
        );
        return $row === null ? [] : [(int) $row['id']];
    }

    /** @return int[] first active checking account of each approved customer */
    private static function bulkTargets(): array
    {
        $rows = Db::all(
            "SELECT a.id, a.user_id FROM accounts a JOIN users u ON u.id = a.user_id
             WHERE a.type = 'CHECKING' AND a.status = 'ACTIVE' AND u.role = 'CUSTOMER' AND u.enrollment_status = 'APPROVED'
             ORDER BY a.created_at ASC, a.id ASC"
        );
        $first = [];
        foreach ($rows as $r) {
            $first[(int) $r['user_id']] ??= (int) $r['id'];
        }
        return array_values($first);
    }

    private static function cleanText(string $value, int $min, int $max): ?string
    {
        $clean = trim((string) preg_replace('/\s+/u', ' ', $value));
        $len = mb_strlen($clean);
        // null = invalid (too short or too long); '' = optional and left empty.
        return $len < $min || $len > $max ? null : $clean;
    }

    private static function hasLongNumber(string $value): bool
    {
        return (bool) preg_match('/\d{7,}/', str_replace([' ', '-'], '', $value));
    }

    private static function parseDate(string $value): ?DateTimeImmutable
    {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return null;
        }
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone('UTC'));
        if ($d === false || $d->format('Y-m-d') !== $value) {
            return null;
        }
        return $d->setTime(12, 0);
    }
}
