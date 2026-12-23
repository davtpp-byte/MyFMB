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

    /** The account ids as the preview shows them, in the form's comma-separated format. */
    private static function displayedSet(int $customer): string
    {
        return AccountHolds::fingerprint(array_column(AccountHolds::accountsFor($customer), 'id'));
    }

    private static function utc(string $text): DateTimeImmutable
    {
        return new DateTimeImmutable($text, new DateTimeZone('UTC'));
    }

    /** A scheduled debit that is PROCESSING with a posting time in the past (overdue), while the account is held. */
    private static function overdueDebit(int $account, int $cents, string $reference): int
    {
        $id = Support::pending($account, -$cents, $reference);
        Db::run("UPDATE transactions SET status = 'PROCESSING', scheduled_for = '2026-12-02 00:00:00' WHERE id = ?", [$id]);
        return $id;
    }

    private static function auditCount(string $action): int
    {
        return (int) Db::one('SELECT COUNT(*) AS n FROM admin_audit_events WHERE action = ?', [$action])['n'];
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
        Assert::same('Pending identity review', AccountHolds::customerNotices($user)[0]['reason']);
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

        Payments::postDue(new DateTimeImmutable('2026-12-08 22:00:00', new DateTimeZone('UTC')));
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
        $set = self::displayedSet($user);
        Assert::same('hold-placed', AccountHolds::place($this->admin, $user, 'all', 0, 'Pending identity review', 'correct horse battery', '', $set));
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
        Assert::same([], AccountHolds::customerNotices($user));
        $to = Support::account($user, 0, 'SAVINGS');
        Assert::same('none', self::refusal(fn () => Transfers::internal($user, (string) $account, (string) $to, '10.00', $this->now())), 'released account can send again');
    }

    public function testNoHoldIsReleasedTwice(): void
    {
        $user = Support::user();
        $account = Support::account($user, 0);
        Assert::same('hold-unavailable', AccountHolds::release($this->admin, $user, $account, 'Nothing to release', 'correct horse battery', ''));
    }

    public function testReleaseRefusesWithoutAcknowledgmentWhenScheduledDebitsAreOverdue(): void
    {
        $user = Support::user();
        $account = Support::account($user, 100_000);
        $overdue = self::overdueDebit($account, 2_000, 'pay_overdue_1');
        Assert::same('hold-placed', self::hold($this->admin, $user, 'single', $account));
        $now = self::utc('2026-12-05 12:00:00');
        $ids = (string) $overdue;

        Assert::same('hold-overdue-ack', AccountHolds::release($this->admin, $user, $account, 'Identity confirmed', 'correct horse battery', '', $ids, false, $now), 'no acknowledgment, nothing released');
        Assert::same('hold-overdue-ack', AccountHolds::release($this->admin, $user, $account, 'Identity confirmed', 'correct horse battery', '', '', true, $now), 'acknowledgment without the displayed set is refused');
        Assert::true(AccountHolds::activeHold($account) !== null, 'the hold stays active after refusals');
        Assert::true(self::auditCount('account.release.refused') >= 2, 'each refusal is audited');
        Assert::same('PROCESSING', Support::status('pay_overdue_1'), 'the overdue debit is untouched');

        Assert::same('hold-released', AccountHolds::release($this->admin, $user, $account, 'Identity confirmed', 'correct horse battery', '', $ids, true, $now), 'acknowledged release proceeds');
        Assert::true(AccountHolds::activeHold($account) === null, 'hold released');
    }

    public function testOverdueAcknowledgmentIsBoundToTheDisplayedSet(): void
    {
        $user = Support::user();
        $account = Support::account($user, 100_000);
        $first = self::overdueDebit($account, 1_000, 'pay_overdue_a');
        Assert::same('hold-placed', self::hold($this->admin, $user, 'single', $account));
        $displayed = (string) $first;
        // A second debit becomes overdue after the warning was shown.
        $second = self::overdueDebit($account, 1_500, 'pay_overdue_b');
        $now = self::utc('2026-12-05 12:00:00');

        Assert::same('hold-overdue-ack', AccountHolds::release($this->admin, $user, $account, 'Identity confirmed', 'correct horse battery', '', $displayed, true, $now), 'stale acknowledgment refused');
        Assert::true(AccountHolds::activeHold($account) !== null, 'still held');
        Assert::same('hold-released', AccountHolds::release($this->admin, $user, $account, 'Identity confirmed', 'correct horse battery', '', AccountHolds::fingerprint([$first, $second]), true, $now), 'reconfirmed set released');
    }

    public function testTemporaryMfaLockoutStopsPlacingAndReleasingHolds(): void
    {
        $user = Support::user();
        $account = Support::account($user, 100_000);
        Db::run('UPDATE users SET mfa_locked_until = DATE_ADD(NOW(), INTERVAL 10 MINUTE) WHERE id = ?', [$this->admin]);
        Assert::same('hold-admin-locked', self::hold($this->admin, $user, 'single', $account), 'placing refused during a lockout');
        Assert::true(AccountHolds::activeHold($account) === null, 'nothing placed');

        Db::run('UPDATE users SET mfa_locked_until = NULL WHERE id = ?', [$this->admin]);
        Assert::same('hold-placed', self::hold($this->admin, $user, 'single', $account));
        Db::run('UPDATE users SET mfa_locked_until = DATE_ADD(NOW(), INTERVAL 10 MINUTE) WHERE id = ?', [$this->admin]);
        Assert::same('hold-admin-locked', AccountHolds::release($this->admin, $user, $account, 'Identity confirmed', 'correct horse battery', ''), 'releasing refused during a lockout');
        Assert::true(AccountHolds::activeHold($account) !== null, 'the hold stays active');

        Db::run('UPDATE users SET mfa_locked_until = DATE_SUB(NOW(), INTERVAL 1 MINUTE) WHERE id = ?', [$this->admin]);
        Assert::same('hold-released', AccountHolds::release($this->admin, $user, $account, 'Identity confirmed', 'correct horse battery', ''), 'an expired lockout no longer blocks');
    }

    public function testAdministratorWhoIsNoLongerEligibleCannotChangeHolds(): void
    {
        $user = Support::user();
        $account = Support::account($user, 100_000);
        Db::run("UPDATE users SET role = 'CUSTOMER' WHERE id = ?", [$this->admin]);
        Assert::same('hold-admin-ineligible', self::hold($this->admin, $user, 'single', $account), 'a demoted administrator cannot place a hold');
        Db::run("UPDATE users SET role = 'ADMIN', access_locked = 1 WHERE id = ?", [$this->admin]);
        Assert::same('hold-admin-ineligible', self::hold($this->admin, $user, 'single', $account), 'a locked administrator cannot place a hold');
        Assert::true(AccountHolds::activeHold($account) === null, 'nothing placed');
    }

    public function testAllScopeRefusesWhenTheAccountSetChangedAfterThePreview(): void
    {
        $user = Support::user();
        $a = Support::account($user, 0);
        $b = Support::account($user, 0, 'SAVINGS');
        $shown = self::displayedSet($user);
        Support::account($user, 0, 'SAVINGS');
        Assert::same('hold-accounts-changed', AccountHolds::place($this->admin, $user, 'all', 0, 'Pending identity review', 'correct horse battery', '', $shown), 'changed set refused');
        Assert::true(AccountHolds::activeHold($a) === null && AccountHolds::activeHold($b) === null, 'no account held by the refused change');
        Assert::same('hold-placed', AccountHolds::place($this->admin, $user, 'all', 0, 'Pending identity review', 'correct horse battery', '', self::displayedSet($user)), 'reconfirmed set placed');
    }

    public function testAllScopeWithoutAnAccountSetIsRefused(): void
    {
        $user = Support::user();
        Support::account($user, 0);
        Assert::same('hold-accounts-changed', AccountHolds::place($this->admin, $user, 'all', 0, 'Pending identity review', 'correct horse battery', ''), 'no displayed set, nothing placed');
    }

    public function testCustomerSeesEveryHeldAccountWithItsOwnReason(): void
    {
        $user = Support::user();
        $first = Support::account($user, 0);
        $second = Support::account($user, 0, 'SAVINGS');
        $unheld = Support::account($user, 0, 'SAVINGS');
        Assert::same('hold-placed', self::hold($this->admin, $user, 'single', $first, 'Reason for checking'));
        Assert::same('hold-placed', self::hold($this->admin, $user, 'single', $second, 'Reason for savings'));
        $notices = AccountHolds::customerNotices($user);
        Assert::same(2, count($notices), 'both held accounts are listed');
        Assert::same([$first, $second], [$notices[0]['account_id'], $notices[1]['account_id']], 'in account order');
        Assert::same(['Reason for checking', 'Reason for savings'], [$notices[0]['reason'], $notices[1]['reason']], 'each reason is kept');
        Assert::true(!in_array($unheld, array_column($notices, 'account_id'), true), 'an unheld account is not listed');
        Assert::same(4, strlen($notices[0]['last4']), 'the account is identified by its last four digits');
    }
}
