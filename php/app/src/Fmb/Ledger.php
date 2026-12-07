<?php
declare(strict_types=1);

namespace Fmb;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Ledger row display, mirroring src/components/transactions.tsx (TransactionRow, TransactionList) and
 * src/lib/external-account-display.ts. Times are shown in UTC (see dateTime()); amounts use Money::format
 * like formatCents.
 */
final class Ledger
{
    private const METHOD_LABELS = [
        'ACH' => 'ACH',
        'WIRE' => 'Wire',
        'BILL_PAY' => 'Bill Pay',
        'INTERNAL' => 'Internal',
        'QUICK_PAY' => 'Quick Pay',
        'MOBILE_DEPOSIT' => 'Mobile Deposit',
    ];

    /** Same rule as clean() in external-account-display.ts: collapse whitespace, reject long account-like numbers. */
    public static function clean(?string $value, string $fallback, int $max = 60): string
    {
        $text = (string) $value;
        // replaceLegacyBrand: longest phrases first, case-insensitive.
        $text = (string) preg_replace('/First Meridian\s+Bank/i', 'FMB', $text);
        $text = (string) preg_replace('/First Meridian\s+debit\s+card/i', 'FMB debit card', $text);
        $text = (string) preg_replace('/First Meridian/i', 'FMB', $text);
        $text = trim((string) preg_replace('/\s+/', ' ', $text));
        if ($text === '' || preg_match('/\d{7,}/', (string) preg_replace('/[\s-]/', '', $text)) === 1) {
            return $fallback;
        }
        return mb_substr($text, 0, $max);
    }

    public static function description(?string $value): string
    {
        return self::clean($value, 'Account activity', 90);
    }

    /**
     * The reference shown on a receipt: the transaction's reference, or its record id when it has none (original
     * transaction.reference ?? transaction.id). Record ids are storage keys and differ between the two apps.
     *
     * @param array<string,mixed> $txn
     */
    /**
     * Statement row order (original: getStatementsData sorts by createdAt ascending). Rows with the same timestamp,
     * such as the two legs of one transfer, keep the original's order, which is the later-recorded row first.
     *
     * @param array<string,mixed> $a
     * @param array<string,mixed> $b
     */
    public static function statementOrder(array $a, array $b): int
    {
        return strcmp((string) $a['created_at'], (string) $b['created_at']) ?: ((int) $b['id'] <=> (int) $a['id']);
    }

    public static function receiptReference(array $txn): string
    {
        $reference = $txn['reference'] ?? null;
        return $reference !== null && $reference !== '' ? (string) $reference : (string) $txn['id'];
    }

    public static function counterparty(?string $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        return self::clean($value, 'FMB', 90);
    }

    public static function methodLabel(?string $method): ?string
    {
        return $method !== null ? (self::METHOD_LABELS[$method] ?? null) : null;
    }

    public static function statusLabel(string $status): ?string
    {
        return match ($status) {
            'PENDING_APPROVAL' => 'Pending',
            'PROCESSING', 'PROCESSING_APPROVAL' => 'Processing',
            'REJECTED' => 'Not completed',
            'PENDING' => 'Pending',
            'FAILED' => 'Failed',
            'COMPLETED' => 'Posted',
            default => null,
        };
    }

    /**
     * "Nov 24, 2026 · 12:00 PM" (formatDateTime). Rendered in UTC: in the parity run the original's
     * ledger times came out in UTC, so PHP uses the same zone. Deployment-zone decision: see docs.
     */
    public static function dateTime(string $utc): string
    {
        $d = new DateTimeImmutable($utc, new DateTimeZone('UTC'));
        return $d->format('M j, Y') . ' · ' . $d->format('g:i A');
    }

    /** @param list<array<string,mixed>> $transactions */
    public static function list(array $transactions, bool $dense = false, string $emptyTitle = 'No transactions yet', string $emptyBody = 'Money movement will show up here.'): string
    {
        if ($transactions === []) {
            return '<div class="px-4 py-10 text-center"><p class="text-[13px] font-bold text-gray-700">' . e($emptyTitle)
                . '</p><p class="mt-1 text-[12px] text-gray-500">' . e($emptyBody) . '</p></div>';
        }
        $rows = '';
        foreach ($transactions as $tx) {
            $rows .= self::row($tx, $dense);
        }
        return '<div>' . $rows . '</div>';
    }

    /** @param array<string,mixed> $tx */
    public static function row(array $tx, bool $dense = false): string
    {
        $amount = (int) $tx['amount'];
        $credit = $amount > 0;
        $status = (string) $tx['status'];
        $statusLabel = self::statusLabel($status);
        $method = self::methodLabel($tx['payment_method'] ?? null);
        $counterparty = self::counterparty($tx['counterparty'] ?? null);
        if ($counterparty === null && preg_match('/^admin(?:ach|wire)_/i', (string) ($tx['reference'] ?? '')) === 1) {
            $counterparty = ($method ?? 'ACH') . ' credit';
        }
        $pad = $dense ? 'px-4 py-3' : 'px-5 py-4';

        $statusClass = $status === 'FAILED' || $status === 'REJECTED'
            ? 'text-bank-red'
            : ($status === 'PENDING_APPROVAL' || $status === 'PROCESSING_APPROVAL' ? 'text-amber-800' : 'text-gray-600');

        $meta = ($counterparty !== null ? e($counterparty) . ' · ' : '') . e(self::dateTime((string) $tx['created_at']));
        if ($statusLabel !== null) {
            $meta .= '<span class="ml-1.5 font-semibold ' . $statusClass . '">· ' . e($statusLabel) . '</span>';
        }

        $processing = '';
        if ($status === 'PROCESSING' && !empty($tx['scheduled_for'])) {
            $scheduled = new DateTimeImmutable((string) $tx['scheduled_for'], new DateTimeZone('UTC'));
            $delayed = !empty($tx['posting_error']) || $scheduled < new DateTimeImmutable('now', new DateTimeZone('UTC'));
            $text = $delayed
                ? 'Processing is delayed. Posting will be retried.'
                : 'Expected to post ' . BusinessCalendar::formatEastern($scheduled) . '.';
            $processing = '<p class="mt-1 text-[10.5px] text-gray-500">' . e($text) . '</p>';
        }

        $methodBadge = $method !== null
            ? '<span class="ml-1.5 inline-flex rounded-sm border border-gray-300 px-1.5 py-0.5 align-middle text-[9px] font-bold uppercase tracking-wide text-gray-600">' . e($method) . '</span>'
            : '';

        return '<div class="flex items-center justify-between gap-3 border-b border-gray-200 last:border-0 ' . $pad . '">'
            . '<div class="min-w-0 flex-1">'
            . '<p class="truncate text-[13px] font-medium text-gray-900">' . e(self::description($tx['description'] ?? null)) . $methodBadge . '</p>'
            . '<p class="mt-0.5 truncate text-[10.5px] text-gray-500">' . $meta . '</p>'
            . $processing
            . '</div>'
            . '<div class="shrink-0 text-right">'
            . '<p class="whitespace-nowrap text-[13px] font-medium tabular-nums ' . ($credit ? 'text-bank-blueDark' : 'text-gray-900') . '">' . e(Money::format($amount, true)) . '</p>'
            . '<a href="' . e(url('/transactions/' . (int) $tx['id'])) . '" data-receipt class="mt-1 inline-flex items-center gap-1 text-[10px] font-semibold text-bank-link underline underline-offset-2 hover:text-bank-blueDark">'
            . Icons::svg('FileText', 'h-3 w-3') . ' Receipt</a>'
            . '</div></div>';
    }
}
