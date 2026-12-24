<?php
declare(strict_types=1);

namespace FmbTest;

require_once __DIR__ . '/Support.php';

use Fmb\Db;
use Fmb\PaymentException;
use Fmb\Payments;
use Fmb\Transfers;

/**
 * Customer transfers between own accounts. Matches the original `transferAction`: both legs are written as
 * PENDING_APPROVAL (INTERNAL, one shared trf_ reference), no balance changes until an administrator approves the
 * group, and the group posts at once on approval in both modes (INTERNAL has no schedule).
 */
final class TransfersTest
{
    private int $customer;
    private int $admin;
    private int $from;
    private int $to;

    public function setUp(): void
    {
        Support::reset();
        $this->customer = Support::user();
        $this->admin = Support::user('ADMIN');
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

    /** @return list<array<string,mixed>> */
    private function legs(string $reference): array
    {
        return Db::all('SELECT account_id, amount, type, status, payment_method, description, counterparty, balance_after, posted_at FROM transactions WHERE reference = ? ORDER BY amount', [$reference]);
    }

    public function testTransferWritesTwoPendingLegsAndChangesNoBalance(): void
    {
        $result = Transfers::internal($this->customer, (string) $this->from, (string) $this->to, '250.00', $this->now());
        Assert::same(25_000, $result['amount']);
        Assert::same(100_000, Support::balance($this->from), 'source untouched until approval');
        Assert::same(0, Support::balance($this->to), 'destination untouched until approval');
        Assert::same('PENDING_APPROVAL', Support::status($result['reference']));

        $legs = $this->legs($result['reference']);
        Assert::same(2, count($legs), 'two legs');
        Assert::same('TRANSFER_OUT', $legs[0]['type']);
        Assert::same(-25_000, (int) $legs[0]['amount']);
        Assert::same(true, str_starts_with((string) $legs[0]['description'], 'Transfer to '), 'source leg description');
        Assert::same(true, str_starts_with((string) $legs[1]['description'], 'Transfer from '), 'destination leg description');
        Assert::same('TRANSFER_IN', $legs[1]['type']);
        Assert::same(25_000, (int) $legs[1]['amount']);
        Assert::same('PENDING_APPROVAL', $legs[0]['status']);
        Assert::same('PENDING_APPROVAL', $legs[1]['status']);
        Assert::same('INTERNAL', $legs[0]['payment_method']);
        Assert::same('INTERNAL', $legs[1]['payment_method']);
        Assert::same(null, $legs[0]['posted_at'], 'no posting time before approval');
        Assert::same(null, $legs[0]['balance_after'], 'no running balance before approval');
        Assert::same(true, str_starts_with($result['reference'], 'trf_'), 'trf_ reference');
    }

    public function testApprovalPostsBothLegsInNormalMode(): void
    {
        $result = Transfers::internal($this->customer, (string) $this->from, (string) $this->to, '250.00', $this->now());
        Payments::approve($this->admin, 'ref:' . $result['reference'], '', '', $this->now(), 'NORMAL');
        Assert::same(75_000, Support::balance($this->from));
        Assert::same(25_000, Support::balance($this->to));
        Assert::same('COMPLETED', Support::status($result['reference']));
        Assert::same(2, (int) Db::one("SELECT COUNT(*) AS n FROM transactions WHERE reference = ? AND status = 'COMPLETED'", [$result['reference']])['n']);
    }

    public function testApprovalPostsAtOnceInRealLifeMode(): void
    {
        // The original does not schedule INTERNAL transfers (no timing policy), so Real-life mode posts them at once too.
        $result = Transfers::internal($this->customer, (string) $this->from, (string) $this->to, '40.00', $this->now());
        Payments::approve($this->admin, 'ref:' . $result['reference'], '2026-12-08', '', $this->now(), 'REAL_LIFE');
        // '40.00' is 4,000 cents.
        Assert::same(96_000, Support::balance($this->from));
        Assert::same(4_000, Support::balance($this->to));
        Assert::same('COMPLETED', Support::status($result['reference']));
    }

    public function testRejectingTheGroupChangesNoBalance(): void
    {
        $result = Transfers::internal($this->customer, (string) $this->from, (string) $this->to, '90.00', $this->now());
        Payments::reject($this->admin, 'ref:' . $result['reference'], $this->now());
        Assert::same(100_000, Support::balance($this->from));
        Assert::same(0, Support::balance($this->to));
        Assert::same('REJECTED', Support::status($result['reference']));
    }

    public function testSecondApprovalChangesNothing(): void
    {
        $result = Transfers::internal($this->customer, (string) $this->from, (string) $this->to, '10.00', $this->now());
        Payments::approve($this->admin, 'ref:' . $result['reference'], '', '', $this->now(), 'NORMAL');
        $this->refused('unavailable', fn () => Payments::approve($this->admin, 'ref:' . $result['reference'], '', '', $this->now(), 'NORMAL'));
        // '10.00' is 1,000 cents.
        Assert::same(99_000, Support::balance($this->from), 'posted once');
        Assert::same(1_000, Support::balance($this->to), 'posted once');
    }

    public function testInsufficientFundsChangesNothing(): void
    {
        $this->refused('insufficient', fn () => Transfers::internal($this->customer, (string) $this->from, (string) $this->to, '1000.01', $this->now()));
        Assert::same(100_000, Support::balance($this->from));
        Assert::same(0, Support::balance($this->to));
        Assert::same(0, (int) Db::one('SELECT COUNT(*) AS n FROM transactions')['n'], 'no legs written');
    }

    public function testHeldScheduledDebitsReduceWhatCanBeRequested(): void
    {
        // $800 of a scheduled bill payment is held (PROCESSING): only $200 is available to request.
        Db::run("INSERT INTO transactions (account_id, amount, type, category, description, status, reference, scheduled_for)
                 VALUES (?, -80000, 'PAYMENT', 'UTILITY', 'Held bill', 'PROCESSING', 'held-1', '2026-12-08 22:00:00')", [$this->from]);
        $this->refused('insufficient', fn () => Transfers::internal($this->customer, (string) $this->from, (string) $this->to, '250.00', $this->now()));
        $result = Transfers::internal($this->customer, (string) $this->from, (string) $this->to, '200.00', $this->now());
        Assert::same('PENDING_APPROVAL', Support::status($result['reference']));
        Assert::same(100_000, Support::balance($this->from), 'still untouched while pending');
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
