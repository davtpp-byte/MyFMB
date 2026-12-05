<?php
declare(strict_types=1);

namespace Fmb;

/**
 * Integer-cent money helpers. Parsing is string-based (no floats), so arithmetic stays exact.
 * Mirrors src/lib/money.ts parseCents/formatCents from the original app.
 */
final class Money
{
    /** Inclusive per-wire cap: $10,000,000.00. */
    public const WIRE_CAP_CENTS = 1_000_000_000;

    /** Signed 32-bit bounds used by the balance columns (kept from the original schema). */
    public const BALANCE_MIN = -2_147_483_648;
    public const BALANCE_MAX = 2_147_483_647;

    /** Parse "1,234.5", "$42", "-3.25" into integer cents; null when invalid. */
    public static function parse(mixed $input): ?int
    {
        if ($input === null) {
            return null;
        }
        $text = str_replace(['$', ',', ' ', "\t", "\n", "\r"], '', (string) $input);
        if (!preg_match('/^(-?)(\d{1,12})(?:\.(\d{1,2}))?$/', $text, $m)) {
            return null;
        }
        $whole = (int) $m[2];
        $frac = isset($m[3]) ? (int) str_pad($m[3], 2, '0') : 0;
        $cents = $whole * 100 + $frac;
        return $m[1] === '-' ? -$cents : $cents;
    }

    /** Format integer cents as "$1,234.56" or "-$1,234.56". */
    public static function format(int $cents, bool $sign = false): string
    {
        $abs = abs($cents);
        $body = number_format(intdiv($abs, 100)) . '.' . str_pad((string) ($abs % 100), 2, '0', STR_PAD_LEFT);
        if ($cents < 0) {
            return '-$' . $body;
        }
        return ($sign && $cents > 0) ? '+$' . $body : '$' . $body;
    }

    public static function fitsBalance(int $cents): bool
    {
        return $cents >= self::BALANCE_MIN && $cents <= self::BALANCE_MAX;
    }
}
