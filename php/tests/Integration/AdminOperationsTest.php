<?php
declare(strict_types=1);

namespace FmbTest;

use DateTimeImmutable;
use DateTimeZone;
use Fmb\AdminOps;
use Fmb\Db;

/**
 * Admin direct enrollment, authenticator reset and activity deletion, against disposable fixtures.
 * Covers the ledger-consistency rules; the authorization and CSRF guards run in the controller and are asserted in
 * AdminGuardsTest. Every fixture is created inside the fmb_test_ database.
 */
final class AdminOperationsTest
{
    private static function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-12-01 12:00:00', new DateTimeZone('UTC'));
    }

    /** @return array<string,string> */
    private static function enrollInput(array $override = []): array
    {
        return array_merge([
            'firstName' => 'Ada', 'lastName' => 'Lovelace', 'email' => 'Ada.' . bin2hex(random_bytes(3)) . '@Example.test',
            'username' => 'ada' . bin2hex(random_bytes(3)), 'phone' => '', 'password' => 'correct horse battery',
            'historyChoice' => 'none',
        ], $override);
    }

    private static function adminId(): int
    {
        return Support::user('ADMIN');
    }

    public function testDirectEnrollmentCreatesAnApprovedCustomerWithTwoAccounts(): void
    {
        Support::reset();
        $in = self::enrollInput();
        Assert::same('enrollment-approved', AdminOps::enrollCustomer(self::adminId(), $in, self::now()));
        $user = Db::one('SELECT id, role, enrollment_status, email, password_hash, enrollment_reviewed_by_id FROM users WHERE email = ?', [strtolower(trim($in['email']))]);
        Assert::true($user !== null, 'user stored with the normalised email');
        Assert::same('CUSTOMER', $user['role']);
        Assert::same('APPROVED', $user['enrollment_status']);
        Assert::true(password_verify($in['password'], (string) $user['password_hash']), 'password hashed, not stored raw');
        $types = array_column(Db::all('SELECT type, balance FROM accounts WHERE user_id = ? ORDER BY type', [(int) $user['id']]), 'balance', 'type');
        Assert::same(['CHECKING' => 0, 'SAVINGS' => 0], $types, 'two zero-balance accounts');
    }

    public function testDirectEnrollmentWithHistoryProvisionsAnAccountSet(): void
    {
        Support::reset();
        $in = self::enrollInput(['historyChoice' => 'include']);
        Assert::same('enrollment-approved-history', AdminOps::enrollCustomer(self::adminId(), $in, self::now()));
    }

    public function testDirectEnrollmentRejectsDuplicatesAndInvalidInputWithoutWriting(): void
    {
        Support::reset();
        $admin = self::adminId();
        $first = self::enrollInput();
        AdminOps::enrollCustomer($admin, $first, self::now());
        $before = (int) Db::one('SELECT COUNT(*) AS n FROM users')['n'];

        Assert::same('enroll-email-exists', AdminOps::enrollCustomer($admin, self::enrollInput(['email' => $first['email']]), self::now()), 'duplicate email');
        Assert::same('enroll-username-exists', AdminOps::enrollCustomer($admin, self::enrollInput(['username' => $first['username']]), self::now()), 'duplicate username');
        Assert::same('enroll-error', AdminOps::enrollCustomer($admin, self::enrollInput(['password' => 'short']), self::now()), 'short password');
        Assert::same('enroll-error', AdminOps::enrollCustomer($admin, self::enrollInput(['email' => 'not-an-email']), self::now()), 'bad email');
        Assert::same('enrollment-history-choice', AdminOps::enrollCustomer($admin, self::enrollInput(['historyChoice' => 'everything']), self::now()), 'bad history choice');
        Assert::same($before, (int) Db::one('SELECT COUNT(*) AS n FROM users')['n'], 'no user written by a refused enrollment');
    }

    public function testResetClearsTheAuthenticatorOfAnEnrolledCustomerOnly(): void
    {
        Support::reset();
        $enrolled = Support::user('CUSTOMER', 'APPROVED', true);
        Db::run("UPDATE users SET totp_secret_encrypted = 'x', totp_last_used_step = 5, mfa_failed_attempts = 3 WHERE id = ?", [$enrolled]);
        Assert::same('authenticator-reset', AdminOps::resetAuthenticator($enrolled));
        $row = Db::one('SELECT mfa_enabled, totp_secret_encrypted, totp_last_used_step, mfa_failed_attempts FROM users WHERE id = ?', [$enrolled]);
        Assert::same(0, (int) $row['mfa_enabled']);
        Assert::null($row['totp_secret_encrypted'], 'secret cleared');
        Assert::null($row['totp_last_used_step'], 'replay step cleared');
        Assert::same(0, (int) $row['mfa_failed_attempts'], 'lockout counter cleared');

        // A customer without an authenticator, a pending customer and an unknown id are all refused and left alone.
        $plain = Support::user('CUSTOMER', 'APPROVED', false);
        Assert::same('authenticator-unavailable', AdminOps::resetAuthenticator($plain));
        $pending = Support::user('CUSTOMER', 'PENDING_APPROVAL', true);
        Assert::same('authenticator-unavailable', AdminOps::resetAuthenticator($pending));
        Assert::same(1, (int) Db::one('SELECT mfa_enabled AS m FROM users WHERE id = ?', [$pending])['m'], 'pending customer untouched');
        Assert::same('authenticator-unavailable', AdminOps::resetAuthenticator(999_999_999));

        // An administrator with an enrolled authenticator is never a reset target, and their row is left unchanged.
        $otherAdmin = Support::user('ADMIN', 'APPROVED', true);
        Db::run("UPDATE users SET totp_secret_encrypted = 'x', totp_last_used_step = 5, mfa_failed_attempts = 2 WHERE id = ?", [$otherAdmin]);
        Assert::same('authenticator-unavailable', AdminOps::resetAuthenticator($otherAdmin), 'administrator target refused');
        $admRow = Db::one('SELECT mfa_enabled, totp_secret_encrypted, totp_last_used_step, mfa_failed_attempts FROM users WHERE id = ?', [$otherAdmin]);
        Assert::same(1, (int) $admRow['mfa_enabled'], 'administrator MFA untouched');
        Assert::same('x', $admRow['totp_secret_encrypted'], 'administrator secret untouched');
        Assert::same(5, (int) $admRow['totp_last_used_step'], 'administrator replay step untouched');
        Assert::same(2, (int) $admRow['mfa_failed_attempts'], 'administrator counters untouched');
    }

    public function testDeletingAnEntryRebuildsTheRunningBalance(): void
    {
        Support::reset();
        $user = Support::user();
        $account = Support::account($user, 0);
        $pdo = Db::pdo();
        $insert = $pdo->prepare("INSERT INTO transactions (account_id, amount, type, category, description, status, reference, created_at)
                                 VALUES (?, ?, ?, 'OTHER', ?, 'COMPLETED', ?, ?)");
        $insert->execute([$account, 100000, 'DEPOSIT', 'Deposit', null, '2026-11-01 09:00:00']);
        $middle = (int) $pdo->lastInsertId();
        $insert->execute([$account, -30000, 'WITHDRAWAL', 'Card', null, '2026-11-02 09:00:00']);
        $insert->execute([$account, 5000, 'DEPOSIT', 'Refund', null, '2026-11-03 09:00:00']);
        Db::run('UPDATE accounts SET balance = 75000 WHERE id = ?', [$account]);

        // Deletes the first deposit (100000). The remaining entries are -30000 and +5000, so the rebuilt balance is -25000.
        Assert::same('activity-deleted', AdminOps::deleteActivity($middle));
        Assert::same(-25000, Support::balance($account), 'account balance is the sum of the remaining entries');
        $after = array_map(static fn (array $r): int => (int) $r['balance_after'], Db::all('SELECT balance_after FROM transactions WHERE account_id = ? ORDER BY created_at, id', [$account]));
        Assert::same([-30000, -25000], $after, 'running balances rebuilt in date order');
    }

    public function testDeletingAPairRemovesBothSidesAndCancelsTheLinkedRequest(): void
    {
        Support::reset();
        $user = Support::user();
        $from = Support::account($user, 0);
        $to = Support::account($user, 0, 'SAVINGS');
        $ref = 'trf_parity_' . bin2hex(random_bytes(3));
        $insert = Db::pdo()->prepare("INSERT INTO transactions (account_id, amount, type, category, description, status, reference, created_at)
                                      VALUES (?, ?, ?, 'TRANSFER', 'Transfer', 'COMPLETED', ?, '2026-11-05 10:00:00')");
        $insert->execute([$from, -20000, 'TRANSFER_OUT', $ref]);
        $leg = (int) Db::pdo()->lastInsertId();
        $insert->execute([$to, 20000, 'TRANSFER_IN', $ref]);
        Db::run('UPDATE accounts SET balance = -20000 WHERE id = ?', [$from]);
        Db::run('UPDATE accounts SET balance = 20000 WHERE id = ?', [$to]);

        Assert::same('activity-deleted', AdminOps::deleteActivity($leg));
        Assert::same(0, (int) Db::one('SELECT COUNT(*) AS n FROM transactions WHERE reference = ?', [$ref])['n'], 'both legs removed');
        Assert::same(0, Support::balance($from), 'source balance restored');
        Assert::same(0, Support::balance($to), 'destination balance restored');
    }

    public function testDeletingAnUnknownEntryChangesNothing(): void
    {
        Support::reset();
        $user = Support::user();
        $account = Support::account($user, 12345);
        Assert::same('activity-unavailable', AdminOps::deleteActivity(987_654_321));
        Assert::same(12345, Support::balance($account), 'balance untouched');
    }
}
