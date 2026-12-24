<?php
declare(strict_types=1);

namespace FmbTest;

require_once __DIR__ . '/Support.php';

use DateTimeImmutable;
use DateTimeZone;
use Fmb\Backfill;
use Fmb\Db;
use Fmb\History\Service;
use RuntimeException;

/** Backfill: all-or-nothing per customer, idempotent, and never replacing existing activity. */
final class BackfillTest
{
    private int $customer;
    private string $email;

    public function setUp(): void
    {
        Support::reset();
        $this->customer = Support::user();
        $this->email = (string) Db::one('SELECT email AS e FROM users WHERE id = ?', [$this->customer])['e'];
    }

    private function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-12-04 15:00:00', new DateTimeZone('UTC'));
    }

    private function count(): int
    {
        return (int) Db::one('SELECT COUNT(*) AS n FROM transactions t JOIN accounts a ON a.id = t.account_id WHERE a.user_id = ?', [$this->customer])['n'];
    }

    public function testApplyAddsHistoryOnceAndThenSkips(): void
    {
        $rows = Backfill::apply($this->now(), $this->email);
        Assert::same('ADDED', $rows[0]['status'], 'first run adds');
        $added = $this->count();
        Assert::true($added > 1000, 'standard history is substantial: ' . $added);
        Assert::same(34_528_275, $rows[0]['summary']['endingTotal'], 'opening history matches the original totals');

        $again = Backfill::apply($this->now(), $this->email);
        Assert::same('SKIP_HAS_ACTIVITY', $again[0]['status'], 'second run skips');
        Assert::same($added, $this->count(), 'second run changes nothing');
    }

    public function testLedgerIsCompleteAfterApply(): void
    {
        Backfill::apply($this->now(), $this->email);
        $accounts = Db::all('SELECT id, balance FROM accounts WHERE user_id = ?', [$this->customer]);
        Assert::true($accounts !== [], 'accounts exist');
        foreach ($accounts as $a) {
            $sum = (int) Db::one("SELECT COALESCE(SUM(amount), 0) AS s FROM transactions WHERE account_id = ? AND status = 'COMPLETED'", [$a['id']])['s'];
            Assert::same($sum, (int) $a['balance'], 'balance equals the completed ledger');
        }
    }

    public function testCustomerWithActivityIsNeverReplaced(): void
    {
        $account = Support::account($this->customer, 50_000);
        Db::run("INSERT INTO transactions (account_id, amount, type, category, description, status) VALUES (?, 1000, 'DEPOSIT', 'TRANSFER', 'Real', 'COMPLETED')", [$account]);
        $before = Db::one("SELECT COUNT(*) AS n FROM transactions WHERE account_id = ?", [$account])['n'];
        $rows = Backfill::apply($this->now(), $this->email);
        Assert::same('SKIP_HAS_ACTIVITY', $rows[0]['status'], 'skipped');
        Assert::same($before, Db::one("SELECT COUNT(*) AS n FROM transactions WHERE account_id = ?", [$account])['n'], 'existing rows untouched');
        Assert::same(0, (int) Db::one('SELECT COUNT(*) AS n FROM transactions WHERE is_history = 1')['n'], 'no simulated rows added');
    }

    /** The reason history and continuation share one transaction: a failure after the opening rows leaves nothing. */
    public function testOpeningHistoryRollsBackWithAFailedStep(): void
    {
        try {
            Db::transaction(function (): void {
                Service::includeHistory($this->customer);
                throw new RuntimeException('simulated failure after the opening history');
            });
            throw new RuntimeException('the failure should have propagated');
        } catch (RuntimeException $e) {
            Assert::same('simulated failure after the opening history', $e->getMessage(), 'propagated');
        }
        Assert::same(0, $this->count(), 'no partial ledger was committed');
        Assert::same(0, (int) Db::one('SELECT COUNT(*) AS n FROM accounts WHERE user_id = ?', [$this->customer])['n'], 'accounts created in the same step were rolled back');
    }

    public function testNestedStepFailureRollsBackOnlyItsOwnWork(): void
    {
        $outer = Support::account($this->customer, 100);
        Db::transaction(function () use ($outer): void {
            Db::run("INSERT INTO transactions (account_id, amount, type, category, description, status) VALUES (?, 1, 'DEPOSIT', 'TRANSFER', 'outer', 'COMPLETED')", [$outer]);
            try {
                Db::transaction(function () use ($outer): void {
                    Db::run("INSERT INTO transactions (account_id, amount, type, category, description, status) VALUES (?, 2, 'DEPOSIT', 'TRANSFER', 'inner', 'COMPLETED')", [$outer]);
                    throw new RuntimeException('inner failure');
                });
            } catch (RuntimeException) {
                // The outer step decides what to do next; the inner work must already be gone.
            }
        });
        $descriptions = array_column(Db::all('SELECT description FROM transactions WHERE account_id = ?', [$outer]), 'description');
        Assert::same(['outer'], $descriptions, 'only the outer work remains');
    }
}
