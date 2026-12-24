<?php
declare(strict_types=1);

namespace FmbTest;

use DateTimeImmutable;
use DateTimeZone;
use Fmb\BusinessCalendar;
use RuntimeException;

/**
 * Differential test: the PHP calendar must reproduce, row for row, outputs captured from the
 * original TypeScript implementation (php/tools/golden/calendar-golden.ts) for all of 2026,
 * including both DST transitions and every cutoff boundary.
 */
final class BusinessCalendarGoldenTest
{
    public function testMatchesOriginalTypeScriptOutputsFor2026(): void
    {
        $rows = json_decode((string) file_get_contents(__DIR__ . '/../fixtures/calendar-golden.json'), true, 512, JSON_THROW_ON_ERROR);
        Assert::true(count($rows) > 7000, 'fixture loaded');
        $checked = 0;
        foreach ($rows as $row) {
            if ($row[0] === 'day') {
                [, $day, $flag] = $row;
                Assert::same($flag === 1, BusinessCalendar::isBusinessDay($day), "isBusinessDay {$day}");
                $checked++;
                continue;
            }
            [, $day, $time, $method, $earliest, $latest, $posting] = $row;
            $now = BusinessCalendar::easternInstant($day, $time);
            $window = BusinessCalendar::postingWindow($method, $now);
            $where = "{$method} {$day} {$time} ET";
            Assert::same($earliest, $window['earliest'], "earliest {$where}");
            Assert::same($latest, $window['typicalLatest'], "typicalLatest {$where}");
            try {
                $actual = BusinessCalendar::validatePostingDate($method, $earliest, '', $now)
                    ->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s') . '.000Z';
            } catch (RuntimeException) {
                $actual = 'ERR';
            }
            Assert::same($posting, $actual, "posting instant {$where}");
            $checked++;
        }
        Assert::true($checked > 7000, "rows compared: {$checked}");
    }
}
