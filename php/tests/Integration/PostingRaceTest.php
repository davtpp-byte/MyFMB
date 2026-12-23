<?php

declare(strict_types=1);

namespace FmbTest;

require_once __DIR__ . '/../Assert.php';
require_once __DIR__ . '/Support.php';
require_once __DIR__ . '/ChildProcess.php';

use Fmb\AccountHolds;
use Fmb\Db;

/**
 * Real races between separate processes. The parent holds the account row lock (the lock every real path takes first),
 * then starts two child processes in a known queue order (the second starts only after the database reports the first
 * one waiting). The parent commits, and both children finish on the state committed while they waited.
 *
 * Each test asserts the final balances, the hold, and the posting state for BOTH interleavings. The outcome of a race is
 * one of two consistent results; a partial result (a posted debit under an active hold, a deleted leg without its
 * partner, a balance that does not match the rows) fails the test.
 */
final class PostingRaceTest
{
    private int $admin;

    public function setUp(): void
    {
        Support::reset();
        $this->admin = Support::user('ADMIN');
        Db::run('UPDATE users SET admin_mfa_optout = 1 WHERE id = ?', [$this->admin]);
    }

    private static function completedEntry(int $account, int $amount, string $type, ?string $reference): int
    {
        Db::run("INSERT INTO transactions (account_id, amount, type, category, description, status, reference, created_at)
                 VALUES (?, ?, ?, 'OTHER', 'Entry', 'COMPLETED', ?, '2026-11-05 10:00:00')", [$account, $amount, $type, $reference]);
        return (int) Db::pdo()->lastInsertId();
    }

    /** Holds the account row lock on the parent connection. The caller commits. */
    private static function lockAccount(int $account): \PDO
    {
        $pdo = Db::pdo();
        $pdo->beginTransaction();
        $pdo->query('SELECT id FROM accounts WHERE id = ' . (int) $account . ' FOR UPDATE')->fetchAll();
        return $pdo;
    }

    // ---- Hold placement versus an actual posting of a pending payment (approval) ----

    /** Posting queued first: the debit posts, then the hold is placed. The final state is the posted debit plus a hold. */
    public function testPostingFirstThenHoldLeavesThePostedDebitAndAnActiveHold(): void
    {
        $user = Support::user();
        $account = Support::account($user, 100_000);
        $payment = 'pay_race_post_first_' . bin2hex(random_bytes(4));
        Support::pending($account, -30_000, $payment);

        $pdo = self::lockAccount($account);
        $posting = ChildProcess::start(['op' => 'approve', 'admin' => $this->admin, 'key' => 'ref:' . $payment]);
        ChildProcess::waitForLockWaits(1, 15.0);
        $placement = ChildProcess::start(['op' => 'place', 'admin' => $this->admin, 'customer' => $user, 'account' => $account, 'text' => 'Identity review', 'password' => 'correct horse battery']);
        ChildProcess::waitForLockWaits(2, 15.0);
        $pdo->commit();

        Assert::same('approved', ChildProcess::resultOf(ChildProcess::finish($posting, 20.0)), 'the posting committed first and is not refused');
        Assert::same('hold-placed', ChildProcess::resultOf(ChildProcess::finish($placement, 20.0)), 'the hold follows the posting');
        Assert::same(70_000, Support::balance($account), 'exact balance: the debit posted once');
        Assert::same('COMPLETED', Support::status($payment), 'the debit is posted');
        Assert::true(AccountHolds::activeHold($account) !== null, 'the hold is active afterwards');
    }

    /** Hold queued first: the hold commits, and the posting is refused as a whole. Nothing is debited. */
    public function testHoldFirstThenPostingRefusesTheDebitAtomically(): void
    {
        $user = Support::user();
        $account = Support::account($user, 100_000);
        $payment = 'pay_race_hold_first_' . bin2hex(random_bytes(4));
        Support::pending($account, -30_000, $payment);

        $pdo = self::lockAccount($account);
        $placement = ChildProcess::start(['op' => 'place', 'admin' => $this->admin, 'customer' => $user, 'account' => $account, 'text' => 'Identity review', 'password' => 'correct horse battery']);
        ChildProcess::waitForLockWaits(1, 15.0);
        $posting = ChildProcess::start(['op' => 'approve', 'admin' => $this->admin, 'key' => 'ref:' . $payment]);
        ChildProcess::waitForLockWaits(2, 15.0);
        $pdo->commit();

        Assert::same('hold-placed', ChildProcess::resultOf(ChildProcess::finish($placement, 20.0)), 'the hold commits first');
        Assert::same('account-held', ChildProcess::resultOf(ChildProcess::finish($posting, 20.0)), 'the posting is refused under the hold');
        Assert::same(100_000, Support::balance($account), 'exact balance: nothing was debited');
        Assert::same('PENDING_APPROVAL', Support::status($payment), 'the payment is still pending, not half-claimed');
        Assert::true(AccountHolds::activeHold($account) !== null, 'the hold is active');
    }

    // ---- Bulk deletion of one leg of a linked transfer versus a posting on the partner account ----

    /**
     * Account A sends 200.00 to account B (a linked transfer, both legs COMPLETED). B also has a pending 50.00 payment.
     * Deleting the A leg must remove both legs (the linked closure locks B), and the payment must see B's balance
     * after the deletion or before it, never a partial pair.
     *
     * @return array{user:int,a:int,b:int,leg:int,payment:string}
     */
    private function linkedPairFixture(): array
    {
        $user = Support::user();
        $a = Support::account($user, 0);
        $b = Support::account($user, 0, 'SAVINGS');
        $reference = 'trf_' . bin2hex(random_bytes(8));
        self::completedEntry($a, 100_000, 'DEPOSIT', null);
        $leg = self::completedEntry($a, -20_000, 'TRANSFER_OUT', $reference);
        self::completedEntry($b, 50_000, 'DEPOSIT', null);
        self::completedEntry($b, 20_000, 'TRANSFER_IN', $reference);
        Db::run('UPDATE accounts SET balance = 80000 WHERE id = ?', [$a]);
        Db::run('UPDATE accounts SET balance = 70000 WHERE id = ?', [$b]);
        $payment = 'pay_race_pair_' . bin2hex(random_bytes(4));
        Support::pending($b, -5_000, $payment);
        return ['user' => $user, 'a' => $a, 'b' => $b, 'leg' => $leg, 'payment' => $payment];
    }

    private function assertLinkedPairOutcome(array $f): void
    {
        // Both legs removed (no partial transfer), balances rebuilt from the remaining COMPLETED rows.
        Assert::same(0, (int) Db::one('SELECT COUNT(*) AS n FROM transactions WHERE account_id IN (?, ?) AND type LIKE ?', [$f['a'], $f['b'], 'TRANSFER%'])['n'], 'no transfer leg remains on either account');
        Assert::same(100_000, Support::balance($f['a']), 'exact balance of the source after the deletion');
        Assert::same(45_000, Support::balance($f['b']), 'exact balance of the partner: deposit 50000 less the posted 5000');
        Assert::same('COMPLETED', Support::status($f['payment']), 'the partner payment posted');
    }

    /** Deletion queued first: the pair is removed, then the payment posts against the rebuilt balance. */
    public function testDeletingALinkedPairFirstThenPostingLeavesTheExpectedBalances(): void
    {
        $f = $this->linkedPairFixture();

        $pdo = self::lockAccount($f['b']);
        $delete = ChildProcess::start(['op' => 'delete', 'admin' => $this->admin, 'customer' => $f['user'], 'account' => $f['a'], 'ids' => [$f['leg']]]);
        ChildProcess::waitForLockWaits(1, 15.0);
        $posting = ChildProcess::start(['op' => 'approve', 'admin' => $this->admin, 'key' => 'ref:' . $f['payment']]);
        ChildProcess::waitForLockWaits(2, 15.0);
        $pdo->commit();

        Assert::same('activity-deleted', ChildProcess::resultOf(ChildProcess::finish($delete, 20.0)), 'the batch is deleted');
        Assert::same('approved', ChildProcess::resultOf(ChildProcess::finish($posting, 20.0)), 'the payment posts after the deletion');
        $this->assertLinkedPairOutcome($f);
    }

    /** Posting queued first: the payment posts, then the pair is removed. The final balances are the same. */
    public function testPostingThenDeletingALinkedPairLeavesTheSameBalances(): void
    {
        $f = $this->linkedPairFixture();

        $pdo = self::lockAccount($f['b']);
        $posting = ChildProcess::start(['op' => 'approve', 'admin' => $this->admin, 'key' => 'ref:' . $f['payment']]);
        ChildProcess::waitForLockWaits(1, 15.0);
        $delete = ChildProcess::start(['op' => 'delete', 'admin' => $this->admin, 'customer' => $f['user'], 'account' => $f['a'], 'ids' => [$f['leg']]]);
        ChildProcess::waitForLockWaits(2, 15.0);
        $pdo->commit();

        Assert::same('approved', ChildProcess::resultOf(ChildProcess::finish($posting, 20.0)), 'the payment posts first');
        Assert::same('activity-deleted', ChildProcess::resultOf(ChildProcess::finish($delete, 20.0)), 'the batch is deleted after the posting');
        $this->assertLinkedPairOutcome($f);
    }
}
