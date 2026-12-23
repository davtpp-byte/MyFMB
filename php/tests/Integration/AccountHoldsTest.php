<?php

declare(strict_types=1);

namespace FmbTest;

require_once __DIR__ . '/Support.php';

use DateTimeImmutable;
use DateTimeZone;
use Fmb\AccountHolds;
use Fmb\BillPay;
use Fmb\Db;
use Fmb\PaymentException;
use Fmb\Payments;
use Fmb\Transfers;

/** Outgoing-funds holds: refused on every debit path, credits still accepted, scheduled debits held, step-up required. */
final class AccountHoldsTest
{
    private int $admin;

    public function setUp(): void
    {
        Support::reset();
        $this->admin = Support::user('ADMIN');
        // An administrator who explicitly opted out of MFA confirms sensitive actions with the password alone.
        Db::run('UPDATE users SET admin_mfa_optout = 1 WHERE id = ?', [$this->admin]);
    }

    private function now(): DateTimeImmutable
    {
        return Support::fridayAfterCutoff();
    }

    /** Runs $fn and returns the PaymentException code it throws, or 'none'. */
    private static function refusal(callable $fn): string
    {
        try {
            $fn();
            return 'none';
        } catch (PaymentException $e) {
            return $e->codeName;
        }
    }

    private static function hold(int $admin, int $customer, string $scope, int $account, string $reason = 'Pending identity review'): string
    {
        return AccountHolds::place($admin, $customer, $scope, $account, $reason, 'correct horse battery', '');
    }

    public function testSingleAccountHoldRefusesInternalTransfersOutOfThatAccountOnly(): void
    {
        $user = Support::user();
        $from = Support::account($user, 100_000);
        $to = Support::account($user, 0, 'SAVINGS');
        $other = Support::account($user, 100_000);
        Assert::same('hold-placed', self::hold($this->admin, $user, 'single', $from));

        Assert::same('account-held', self::refusal(fn () => Transfers::internal($user, (string) $from, (string) $to, '10.00', $this->now())), 'transfer out of held account refused');
        Assert::same('none', self::refusal(fn () => Transfers::internal($user, (string) $other, (string) $to, '10.00', $this->now())), 'other account not affected');
        Assert::same(100_000, Support::balance($from), 'held account balance unchanged');
        Assert::same('Pending identity review', AccountHolds::customerNotice($user));
    }

    public function testHeldAccountCanStillReceiveCredits(): void
    {
        $user = Support::user();
        $account = Support::account($user, 0);
        Assert::same('hold-placed', self::hold($this->admin, $user, 'single', $account));
        Support::pending($account, 5_000, 'credit_held_1');
        Payments::approve($this->admin, 'ref:credit_held_1', '', '', $this->now(), 'NORMAL');
        Assert::same(5_000, Support::balance($account), 'incoming credit posts while the account is held');
    }

    public function testBillPayIsRefusedWhileHeld(): void
    {
        $user = Support::user();
        $account = Support::account($user, 100_000);
        Assert::same('hold-placed', self::hold($this->admin, $user, 'single', $account));
        $payeeId = BillPay::addPayee($user, 'Metro Power', 'UTILITIES', '00-1234-567890')['id'];
        Assert::same('account-held', self::refusal(fn () => BillPay::pay($user, (string) $payeeId, (string) $account, '10.00', '', 'ONCE', '', $this->now())), 'bill pay refused');
    }

    public function testApprovalOfAnAlreadySubmittedDebitIsRefusedAtFinalApproval(): void
    {
        $user = Support::user();
        $account = Support::account($user, 100_000);
        Support::pending($account, -1_000, 'pay_held_final');
        Assert::same('hold-placed', self::hold($this->admin, $user, 'single', $account));
        Assert::same('account-held', self::refusal(fn () => Payments::approve($this->admin, 'ref:pay_held_final', '', '', $this->now(), 'NORMAL')));
        Assert::same('PENDING_APPROVAL', Support::status('pay_held_final'), 'the debit stays pending, not posted and not cancelled');
        Assert::same(100_000, Support::balance($account), 'balance unchanged');
    }

    public function testScheduledDebitIsNotPaidWhileHeldAndKeepsItsRecord(): void
    {
        $user = Support::user();
        $account = Support::account($user, 100_000);
        $id = Support::pending($account, -2_000, 'pay_held_sched');
        Payments::approve($this->admin, 'ref:pay_held_sched', '2026-12-08', '', $this->now(), 'REAL_LIFE');
        Assert::same('PROCESSING', Support::status('pay_held_sched'));
        Assert::same('hold-placed', self::hold($this->admin, $user, 'single', $account));

        Payments::postDue(new DateTimeImmutable('2026-12-08 21:00:00', new DateTimeZone('UTC')));
        Assert::same('PROCESSING', Support::status('pay_held_sched'), 'the scheduled debit is not paid while held');
        Assert::same(100_000, Support::balance($account), 'balance unchanged');
        $row = Db::one('SELECT posting_error, scheduled_for FROM transactions WHERE id = ?', [$id]);
        Assert::same(AccountHolds::POSTING_ERROR, $row['posting_error'] ?? null, 'fixed hold reason recorded');
        Assert::true(Db::one('SELECT id FROM transactions WHERE id = ?', [$id]) !== null, 'record kept');
    }

    public function testAllAccountsScopeAppliesOnlyToExistingAccounts(): void
    {
        $user = Support::user();
        $a = Support::account($user, 0);
        $b = Support::account($user, 0, 'SAVINGS');
        Assert::same('hold-placed', self::hold($this->admin, $user, 'all', $a));
        $later = Support::account($user, 0);
        $held = array_map(static fn (array $r): bool => (bool) $r['held'], AccountHolds::accountsFor($user));
        Assert::same([true, true, false], $held, 'existing accounts held, later account not');
        Assert::same(true, (bool) Db::one('SELECT EXISTS (SELECT 1 FROM account_outgoing_holds WHERE account_id = ? AND released_at IS NULL) AS e', [$b])['e']);
        Assert::same(0, (int) Db::one('SELECT COUNT(*) AS n FROM account_outgoing_holds WHERE account_id = ?', [$later])['n']);
    }

    public function testReasonIsRequiredAndBounded(): void
    {
        $user = Support::user();
        $account = Support::account($user, 0);
        Assert::same('hold-reason', AccountHolds::place($this->admin, $user, 'single', $account, '   ', 'correct horse battery', ''));
        Assert::same('hold-reason', AccountHolds::place($this->admin, $user, 'single', $account, str_repeat('x', 1001), 'correct horse battery', ''));
        Assert::same('hold-placed', AccountHolds::place($this->admin, $user, 'single', $account, str_repeat('x', 1000), 'correct horse battery', ''));
    }

    public function testStepUpIsRequiredAndWrongPasswordChangesNothing(): void
    {
        $user = Support::user();
        $account = Support::account($user, 0);
        Assert::same('stepup-password', AccountHolds::place($this->admin, $user, 'single', $account, 'Reason', 'wrong password', ''));
        Assert::same(null, AccountHolds::activeHold($account), 'no hold without step-up');
    }

    public function testReleaseRequiresARemarkAndRestoresDebits(): void
    {
        $user = Support::user();
        $account = Support::account($user, 100_000);
        Assert::same('hold-placed', self::hold($this->admin, $user, 'single', $account));
        Assert::same('hold-remark', AccountHolds::release($this->admin, $user, $account, '  ', 'correct horse battery', ''));
        Assert::same('hold-released', AccountHolds::release($this->admin, $user, $account, 'Identity confirmed', 'correct horse battery', ''));
        Assert::same(null, AccountHolds::customerNotice($user));
        $to = Support::account($user, 0, 'SAVINGS');
        Assert::same('none', self::refusal(fn () => Transfers::internal($user, (string) $account, (string) $to, '10.00', $this->now())), 'released account can send again');
    }

    public function testNoHoldIsReleasedTwice(): void
    {
        $user = Support::user();
        $account = Support::account($user, 0);
        Assert::same('hold-unavailable', AccountHolds::release($this->admin, $user, $account, 'Nothing to release', 'correct horse battery', ''));
    }
}
