<?php
declare(strict_types=1);

namespace FmbTest;

use DateTimeImmutable;
use DateTimeZone;
use Fmb\Db;
use Fmb\Enrollment;

/** Enrollment decisions: include/none history choice, reject, and the one-decision-only guard. */
final class EnrollmentTest
{
    private static function pendingUser(): int
    {
        $email = 'pending' . bin2hex(random_bytes(4)) . '@example.test';
        Db::run("INSERT INTO users (email, password_hash, first_name, last_name, role, enrollment_status) VALUES (?, ?, 'Pending', 'Customer', 'CUSTOMER', 'PENDING_APPROVAL')",
            [$email, password_hash('correct horse battery', PASSWORD_DEFAULT)]);
        return (int) Db::pdo()->lastInsertId();
    }

    private static function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-12-01 12:00:00', new DateTimeZone('UTC'));
    }

    public function testApproveWithoutHistoryCreatesNoAccounts(): void
    {
        Support::reset();
        $userId = self::pendingUser();
        Assert::same('enrollment-approved', Enrollment::review(1, $userId, 'approve', 'none', self::now()), 'approve with none');
        Assert::same(0, (int) Db::one('SELECT COUNT(*) AS n FROM accounts WHERE user_id = ?', [$userId])['n'], 'no accounts for none');
        Assert::same('APPROVED', (string) Db::one('SELECT enrollment_status AS s FROM users WHERE id = ?', [$userId])['s'], 'approved');
    }

    public function testApproveWithIncludeAddsStandardHistory(): void
    {
        Support::reset();
        $userId = self::pendingUser();
        Assert::same('enrollment-approved-history', Enrollment::review(1, $userId, 'approve', 'include', self::now()), 'approve with include');
        Assert::same(2, (int) Db::one('SELECT COUNT(*) AS n FROM accounts WHERE user_id = ?', [$userId])['n'], 'checking and savings created');
        Assert::true((int) Db::one('SELECT COUNT(*) AS n FROM transactions t JOIN accounts a ON a.id = t.account_id WHERE a.user_id = ?', [$userId])['n'] > 1000, 'history applied');
    }

    public function testHistoryChoiceIsRequiredAndDecisionIsTakenOnce(): void
    {
        Support::reset();
        $userId = self::pendingUser();
        Assert::same('enrollment-history-choice', Enrollment::review(1, $userId, 'approve', '', self::now()), 'choice required');
        Assert::same('PENDING_APPROVAL', (string) Db::one('SELECT enrollment_status AS s FROM users WHERE id = ?', [$userId])['s'], 'no change without a choice');
        Enrollment::review(1, $userId, 'approve', 'none', self::now());
        Assert::same('enrollment-unavailable', Enrollment::review(1, $userId, 'approve', 'include', self::now()), 'second decision refused');
    }

    public function testRejectMarksPendingActivityRejected(): void
    {
        Support::reset();
        $userId = self::pendingUser();
        Db::run("INSERT INTO accounts (user_id, type, name, account_number, routing_number, balance) VALUES (?, 'CHECKING', 'Everyday Checking', '1999999999991', '021000021', 0)", [$userId]);
        $accountId = (int) Db::pdo()->lastInsertId();
        Support::pending($accountId, -5_000, 'enroll-ref-1');
        Assert::same('enrollment-rejected', Enrollment::review(1, $userId, 'reject', '', self::now()), 'reject');
        Assert::same('REJECTED', Support::status('enroll-ref-1'), 'pending activity rejected');
    }
}
