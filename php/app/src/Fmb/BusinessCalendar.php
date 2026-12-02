<?php
declare(strict_types=1);

namespace Fmb;

use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;

/**
 * Port of src/lib/business-calendar.ts. This is a simulation policy, not a promise about any
 * bank or payment network. Wall-clock logic is America/New_York; functions take explicit
 * instants so tests can pin cutoffs, holidays and DST boundaries.
 */
final class BusinessCalendar
{
    public const BANK_TIME_ZONE = 'America/New_York';

    /** @var array<string,array{label:string,minDays:int,maxDays:int,cutoff:string,posting:string}> */
    public const TIMING = [
        'ACH' => ['label' => 'Standard ACH · usually 1–3 business days', 'minDays' => 1, 'maxDays' => 3, 'cutoff' => '14:00', 'posting' => '17:00'],
        'WIRE' => ['label' => 'Domestic wire · same or next business day', 'minDays' => 0, 'maxDays' => 1, 'cutoff' => '16:00', 'posting' => '17:00'],
        'BILL_PAY' => ['label' => 'Bill payment · usually 1–3 business days', 'minDays' => 1, 'maxDays' => 3, 'cutoff' => '14:00', 'posting' => '17:00'],
        'MOBILE_DEPOSIT' => ['label' => 'Mobile deposit · usually 1–3 business days', 'minDays' => 1, 'maxDays' => 3, 'cutoff' => '14:00', 'posting' => '17:00'],
        'CARD' => ['label' => 'Card purchase · usually 1–3 business days', 'minDays' => 1, 'maxDays' => 3, 'cutoff' => '17:00', 'posting' => '17:30'],
    ];

    /**
     * Policy for a payment method. Returns null for immediate (internal) methods.
     *
     * @param array<string,string> $overrides BANK_<METHOD>_CUTOFF_ET / BANK_<METHOD>_POSTING_ET values
     * @return array{label:string,minDays:int,maxDays:int,cutoff:string,posting:string}|null
     */
    public static function timingPolicy(?string $method, array $overrides = []): ?array
    {
        $overrides = $overrides ?: self::envOverrides();
        $key = $method ?: 'ACH';
        if (in_array($key, ['INTERNAL', 'QUICK_PAY'], true)) {
            return null;
        }
        if (!isset(self::TIMING[$key])) {
            throw new RuntimeException('Unsupported payment method');
        }
        $base = self::TIMING[$key];
        $cutoff = $overrides["BANK_{$key}_CUTOFF_ET"] ?? $base['cutoff'];
        $posting = $overrides["BANK_{$key}_POSTING_ET"] ?? $base['posting'];
        if (!self::isHhmm($cutoff) || !self::isHhmm($posting) || strcmp($posting, $cutoff) <= 0) {
            throw new RuntimeException('Invalid bank timing configuration');
        }
        return ['label' => $base['label'], 'minDays' => $base['minDays'], 'maxDays' => $base['maxDays'], 'cutoff' => $cutoff, 'posting' => $posting];
    }

    /** @return array{date:string,time:string} Eastern wall-clock date and HH:MM for an instant. */
    public static function easternParts(DateTimeImmutable $instant): array
    {
        $et = $instant->setTimezone(new DateTimeZone(self::BANK_TIME_ZONE));
        return ['date' => $et->format('Y-m-d'), 'time' => $et->format('H:i')];
    }

    public static function addCalendarDays(string $date, int $count): string
    {
        $d = new DateTimeImmutable($date . 'T12:00:00', new DateTimeZone('UTC'));
        return $d->modify(sprintf('%+d days', $count))->format('Y-m-d');
    }

    public static function weekday(string $date): int
    {
        return (int) (new DateTimeImmutable($date . 'T12:00:00', new DateTimeZone('UTC')))->format('w');
    }

    /** Nth weekday (0=Sun..6=Sat) of a month. */
    private static function nthWeekday(int $year, int $month, int $weekday, int $nth): string
    {
        $first = sprintf('%04d-%02d-01', $year, $month);
        return self::addCalendarDays($first, (($weekday - self::weekday($first) + 7) % 7) + ($nth - 1) * 7);
    }

    /** Federal Reserve-style holiday calendar used by the original app. */
    public static function isBusinessDay(string $date): bool
    {
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m) || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return false;
        }
        $wd = self::weekday($date);
        if ($wd === 0 || $wd === 6) {
            return false;
        }
        $y = (int) $m[1];
        $holidays = [
            self::nthWeekday($y, 1, 1, 3),   // MLK Day
            self::nthWeekday($y, 2, 1, 3),   // Presidents' Day
            self::nthWeekday($y, 9, 1, 1),   // Labor Day
            self::nthWeekday($y, 10, 1, 2),  // Columbus / Indigenous Peoples' Day
            self::nthWeekday($y, 11, 4, 4),  // Thanksgiving
        ];
        $memorial = sprintf('%04d-05-31', $y);
        while (self::weekday($memorial) !== 1) {
            $memorial = self::addCalendarDays($memorial, -1);
        }
        $holidays[] = $memorial;
        // Sunday fixed-date holidays are observed Monday; a Saturday holiday does not close the Friday.
        foreach (['01-01', '06-19', '07-04', '11-11', '12-25'] as $md) {
            $holiday = "{$y}-{$md}";
            $holidays[] = $holiday;
            if (self::weekday($holiday) === 0) {
                $holidays[] = self::addCalendarDays($holiday, 1);
            }
        }
        return !in_array($date, $holidays, true);
    }

    public static function addBusinessDays(string $date, int $days): string
    {
        $result = $date;
        while ($days > 0) {
            $result = self::addCalendarDays($result, 1);
            if (self::isBusinessDay($result)) {
                $days--;
            }
        }
        return $result;
    }

    /**
     * Earliest and typical-latest posting days for a method, given the current instant.
     *
     * @return array{label:string,minDays:int,maxDays:int,cutoff:string,posting:string,earliest:string,typicalLatest:string}|null
     */
    public static function postingWindow(?string $method, DateTimeImmutable $now, array $overrides = []): ?array
    {
        $overrides = $overrides ?: self::envOverrides();
        $policy = self::timingPolicy($method, $overrides);
        if ($policy === null) {
            return null;
        }
        $et = self::easternParts($now);
        $base = $et['date'];
        if (!self::isBusinessDay($base)) {
            while (!self::isBusinessDay($base)) {
                $base = self::addCalendarDays($base, 1);
            }
        } elseif (strcmp($et['time'], $policy['cutoff']) >= 0) {
            $base = self::addBusinessDays($base, 1);
        }
        return $policy + [
            'earliest' => self::addBusinessDays($base, $policy['minDays']),
            'typicalLatest' => self::addBusinessDays($base, $policy['maxDays']),
        ];
    }

    /**
     * Validate a chosen posting day and return the UTC instant at which it posts.
     * Throws RuntimeException with a customer-safe message on any violation.
     */
    public static function validatePostingDate(?string $method, string $date, string $reason, DateTimeImmutable $now, array $overrides = []): DateTimeImmutable
    {
        $overrides = $overrides ?: self::envOverrides();
        $window = self::postingWindow($method, $now, $overrides);
        if ($window === null) {
            throw new RuntimeException('Choose an eligible business day within the next year.');
        }
        $today = self::easternParts($now)['date'];
        if (!self::isBusinessDay($date) || strcmp($date, $window['earliest']) < 0 || strcmp($date, self::addCalendarDays($today, 366)) > 0) {
            throw new RuntimeException('Choose an eligible business day within the next year.');
        }
        if (strcmp($date, $window['typicalLatest']) > 0 && mb_strlen(trim($reason)) < 5) {
            throw new RuntimeException('A reason of at least five characters is required for a later posting date.');
        }
        if (mb_strlen($reason) > 500) {
            throw new RuntimeException('The scheduling reason must be at most 500 characters.');
        }
        $result = self::easternInstant($date, $window['posting']);
        if ($result <= $now) {
            throw new RuntimeException('The posting time has passed. Review the refreshed dates.');
        }
        return $result;
    }

    /** Converts an Eastern wall-clock date and time (DST-aware) to a UTC instant. */
    public static function easternInstant(string $date, string $time): DateTimeImmutable
    {
        $local = new DateTimeImmutable("{$date} {$time}:00", new DateTimeZone(self::BANK_TIME_ZONE));
        return $local->setTimezone(new DateTimeZone('UTC'));
    }

    public static function formatEastern(DateTimeImmutable $instant): string
    {
        // Same text as the original's Intl format (weekday, month, day, year, time, zone): "Fri, Dec 4, 2026, 12:01 PM EST".
        return $instant->setTimezone(new DateTimeZone(self::BANK_TIME_ZONE))->format('D, M j, Y, g:i A T');
    }

    /** BANK_<METHOD>_CUTOFF_ET / BANK_<METHOD>_POSTING_ET from configuration, when set. */
    public static function envOverrides(): array
    {
        $out = [];
        foreach (array_keys(self::TIMING) as $method) {
            foreach (['CUTOFF', 'POSTING'] as $part) {
                $name = "BANK_{$method}_{$part}_ET";
                $value = Env::get($name);
                if ($value !== null && $value !== '') {
                    $out[$name] = $value;
                }
            }
        }
        return $out;
    }

    private static function isHhmm(string $t): bool
    {
        return (bool) preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $t);
    }
}
