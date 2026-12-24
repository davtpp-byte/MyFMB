<?php
declare(strict_types=1);

namespace FmbTest;

require_once __DIR__ . '/Support.php';

use DateTimeImmutable;
use DateTimeZone;
use Fmb\Db;
use Fmb\PaymentException;
use Fmb\Payments;

/** Ledger behaviour against a real MariaDB/MySQL server: modes, schedules, holds, posting, claims. */
final class PaymentsTest
{
    private int $admin;
    private int $customer;
    private int $account;

    public function setUp(): void
    {
        Support::reset();
        $this->admin = Support::user('ADMIN');
        $this->customer = Support::user();
        $this->account = Support::account($this->customer, 100_000); // $1,000.00
    }

    private function now(): DateTimeImmutable
    {
        return Support::fridayAfterCutoff();
    }

    private function utc(string $local): DateTimeImmutable
    {
        return new DateTimeImmutable($local, new DateTimeZone('UTC'));
    }

    public function testNormalModePostsImmediatelyOnApproval(): void
    {
        Support::pending($this->account, -25_000, 'ref-normal');
        $result = Payments::approve($this->admin, 'ref:ref-normal', '', '', $this->now(), 'NORMAL');
        Assert::same('approved', $result['status']);
        Assert::same(75_000, Support::balance($this->account));
        Assert::same('COMPLETED', Support::status('ref-normal'));
        Assert::same(75_000, (int) Db::one("SELECT balance_after FROM transactions WHERE reference = 'ref-normal'")['balance_after']);
    }

    public function testRealLifeModeSchedulesWithoutMovingBalanceAndHoldsFunds(): void
    {
        Support::pending($this->account, -25_000, 'ref-rl');
        $result = Payments::approve($this->admin, 'ref:ref-rl', '2026-12-08', '', $this->now(), 'REAL_LIFE');
        Assert::same('scheduled', $result['status']);
        Assert::same('2026-12-08 22:00:00.000000', $result['scheduled_for'], '5:00 PM ET on Tue Dec 8 (EST) is 22:00 UTC');
        Assert::same(100_000, Support::balance($this->account), 'posted balance unchanged until due');
        Assert::same(75_000, Payments::availableCents($this->account), 'available reflects the hold');
        Assert::same('PROCESSING', Support::status('ref-rl'));
    }

    public function testScheduledPaymentNeverPostsEarly(): void
    {
        Support::pending($this->account, -25_000, 'ref-early');
        Payments::approve($this->admin, 'ref:ref-early', '2026-12-08', '', $this->now(), 'REAL_LIFE');
        $justBefore = $this->utc('2026-12-08 21:59:59');
        Assert::same([], Payments::postDue($justBefore), 'nothing due a second early');
        Assert::same(100_000, Support::balance($this->account));
        Assert::same('PROCESSING', Support::status('ref-early'));
    }

    public function testSwitchingToNormalNeverPostsAlreadyApprovedSchedules(): void
    {
        Support::pending($this->account, -25_000, 'ref-sched');
        Payments::approve($this->admin, 'ref:ref-sched', '2026-12-08', '', $this->now(), 'REAL_LIFE');
        // Admin now uses Normal mode for a different payment.
        Support::pending($this->account, -1_000, 'ref-other');
        Payments::approve($this->admin, 'ref:ref-other', '', '', $this->now(), 'NORMAL');
        Assert::same(99_000, Support::balance($this->account), 'only the Normal-mode payment posted');
        Assert::same('PROCESSING', Support::status('ref-sched'), 'scheduled payment still waiting');
        Assert::same([], Payments::postDue($this->utc('2026-12-08 21:00:00')), 'still not due');
    }

    public function testDueScheduledPaymentPostsExactlyOnceAtPostingTime(): void
    {
        Support::pending($this->account, -25_000, 'ref-due');
        Payments::approve($this->admin, 'ref:ref-due', '2026-12-08', '', $this->now(), 'REAL_LIFE');
        $first = Payments::postDue($this->utc('2026-12-08 22:00:00'));
        Assert::same('posted', $first[0]['status']);
        Assert::same(75_000, Support::balance($this->account));
        Assert::same([], Payments::postDue($this->utc('2026-12-09 00:00:00')), 'second run does nothing');
        Assert::same(75_000, Support::balance($this->account), 'no double posting');
    }

    public function testInsufficientFundsRejectsWithoutPartialChange(): void
    {
        Support::pending($this->account, -200_000, 'ref-big');
        Assert::throws(PaymentException::class, fn () => Payments::approve($this->admin, 'ref:ref-big', '', '', $this->now(), 'NORMAL'));
        Assert::same(100_000, Support::balance($this->account));
        Assert::same('PENDING_APPROVAL', Support::status('ref-big'), 'still pending for review');
    }

    public function testDuplicateApprovalIsRejectedAndChargesOnce(): void
    {
        Support::pending($this->account, -25_000, 'ref-dup');
        Payments::approve($this->admin, 'ref:ref-dup', '', '', $this->now(), 'NORMAL');
        try {
            Payments::approve($this->admin, 'ref:ref-dup', '', '', $this->now(), 'NORMAL');
            throw new \RuntimeException('second approval should fail');
        } catch (PaymentException $e) {
            Assert::same('unavailable', $e->codeName);
        }
        Assert::same(75_000, Support::balance($this->account));
    }

    public function testCustomerCannotApprove(): void
    {
        Support::pending($this->account, -25_000, 'ref-auth');
        Assert::throws(PaymentException::class, fn () => Payments::approve($this->customer, 'ref:ref-auth', '', '', $this->now(), 'NORMAL'));
        Assert::same(100_000, Support::balance($this->account));
    }

    public function testAdminCreditPostsImmediatelyInRealLifeMode(): void
    {
        Support::pending($this->account, 5_000, 'adminach_credit1');
        $result = Payments::approve($this->admin, 'ref:adminach_credit1', '', '', $this->now(), 'REAL_LIFE');
        Assert::same('approved', $result['status']);
        Assert::same(105_000, Support::balance($this->account));
    }

    public function testScheduledDebitsReduceAvailableForLaterApprovals(): void
    {
        Support::pending($this->account, -60_000, 'ref-hold');
        Payments::approve($this->admin, 'ref:ref-hold', '2026-12-08', '', $this->now(), 'REAL_LIFE');
        Support::pending($this->account, -50_000, 'ref-second');
        Assert::throws(PaymentException::class, fn () => Payments::approve($this->admin, 'ref:ref-second', '', '', $this->now(), 'NORMAL'), 'held $600 leaves only $400');
        Assert::same(100_000, Support::balance($this->account));
    }

    public function testScheduleRejectsWeekendAndShortReasonForLaterDate(): void
    {
        Support::pending($this->account, -1_000, 'ref-weekend');
        Assert::throws(PaymentException::class, fn () => Payments::approve($this->admin, 'ref:ref-weekend', '2026-12-12', '', $this->now(), 'REAL_LIFE'));
        Support::pending($this->account, -1_000, 'ref-late');
        Assert::throws(PaymentException::class, fn () => Payments::approve($this->admin, 'ref:ref-late', '2026-12-11', '', $this->now(), 'REAL_LIFE'), 'later than typical window needs a reason');
        Assert::same('PENDING_APPROVAL', Support::status('ref-late'));
    }

    public function testRejectDeclinesWholeGroup(): void
    {
        Support::pending($this->account, -1_000, 'ref-no');
        Payments::reject($this->admin, 'ref:ref-no', $this->now());
        Assert::same('REJECTED', Support::status('ref-no'));
        Assert::same(100_000, Support::balance($this->account));
    }
}
