<?php
declare(strict_types=1);

namespace FmbTest;

use Fmb\History\Generator;
use Fmb\History\Service;

/**
 * The $5,000 checking floor for generated activity: a discretionary debit that would take a checking or savings
 * balance below the floor is skipped (the original application's rule). Credits always post, and card accounts
 * are never floored.
 */
final class CheckingFloorTest
{
    private const FLOOR = 500_000;

    private static function ev(int $amount): array
    {
        return ['amount' => $amount, 'ts' => 0];
    }

    public function testFloorConstantMatchesOriginal(): void
    {
        Assert::same(self::FLOOR, Service::CHECKING_FLOOR_CENTS, '$5,000 in cents');
    }

    public function testDebitBelowFloorIsSkippedAndDoesNotMoveBalance(): void
    {
        $plan = Service::applyFloor(600_000, [self::ev(-200_000)], false);
        Assert::same(600_000, $plan['balance'], 'balance unchanged');
        Assert::same([], $plan['rows'], 'debit not posted');
        Assert::same(1, $plan['skipped'], 'one skipped');
    }

    public function testDebitExactlyToFloorIsAllowed(): void
    {
        $plan = Service::applyFloor(700_000, [self::ev(-200_000)], false);
        Assert::same(500_000, $plan['balance'], 'lands exactly on the floor');
        Assert::same(0, $plan['skipped'], 'not skipped');
    }

    public function testDebitOneCentBelowFloorIsSkipped(): void
    {
        $plan = Service::applyFloor(700_000, [self::ev(-200_001)], false);
        Assert::same(700_000, $plan['balance'], 'one cent below the floor is skipped');
    }

    public function testCreditsAlwaysPostEvenBelowFloor(): void
    {
        $plan = Service::applyFloor(0, [self::ev(100), self::ev(250_000)], false);
        Assert::same(250_100, $plan['balance'], 'credits post from any balance');
        Assert::same(2, count($plan['rows']), 'both credits posted');
    }

    public function testCardAccountsAreNotFloored(): void
    {
        $plan = Service::applyFloor(0, [self::ev(-900_000)], true);
        Assert::same(-900_000, $plan['balance'], 'credit account may go below the floor');
        Assert::same(0, $plan['skipped'], 'not skipped');
    }

    public function testLaterDebitIsEvaluatedAgainstTheRunningBalance(): void
    {
        // 600k: -200k would reach 400k (skipped); -50k reaches 550k (posts); -100k would reach 450k (skipped).
        $plan = Service::applyFloor(600_000, [self::ev(-200_000), self::ev(-50_000), self::ev(-100_000)], false);
        Assert::same(550_000, $plan['balance'], 'only the allowed debit moved the balance');
        Assert::same(2, $plan['skipped'], 'two debits skipped');
        Assert::same(1, count($plan['rows']), 'one debit posted');
    }

    /** The original reconciled history never dips below the floor, so the rule must not change it. */
    public function testOriginalHistoryTriggersNoFloorSkips(): void
    {
        $events = Generator::userHistory('golden.one@example.test')['events'];
        $checking = array_values(array_filter($events, static fn (array $e) => $e['account'] === 'CHECKING'));
        $plan = Service::applyFloor(0, $checking, false);
        Assert::same(0, $plan['skipped'], 'no generated checking debit is skipped');
        Assert::same(24_528_275, $plan['balance'], 'checking ending matches the original reconciliation');
    }
}
