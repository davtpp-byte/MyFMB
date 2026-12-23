<?php

declare(strict_types=1);

namespace FmbTest;

require_once __DIR__ . '/Support.php';

use DateTimeImmutable;
use DateTimeZone;
use Fmb\AccountHolds;
use Fmb\Db;
use Fmb\LinkedAccounts;
use Fmb\MoneyRequests;
use Fmb\PaymentException;
use Fmb\Transfers;

/** Outgoing-funds holds on the remaining debit paths: Quick Pay, money request payment, and linked-account withdrawal. */
final class AccountHoldsPathsTest
{
    private int $admin;

    public function setUp(): void
    {
        Support::reset();
        $this->admin = Support::user('ADMIN');
        Db::run('UPDATE users SET admin_mfa_optout = 1 WHERE id = ?', [$this->admin]);
    }

    private function now(): DateTimeImmutable
    {
        return Support::fridayAfterCutoff();
    }

    private static function refusal(callable $fn): string
    {
        try {
            $fn();
            return 'none';
        } catch (PaymentException $e) {
            return $e->codeName;
        }
    }

    private function hold(int $customer, int $account): void
    {
        Assert::same('hold-placed', AccountHolds::place($this->admin, $customer, 'single', $account, 'Account review', 'correct horse battery', ''));
    }

    private static function emailOf(int $userId): string
    {
        return (string) Db::one('SELECT email FROM users WHERE id = ?', [$userId])['email'];
    }

    public function testQuickPayFromAHeldAccountIsRefusedAndNothingMoves(): void
    {
        $payer = Support::user();
        $from = Support::account($payer, 100_000);
        $recipient = Support::user();
        Support::account($recipient, 0);
        $this->hold($payer, $from);

        Assert::same('account-held', self::refusal(fn () => Transfers::quickPay($payer, (string) $from, self::emailOf($recipient), '10.00', $this->now())), 'quick pay refused');
        Assert::same(100_000, Support::balance($from), 'held balance unchanged');
    }

    public function testQuickPayToAHeldRecipientIsStillAccepted(): void
    {
        $payer = Support::user();
        $from = Support::account($payer, 100_000);
        $recipient = Support::user();
        $to = Support::account($recipient, 0);
        $this->hold($recipient, $to);

        // Credits are not blocked: the held recipient can still receive money. The payer's account is not held.
        Assert::same('none', self::refusal(fn () => Transfers::quickPay($payer, (string) $from, self::emailOf($recipient), '10.00', $this->now())), 'payment into a held account is accepted');
    }

    public function testPayingAMoneyRequestFromAHeldAccountIsRefused(): void
    {
        $requester = Support::user();
        $requesterAccount = Support::account($requester, 0);
        $payer = Support::user();
        $payerAccount = Support::account($payer, 100_000);
        $created = MoneyRequests::create($requester, (string) $requesterAccount, self::emailOf($payer), '5.00', 'Dinner', $this->now());
        $this->hold($payer, $payerAccount);

        Assert::same('account-held', self::refusal(fn () => MoneyRequests::pay($payer, (int) $created['id'], (string) $payerAccount, $this->now())), 'money request payment refused');
        Assert::same(100_000, Support::balance($payerAccount), 'payer balance unchanged');
        Assert::same('OPEN', (string) Db::one('SELECT status FROM money_requests WHERE id = ?', [(int) $created['id']])['status'], 'the request stays open');
    }

    public function testWithdrawalFromAHeldAccountIsRefused(): void
    {
        $user = Support::user();
        $account = Support::account($user, 100_000);
        Db::run("INSERT INTO external_accounts (user_id, institution_name, nickname, account_type, account_mask, status) VALUES (?, 'Harbor Credit Union', 'Savings', 'SAVINGS', '1234', 'VERIFIED')", [$user]);
        $destination = (int) Db::pdo()->lastInsertId();
        $this->hold($user, $account);

        Assert::same('account-held', self::refusal(fn () => LinkedAccounts::withdraw($user, (string) $account, (string) $destination, '10.00', 'ACH', $this->now())), 'withdrawal refused');
        Assert::same(100_000, Support::balance($account), 'balance unchanged');
    }

    public function testWithdrawalFromAnUnheldAccountIsNotRefusedForTheHold(): void
    {
        $user = Support::user();
        $account = Support::account($user, 100_000);
        Db::run("INSERT INTO external_accounts (user_id, institution_name, nickname, account_type, account_mask, status) VALUES (?, 'Harbor Credit Union', 'Savings', 'SAVINGS', '1234', 'VERIFIED')", [$user]);
        $destination = (int) Db::pdo()->lastInsertId();
        Assert::same('none', self::refusal(fn () => LinkedAccounts::withdraw($user, (string) $account, (string) $destination, '10.00', 'ACH', $this->now())), 'no hold, withdrawal accepted');
    }
}
