<?php
declare(strict_types=1);

namespace FmbTest;

require_once __DIR__ . '/Support.php';

use Fmb\Db;
use Fmb\PaymentException;
use Fmb\Payments;
use Fmb\Transfers;

/** Customer transfers between own accounts: immediate posting, both legs, ownership, available funds. */
final class TransfersTest
{
    private int $customer;
    private int $from;
    private int $to;

    public function setUp(): void
    {
        Support::reset();
        $this->customer = Support::user();
        $this->from = Support::account($this->customer, 100_000);
        $this->to = Support::account($this->customer, 0, 'SAVINGS');
    }

    private function now(): \DateTimeImmutable
    {
        return Support::fridayAfterCutoff();
    }

    private function refused(string $code, callable $fn): void
    {
        try {
            $fn();
        } catch (PaymentException $e) {
            Assert::same($code, $e->codeName, 'refusal code');
            return;
        }
        throw new \RuntimeException("expected refusal {$code}");
    }

    public function testTransferMovesMoneyAndWritesBothCompletedLegs(): void
    {
        $result = Transfers::internal($this->customer, (string) $this->from, (string) $this->to, '250.00', $this->now());
        Assert::same(25_000, $result['amount']);
        Assert::same(75_000, Support::balance($this->from));
        Assert::same(25_000, Support::balance($this->to));
        $legs = Db::all('SELECT account_id, amount, type, status, payment_method, balance_after FROM transactions WHERE reference = ? ORDER BY amount', [$result['reference']]);
        Assert::same(2, count($legs), 'two legs');
        Assert::same('TRANSFER_OUT', $legs[0]['type']);
        Assert::same(-25_000, (int) $legs[0]['amount']);
        Assert::same(75_000, (int) $legs[0]['balance_after']);
        Assert::same('TRANSFER_IN', $legs[1]['type']);
        Assert::same(25_000, (int) $legs[1]['amount']);
        Assert::same('COMPLETED', $legs[0]['status']);
        Assert::same('COMPLETED', $legs[1]['status']);
        Assert::same('INTERNAL', $legs[0]['payment_method']);
    }

    public function testTransferIsNotSubjectToApprovalModes(): void
    {
        // A transfer posts at once; there is no pending state to approve.
        $result = Transfers::internal($this->customer, (string) $this->from, (string) $this->to, '1.00', $this->now());
        Assert::same('COMPLETED', Support::status($result['reference']));
    }

    public function testInsufficientFundsChangesNothing(): void
    {
        $this->refused('insufficient', fn () => Transfers::internal($this->customer, (string) $this->from, (string) $this->to, '1000.01', $this->now()));
        Assert::same(100_000, Support::balance($this->from));
        Assert::same(0, Support::balance($this->to));
        Assert::same(0, (int) Db::one('SELECT COUNT(*) AS n FROM transactions')['n'], 'no legs written');
    }

    public function testHeldScheduledDebitsReduceWhatCanBeTransferred(): void
    {
        // $800 of a scheduled bill payment is held (PROCESSING): only $200 is available to transfer.
        Db::run("INSERT INTO transactions (account_id, amount, type, category, description, status, reference, scheduled_for)
                 VALUES (?, -80000, 'PAYMENT', 'UTILITY', 'Held bill', 'PROCESSING', 'held-1', '2026-12-08 22:00:00')", [$this->from]);
        $this->refused('insufficient', fn () => Transfers::internal($this->customer, (string) $this->from, (string) $this->to, '250.00', $this->now()));
        Transfers::internal($this->customer, (string) $this->from, (string) $this->to, '200.00', $this->now());
        Assert::same(80_000, Support::balance($this->from), 'posted balance after the transfer');
        Assert::same(20_000, Support::balance($this->to), 'received');
        Assert::same(0, Payments::availableCents($this->from), 'the $800 hold leaves nothing available');
    }

    public function testCannotTransferFromSomeoneElsesAccount(): void
    {
        $other = Support::user();
        $otherAccount = Support::account($other, 50_000);
        $this->refused('transfer-accounts', fn () => Transfers::internal($this->customer, (string) $otherAccount, (string) $this->to, '10.00', $this->now()));
        Assert::same(50_000, Support::balance($otherAccount), 'untouched');
    }

    public function testSameAccountAndNonPositiveAmountsAreRefused(): void
    {
        $this->refused('transfer-accounts', fn () => Transfers::internal($this->customer, (string) $this->from, (string) $this->from, '10.00', $this->now()));
        $this->refused('transfer-amount', fn () => Transfers::internal($this->customer, (string) $this->from, (string) $this->to, '0', $this->now()));
        $this->refused('transfer-amount', fn () => Transfers::internal($this->customer, (string) $this->from, (string) $this->to, '-5.00', $this->now()));
        $this->refused('transfer-amount', fn () => Transfers::internal($this->customer, (string) $this->from, (string) $this->to, 'abc', $this->now()));
        Assert::same(100_000, Support::balance($this->from));
    }
}
