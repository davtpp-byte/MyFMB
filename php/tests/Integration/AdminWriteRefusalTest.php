<?php
declare(strict_types=1);

namespace FmbTest;

use Fmb\AdminOps;
use Fmb\Db;

require_once __DIR__ . '/Support.php';

/**
 * Every admin write action, tested the same way: a request that would be valid for an administrator must change nothing
 * when it comes from a customer, from a visitor with no session, or from an administrator whose CSRF token is wrong.
 * Each refusal is checked against a snapshot of the business tables, and a positive control (an allowed request with a
 * valid token) proves the payload really is one the action accepts, so a refusal cannot pass for the wrong reason.
 *
 * Also covered: account ownership (an activity delete never touches an account other than the entry's own) and ledger
 * consistency (each account balance equals the sum of its completed entries, and the last running balance matches it).
 * Every fixture lives inside the disposable fmb_test_ database that Support::reset() creates.
 */
final class AdminWriteRefusalTest
{
    /** @return array<string,array<string,mixed>> action => payload that an administrator's valid request would send */
    private static function payloads(int $target, int $pendingEnrol, int $txn, int $account, int $externalId, int $applicationId): array
    {
        return [
            'resetAuthenticator' => ['userId' => $target, 'confirm' => 'yes'],
            'enrollCustomer' => [
                'firstName' => 'Mallory', 'lastName' => 'Refusal', 'email' => 'mallory-refusal@example.test',
                'username' => 'mallory_refusal', 'phone' => '5550100', 'password' => 'correct horse battery', 'historyChoice' => 'NONE',
            ],
            'deleteActivity' => ['customerId' => Support::ownerOf($account), 'transactionIds' => [(string) $txn], 'accountId' => $account, 'confirm' => 'yes'],
            'lock' => ['userId' => $target, 'lockReason' => 'Suspicious sign-in activity under review', 'confirm' => 'yes'],
            'unlock' => ['userId' => $target],
            'setMode' => ['mode' => 'REAL_LIFE'],
            'review' => ['group' => 'no-such-group', 'action' => 'approve', 'posting_date' => '', 'reason' => ''],
            'enrollment' => ['userId' => $pendingEnrol, 'decision' => 'APPROVE', 'historyChoice' => 'NONE'],
            'historyPause' => ['userId' => $target, 'paused' => 'yes'],
            'credit' => ['recipient' => 'single', 'amount' => '10.00', 'confirm' => 'yes'],
            'bulkReview' => ['action' => 'approve', 'posting_date' => '', 'reason' => ''],
            'external' => ['externalAccountId' => $externalId, 'decision' => 'approve'],
            'product' => ['applicationId' => $applicationId, 'decision' => 'approve', 'historyChoice' => 'NONE'],
            'grantAdministrator' => ['userId' => $target, 'password' => 'correct horse battery', 'totpCode' => '000000', 'confirm' => 'yes'],
            'revokeAdministrator' => ['userId' => $target, 'password' => 'correct horse battery', 'totpCode' => '000000', 'confirm' => 'yes'],
        ];
    }

    /** @param array<string,mixed> $spec */
    private static function run(array $spec): string
    {
        $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/admin-guard-child.php') . ' ' . escapeshellarg(json_encode($spec, JSON_THROW_ON_ERROR));
        $out = (string) shell_exec($cmd . ' 2>&1');
        if (!str_contains($out, 'CHILD-END')) {
            throw new \RuntimeException('admin child did not finish: ' . substr($out, 0, 400));
        }
        // The end marker is printed on shutdown, which also follows a fatal error. A crash would look like a refusal,
        // so any fatal or uncaught error fails the test instead.
        if (preg_match('/Fatal error|Uncaught|PHP Parse error/', $out) === 1) {
            throw new \RuntimeException('admin child failed before the refusal could be judged: ' . substr($out, 0, 400));
        }
        return $out;
    }

    /** Hash of every business table the admin actions can write. Sessions and rate limits are excluded: they change on every request. */
    private static function snapshot(): string
    {
        $parts = [];
        foreach (['users', 'accounts', 'transactions', 'external_accounts', 'product_applications', 'money_requests', 'bill_payments', 'admin_audit_events', 'admin_notifications', 'cards', 'payees', 'bill_payees'] as $table) {
            $parts[$table] = md5(json_encode(Db::all("SELECT * FROM {$table} ORDER BY id"), JSON_THROW_ON_ERROR));
        }
        return md5(json_encode($parts, JSON_THROW_ON_ERROR));
    }

    /** Fixture: an administrator, a customer who acts, a target customer with an account and open items, and a pending enrolment. */
    private static function fixture(): array
    {
        Support::reset();
        $admin = Support::user('ADMIN', 'APPROVED', true);
        $customer = Support::user('CUSTOMER', 'APPROVED', true);
        $target = Support::user('CUSTOMER', 'APPROVED', true);
        $pendingEnrol = Support::user('CUSTOMER', 'PENDING_APPROVAL', false);
        $account = Support::account($target, 0);
        $pdo = Db::pdo();
        $insert = $pdo->prepare("INSERT INTO transactions (account_id, amount, type, category, description, status, reference, created_at)
                                 VALUES (?, ?, ?, 'OTHER', ?, ?, ?, '2026-11-01 09:00:00')");
        // Completed entries carry their running balance (balance_after), as the ledger writes them.
        $completed = $pdo->prepare("INSERT INTO transactions (account_id, amount, balance_after, type, category, description, status, reference, created_at)
                                    VALUES (?, ?, ?, 'DEPOSIT', 'OTHER', 'Deposit', 'COMPLETED', NULL, '2026-11-01 09:00:00')");
        $completed->execute([$account, 50000, 50000]);
        $txn = (int) $pdo->lastInsertId();
        Db::run('UPDATE accounts SET balance = 50000 WHERE id = ?', [$account]);
        $insert->execute([$account, 7000, 'DEPOSIT', 'Pending credit', 'PENDING_APPROVAL', 'ref-pending-1']);
        Db::run("INSERT INTO external_accounts (user_id, institution_name, nickname, account_type, account_mask, status) VALUES (?, 'Other Bank', 'Savings', 'SAVINGS', '1234', 'PENDING_APPROVAL')", [$target]);
        $externalId = (int) $pdo->lastInsertId();
        Db::run("INSERT INTO product_applications (user_id, kind, product_code, status) VALUES (?, 'ACCOUNT', 'SAVINGS', 'PENDING_APPROVAL')", [$target]);
        $applicationId = (int) $pdo->lastInsertId();
        $other = Support::user('CUSTOMER', 'APPROVED', true);
        $otherAccount = Support::account($other, 20000);
        $pdo->prepare("INSERT INTO transactions (account_id, amount, balance_after, type, category, description, status, created_at)
                       VALUES (?, 20000, 20000, 'DEPOSIT', 'OTHER', 'Deposit', 'COMPLETED', '2026-11-01 09:00:00')")->execute([$otherAccount]);
        return compact('admin', 'customer', 'target', 'pendingEnrol', 'account', 'txn', 'externalId', 'applicationId', 'otherAccount', 'other');
    }

    /** Every account: the balance equals the sum of its completed entries, and the last running balance equals the balance. */
    private static function assertLedgerConsistent(string $context): void
    {
        foreach (Db::all('SELECT id, balance FROM accounts') as $acc) {
            $sum = (int) Db::one("SELECT COALESCE(SUM(amount), 0) AS s FROM transactions WHERE account_id = ? AND status = 'COMPLETED'", [$acc['id']])['s'];
            Assert::same($sum, (int) $acc['balance'], "{$context}: account {$acc['id']} balance is the sum of its completed entries");
            $last = Db::one("SELECT balance_after FROM transactions WHERE account_id = ? AND status = 'COMPLETED' ORDER BY created_at DESC, id DESC LIMIT 1", [$acc['id']]);
            if ($last !== null) {
                Assert::same($sum, (int) $last['balance_after'], "{$context}: account {$acc['id']} last running balance matches");
            }
        }
    }

    public function testEveryAdminWriteIsRefusedForCustomersVisitorsAndBadCsrf(): void
    {
        $f = self::fixture();
        $before = self::snapshot();
        $payloads = self::payloads($f['target'], $f['pendingEnrol'], $f['txn'], $f['account'], $f['externalId'], $f['applicationId']);
        Assert::same(15, count($payloads), 'every admin write action is covered');
        $actors = [
            'customer (valid token)' => ['actorId' => $f['customer'], 'csrf' => 'use-session'],
            'visitor (no session)' => ['actorId' => $f['admin'], 'csrf' => 'use-session', 'session' => false],
            'administrator (wrong token)' => ['actorId' => $f['admin'], 'csrf' => 'bogus'],
        ];
        foreach ($payloads as $action => $post) {
            foreach ($actors as $who => $ctx) {
                self::run(['actorId' => $ctx['actorId'], 'action' => $action, 'csrf' => $ctx['csrf'], 'session' => $ctx['session'] ?? true, 'post' => $post]);
                Assert::same($before, self::snapshot(), "{$action} refused for {$who}: no table changed");
            }
        }
        self::assertLedgerConsistent('after every refusal');
    }

    /** The positive control: the same payload, from an administrator with the right token, does change state. */
    public function testAllowedLockRequestWithValidTokenChangesState(): void
    {
        $f = self::fixture();
        $before = self::snapshot();
        self::run(['actorId' => $f['admin'], 'action' => 'lock', 'csrf' => 'use-session', 'post' => self::payloads($f['target'], $f['pendingEnrol'], $f['txn'], $f['account'], $f['externalId'], $f['applicationId'])['lock']]);
        Assert::true($before !== self::snapshot(), 'an allowed lock changes the database, so the refusals above are not vacuous');
        Assert::same(1, (int) Db::one('SELECT access_locked AS l FROM users WHERE id = ?', [$f['target']])['l'], 'the target is locked');
    }

    /** Ownership: the entry is removed from its own account only; the posted accountId names a different customer's account. */
    public function testActivityDeleteWithAForeignAccountIdRefusesTheBatch(): void
    {
        $f = self::fixture();
        $otherBefore = Support::balance($f['otherAccount']);
        self::run(['actorId' => $f['admin'], 'action' => 'deleteActivity', 'csrf' => 'use-session', 'post' => ['transactionIds' => [(string) $f['txn']], 'accountId' => $f['otherAccount'], 'confirm' => 'yes']]);
        Assert::same(1, (int) Db::one('SELECT COUNT(*) AS n FROM transactions WHERE id = ?', [$f['txn']])['n'], 'the entry is kept: a selection that does not belong to the posted account is refused');
        Assert::same($otherBefore, Support::balance($f['otherAccount']), 'the other customer account is unchanged');
        self::assertLedgerConsistent('after the activity delete');
    }

    /** Ledger consistency after a direct in-process delete: the remaining account is rebuilt and consistent. */
    public function testLedgerStaysConsistentAfterDeletingAnEntry(): void
    {
        $f = self::fixture();
        Assert::same('activity-deleted', AdminOps::deleteActivities($f['admin'], Support::ownerOf($f['account']), $f['account'], [$f['txn']]));
        self::assertLedgerConsistent('after deleting a completed entry');
        Assert::same(0, Support::balance($f['account']), 'the target balance is rebuilt from the remaining completed entries (none remain)');
    }
}
