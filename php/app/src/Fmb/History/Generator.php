<?php
declare(strict_types=1);

namespace Fmb\History;

use RuntimeException;

/**
 * Port of src/lib/history.ts (generateUserHistory). FICTIONAL demo activity, Jan 3 2023 - Oct 15 2026.
 *
 * Every user gets the same reconciled totals ($950,000 opening, +$450,000 later credits,
 * -$1,054,717.25 external debits, $345,282.75 ending), with per-user variation from a seeded PRNG.
 * Times are UTC (the original generated in the server's local zone; the PHP port fixes UTC so the
 * output is identical everywhere). Each random draw happens in the same order as the original.
 *
 * Event shape: account, ts (unix seconds), amount (cents, signed), type, category, description,
 * counterparty, paymentMethod, internal, opening.
 */
final class Generator
{
    public const HISTORY_START = 1672736400;   // 2023-01-03 09:00 UTC
    public const HISTORY_END = 1792065600;     // 2026-10-15 12:00 UTC
    public const OPENING_DEPOSIT_CENTS = 95_000_000;
    public const LATER_CREDITS_CENTS = 45_000_000;
    public const EXTERNAL_DEBITS_CENTS = 105_471_725;
    public const ENDING_TOTAL_CENTS = 34_528_275;
    public const CHECKING_ENDING_CENTS = 24_528_275;
    public const SAVINGS_ENDING_CENTS = 10_000_000;
    public const SAVINGS_TRANSFERS_CENTS = 9_640_000;
    public const SAVINGS_INTEREST_CENTS = 360_000;
    public const OPENING_DESCRIPTION = 'Opening deposit — initial account funding';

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

    /** Civil date/time helpers in UTC with JavaScript's overflow rules (month 12 rolls over, day 0 = last day of previous month). */
    public static function at(int $y, int $m, int $d, int $hour = 10, int $min = 0): int
    {
        return gmmktime($hour, $min, 0, $m + 1, $d, $y);
    }

    /** new Date(y, m, day + days, hour) for an instant. */
    public static function addDays(int $ts, int $days, int $hour): int
    {
        [$y, $m, $d] = array_map('intval', explode('-', gmdate('Y-n-j', $ts)));
        return gmmktime($hour, 0, 0, $m, $d + $days, $y);
    }

    /** @return array{0:int,1:int} year and zero-based month of an instant */
    public static function ym(int $ts): array
    {
        [$y, $m] = array_map('intval', explode('-', gmdate('Y-n', $ts)));
        return [$y, $m - 1];
    }

    /**
     * @return array{events: list<array<string,mixed>>, summary: array<string,int>}
     */
    public static function userHistory(string $email): array
    {
        $rng = new Rng(Rng::hashSeed('vela-history:' . mb_strtolower($email, 'UTF-8')));
        $events = [];
        $push = static function (array $e) use (&$events): void {
            $events[] = $e;
        };
        $ev = static fn (string $account, int $ts, int $amount, string $type, string $category, string $description, ?string $counterparty = null, ?string $paymentMethod = null, bool $internal = false, bool $opening = false): array => [
            'account' => $account, 'ts' => $ts, 'amount' => $amount, 'type' => $type, 'category' => $category,
            'description' => $description, 'counterparty' => $counterparty, 'paymentMethod' => $paymentMethod,
            'internal' => $internal, 'opening' => $opening,
        ];

        $employer = $rng->pick(self::EMPLOYERS);

        // Months Jan 2023 .. Oct 2026 inclusive (46 months).
        $months = [];
        for ($y = 2023; $y <= 2026; $y++) {
            for ($m = 0; $m < 12; $m++) {
                if ($y === 2026 && $m > 9) {
                    break;
                }
                $months[] = [$y, $m];
            }
        }
        $monthCount = count($months);

        // Opening deposit.
        $push($ev('CHECKING', self::HISTORY_START, self::OPENING_DEPOSIT_CENTS, 'DEPOSIT', 'TRANSFER', self::OPENING_DESCRIPTION, 'External bank ••1234', 'ACH', false, true));

        // Payroll every other Friday from Jan 13 2023 — $342,000.
        $payDates = [];
        for ($d = self::at(2023, 0, 13, 9); $d <= self::HISTORY_END; $d = self::addDays($d, 14, 9)) {
            $payDates[] = $d;
        }
        $weights = [];
        foreach ($payDates as $_) {
            $weights[] = 0.85 + $rng->next() * 0.3;
        }
        foreach (Rng::distribute(34_200_000, $weights, 250_000) as $i => $amount) {
            $push($ev('CHECKING', $payDates[$i], $amount, 'DEPOSIT', 'INCOME',
                'Payroll — ' . preg_replace('/ Inc\.| LLC/', '', $employer, 1), $employer, 'ACH'));
        }

        // Annual bonuses (Dec 2023/2024/2025) — $48,000.
        $weights = [];
        foreach ([1, 1.1, 1.2] as $w) {
            $weights[] = $w * (0.9 + $rng->next() * 0.2);
        }
        foreach (Rng::distribute(4_800_000, $weights, 500_000) as $i => $amount) {
            $push($ev('CHECKING', self::at(2023 + $i, 11, 15, 9), $amount, 'DEPOSIT', 'INCOME', 'Annual bonus', $employer, 'ACH'));
        }

        // External / consulting deposits, roughly quarterly — $36,000.
        $extDates = [];
        foreach ($months as $i => [$y, $m]) {
            if ($i % 3 === 1) {
                $extDates[] = self::at($y, $m, 17, 11);
            }
        }
        $weights = [];
        foreach ($extDates as $_) {
            $weights[] = 0.7 + $rng->next() * 0.6;
        }
        foreach (Rng::distribute(3_600_000, $weights, 50_000) as $i => $amount) {
            $push($ev('CHECKING', $extDates[$i], $amount, 'DEPOSIT', 'INCOME', 'External deposit — consulting income', 'External bank ••1234', 'ACH'));
        }

        // Tax refunds each April — $12,000.
        $weights = [];
        foreach ([1, 1, 1, 1] as $w) {
            $weights[] = $w * (0.8 + $rng->next() * 0.4);
        }
        foreach (Rng::distribute(1_200_000, $weights, 50_000) as $i => $amount) {
            $push($ev('CHECKING', self::at(2023 + $i, 3, 18, 9), $amount, 'DEPOSIT', 'INCOME', 'Tax refund — U.S. Treasury', 'U.S. Department of the Treasury', 'ACH'));
        }

        // Refunds / cashback / reimbursements, monthly — $8,400.
        $weights = [];
        foreach ($months as $_) {
            $weights[] = 0.5 + $rng->next();
        }
        foreach (Rng::distribute(840_000, $weights, 2_000) as $i => $amount) {
            [$y, $m] = $months[$i];
            $push($ev('CHECKING', self::at($y, $m, 14, 14), $amount, 'DEPOSIT', 'OTHER', $rng->pick(self::REFUNDS), 'FMB', 'ACH'));
        }

        // Savings interest on month-end, weighted later — $3,600.
        $weights = [];
        for ($i = 0; $i < $monthCount - 1; $i++) {
            $weights[] = 0.3 + $i / 12;
        }
        foreach (Rng::distribute(self::SAVINGS_INTEREST_CENTS, $weights, 100) as $i => $amount) {
            [$y, $m] = $months[$i];
            $push($ev('SAVINGS', self::at($y, $m + 1, 0, 6), $amount, 'INTEREST', 'INCOME', 'Interest payment', 'FMB Savings', 'ACH'));
        }

        // Internal savings sweeps (net zero, excluded from external totals).
        $weights = [];
        for ($i = 0; $i < $monthCount - 1; $i++) {
            $weights[] = 0.8 + ($i / $monthCount) * 0.5 + $rng->next() * 0.15;
        }
        foreach (Rng::distribute(self::SAVINGS_TRANSFERS_CENTS, $weights, 50_000) as $i => $amount) {
            [$y, $m] = $months[$i];
            $date = self::at($y, $m, 28, 17);
            $push($ev('CHECKING', $date, -$amount, 'TRANSFER_OUT', 'SAVINGS', 'Monthly savings sweep', 'To High-Yield Savings', 'INTERNAL', true));
            $push($ev('SAVINGS', $date + 60, $amount, 'TRANSFER_IN', 'SAVINGS', 'Monthly savings sweep', 'From Everyday Checking', 'INTERNAL', true));
        }

        // Debits. Each helper distributes first (drawing weights), then builds rows in order.
        $debit = function (int $total, array $dates, callable $make, int $minEach = 100) use ($rng, $push, $ev): void {
            $weights = [];
            foreach ($dates as $_) {
                $weights[] = 0.7 + $rng->next() * 0.6;
            }
            foreach (Rng::distribute($total, $weights, $minEach) as $i => $amount) {
                $attrs = $make($dates[$i]);
                $push($ev('CHECKING', $dates[$i], -$amount, $attrs['type'], $attrs['category'], $attrs['description'],
                    $attrs['counterparty'] ?? null, $attrs['paymentMethod'] ?? null));
            }
        };

        // Mortgage on the 1st from Feb 2023 — $89,700.
        $mortgageDates = [];
        for ($i = 1; $i < $monthCount; $i++) {
            [$y, $m] = $months[$i];
            $mortgageDates[] = self::at($y, $m, 1, 8);
        }
        $weights = [];
        foreach ($mortgageDates as $_) {
            $weights[] = 0.97 + $rng->next() * 0.06;
        }
        foreach (Rng::distribute(8_970_000, $weights, 150_000) as $i => $amount) {
            $push($ev('CHECKING', $mortgageDates[$i], -$amount, 'PAYMENT', 'HOUSING', 'Mortgage — Lakeshore Properties', 'Lakeshore Properties LLC', 'BILL_PAY'));
        }

        // Fixed-date monthly bills; the utilities pool must total exactly $38,480.
        $fixedBills = [
            ['day' => 5, 'total' => 133_400, 'min' => 2_900, 'seasonal' => null, 'type' => 'PAYMENT', 'category' => 'HEALTH', 'description' => 'Lakeshore Fitness', 'counterparty' => 'Lakeshore Fitness'],
            ['day' => 8, 'total' => 82_754, 'min' => 1_799, 'seasonal' => null, 'type' => 'PAYMENT', 'category' => 'ENTERTAINMENT', 'description' => 'Netflix', 'counterparty' => 'Netflix Inc.'],
            ['day' => 10, 'total' => 1_311_000, 'min' => 28_500, 'seasonal' => null, 'type' => 'PAYMENT', 'category' => 'OTHER', 'description' => 'Home & auto insurance', 'counterparty' => 'Statewide Insurance'],
            ['day' => 12, 'total' => 55_154, 'min' => 1_199, 'seasonal' => null, 'type' => 'PAYMENT', 'category' => 'ENTERTAINMENT', 'description' => 'Spotify', 'counterparty' => 'Spotify USA'],
            ['day' => 15, 'total' => 650_000, 'min' => 4_000, 'seasonal' => [1.25, 1.1, 0.9, 0.8, 0.85, 1.15, 1.35, 1.3, 1.0, 0.85, 0.95, 1.2], 'type' => 'PAYMENT', 'category' => 'UTILITIES', 'description' => 'ComEd', 'counterparty' => 'ComEd'],
            ['day' => 18, 'total' => 520_000, 'min' => 3_000, 'seasonal' => [1.6, 1.45, 1.15, 0.8, 0.55, 0.4, 0.35, 0.35, 0.5, 0.8, 1.2, 1.5], 'type' => 'PAYMENT', 'category' => 'UTILITIES', 'description' => 'People Gas', 'counterparty' => 'People Gas'],
            ['day' => 20, 'total' => 391_000, 'min' => 8_500, 'seasonal' => null, 'type' => 'PAYMENT', 'category' => 'UTILITIES', 'description' => 'Mobile phone — T-Mobile', 'counterparty' => 'T-Mobile'],
            ['day' => 22, 'total' => 299_000, 'min' => 6_500, 'seasonal' => null, 'type' => 'PAYMENT', 'category' => 'UTILITIES', 'description' => 'Xfinity Internet', 'counterparty' => 'Comcast'],
            ['day' => 25, 'total' => 405_692, 'min' => 5_000, 'seasonal' => 'water', 'type' => 'PAYMENT', 'category' => 'UTILITIES', 'description' => 'City Water & Sewer', 'counterparty' => 'City of Chicago Water'],
        ];
        $utilitiesTotal = 0;
        foreach ($fixedBills as $bill) {
            $occurrences = [];
            foreach ($months as [$y, $m]) {
                if (self::at($y, $m, $bill['day'], 10) <= self::HISTORY_END) {
                    $occurrences[] = [$y, $m];
                }
            }
            $weights = [];
            foreach ($occurrences as [$_y, $m]) {
                $season = match (true) {
                    $bill['seasonal'] === null => 1,
                    $bill['seasonal'] === 'water' => 0.8 + (($m * 7) % 5) * 0.12,
                    default => $bill['seasonal'][$m],
                };
                $weights[] = $season * (0.95 + $rng->next() * 0.1);
            }
            $min = min($bill['min'], intdiv($bill['total'], count($occurrences)));
            $amounts = Rng::distribute($bill['total'], $weights, $min);
            $utilitiesTotal += array_sum($amounts);
            foreach ($amounts as $i => $amount) {
                [$y, $m] = $occurrences[$i];
                $push($ev('CHECKING', self::at($y, $m, $bill['day'], 10), -$amount, $bill['type'], $bill['category'],
                    $bill['description'], $bill['counterparty'], 'BILL_PAY'));
            }
        }
        if ($utilitiesTotal !== 3_848_000) {
            throw new RuntimeException("Utilities pool mismatch: {$utilitiesTotal}");
        }

        // Weekly-ish everyday spending.
        $weeklyDates = static function (int $startOffsetDays, int $stepDays): array {
            $out = [];
            for ($d = gmmktime(13, 0, 0, 1, 3 + $startOffsetDays, 2023); $d <= self::HISTORY_END; $d = self::addDays($d, $stepDays, 13)) {
                $out[] = $d;
            }
            return $out;
        };
        $debit(7_200_000, $weeklyDates(2, 4), function () use ($rng) {
            $name = $rng->pick([...self::GROCERY, ...self::DINING]);
            $card = $rng->next() > 0.5;
            return ['type' => $card ? 'CARD_PURCHASE' : 'PAYMENT', 'category' => 'FOOD', 'description' => $name,
                'counterparty' => $card ? 'FMB debit card' : 'ACH debit', 'paymentMethod' => $card ? null : 'ACH'];
        }, 500);
        $debit(9_600_000, $weeklyDates(4, 6), function () use ($rng) {
            return ['type' => 'CARD_PURCHASE', 'category' => 'SHOPPING', 'description' => $rng->pick(self::RETAIL), 'counterparty' => 'FMB debit card'];
        }, 800);
        $debit(5_400_000, $weeklyDates(1, 5), function () use ($rng) {
            $name = $rng->pick(self::TRANSPORT_MERCHANTS);
            $card = $rng->next() > 0.4;
            return ['type' => $card ? 'CARD_PURCHASE' : 'PAYMENT', 'category' => 'TRANSPORT', 'description' => $name,
                'counterparty' => $card ? 'FMB debit card' : 'ACH debit', 'paymentMethod' => $card ? null : 'ACH'];
        }, 500);
        $healthDates = [];
        for ($i = 0; $i < $monthCount - 1; $i++) {
            [$y, $m] = $months[$i];
            $healthDates[] = self::at($y, $m, 19, 11);
        }
        $debit(3_200_000, $healthDates, function () use ($rng) {
            $name = $rng->pick(self::HEALTH_MERCHANTS);
            return ['type' => 'PAYMENT', 'category' => 'HEALTH', 'description' => $name, 'counterparty' => $name, 'paymentMethod' => 'ACH'];
        }, 1_000);
        $travelDates = [];
        foreach ($months as $i => [$y, $m]) {
            if ($i % 3 === 2) {
                $travelDates[] = self::at($y, $m, 14, 15);
            }
        }
        $debit(6_800_000, $travelDates, function () use ($rng) {
            return ['type' => 'CARD_PURCHASE', 'category' => 'ENTERTAINMENT', 'description' => $rng->pick(self::TRAVEL), 'counterparty' => 'FMB debit card'];
        }, 50_000);
        // Taxes: April filing + quarterly estimates — $118,000.
        $taxDates = [];
        for ($y = 2023; $y <= 2026; $y++) {
            $taxDates[] = self::at($y, 3, 15, 9);
            $taxDates[] = self::at($y, 5, 15, 9);
            $taxDates[] = self::at($y, 8, 15, 9);
            if ($y < 2026) {
                $taxDates[] = self::at($y + 1, 0, 15, 9);
            }
        }
        $taxDates = array_values(array_filter($taxDates, static fn (int $d) => $d <= self::HISTORY_END));
        $debit(11_800_000, $taxDates, static function (int $date) {
            return ['type' => 'PAYMENT', 'category' => 'OTHER',
                'description' => (int) gmdate('n', $date) - 1 === 3 ? 'Federal tax payment — IRS' : 'Estimated tax payment',
                'counterparty' => 'U.S. Department of the Treasury', 'paymentMethod' => 'ACH'];
        }, 50_000);
        // Brokerage transfers on the 16th monthly — $385,000.
        $brokerDates = [];
        for ($i = 0; $i < $monthCount - 1; $i++) {
            [$y, $m] = $months[$i];
            $brokerDates[] = self::at($y, $m, 16, 10);
        }
        $debit(38_500_000, $brokerDates, static fn () => [
            'type' => 'TRANSFER_OUT', 'category' => 'OTHER', 'description' => 'Brokerage transfer — external investment account',
            'counterparty' => 'External brokerage ••7741', 'paymentMethod' => 'ACH',
        ], 100_000);
        // Home / family / large purchases, roughly every 4 months — $86,000.
        $largeDates = [];
        foreach ($months as $i => [$y, $m]) {
            if ($i % 4 === 3) {
                $largeDates[] = self::at($y, $m, 9, 12);
            }
        }
        $debit(8_600_000, $largeDates, function () use ($rng) {
            return ['type' => 'PAYMENT', 'category' => 'HOUSING', 'description' => $rng->pick(self::HOME), 'counterparty' => 'ACH debit', 'paymentMethod' => 'ACH'];
        }, 50_000);
        // Fees & miscellaneous on the 26th monthly — $15,537.25.
        $feeDates = [];
        for ($i = 0; $i < $monthCount - 1; $i++) {
            [$y, $m] = $months[$i];
            $feeDates[] = self::at($y, $m, 26, 10);
        }
        $debit(1_553_725, $feeDates, function () use ($rng) {
            return ['type' => 'FEE', 'category' => 'OTHER', 'description' => $rng->pick(self::FEES), 'counterparty' => 'FMB', 'paymentMethod' => 'ACH'];
        }, 200);

        usort($events, static fn (array $a, array $b) => $a['ts'] <=> $b['ts']); // stable, like Array.prototype.sort

        return ['events' => $events, 'summary' => self::verify($events)];
    }

    /**
     * Reconciliation: the same checks the original runs before returning any history.
     *
     * @param list<array<string,mixed>> $events
     * @return array<string,int>
     */
    public static function verify(array $events): array
    {
        $checking = 0;
        $savings = 0;
        $minChecking = PHP_INT_MAX;
        $minSavings = PHP_INT_MAX;
        $laterCredits = 0;
        $externalDebits = 0;
        $internalNet = 0;
        foreach ($events as $e) {
            if ($e['account'] === 'CHECKING') {
                $checking += $e['amount'];
                $minChecking = min($minChecking, $checking);
            } else {
                $savings += $e['amount'];
                $minSavings = min($minSavings, $savings);
            }
            if ($e['internal']) {
                $internalNet += $e['amount'];
            } elseif ($e['opening']) {
                continue;
            } elseif ($e['amount'] > 0) {
                $laterCredits += $e['amount'];
            } else {
                $externalDebits += -$e['amount'];
            }
        }
        $summary = [
            'openingCredits' => self::OPENING_DEPOSIT_CENTS,
            'laterCredits' => $laterCredits,
            'externalDebits' => $externalDebits,
            'internalNet' => $internalNet,
            'checkingEnding' => $checking,
            'savingsEnding' => $savings,
            'endingTotal' => $checking + $savings,
            'transactionCount' => count($events),
            'minCheckingBalance' => $minChecking,
            'minSavingsBalance' => $minSavings,
        ];
        if ($laterCredits !== self::LATER_CREDITS_CENTS || $externalDebits !== self::EXTERNAL_DEBITS_CENTS
            || $internalNet !== 0 || $checking !== self::CHECKING_ENDING_CENTS || $savings !== self::SAVINGS_ENDING_CENTS
            || $summary['endingTotal'] !== self::ENDING_TOTAL_CENTS || $minChecking <= 0 || $minSavings < 0) {
            throw new RuntimeException('History reconciliation failed: ' . json_encode($summary));
        }
        return $summary;
    }
}
