<?php
declare(strict_types=1);

namespace FmbTest;

use Fmb\History\ContinuingGenerator;
use Fmb\History\Generator;
use Fmb\History\ProductHistory;

/**
 * Differential test (no database): the PHP history generators must reproduce, event for event, the
 * outputs of the ORIGINAL TypeScript generators captured in php/tests/fixtures/history-golden.json by
 * php/tools/golden/history-golden.ts. Covers the full 2023-2026 history with its summary, both continuation
 * windows, and every product-history series, for three fictional identities.
 */
final class HistoryGoldenTest
{
    /** @return array{account:string,date:string,amount:int,type:string,category:string,description:string,counterparty:?string,paymentMethod:?string,internal:bool,opening:bool} */
    private static function canonical(array $e): array
    {
        return [
            'account' => $e['account'],
            'date' => gmdate('Y-m-d\TH:i:s.000\Z', $e['ts']),
            'amount' => $e['amount'],
            'type' => $e['type'],
            'category' => $e['category'],
            'description' => $e['description'],
            'counterparty' => $e['counterparty'],
            'paymentMethod' => $e['paymentMethod'],
            'internal' => (bool) $e['internal'],
            'opening' => (bool) $e['opening'],
        ];
    }

    private static function golden(): array
    {
        $raw = (string) file_get_contents(__DIR__ . '/../fixtures/history-golden.json');
        return json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    }

    /** Compares two event lists; fails with the first differing index. */
    private static function assertSameEvents(array $expected, array $actual, string $label): void
    {
        Assert::same(count($expected), count($actual), "{$label}: event count");
        foreach ($expected as $i => $want) {
            $got = self::canonical($actual[$i]);
            if ($got !== $want) {
                throw new \RuntimeException("{$label}: event #{$i} differs\n got: " . json_encode($got) . "\nwant: " . json_encode($want));
            }
        }
    }

    public function testFullHistoryAndSummaryMatchOriginal(): void
    {
        $golden = self::golden();
        foreach ($golden['history'] as $key => $expected) {
            $result = Generator::userHistory($key);
            self::assertSameEvents($expected['events'], $result['events'], "history {$key}");
            $s = $result['summary'];
            $g = $expected['summary'];
            Assert::same($g['openingCredits'], $s['openingCredits'], "{$key} openingCredits");
            Assert::same($g['laterCredits'], $s['laterCredits'], "{$key} laterCredits");
            Assert::same($g['externalDebits'], $s['externalDebits'], "{$key} externalDebits");
            Assert::same($g['checkingEnding'], $s['checkingEnding'], "{$key} checkingEnding");
            Assert::same($g['savingsEnding'], $s['savingsEnding'], "{$key} savingsEnding");
            Assert::same($g['endingTotal'], $s['endingTotal'], "{$key} endingTotal");
        }
    }

    public function testContinuationWindowsMatchOriginal(): void
    {
        $golden = self::golden();
        foreach ($golden['continuation'] as $key => $windows) {
            foreach ($windows as $w) {
                $from = (new \DateTimeImmutable($w['from']))->getTimestamp();
                $to = (new \DateTimeImmutable($w['to']))->getTimestamp();
                self::assertSameEvents($w['events'], ContinuingGenerator::generate($key, $from, $to), "continuation {$key} to {$w['to']}");
            }
        }
    }

    public function testProductHistoryMatchesOriginal(): void
    {
        $golden = self::golden();
        $through = gmmktime(12, 0, 0, 2, 15, 2027);
        $checked = 0;
        foreach ($golden['products'] as $key => $series) {
            foreach ($series as $code => $expected) {
                self::assertSameEvents($expected, ProductHistory::generate($key, $code, $through), "product {$code} for {$key}");
                $checked += count($expected);
            }
        }
        Assert::true($checked > 2000, 'product fixture loaded');
    }
}
