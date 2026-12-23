<?php
declare(strict_types=1);

namespace FmbTest;

use Fmb\Db;

/**
 * Admin security coverage that AdminGuardsTest and AdminOperationsTest do not reach:
 *   - customer search on the admin Customers view (authorization, approved-only, matching rules, wildcard literals, cap),
 *   - a locked administrator is refused on every admin action, with a control showing the same request succeeds once
 *     the lock is removed,
 *   - authenticator reset refuses invalid or ineligible targets and changes nothing else.
 * Every request runs in a child process as a real session (admin-guard-child.php). Outcomes are read from the database
 * or from the rendered page, not from response codes, which CLI does not report.
 */
final class AdminSecurityTest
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

    /** A user with an exact name, email and username (the search matches on them). */
    private static function person(string $first, string $last, string $email, ?string $username, string $role = 'CUSTOMER', string $enrollment = 'APPROVED', bool $mfa = false): int
    {
        Db::run(
            'INSERT INTO users (email, username, username_normalized, password_hash, first_name, last_name, role, enrollment_status, mfa_enabled) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$email, $username, $username === null ? null : strtolower($username), password_hash('correct horse battery', PASSWORD_DEFAULT), $first, $last, $role, $enrollment, $mfa ? 1 : 0]
        );
        return (int) Db::pdo()->lastInsertId();
    }

    private static function admin(): int
    {
        return Support::user('ADMIN', 'APPROVED', true);
    }

    private static function mfa(int $userId): int
    {
        return (int) Db::one('SELECT mfa_enabled AS m FROM users WHERE id = ?', [$userId])['m'];
    }

    /**
     * The customer-matches section only. The Customers view's picker lists every approved customer on the page, so a
     * whole-page check would pass for the wrong reason.
     */
    private static function search(int $actorId, string $query): string
    {
        return self::matchesSection(self::run(['actorId' => $actorId, 'action' => 'queue', 'get' => ['view' => 'customers', 'q' => $query]]));
    }

    private static function matchesSection(string $html): string
    {
        $start = strpos($html, 'aria-label="Customer matches"');
        if ($start === false) {
            return '';
        }
        $end = strpos($html, '</section>', $start);
        return substr($html, $start, $end === false ? strlen($html) - $start : $end - $start);
    }

    public function testSearchMatchesApprovedCustomersByNameEmailAndUsernameIgnoringCase(): void
    {
        Support::reset();
        $admin = self::admin();
        self::person('Zelda', 'Searchable', 'zelda.search@example.test', 'zeldasearch');
        self::person('Yvonne', 'Otherperson', 'yvonne.other@example.test', 'yvonneother');

        $byName = self::search($admin, 'zelda');
        Assert::true(str_contains($byName, 'zelda.search@example.test'), 'name matches');
        Assert::false(str_contains($byName, 'yvonne.other@example.test'), 'a non-matching customer is not listed');

        Assert::true(str_contains(self::search($admin, 'ZELDA.SEARCH@'), 'zelda.search@example.test'), 'email matches ignoring case');
        Assert::true(str_contains(self::search($admin, 'ZeldaSearch'), 'zelda.search@example.test'), 'username matches ignoring case');
    }

    public function testSearchOmitsPendingCustomersAndAdministratorsFromTheCustomerList(): void
    {
        Support::reset();
        $admin = self::admin();
        self::person('Zelda', 'Pending', 'zelda.pending@example.test', 'zeldapending', 'CUSTOMER', 'PENDING_APPROVAL');
        self::person('Zelda', 'Staff', 'zelda.staff@example.test', 'zeldastaff', 'ADMIN', 'APPROVED');

        $out = self::search($admin, 'zelda');
        Assert::false(str_contains($out, 'zelda.pending@example.test'), 'a customer not yet approved is not listed');
        Assert::false(str_contains($out, 'zelda.staff@example.test'), 'an administrator is not listed as a customer');
    }

    public function testSearchTreatsWildcardCharactersAsLiterals(): void
    {
        Support::reset();
        $admin = self::admin();
        self::person('Zelda', 'Searchable', 'zelda.wild@example.test', 'zeldawild');

        Assert::false(str_contains(self::search($admin, '%'), 'zelda.wild@example.test'), '% does not match every customer');
        Assert::false(str_contains(self::search($admin, '_'), 'zelda.wild@example.test'), '_ does not match every customer');
        Assert::true(str_contains(self::search($admin, '%'), 'No approved customers match'), 'a literal % finds nothing');
    }

    public function testSearchShowsAtMostThirtyCustomersWithANotice(): void
    {
        Support::reset();
        $admin = self::admin();
        for ($i = 1; $i <= 31; $i++) {
            self::person('Capper', 'N' . $i, sprintf('capper%02d@example.test', $i), null);
        }

        $out = self::search($admin, 'Capper');
        Assert::same(30, substr_count($out, '<strong>Capper'), 'thirty matches are listed');
        Assert::true(str_contains($out, 'Showing the first 30 matches'), 'the cap is explained to the administrator');
    }

    public function testCustomerCannotSearchTheAdminCustomerList(): void
    {
        Support::reset();
        self::person('Zelda', 'Searchable', 'zelda.guard@example.test', 'zeldaguard');
        $customer = Support::user('CUSTOMER', 'APPROVED', true);

        $out = self::run(['actorId' => $customer, 'action' => 'queue', 'get' => ['view' => 'customers', 'q' => 'zelda']]);
        Assert::false(str_contains($out, 'zelda.guard@example.test'), 'a customer cannot search other customers');
        Assert::false(str_contains($out, 'Customers &amp; security'), 'a customer does not receive the admin page');
    }

    public function testLockedAdministratorIsRefusedOnEveryAdminAction(): void
    {
        Support::reset();
        $admin = self::admin();
        $target = Support::user('CUSTOMER', 'APPROVED', true);
        $account = Support::account(Support::user(), 5000);
        $txn = Support::pending($account, -1000, 'pay_locked_1', 'ACH');
        self::person('Zelda', 'Searchable', 'zelda.locked@example.test', 'zeldalocked');
        Db::run("UPDATE users SET access_locked = 1, lock_reason = 'Test lock for the admin refusal check' WHERE id = ?", [$admin]);

        Assert::false(str_contains(self::search($admin, 'zelda'), 'zelda.locked@example.test'), 'locked admin sees no customer search results');
        self::run(['actorId' => $admin, 'action' => 'resetAuthenticator', 'csrf' => 'use-session', 'post' => ['userId' => $target, 'confirm' => 'yes']]);
        Assert::same(1, self::mfa($target), 'locked admin cannot reset an authenticator');
        self::run(['actorId' => $admin, 'action' => 'enrollCustomer', 'csrf' => 'use-session', 'post' => [
            'firstName' => 'Locked', 'lastName' => 'Test', 'email' => 'locked-enroll@example.test', 'username' => 'lockedenroll',
            'phone' => '', 'password' => 'correct horse battery', 'historyChoice' => 'none',
        ]]);
        Assert::same(0, (int) Db::one("SELECT COUNT(*) AS n FROM users WHERE email = 'locked-enroll@example.test'")['n'], 'locked admin cannot enroll a customer');
        self::run(['actorId' => $admin, 'action' => 'deleteActivity', 'csrf' => 'use-session', 'post' => ['transactionIds' => [(string) $txn], 'accountId' => $account, 'confirm' => 'yes']]);
        Assert::same(1, (int) Db::one('SELECT COUNT(*) AS n FROM transactions WHERE id = ?', [$txn])['n'], 'locked admin cannot delete activity');

        // Control: the same administrator, unlocked, performs the same reset, so the refusals above came from the lock.
        Db::run('UPDATE users SET access_locked = 0, lock_reason = NULL WHERE id = ?', [$admin]);
        self::run(['actorId' => $admin, 'action' => 'resetAuthenticator', 'csrf' => 'use-session', 'post' => ['userId' => $target, 'confirm' => 'yes']]);
        Assert::same(0, self::mfa($target), 'control: the unlocked administrator resets the authenticator');
        Assert::true(str_contains(self::search($admin, 'zelda'), 'zelda.locked@example.test'), 'control: the unlocked administrator finds the customer');
    }

    public function testResetRefusesInvalidAndIneligibleTargetsWithoutChangingOthers(): void
    {
        Support::reset();
        $admin = self::admin();
        $enrolled = Support::user('CUSTOMER', 'APPROVED', true);
        $unenrolled = Support::user('CUSTOMER', 'APPROVED', false);
        $pending = self::person('Pending', 'Enrolled', 'pending-mfa@example.test', null, 'CUSTOMER', 'PENDING_APPROVAL', true);

        foreach (['0', '999999', (string) $unenrolled, (string) $pending] as $userId) {
            self::run(['actorId' => $admin, 'action' => 'resetAuthenticator', 'csrf' => 'use-session', 'post' => ['userId' => $userId, 'confirm' => 'yes']]);
        }

        Assert::same(1, self::mfa($pending), 'a customer who is not approved is not reset');
        Assert::same(1, self::mfa($enrolled), 'an unrelated enrolled customer is untouched by refused requests');
        Assert::same(0, self::mfa($unenrolled), 'an approved customer without an authenticator stays without one');
        // A zero id is refused before any target exists, so it is not audited; the three real targets are.
        Assert::same(3, (int) Db::one("SELECT COUNT(*) AS n FROM admin_audit_events WHERE action = 'authenticator.reset_refused' AND actor_id = ?", [$admin])['n'], 'every refused existing target is audited');
        Assert::same(0, (int) Db::one("SELECT COUNT(*) AS n FROM admin_audit_events WHERE action = 'authenticator.reset' AND actor_id = ?", [$admin])['n'], 'no reset is recorded');

        // Control: the eligible target is reset and nothing else changes.
        self::run(['actorId' => $admin, 'action' => 'resetAuthenticator', 'csrf' => 'use-session', 'post' => ['userId' => (string) $enrolled, 'confirm' => 'yes']]);
        Assert::same(0, self::mfa($enrolled), 'control: the enrolled, approved target is reset');
        Assert::same(1, self::mfa($pending), 'control: the pending customer still has its flag after a successful reset');
    }
}
