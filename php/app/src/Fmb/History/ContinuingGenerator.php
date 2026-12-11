<?php
declare(strict_types=1);

namespace Fmb\History;

/**
 * Port of generateContinuingHistory() in src/lib/history-continue.ts.
 *
 * Continues the same cadence after the fixed history ends (payroll, bills, sweeps, interest, spending).
 * Random draws follow the original order and are made for every month from Jan 2023, even when an
 * event falls outside the requested window, so any window yields the same values for the same date.
 * FICTIONAL demo activity.
 */
final class ContinuingGenerator
{
    private const EMPLOYERS = [
        'Northstar Labs Inc.', 'Quantum Design Co.', 'Harborview Health', 'FMB Consulting LLC', 'Brightline Technologies',
    ];
    private const GROCERY = ["Whole Foods Market", "Trader Joe's", "Mariano's", 'Jewel-Osco', 'Aldi'];
    private const DINING = ['Sweetgreen', 'Shake Shack', "Domino's Pizza", "Joe's Pizza", 'Doordash', 'Chipotle', 'Pret A Manger', 'Starbucks'];
    private const RETAIL = ['Amazon', 'Target', 'Apple Store', 'Uniqlo', 'Best Buy', 'IKEA', 'Costco'];
    private const TRANSPORT_MERCHANTS = ['Uber', 'Lyft', 'Shell', 'CTA Ventra', 'SpotHero', 'BP'];
    private const HEALTH_MERCHANTS = ['Walgreens', 'CVS Pharmacy', 'Lakeshore Fitness', 'Northwestern Medicine'];
    private const REFUNDS = ['Merchant refund', 'Card cashback credit', 'Expense reimbursement', 'Deposit adjustment credit'];
    private const TRAVEL = ['United Airlines', 'Marriott Hotels', 'Delta Air Lines', 'Airbnb', 'American Airlines'];
    private const HOME = ['Home improvement payment', 'Furniture & appliances', 'Tuition payment', 'Vehicle purchase payment', 'Home repair contractor'];
    private const FEES = ['Wire service fee', 'Account service charges', 'ATM & card fees', 'Miscellaneous account fee'];

    /**
     * @return list<array<string,mixed>> events strictly after $from and up to and including $to, sorted by time
     */
    public static function generate(string $email, int $from, int $to): array
    {
        if ($to <= $from) {
            return [];
        }
        $rng = new Rng(Rng::hashSeed('vela-history-continue:' . mb_strtolower($email, 'UTF-8')));
        $events = [];
        $push = static function (array $e) use (&$events, $from, $to): void {
            if ($e['ts'] > $from && $e['ts'] <= $to) {
                $events[] = $e;
            }
        };
        $ev = static fn (string $account, int $ts, int $amount, string $type, string $category, string $description, ?string $counterparty = null, ?string $paymentMethod = null, bool $internal = false): array => [
            'account' => $account, 'ts' => $ts, 'amount' => $amount, 'type' => $type, 'category' => $category,
            'description' => $description, 'counterparty' => $counterparty, 'paymentMethod' => $paymentMethod,
            'internal' => $internal, 'opening' => false,
        ];
        $jitter = static function (Rng $rng, int $base, float $spread = 0.12): int {
            return max(1, (int) floor($base * (1 - $spread + $rng->next() * $spread * 2) + 0.5));
        };

        $employer = $rng->pick(self::EMPLOYERS);

        // Payroll every other Friday from Jan 13 2023 through $to.
        for ($d = Generator::at(2023, 0, 13, 9); $d <= $to; $d = Generator::addDays($d, 14, 9)) {
            $push($ev('CHECKING', $d, $jitter($rng, 345_000, 0.08), 'DEPOSIT', 'INCOME',
                'Payroll — ' . preg_replace('/ Inc\.| LLC/', '', $employer, 1), $employer, 'ACH'));
        }

        $months = self::monthsOverlapping($from, $to);
        foreach ($months as [$y, $m]) {
            if ($m === 11) {
                $push($ev('CHECKING', Generator::at($y, 11, 15, 9), $jitter($rng, 1_600_000, 0.15), 'DEPOSIT', 'INCOME', 'Annual bonus', $employer, 'ACH'));
            }
            if ($m % 3 === 1) {
                $push($ev('CHECKING', Generator::at($y, $m, 17, 11), $jitter($rng, 80_000, 0.25), 'DEPOSIT', 'INCOME',
                    'External deposit — consulting income', 'External bank ••1234', 'ACH'));
            }
            if ($m === 3) {
                $push($ev('CHECKING', Generator::at($y, 3, 18, 9), $jitter($rng, 300_000, 0.2), 'DEPOSIT', 'INCOME',
                    'Tax refund — U.S. Treasury', 'U.S. Department of the Treasury', 'ACH'));
            }
            $refundAmount = $jitter($rng, 18_000, 0.4);
            $push($ev('CHECKING', Generator::at($y, $m, 14, 14), $refundAmount, 'DEPOSIT', 'OTHER', $rng->pick(self::REFUNDS), 'FMB', 'ACH'));

            $interest = $jitter($rng, 15_000, 0.2);
            $push($ev('SAVINGS', Generator::at($y, $m + 1, 0, 6), $interest, 'INTEREST', 'INCOME', 'Interest payment', 'FMB Savings', 'ACH'));

            $sweepDate = Generator::at($y, $m, 28, 17);
            $sweep = $jitter($rng, 214_000, 0.1);
            $push($ev('CHECKING', $sweepDate, -$sweep, 'TRANSFER_OUT', 'SAVINGS', 'Monthly savings sweep', 'To High-Yield Savings', 'INTERNAL', true));
            $push($ev('SAVINGS', $sweepDate + 60, $sweep, 'TRANSFER_IN', 'SAVINGS', 'Monthly savings sweep', 'From Everyday Checking', 'INTERNAL', true));

            $push($ev('CHECKING', Generator::at($y, $m, 1, 8), -$jitter($rng, 199_000, 0.04), 'PAYMENT', 'HOUSING',
                'Mortgage — Lakeshore Properties', 'Lakeshore Properties LLC', 'BILL_PAY'));
        }

        // Fixed monthly bills.
        $bills = [
            ['day' => 5, 'amount' => 2_900, 'seasonal' => null, 'type' => 'PAYMENT', 'category' => 'HEALTH', 'description' => 'Lakeshore Fitness', 'counterparty' => 'Lakeshore Fitness'],
            ['day' => 8, 'amount' => 1_799, 'seasonal' => null, 'type' => 'PAYMENT', 'category' => 'ENTERTAINMENT', 'description' => 'Netflix', 'counterparty' => 'Netflix Inc.'],
            ['day' => 10, 'amount' => 28_500, 'seasonal' => null, 'type' => 'PAYMENT', 'category' => 'OTHER', 'description' => 'Home & auto insurance', 'counterparty' => 'Statewide Insurance'],
            ['day' => 12, 'amount' => 1_199, 'seasonal' => null, 'type' => 'PAYMENT', 'category' => 'ENTERTAINMENT', 'description' => 'Spotify', 'counterparty' => 'Spotify USA'],
            ['day' => 15, 'amount' => 12_000, 'seasonal' => [1.25, 1.1, 0.9, 0.8, 0.85, 1.15, 1.35, 1.3, 1.0, 0.85, 0.95, 1.2], 'type' => 'PAYMENT', 'category' => 'UTILITIES', 'description' => 'ComEd', 'counterparty' => 'ComEd'],
            ['day' => 18, 'amount' => 10_000, 'seasonal' => [1.6, 1.45, 1.15, 0.8, 0.55, 0.4, 0.35, 0.35, 0.5, 0.8, 1.2, 1.5], 'type' => 'PAYMENT', 'category' => 'UTILITIES', 'description' => 'People Gas', 'counterparty' => 'People Gas'],
            ['day' => 20, 'amount' => 8_500, 'seasonal' => null, 'type' => 'PAYMENT', 'category' => 'UTILITIES', 'description' => 'Mobile phone — T-Mobile', 'counterparty' => 'T-Mobile'],
            ['day' => 22, 'amount' => 6_500, 'seasonal' => null, 'type' => 'PAYMENT', 'category' => 'UTILITIES', 'description' => 'Xfinity Internet', 'counterparty' => 'Comcast'],
            ['day' => 25, 'amount' => 8_000, 'seasonal' => null, 'type' => 'PAYMENT', 'category' => 'UTILITIES', 'description' => 'City Water & Sewer', 'counterparty' => 'City of Chicago Water'],
        ];
        foreach ($bills as $bill) {
            foreach ($months as [$y, $m]) {
                $season = $bill['seasonal'] === null ? 1 : $bill['seasonal'][$m];
                $amount = (int) floor($bill['amount'] * $season * (0.95 + $rng->next() * 0.1) + 0.5);
                $push($ev('CHECKING', Generator::at($y, $m, $bill['day'], 10), -$amount, $bill['type'], $bill['category'],
                    $bill['description'], $bill['counterparty'], 'BILL_PAY'));
            }
        }

        // Weekly spending.
        $weekly = function (int $startOffsetDays, int $stepDays, callable $make, int $base) use ($rng, $push, $to): void {
            for ($d = gmmktime(13, 0, 0, 1, 3 + $startOffsetDays, 2023); $d <= $to; $d = Generator::addDays($d, $stepDays, 13)) {
                $amount = -self::jitterStatic($rng, $base, 0.35);
                $attrs = $make();
                $push(['account' => 'CHECKING', 'ts' => $d, 'amount' => $amount, 'type' => $attrs['type'], 'category' => $attrs['category'],
                    'description' => $attrs['description'], 'counterparty' => $attrs['counterparty'] ?? null,
                    'paymentMethod' => $attrs['paymentMethod'] ?? null, 'internal' => false, 'opening' => false]);
            }
        };
        $weekly(2, 4, function () use ($rng) {
            $name = $rng->pick([...self::GROCERY, ...self::DINING]);
            $card = $rng->next() > 0.5;
            return ['type' => $card ? 'CARD_PURCHASE' : 'PAYMENT', 'category' => 'FOOD', 'description' => $name,
                'counterparty' => $card ? 'FMB debit card' : 'ACH debit', 'paymentMethod' => $card ? null : 'ACH'];
        }, 6_500);
        $weekly(4, 6, function () use ($rng) {
            return ['type' => 'CARD_PURCHASE', 'category' => 'SHOPPING', 'description' => $rng->pick(self::RETAIL), 'counterparty' => 'FMB debit card'];
        }, 8_500);
        $weekly(1, 5, function () use ($rng) {
            $name = $rng->pick(self::TRANSPORT_MERCHANTS);
            $card = $rng->next() > 0.4;
            return ['type' => $card ? 'CARD_PURCHASE' : 'PAYMENT', 'category' => 'TRANSPORT', 'description' => $name,
                'counterparty' => $card ? 'FMB debit card' : 'ACH debit', 'paymentMethod' => $card ? null : 'ACH'];
        }, 3_200);

        foreach ($months as [$y, $m]) {
            $health = -$jitter($rng, 7_500, 0.3);
            $push($ev('CHECKING', Generator::at($y, $m, 19, 11), $health, 'PAYMENT', 'HEALTH', $rng->pick(self::HEALTH_MERCHANTS), 'ACH debit', 'ACH'));
            if ($m % 3 === 2) {
                $travel = -$jitter($rng, 180_000, 0.25);
                $push($ev('CHECKING', Generator::at($y, $m, 14, 15), $travel, 'CARD_PURCHASE', 'ENTERTAINMENT', $rng->pick(self::TRAVEL), 'FMB debit card'));
            }
            if ($m === 3 || $m === 5 || $m === 8 || $m === 0) {
                $tax = -$jitter($rng, 250_000, 0.2);
                $push($ev('CHECKING', Generator::at($y, $m, 15, 9), $tax, 'PAYMENT', 'OTHER',
                    $m === 3 ? 'Federal tax payment — IRS' : 'Estimated tax payment', 'U.S. Department of the Treasury', 'ACH'));
            }
            $broker = -$jitter($rng, 85_000, 0.15);
            $push($ev('CHECKING', Generator::at($y, $m, 16, 10), $broker, 'TRANSFER_OUT', 'OTHER',
                'Brokerage transfer — external investment account', 'External brokerage ••7741', 'ACH'));
            if ($m % 4 === 3) {
                $home = -$jitter($rng, 220_000, 0.2);
                $push($ev('CHECKING', Generator::at($y, $m, 9, 12), $home, 'PAYMENT', 'HOUSING', $rng->pick(self::HOME), 'ACH debit', 'ACH'));
            }
            $fee = -$jitter($rng, 3_400, 0.3);
            $push($ev('CHECKING', Generator::at($y, $m, 26, 10), $fee, 'FEE', 'OTHER', $rng->pick(self::FEES), 'FMB', 'ACH'));
        }

        usort($events, static fn (array $a, array $b) => $a['ts'] <=> $b['ts']);
        return $events;
    }

    private static function jitterStatic(Rng $rng, int $base, float $spread): int
    {
        return max(1, (int) floor($base * (1 - $spread + $rng->next() * $spread * 2) + 0.5));
    }

    /**
     * Months overlapping (from, to], starting from the month of $from (as in monthsOverlapping()).
     *
     * @return list<array{0:int,1:int}>
     */
    public static function monthsOverlapping(int $from, int $to): array
    {
        [$y, $m] = Generator::ym($from);
        [$ty, $tm] = Generator::ym($to);
        $out = [];
        while ($y < $ty || ($y === $ty && $m <= $tm)) {
            $out[] = [$y, $m];
            $m++;
            if ($m > 11) {
                $m = 0;
                $y++;
            }
        }
        return $out;
    }
}
