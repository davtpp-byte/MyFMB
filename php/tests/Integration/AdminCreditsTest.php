<?php
declare(strict_types=1);

namespace FmbTest;

require_once __DIR__ . '/Support.php';

use DateTimeImmutable;
use DateTimeZone;
use Fmb\AdminCredits;
use Fmb\Db;
use Fmb\PaymentException;
use Fmb\Payments;

/** Administrator credits against a real database: pending until approved, bulk targeting, limits, refusals. */
final class AdminCreditsTest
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

    /** @return array<string,string> a valid form, overridable per test */
    private function form(array $over = []): array
    {
        return array_merge([
            'paymentMethod' => 'ACH',
            'senderName' => 'Jordan Lee',
            'sourceName' => 'Example Credit Union',
            'sourceLast4' => '4321',
            'amount' => '250.00',
            'activityDate' => '2026-11-20',
            'confirm' => 'yes',
            'bulkConfirm' => '',
        ], $over);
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

    public function testSingleCreditIsPendingUntilApprovedThenPostsOnce(): void
    {
        $result = AdminCredits::submit((string) $this->account, $this->form(), $this->now());
        Assert::same(1, $result['count'], 'one account');
        Assert::same(100_000, Support::balance($this->account), 'nothing posts on submission');
        Assert::same('PENDING_APPROVAL', Support::status($result['reference']), 'waits for approval');

        $approved = Payments::approve($this->admin, 'ref:' . $result['reference'], '', '', $this->now(), 'NORMAL');
        Assert::same('approved', $approved['status']);
        Assert::same(125_000, Support::balance($this->account), 'credit posted');
        Assert::same('COMPLETED', Support::status($result['reference']));
    }

    public function testCreditPostsImmediatelyOnApprovalInRealLifeMode(): void
    {
        $result = AdminCredits::submit((string) $this->account, $this->form(['paymentMethod' => 'WIRE']), $this->now());
        $approved = Payments::approve($this->admin, 'ref:' . $result['reference'], '', '', $this->now(), 'REAL_LIFE');
        Assert::same('approved', $approved['status'], 'admin credits never schedule');
        Assert::same(125_000, Support::balance($this->account));
    }

    public function testCreditRowsCarryActivityDateAndSenderDetails(): void
    {
        $result = AdminCredits::submit((string) $this->account, $this->form(), $this->now());
        $row = Db::one('SELECT * FROM transactions WHERE reference = ?', [$result['reference']]);
        Assert::same('2026-11-20 12:00:00.000000', (string) $row['created_at'], 'activity date, noon UTC');
        Assert::same('Jordan Lee', $row['description']);
        Assert::same('Example Credit Union · •••• 4321', $row['counterparty']);
        Assert::same('DEPOSIT', $row['type']);
        Assert::same(25_000, (int) $row['amount']);
        Assert::true(str_starts_with((string) $row['reference'], 'adminach_'), 'reference prefix drives posting rules');
    }

    public function testBulkCreditTargetsEachApprovedCustomersFirstCheckingOnly(): void
    {
        $second = Support::user();
        $secondChecking = Support::account($second, 0);
        Support::account($second, 0, 'SAVINGS');          // not a checking account
        $pending = Support::user('CUSTOMER', 'PENDING_APPROVAL');
        Support::account($pending, 0);                    // enrollment not approved

        $result = AdminCredits::submit(AdminCredits::ALL_CUSTOMERS, $this->form(['bulkConfirm' => 'yes']), $this->now());
        Assert::same(2, $result['count'], 'two approved customers, one checking account each');

        $approved = Payments::approve($this->admin, 'ref:' . $result['reference'], '', '', $this->now(), 'NORMAL');
        Assert::same('approved', $approved['status']);
        Assert::same(125_000, Support::balance($this->account));
        Assert::same(25_000, Support::balance($secondChecking));
        Assert::same(2, (int) Db::one('SELECT COUNT(*) AS n FROM transactions WHERE reference = ?', [$result['reference']])['n']);
    }

    public function testBulkCreditNeedsSecondConfirmation(): void
    {
        $this->refused('credit-confirm', fn () => AdminCredits::submit(AdminCredits::ALL_CUSTOMERS, $this->form(), $this->now()));
        Assert::same(0, (int) Db::one('SELECT COUNT(*) AS n FROM transactions')['n'], 'nothing written');
    }

    public function testSubmissionNeedsConfirmation(): void
    {
        $this->refused('credit-confirm', fn () => AdminCredits::submit((string) $this->account, $this->form(['confirm' => '']), $this->now()));
    }

    public function testAmountLimitsMatchOriginal(): void
    {
        $this->refused('credit-limit', fn () => AdminCredits::submit((string) $this->account, $this->form(['amount' => '100000.01']), $this->now()));
        $ok = AdminCredits::submit((string) $this->account, $this->form(['amount' => '100000.00']), $this->now());
        Assert::same(1, $ok['count'], 'ACH at exactly $100,000 is allowed');
        $wire = AdminCredits::submit((string) $this->account, $this->form(['paymentMethod' => 'WIRE', 'amount' => '5000000.00']), $this->now());
        Assert::same(1, $wire['count'], 'wires allow up to $10 million');
        $this->refused('credit-error', fn () => AdminCredits::submit((string) $this->account, $this->form(['amount' => '0.99']), $this->now()));
    }

    public function testRejectsInvalidSenderSourceAndDate(): void
    {
        $this->refused('credit-error', fn () => AdminCredits::submit((string) $this->account, $this->form(['senderName' => 'J']), $this->now()));
        $this->refused('credit-error', fn () => AdminCredits::submit((string) $this->account, $this->form(['senderName' => 'Account 12345678']), $this->now()));
        $this->refused('credit-error', fn () => AdminCredits::submit((string) $this->account, $this->form(['sourceLast4' => '43']), $this->now()));
        $this->refused('credit-error', fn () => AdminCredits::submit((string) $this->account, $this->form(['activityDate' => '2026-02-30']), $this->now()));
        $this->refused('credit-error', fn () => AdminCredits::submit((string) $this->account, $this->form(['paymentMethod' => 'CARD']), $this->now()));
    }

    public function testCannotCreditUnapprovedCustomerOrUnknownAccount(): void
    {
        $pending = Support::user('CUSTOMER', 'PENDING_APPROVAL');
        $pendingAccount = Support::account($pending, 0);
        $this->refused('account', fn () => AdminCredits::submit((string) $pendingAccount, $this->form(), $this->now()));
        $this->refused('account', fn () => AdminCredits::submit('999999999', $this->form(), $this->now()));
        $this->refused('account', fn () => AdminCredits::submit('not-a-number', $this->form(), $this->now()));
    }

    public function testRejectingACreditPostsNothing(): void
    {
        $result = AdminCredits::submit((string) $this->account, $this->form(), $this->now());
        Payments::reject($this->admin, 'ref:' . $result['reference'], $this->now());
        Assert::same('REJECTED', Support::status($result['reference']));
        Assert::same(100_000, Support::balance($this->account));
    }

    public function testBulkApprovalDecidesEachGroupIndependently(): void
    {
        // One credit that can post and one debit the account cannot cover: the second is refused, the first posts.
        $credit = AdminCredits::submit((string) $this->account, $this->form(), $this->now());
        Support::pending($this->account, -500_000, 'ref-too-big');
        $ok = 0;
        $failed = 0;
        foreach (['ref:' . $credit['reference'], 'ref:ref-too-big'] as $key) {
            try {
                Payments::approve($this->admin, $key, '', '', $this->now(), 'NORMAL');
                $ok++;
            } catch (PaymentException) {
                $failed++;
            }
        }
        Assert::same(1, $ok, 'one group approved');
        Assert::same(1, $failed, 'one group refused');
        Assert::same(125_000, Support::balance($this->account), 'only the credit changed the balance');
        Assert::same('PENDING_APPROVAL', Support::status('ref-too-big'), 'refused debit stays pending');
    }
}
