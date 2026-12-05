<?php
declare(strict_types=1);

namespace FmbTest;

require_once __DIR__ . '/Support.php';

use DateTimeImmutable;
use DateTimeZone;
use Fmb\BillPay;
use Fmb\Db;
use Fmb\PaymentException;
use Fmb\Payments;

/** Bill pay: saved billers, payments that wait for approval, and posting under Normal and Real-life modes. */
final class BillPayTest
{
    private int $admin;
    private int $customer;
    private int $account;
    private int $payee;

    public function setUp(): void
    {
        Support::reset();
        $this->admin = Support::user('ADMIN');
        $this->customer = Support::user();
        $this->account = Support::account($this->customer, 100_000); // $1,000.00
        $this->payee = BillPay::addPayee($this->customer, 'Metro Power', 'UTILITIES', '00-1234-567890')['id'];
    }

    private function now(): DateTimeImmutable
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

    private function pay(string $amount = '60.00', string $date = '2026-12-08'): string
    {
        return BillPay::pay($this->customer, (string) $this->payee, (string) $this->account, $amount, $date, 'ONCE', '', $this->now())['confirmation'];
    }

    public function testAddingPayeeStoresMaskAndEncryptsTheNumber(): void
    {
        $row = Db::one('SELECT name, account_mask, encrypted_account_number FROM bill_payees WHERE id = ?', [$this->payee]);
        Assert::same('Metro Power', $row['name']);
        Assert::same('•••• 7890', $row['account_mask']);
        Assert::true(!str_contains((string) $row['encrypted_account_number'], '1234567890'), 'number is not stored in clear');
    }

    public function testPayeeValidation(): void
    {
        $this->refused('payee-name', fn () => BillPay::addPayee($this->customer, 'A', 'UTILITIES', '1234567890'));
        $this->refused('payee-account', fn () => BillPay::addPayee($this->customer, 'Gas Co', 'UTILITIES', '12'));
    }

    public function testPaymentWaitsForApprovalAndMovesNoMoney(): void
    {
        $ref = $this->pay();
        Assert::same(100_000, Support::balance($this->account), 'nothing posts on submission');
        Assert::same('PENDING_APPROVAL', Support::status($ref));
        $row = Db::one('SELECT payment_method, type, amount, category, description FROM transactions WHERE reference = ?', [$ref]);
        Assert::same('BILL_PAY', $row['payment_method']);
        Assert::same('PAYMENT', $row['type']);
        Assert::same(-6_000, (int) $row['amount']);
        Assert::same('Metro Power', $row['description']);
        Assert::same('PENDING_APPROVAL', Db::one('SELECT status FROM bill_payments WHERE confirmation_number = ?', [$ref])['status']);
    }

    public function testNormalModeApprovalPostsImmediately(): void
    {
        $ref = $this->pay();
        $result = Payments::approve($this->admin, 'ref:' . $ref, '', '', $this->now(), 'NORMAL');
        Assert::same('approved', $result['status']);
        Assert::same(94_000, Support::balance($this->account));
        Assert::same('COMPLETED', Support::status($ref));
        Assert::same('COMPLETED', $this->billStatus($ref), 'the bill payment is COMPLETED once it posts');
    }

    public function testRealLifeApprovalSchedulesAndHoldsFunds(): void
    {
        $ref = $this->pay();
        $result = Payments::approve($this->admin, 'ref:' . $ref, '2026-12-08', '', $this->now(), 'REAL_LIFE');
        Assert::same('scheduled', $result['status']);
        Assert::same(100_000, Support::balance($this->account), 'posted balance unchanged until the posting day');
        Assert::same(94_000, Payments::availableCents($this->account), 'available reflects the hold');
        Assert::same('PROCESSING', Support::status($ref));
        Assert::same('PROCESSING', $this->billStatus($ref), 'the bill payment is PROCESSING while it is scheduled');
    }

    public function testSwitchingToNormalNeverPostsAnApprovedSchedule(): void
    {
        $scheduled = $this->pay('60.00');
        Payments::approve($this->admin, 'ref:' . $scheduled, '2026-12-08', '', $this->now(), 'REAL_LIFE');
        $other = $this->pay('5.00');
        Payments::approve($this->admin, 'ref:' . $other, '', '', $this->now(), 'NORMAL');
        Assert::same(99_500, Support::balance($this->account), 'only the Normal-mode payment posted');
        Assert::same('PROCESSING', Support::status($scheduled), 'approved schedule still waiting');
        Assert::same([], Payments::postDue(new DateTimeImmutable('2026-12-08 21:00:00', new DateTimeZone('UTC'))), 'not due yet');
    }

    public function testRejectedBillPaymentIsCanceled(): void
    {
        $ref = $this->pay();
        Payments::reject($this->admin, 'ref:' . $ref, $this->now());
        Assert::same('REJECTED', Support::status($ref));
        Assert::same('CANCELED', $this->billStatus($ref), 'the bill payment is CANCELED when rejected');
        Assert::same(100_000, Support::balance($this->account), 'a rejected payment moves no money');
    }

    private function billStatus(string $reference): string
    {
        return (string) Db::one('SELECT status FROM bill_payments WHERE confirmation_number = ?', [$reference])['status'];
    }

    public function testScheduledBillPostsOnceOnItsPostingDay(): void
    {
        $ref = $this->pay();
        Payments::approve($this->admin, 'ref:' . $ref, '2026-12-08', '', $this->now(), 'REAL_LIFE');
        $posted = Payments::postDue(new DateTimeImmutable('2026-12-08 22:00:00', new DateTimeZone('UTC')));
        Assert::same(1, count($posted), 'posted once');
        Assert::same(94_000, Support::balance($this->account));
        Assert::same([], Payments::postDue(new DateTimeImmutable('2026-12-09 22:00:00', new DateTimeZone('UTC'))), 'not posted again');
    }

    public function testInsufficientFundsAreRefusedAtPayment(): void
    {
        $this->refused('insufficient', fn () => $this->pay('1000.01'));
        Assert::same(0, (int) Db::one('SELECT COUNT(*) AS n FROM bill_payments')['n'], 'no request written');
    }

    public function testPastDateAndUnknownPayeeAreRefused(): void
    {
        $this->refused('bill-date', fn () => $this->pay('10.00', '2026-11-01'));
        $other = Support::user();
        $otherPayee = BillPay::addPayee($other, 'Other Co', 'OTHER', '99998888')['id'];
        $this->refused('payee', fn () => BillPay::pay($this->customer, (string) $otherPayee, (string) $this->account, '10.00', '2026-12-08', 'ONCE', '', $this->now()));
    }
}
