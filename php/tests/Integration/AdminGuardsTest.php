<?php
declare(strict_types=1);

namespace FmbTest;

use Fmb\Db;

/**
 * Authorization, CSRF and account-ownership guards on the three direct admin actions. Each request runs in a child
 * process as a real session (admin-guard-child.php). Outcomes are asserted from database state, which does not depend on
 * how the response status is reported in CLI.
 */
final class AdminGuardsTest
{
    /** @param array<string,mixed> $spec */
    private static function run(array $spec): string
    {
        $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/admin-guard-child.php') . ' ' . escapeshellarg(json_encode($spec, JSON_THROW_ON_ERROR));
        $out = (string) shell_exec($cmd . ' 2>&1');
        if (!str_contains($out, 'CHILD-END')) {
            throw new \RuntimeException('admin child did not finish: ' . substr($out, 0, 400));
        }
        return $out;
    }

    /**
     * A signed-in actor must be enrolled in MFA: Guard::requireUser redirects anyone without it before the role and CSRF
     * checks run, which would make a refusal test pass for the wrong reason. Each actor is therefore fully signed in.
     */
    private static function admin(): int
    {
        return Support::user('ADMIN', 'APPROVED', true);
    }

    private static function customer(): int
    {
        return Support::user('CUSTOMER', 'APPROVED', true);
    }

    public function testCustomerCannotResetAnAuthenticator(): void
    {
        Support::reset();
        $customer = self::customer();
        $target = Support::user('CUSTOMER', 'APPROVED', true);
        self::run(['actorId' => $customer, 'action' => 'resetAuthenticator', 'csrf' => 'use-session', 'post' => ['userId' => $target, 'confirm' => 'yes']]);
        Assert::same(1, (int) Db::one('SELECT mfa_enabled AS m FROM users WHERE id = ?', [$target])['m'], 'non-admin reset refused');
    }

    public function testResetWithoutCsrfChangesNothing(): void
    {
        Support::reset();
        $admin = self::admin();
        $target = Support::user('CUSTOMER', 'APPROVED', true);
        self::run(['actorId' => $admin, 'action' => 'resetAuthenticator', 'csrf' => 'bogus', 'post' => ['userId' => $target, 'confirm' => 'yes']]);
        Assert::same(1, (int) Db::one('SELECT mfa_enabled AS m FROM users WHERE id = ?', [$target])['m'], 'bad CSRF refused');
    }

    public function testResetNeedsTheExplicitConfirmation(): void
    {
        Support::reset();
        $admin = self::admin();
        $target = Support::user('CUSTOMER', 'APPROVED', true);
        self::run(['actorId' => $admin, 'action' => 'resetAuthenticator', 'csrf' => 'use-session', 'post' => ['userId' => $target]]);
        Assert::same(1, (int) Db::one('SELECT mfa_enabled AS m FROM users WHERE id = ?', [$target])['m'], 'unconfirmed reset refused');
    }

    public function testAdminResetWithCsrfAndConfirmationClearsTheTarget(): void
    {
        Support::reset();
        $admin = self::admin();
        $target = Support::user('CUSTOMER', 'APPROVED', true);
        self::run(['actorId' => $admin, 'action' => 'resetAuthenticator', 'csrf' => 'use-session', 'post' => ['userId' => $target, 'confirm' => 'yes']]);
        Assert::same(0, (int) Db::one('SELECT mfa_enabled AS m FROM users WHERE id = ?', [$target])['m'], 'reset applied');
        Assert::same(1, (int) Db::one("SELECT COUNT(*) AS n FROM admin_audit_events WHERE action = 'authenticator.reset' AND actor_id = ?", [$admin])['n'], 'audited');
    }

    public function testCustomerCannotEnrollACustomer(): void
    {
        Support::reset();
        $customer = self::customer();
        self::run(['actorId' => $customer, 'action' => 'enrollCustomer', 'csrf' => 'use-session', 'post' => [
            'firstName' => 'Mallory', 'lastName' => 'Test', 'email' => 'mallory@example.test', 'username' => 'mallory',
            'phone' => '', 'password' => 'correct horse battery', 'historyChoice' => 'none',
        ]]);
        Assert::same(0, (int) Db::one("SELECT COUNT(*) AS n FROM users WHERE email = 'mallory@example.test'")['n'], 'no customer created by a non-admin');
    }

    public function testEnrollmentWithoutCsrfCreatesNothing(): void
    {
        Support::reset();
        self::run(['actorId' => self::admin(), 'action' => 'enrollCustomer', 'csrf' => 'bogus', 'post' => [
            'firstName' => 'Ada', 'lastName' => 'Test', 'email' => 'ada-csrf@example.test', 'username' => 'adacsrf',
            'phone' => '', 'password' => 'correct horse battery', 'historyChoice' => 'none',
        ]]);
        Assert::same(0, (int) Db::one("SELECT COUNT(*) AS n FROM users WHERE email = 'ada-csrf@example.test'")['n'], 'bad CSRF creates nothing');
    }

    public function testAdminEnrollmentWithCsrfCreatesTheCustomer(): void
    {
        Support::reset();
        self::run(['actorId' => self::admin(), 'action' => 'enrollCustomer', 'csrf' => 'use-session', 'post' => [
            'firstName' => 'Ada', 'lastName' => 'Test', 'email' => 'ada-ok@example.test', 'username' => 'adaok',
            'phone' => '', 'password' => 'correct horse battery', 'historyChoice' => 'none',
        ]]);
        Assert::same('APPROVED', (string) Db::one("SELECT enrollment_status AS s FROM users WHERE email = 'ada-ok@example.test'")['s'], 'created and approved');
    }

    public function testCustomerCannotDeleteAnotherCustomersActivity(): void
    {
        Support::reset();
        $owner = Support::user();
        $account = Support::account($owner, 5000);
        $txn = Support::pending($account, -1000, 'pay_owner_1', 'ACH');
        $attacker = self::customer();
        self::run(['actorId' => $attacker, 'action' => 'deleteActivity', 'csrf' => 'use-session', 'post' => ['transactionIds' => [(string) $txn], 'accountId' => $account, 'confirm' => 'yes']]);
        Assert::same(1, (int) Db::one('SELECT COUNT(*) AS n FROM transactions WHERE id = ?', [$txn])['n'], 'owner entry kept');
    }

    public function testActivityDeletionNeedsCsrfAndConfirmation(): void
    {
        Support::reset();
        $admin = self::admin();
        $account = Support::account(Support::user(), 5000);
        $txn = Support::pending($account, -1000, 'pay_guard_1', 'ACH');
        self::run(['actorId' => $admin, 'action' => 'deleteActivity', 'csrf' => 'bogus', 'post' => ['transactionIds' => [(string) $txn], 'accountId' => $account, 'confirm' => 'yes']]);
        Assert::same(1, (int) Db::one('SELECT COUNT(*) AS n FROM transactions WHERE id = ?', [$txn])['n'], 'bad CSRF keeps entry');
        self::run(['actorId' => $admin, 'action' => 'deleteActivity', 'csrf' => 'use-session', 'post' => ['transactionIds' => [(string) $txn], 'accountId' => $account]]);
        Assert::same(1, (int) Db::one('SELECT COUNT(*) AS n FROM transactions WHERE id = ?', [$txn])['n'], 'unconfirmed deletion keeps entry');
    }

    public function testAdminActivityDeletionWithCsrfAndConfirmationRemovesTheEntry(): void
    {
        Support::reset();
        $admin = self::admin();
        $account = Support::account(Support::user(), 5000);
        $txn = Support::pending($account, -1000, 'pay_guard_2', 'ACH');
        self::run(['actorId' => $admin, 'action' => 'deleteActivity', 'csrf' => 'use-session', 'post' => ['customerId' => Support::ownerOf($account), 'transactionIds' => [(string) $txn], 'accountId' => $account, 'confirm' => 'yes']]);
        Assert::same(0, (int) Db::one('SELECT COUNT(*) AS n FROM transactions WHERE id = ?', [$txn])['n'], 'entry removed');
    }
}
