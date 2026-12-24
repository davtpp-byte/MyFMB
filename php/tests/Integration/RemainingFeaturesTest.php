<?php
declare(strict_types=1);

namespace FmbTest;

require_once __DIR__ . '/Support.php';

use DateTimeImmutable;
use DateTimeZone;
use Fmb\Backfill;
use Fmb\Db;
use Fmb\LinkedAccounts;
use Fmb\MobileDeposit;
use Fmb\PaymentException;
use Fmb\Payments;
use Fmb\ProductApplications;

/**
 * Linked accounts, mobile deposit, product applications and the backfill plan, against real MariaDB.
 * Simulated behaviour (microdeposits, check deposit, generated history) is asserted through the same paths the UI uses.
 */
final class RemainingFeaturesTest
{
    private int $admin;
    private int $customer;
    private int $account;

    public function setUp(): void
    {
        Support::reset();
        $this->admin = Support::user('ADMIN');
        $this->customer = Support::user();
        $this->account = Support::account($this->customer, 100_000);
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

    /** Adds a destination, starts the simulated challenge, and returns [externalId, issued1, issued2]. */
    private function challenged(): array
    {
        $id = LinkedAccounts::add($this->customer, 'Harbor Credit Union', 'Savings jar', 'SAVINGS', '123456789', '021000021')['id'];
        Assert::same('challenge-issued', LinkedAccounts::issueChallenge($this->admin, $id, $this->now()));
        $row = Db::one('SELECT microdeposit_amount1 a, microdeposit_amount2 b FROM external_accounts WHERE id = ?', [$id]);
        return [$id, (int) $row['a'], (int) $row['b']];
    }

    public function testVerificationAcceptsEitherOrderAndStoresOnlyLastFour(): void
    {
        [$id, $a, $b] = $this->challenged();
        $mask = Db::one('SELECT account_mask m FROM external_accounts WHERE id = ?', [$id])['m'];
        Assert::same('6789', $mask, 'only last four stored');
        Assert::same('verified', LinkedAccounts::verify($this->customer, $id, (string) ($b / 100), (string) ($a / 100), $this->now()));
        Assert::same('VERIFIED', Db::one('SELECT status s FROM external_accounts WHERE id = ?', [$id])['s']);
        Assert::null(Db::one('SELECT microdeposit_amount1 a FROM external_accounts WHERE id = ?', [$id])['a'], 'amounts cleared');
    }

    public function testFiveWrongAnswersLockTheChallenge(): void
    {
        [$id, $a, $b] = $this->challenged();
        $wrong = $a === 1 ? '0.02' : '0.01';
        for ($i = 1; $i <= 4; $i++) {
            Assert::same('microdeposit-mismatch', LinkedAccounts::verify($this->customer, $id, $wrong, $wrong, $this->now()), "attempt {$i}");
        }
        Assert::same('microdeposit-attempts', LinkedAccounts::verify($this->customer, $id, $wrong, $wrong, $this->now()), 'fifth attempt');
        Assert::same('microdeposit-attempts', LinkedAccounts::verify($this->customer, $id, (string) ($a / 100), (string) ($b / 100), $this->now()), 'correct answer after lock');
        Assert::same('CHALLENGE_ACTIVE', Db::one('SELECT status s FROM external_accounts WHERE id = ?', [$id])['s'], 'still locked, not verified');
        Assert::same('challenge-issued', LinkedAccounts::issueChallenge($this->admin, $id, $this->now()), 'admin may reissue after lock');
    }

    public function testExpiredChallengeRefusesAndCanBeReissued(): void
    {
        [$id, $a, $b] = $this->challenged();
        $later = $this->now()->modify('+8 days');
        $this->refused('microdeposit-expired', fn () => LinkedAccounts::verify($this->customer, $id, (string) ($a / 100), (string) ($b / 100), $later));
        Assert::same('challenge-issued', LinkedAccounts::issueChallenge($this->admin, $id, $later), 'reissue after expiry');
    }

    public function testWithdrawalWaitsForApprovalAndNeedsVerifiedDestination(): void
    {
        [$id, $a, $b] = $this->challenged();
        $account = (string) $this->account;
        $this->refused('destination', fn () => LinkedAccounts::withdraw($this->customer, $account, (string) $id, '10.00', 'ACH', $this->now()));
        LinkedAccounts::verify($this->customer, $id, (string) ($a / 100), (string) ($b / 100), $this->now());
        $ref = LinkedAccounts::withdraw($this->customer, $account, (string) $id, '250.00', 'ACH', $this->now());
        $row = Db::one("SELECT type, amount, status FROM transactions WHERE reference = ? AND account_id = ?", [$ref, $this->account]);
        Assert::same('WITHDRAWAL', $row['type'], 'type');
        Assert::same(-25_000, (int) $row['amount'], 'debit amount');
        Assert::same('PENDING_APPROVAL', $row['status'], 'waits for approval');
        Assert::same(100_000, Support::balance($this->account), 'balance unchanged until approval');
        $this->refused('insufficient', fn () => LinkedAccounts::withdraw($this->customer, $account, (string) $id, '9999.00', 'ACH', $this->now()));
    }

    public function testMobileDepositIsCappedAndPostsOnlyWhenApproved(): void
    {
        $account = (string) $this->account;
        $this->refused('deposit-amount', fn () => MobileDeposit::submit($this->customer, $account, '5000.01', '1042'));
        $this->refused('check-number', fn () => MobileDeposit::submit($this->customer, $account, '50.00', 'x'));
        $ref = MobileDeposit::submit($this->customer, $account, '50.00', '1042');
        Assert::same(100_000, Support::balance($this->account), 'not credited while pending');
        $row = Db::one("SELECT type, amount, payment_method pm, counterparty FROM transactions WHERE reference = ?", [$ref]);
        Assert::same('DEPOSIT', $row['type'], 'type');
        Assert::same(5_000, (int) $row['amount'], 'credit amount');
        Assert::same('MOBILE_DEPOSIT', $row['pm'], 'method');
        Assert::same('Check 1042', $row['counterparty'], 'check number only');
        Payments::approve($this->admin, 'ref:' . $ref, '', '', $this->now(), 'NORMAL');
        Assert::same(105_000, Support::balance($this->account), 'credited after approval');
    }

    public function testDebitCardIssuedOnApprovalAndOneCardPerAccount(): void
    {
        $account = $this->account;
        $appId = ProductApplications::apply($this->customer, 'DEBIT_VISA', 'Daily', (string) $account)['id'];
        $this->refused('product-pending', fn () => ProductApplications::apply($this->customer, 'DEBIT_VISA', '', (string) $account));
        Assert::same(0, (int) Db::one("SELECT COUNT(*) c FROM cards WHERE account_id = ?", [$account])['c'], 'no card before approval');
        Assert::same('product-approved', ProductApplications::review($this->admin, $appId, 'approve', 'none', $this->now()));
        $card = Db::one("SELECT kind, status, daily_limit FROM cards WHERE account_id = ?", [$account]);
        Assert::same('DEBIT', $card['kind'], 'debit card');
        Assert::same('ACTIVE', $card['status'], 'active');
        Assert::same(50_000, (int) $card['daily_limit'], 'daily limit as the original');

        // The original refuses a second debit card on the same account at submission (not only at approval).
        $this->refused('debit-exists', fn () => ProductApplications::apply($this->customer, 'DEBIT_VISA', '', (string) $account));
    }

    public function testBackfillPlanWritesNothing(): void
    {
        $fresh = Support::user();
        $rows = Backfill::plan($this->emailOf($fresh));
        Assert::same('WOULD_ADD', $rows[0]['status'], 'customer without activity would be added');
        Assert::same(0, (int) Db::one("SELECT COUNT(*) c FROM transactions WHERE account_id IN (SELECT id FROM accounts WHERE user_id = ?) AND is_history = 1", [$fresh])['c'], 'dry run wrote nothing');
        Db::run("INSERT INTO transactions (account_id, amount, type, category, description, status) VALUES (?, 1000, 'DEPOSIT', 'TRANSFER', 'Seed', 'COMPLETED')", [$this->account]);
        $rows = Backfill::plan($this->emailOf($this->customer));
        Assert::same('SKIP_HAS_ACTIVITY', $rows[0]['status'], 'customer with activity is skipped');
    }

    private function emailOf(int $userId): string
    {
        return (string) Db::one('SELECT email e FROM users WHERE id = ?', [$userId])['e'];
    }
}
