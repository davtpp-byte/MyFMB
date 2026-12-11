<?php
declare(strict_types=1);

namespace Fmb\History;

use Fmb\Products;

/**
 * Port of src/lib/product-history.ts: generated activity for additional products (business accounts,
 * extra savings, money market, CDs, everyday checking, credit cards). Kept separate from the reconciled
 * personal checking/savings history. Output is verified against php/tests/fixtures/history-golden.json.
 */
final class ProductHistory
{
    private const CLIENTS = ['Harbor Logistics LLC', 'North Shore Clinics', 'Lakeside Bakery', 'Prairie Software', 'Cinder & Co.'];
    private const VENDORS = ['Office Depot', 'Staples', 'UPS Store', 'QuickBooks Payroll', 'Gusto', 'AWS', 'Square'];
    private const CARD_SPEND = ['United Airlines', 'Starbucks', 'Amazon Business', 'Shell', 'Hilton Hotels', 'Office Depot', 'Uber'];

    public static function openingDescriptionFor(string $productCode): string
    {
        $product = Products::byCode($productCode);
        return $product !== null ? 'Opening deposit — ' . $product['name'] : 'Opening deposit — additional account';
    }

    /**
     * @return list<array<string,mixed>> events sorted by time, each with ts (Unix seconds)
     */
    public static function generate(string $userKey, string $productCode, int $through): array
    {
        $product = Products::byCode($productCode);
        if ($product === null) {
            return [];
        }
        $rng = new Rng(Rng::hashSeed('vela-product-history:' . $productCode . ':' . mb_strtolower($userKey, 'UTF-8')));
        $events = [];
        $push = static function (array $e) use (&$events, $through): void {
            if ($e['ts'] > $through) {
                return;
            }
            if (!$e['opening'] && $e['ts'] < Generator::HISTORY_START) {
                return;
            }
            $events[] = $e;
        };
        $ev = static fn (int $ts, int $amount, string $type, string $category, string $description, ?string $counterparty = null, ?string $paymentMethod = null, bool $internal = false, bool $opening = false): array => [
            'account' => 'CHECKING', 'ts' => $ts, 'amount' => $amount, 'type' => $type, 'category' => $category,
            'description' => $description, 'counterparty' => $counterparty, 'paymentMethod' => $paymentMethod,
            'internal' => $internal, 'opening' => $opening,
        ];
        $jitter = static function (Rng $rng, int $base, float $spread = 0.15): int {
            return max(1, (int) floor($base * (1 - $spread + $rng->next() * $spread * 2) + 0.5));
        };

        $opening = self::openingDescriptionFor($productCode);
        $openingAmount = match ($productCode) {
            'BUSINESS_CHECKING' => 7_500_000,
            'BUSINESS_SAVINGS' => 1_500_000,
            'MONEY_MARKET' => 2_500_000,
            'CD_12' => 1_000_000,
            'HIGH_YIELD_SAVINGS' => 250_000,
            'CREDIT_CASH_REWARDS', 'CREDIT_TRAVEL' => 0,
            default => 500_000,
        };
        if ($openingAmount > 0) {
            $push($ev(Generator::HISTORY_START, $openingAmount, 'DEPOSIT', 'TRANSFER', $opening, 'External bank ••1234', 'ACH', false, true));
        }

        $months = self::monthsThrough($through);

        if ($productCode === 'BUSINESS_CHECKING') {
            foreach ($months as [$y, $m]) {
                $push($ev(Generator::at($y, $m, 4, 9), $jitter($rng, 1_150_000, 0.2), 'DEPOSIT', 'INCOME',
                    'Client payment — ' . $rng->pick(self::CLIENTS), $rng->pick(self::CLIENTS), 'ACH'));
                $push($ev(Generator::at($y, $m, 18, 9), $jitter($rng, 880_000, 0.2), 'DEPOSIT', 'INCOME',
                    'Client payment — ' . $rng->pick(self::CLIENTS), $rng->pick(self::CLIENTS), 'ACH'));
                $push($ev(Generator::at($y, $m, 1, 8), -$jitter($rng, 320_000, 0.05), 'PAYMENT', 'HOUSING',
                    'Commercial rent — River North Plaza', 'River North Plaza LLC', 'BILL_PAY'));
                $push($ev(Generator::at($y, $m, 15, 10), -$jitter($rng, 640_000, 0.08), 'PAYMENT', 'OTHER',
                    'Payroll — Gusto', 'Gusto', 'ACH'));
                $push($ev(Generator::at($y, $m, 12, 13), -$jitter($rng, 45_000, 0.3), 'CARD_PURCHASE', 'SHOPPING',
                    $rng->pick(self::VENDORS), 'FMB debit card'));
                $push($ev(Generator::at($y, $m, 22, 11), -$jitter($rng, 28_000, 0.25), 'PAYMENT', 'UTILITIES',
                    $rng->pick(['ComEd', 'Xfinity Business', 'AT&T Business']), 'ACH debit', 'ACH'));
            }
        } elseif (in_array($productCode, ['BUSINESS_SAVINGS', 'HIGH_YIELD_SAVINGS', 'MONEY_MARKET'], true)) {
            foreach ($months as [$y, $m]) {
                if ($m % 2 === 0 && $productCode !== 'HIGH_YIELD_SAVINGS') {
                    $push($ev(Generator::at($y, $m, 28, 16), $jitter($rng, 80_000, 0.2), 'TRANSFER_IN', 'SAVINGS',
                        'Reserve transfer', 'From operating account', 'INTERNAL', true));
                }
                $interestTs = Generator::at($y, $m + 1, 0, 6);
                $push($ev($interestTs, $jitter($rng, $productCode === 'MONEY_MARKET' ? 8_000 : 4_500, 0.15), 'INTEREST', 'INCOME',
                    'Interest payment', 'FMB', 'ACH'));
            }
        } elseif ($productCode === 'CD_12') {
            foreach ($months as [$y, $m]) {
                $push($ev(Generator::at($y, $m + 1, 0, 6), $jitter($rng, 3_300, 0.05), 'INTEREST', 'INCOME',
                    'CD interest payment', 'FMB', 'ACH'));
            }
        } elseif ($productCode === 'EVERYDAY_CHECKING') {
            foreach ($months as [$y, $m]) {
                $push($ev(Generator::at($y, $m, 7, 9), $jitter($rng, 180_000, 0.15), 'DEPOSIT', 'INCOME',
                    'External deposit', 'External bank ••1234', 'ACH'));
                $push($ev(Generator::at($y, $m, 11, 13), -$jitter($rng, 22_000, 0.3), 'CARD_PURCHASE', 'FOOD',
                    $rng->pick(['Whole Foods Market', 'Chipotle', 'Starbucks']), 'FMB debit card'));
                $push($ev(Generator::at($y, $m, 21, 14), -$jitter($rng, 35_000, 0.3), 'CARD_PURCHASE', 'SHOPPING',
                    $rng->pick(['Amazon', 'Target', 'Apple Store']), 'FMB debit card'));
            }
        } elseif ($product['kind'] === 'CREDIT_CARD') {
            foreach ($months as [$y, $m]) {
                $spend = $jitter($rng, 42_000, 0.35);
                $push($ev(Generator::at($y, $m, 8, 15), -$spend, 'CARD_PURCHASE', 'SHOPPING',
                    $rng->pick(self::CARD_SPEND), 'FMB credit card'));
                $extra = $jitter($rng, 18_000, 0.4);
                $push($ev(Generator::at($y, $m, 19, 16), -$extra, 'CARD_PURCHASE', 'FOOD',
                    $rng->pick(['Sweetgreen', 'Shake Shack', 'Starbucks']), 'FMB credit card'));
                $payment = self::jsRound(($spend + $extra) * (0.72 + $rng->next() * 0.2));
                $push($ev(Generator::at($y, $m, 27, 9), $payment, 'PAYMENT', 'TRANSFER',
                    'Automatic payment from Everyday Checking', 'Everyday Checking', 'INTERNAL'));
            }
        }

        // Stable sort by time (PHP 8+ sort is stable, as is JavaScript's Array.prototype.sort).
        usort($events, static fn (array $a, array $b): int => $a['ts'] <=> $b['ts']);
        return array_values(array_filter($events, static fn (array $e): bool => $e['ts'] <= $through));
    }

    /** Year/zero-based month pairs from January 2023 through the month of $through, as monthsThrough() in TS. */
    private static function monthsThrough(int $through): array
    {
        $out = [];
        $endYear = (int) gmdate('Y', $through);
        for ($y = 2023; $y <= $endYear; $y++) {
            for ($m = 0; $m < 12; $m++) {
                if (Generator::at($y, $m, 1, 0) > $through) {
                    return $out;
                }
                $out[] = [$y, $m];
            }
        }
        return $out;
    }

    /** Math.round for the positive values used here (half rounds up). */
    private static function jsRound(float $x): int
    {
        return (int) floor($x + 0.5);
    }
}
