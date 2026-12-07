<?php
declare(strict_types=1);

namespace FmbTest;

use Fmb\Ledger;

/**
 * Statement row order (original: getStatementsData). Oldest first; the two legs of one transfer share a timestamp and
 * keep the original's order (the later-recorded row first). The fixture seeds the two legs in that order.
 */
final class StatementOrderTest
{
    public function testOlderRowsComeFirst(): void
    {
        $older = ['id' => 9, 'created_at' => '2026-12-01 10:00:00'];
        $newer = ['id' => 1, 'created_at' => '2026-12-03 09:00:00'];
        Assert::true(Ledger::statementOrder($older, $newer) < 0, 'older row first, whatever its id');
        Assert::true(Ledger::statementOrder($newer, $older) > 0);
    }

    public function testTransferLegsWithOneTimestampKeepTheOriginalOrder(): void
    {
        $out = ['id' => 7, 'created_at' => '2026-12-01 12:00:00']; // Transfer to High-Yield Savings (recorded first)
        $in = ['id' => 8, 'created_at' => '2026-12-01 12:00:00'];  // Transfer from Everyday Checking (recorded second)
        $rows = [$out, $in];
        usort($rows, [Ledger::class, 'statementOrder']);
        Assert::same(8, $rows[0]['id'], 'the later-recorded leg is listed first, as in the original');
        Assert::same(7, $rows[1]['id']);
    }
}
