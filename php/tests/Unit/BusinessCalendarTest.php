<?php
declare(strict_types=1);

namespace FmbTest;

use DateTimeImmutable;
use DateTimeZone;
use Fmb\BusinessCalendar;
use RuntimeException;

/**
 * Eastern-time posting rules: holidays, weekends, cutoffs, DST boundaries, later-date limits.
 * Expected values were derived from the original src/lib/business-calendar.ts policy.
 */
final class BusinessCalendarTest
{
    private static function at(string $local): DateTimeImmutable
    {
        return new DateTimeImmutable($local, new DateTimeZone('America/New_York'));
    }

    public function testCalendarAnchorsMatchTheExpectedWeekdays(): void
    {
        // Guard the fixture dates used below so the assertions cannot silently test the wrong day.
        Assert::same(5, BusinessCalendar::weekday('2026-12-04'), 'Friday');
        Assert::same(0, BusinessCalendar::weekday('2027-07-04'), 'Sunday');
        Assert::same(4, BusinessCalendar::weekday('2026-11-26'), 'Thanksgiving 2026 is a Thursday');
    }

    public function testWeekendsAndFederalHolidaysAreClosed(): void
    {
        Assert::false(BusinessCalendar::isBusinessDay('2026-12-05'), 'Saturday');
        Assert::false(BusinessCalendar::isBusinessDay('2026-11-26'), 'Thanksgiving');
        Assert::false(BusinessCalendar::isBusinessDay('2026-05-25'), 'Memorial Day 2026');
        Assert::false(BusinessCalendar::isBusinessDay('2026-12-25'), 'Christmas (Friday)');
        Assert::false(BusinessCalendar::isBusinessDay('2026-09-07'), 'Labor Day 2026');
        Assert::false(BusinessCalendar::isBusinessDay('2027-07-05'), 'Sunday July 4 observed Monday');
        Assert::false(BusinessCalendar::isBusinessDay('2027-07-04'), 'Sunday itself');
        Assert::false(BusinessCalendar::isBusinessDay('2026-02-30'), 'impossible date');
        Assert::false(BusinessCalendar::isBusinessDay('2026-1-1'), 'malformed');
    }

    public function testSaturdayHolidayDoesNotCloseTheFriday(): void
    {
        // July 4 2026 is a Saturday: the original calendar keeps Friday July 3 open.
        Assert::true(BusinessCalendar::isBusinessDay('2026-07-03'));
    }

    public function testAddBusinessDaysSkipsWeekendsAndHolidays(): void
    {
        // Wed Nov 25 2026 + 1 business day: Thu Nov 26 is Thanksgiving, so the next open day is Fri Nov 27.
        Assert::same('2026-11-27', BusinessCalendar::addBusinessDays('2026-11-25', 1));
        // Fri Nov 27 + 1 business day skips the weekend to Monday Nov 30.
        Assert::same('2026-11-30', BusinessCalendar::addBusinessDays('2026-11-27', 1));
    }

    public function testAchCutoffBoundaryAtTwoPm(): void
    {
        // Wednesday 13:59 ET is before the 14:00 ACH cutoff: base = Wed, earliest = Thu (minDays 1).
        $before = BusinessCalendar::postingWindow('ACH', self::at('2026-12-02 13:59:00'));
        Assert::same('2026-12-03', $before['earliest'], 'before cutoff');
        // At 14:00 ET the cutoff has passed: base moves to Thursday, so earliest is Friday.
        $atCutoff = BusinessCalendar::postingWindow('ACH', self::at('2026-12-02 14:00:00'));
        Assert::same('2026-12-04', $atCutoff['earliest'], 'at cutoff');
    }

    public function testWireSameDayBeforeFourPm(): void
    {
        $window = BusinessCalendar::postingWindow('WIRE', self::at('2026-12-02 15:59:00'));
        Assert::same('2026-12-02', $window['earliest'], 'same-day wire before 4pm');
        $late = BusinessCalendar::postingWindow('WIRE', self::at('2026-12-02 16:00:00'));
        Assert::same('2026-12-03', $late['earliest'], 'next-day wire at 4pm');
    }

    public function testWeekendNowRollsToMonday(): void
    {
        $window = BusinessCalendar::postingWindow('ACH', self::at('2026-12-05 10:00:00'));
        Assert::same('2026-12-08', $window['earliest']);
    }

    public function testPostingInstantIsEasternFivePmAcrossDst(): void
    {
        // Standard time (EST, UTC-5) in November, daylight time (EDT, UTC-4) in March.
        Assert::same('2026-11-03T22:00:00+00:00', BusinessCalendar::easternInstant('2026-11-03', '17:00')->format('c'));
        Assert::same('2027-03-15T21:00:00+00:00', BusinessCalendar::easternInstant('2027-03-15', '17:00')->format('c'));
    }

    public function testValidatePostingDateReturnsDueInstant(): void
    {
        $now = self::at('2026-12-04 15:00:00'); // Friday after the ACH cutoff
        $due = BusinessCalendar::validatePostingDate('ACH', '2026-12-08', '', $now);
        Assert::same('2026-12-08T22:00:00+00:00', $due->format('c'), '17:00 ET on Tue Dec 8 (EST)');
    }

    public function testValidatePostingDateRejectsTooEarlyWeekendAndHoliday(): void
    {
        $now = self::at('2026-12-04 15:00:00');
        Assert::throws(RuntimeException::class, fn () => BusinessCalendar::validatePostingDate('ACH', '2026-12-07', '', $now), 'before earliest');
        Assert::throws(RuntimeException::class, fn () => BusinessCalendar::validatePostingDate('ACH', '2026-12-12', '', $now), 'Saturday');
        Assert::throws(RuntimeException::class, fn () => BusinessCalendar::validatePostingDate('ACH', '2026-12-25', '', $now), 'holiday');
    }

    public function testLaterDateRequiresReason(): void
    {
        $now = self::at('2026-12-04 15:00:00');
        // typicalLatest for ACH is 3 business days after the base (Mon Dec 7) = Thu Dec 10.
        Assert::throws(RuntimeException::class, fn () => BusinessCalendar::validatePostingDate('ACH', '2026-12-11', '', $now), 'no reason');
        Assert::throws(RuntimeException::class, fn () => BusinessCalendar::validatePostingDate('ACH', '2026-12-11', 'abc', $now), 'short reason');
        $due = BusinessCalendar::validatePostingDate('ACH', '2026-12-11', 'Customer asked for later date', $now);
        Assert::same('2026-12-11', BusinessCalendar::easternParts($due)['date']);
    }

    public function testInternalAndQuickPayHaveNoSchedule(): void
    {
        Assert::null(BusinessCalendar::timingPolicy('INTERNAL'));
        Assert::null(BusinessCalendar::timingPolicy('QUICK_PAY'));
        Assert::throws(RuntimeException::class, fn () => BusinessCalendar::timingPolicy('CRYPTO'), 'unknown method');
    }

    public function testInvalidTimingOverridesAreRejected(): void
    {
        Assert::throws(RuntimeException::class, fn () => BusinessCalendar::timingPolicy('ACH', ['BANK_ACH_CUTOFF_ET' => '18:00', 'BANK_ACH_POSTING_ET' => '17:00']), 'posting before cutoff');
        Assert::throws(RuntimeException::class, fn () => BusinessCalendar::timingPolicy('ACH', ['BANK_ACH_CUTOFF_ET' => '25:00']), 'bad time');
    }
}
