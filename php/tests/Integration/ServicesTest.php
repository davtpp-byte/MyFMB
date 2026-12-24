<?php
declare(strict_types=1);

namespace FmbTest;

require_once __DIR__ . '/Support.php';

use Fmb\Cards;
use Fmb\Crypto;
use Fmb\Db;
use Fmb\PaymentException;
use Fmb\Settings;
use Fmb\Totp;

/** Cards (freeze, daily limit, ownership), profile, passcode change with authenticator, Username / User ID. */
final class ServicesTest
{
    private int $customer;
    private int $account;
    private int $card;
    private string $secret;

    public function setUp(): void
    {
        Support::reset();
        $this->customer = Support::user();
        $this->account = Support::account($this->customer, 100_000);
        Db::run("INSERT INTO cards (account_id, last4, brand, kind, status, daily_limit) VALUES (?, '4242', 'Visa', 'DEBIT', 'ACTIVE', 50000)", [$this->account]);
        $this->card = (int) Db::pdo()->lastInsertId();
        $this->secret = Totp::generateSecret();
        Db::run('UPDATE users SET mfa_enabled = 1, totp_secret_encrypted = ? WHERE id = ?', [Crypto::encrypt($this->secret, Crypto::key()), $this->customer]);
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

    private function user(): array
    {
        return Db::one('SELECT * FROM users WHERE id = ?', [$this->customer]);
    }

    private function currentCode(): string
    {
        return Totp::codeAt($this->secret, Totp::currentStep());
    }

    public function testFreezeAndUnfreezeOwnCard(): void
    {
        Assert::same('FROZEN', Cards::toggle($this->customer, (string) $this->card));
        Assert::same('FROZEN', (string) Db::one('SELECT status FROM cards WHERE id = ?', [$this->card])['status']);
        Assert::same('ACTIVE', Cards::toggle($this->customer, (string) $this->card));
    }

    public function testCannotChangeAnotherCustomersCard(): void
    {
        $other = Support::user();
        $otherAccount = Support::account($other, 0);
        Db::run("INSERT INTO cards (account_id, last4, brand, kind, status, daily_limit) VALUES (?, '9999', 'Visa', 'DEBIT', 'ACTIVE', 50000)", [$otherAccount]);
        $otherCard = (int) Db::pdo()->lastInsertId();
        $this->refused('card-not-found', fn () => Cards::toggle($this->customer, (string) $otherCard));
        $this->refused('card-not-found', fn () => Cards::setDailyLimit($this->customer, (string) $otherCard, '10.00'));
        Assert::same('ACTIVE', (string) Db::one('SELECT status FROM cards WHERE id = ?', [$otherCard])['status']);
    }

    public function testClosedAndUnknownCardsAreNotFound(): void
    {
        Db::run("UPDATE cards SET status = 'CLOSED' WHERE id = ?", [$this->card]);
        $this->refused('card-not-found', fn () => Cards::toggle($this->customer, (string) $this->card));
        $this->refused('card-not-found', fn () => Cards::toggle($this->customer, 'abc'));
    }

    public function testDailyLimitIsSavedAndMustBePositive(): void
    {
        Assert::same(75_000, Cards::setDailyLimit($this->customer, (string) $this->card, '750.00'));
        Assert::same(75_000, (int) Db::one('SELECT daily_limit FROM cards WHERE id = ?', [$this->card])['daily_limit']);
        $this->refused('card-limit', fn () => Cards::setDailyLimit($this->customer, (string) $this->card, '0'));
        $this->refused('card-limit', fn () => Cards::setDailyLimit($this->customer, (string) $this->card, '-5'));
        Assert::same(1, count(Cards::forUser($this->customer)), 'listed once');
    }

    public function testProfileKeepsBlankNamesAndValidatesPhone(): void
    {
        Settings::updateProfile($this->user(), '  Ivy ', '', '+234 801 234 5678');
        $row = Db::one('SELECT first_name, last_name, phone FROM users WHERE id = ?', [$this->customer]);
        Assert::same('Ivy', $row['first_name'], 'trimmed');
        Assert::same('User', $row['last_name'], 'blank keeps the existing name');
        Assert::same('+234 801 234 5678', $row['phone']);
        $this->refused('profile-phone', fn () => Settings::updateProfile($this->user(), 'Ivy', 'Test', 'call me'));
        Settings::updateProfile($this->user(), 'Ivy', 'Test', '');
        Assert::null(Db::one('SELECT phone FROM users WHERE id = ?', [$this->customer])['phone'], 'blank phone clears it');
    }

    public function testPasscodeChangeNeedsCurrentPasscodeAndAuthenticatorCode(): void
    {
        $now = time();
        $this->refused('passcode-current', fn () => Settings::changePasswordAction($this->user(), 'wrong passcode', 'new-passcode-1', $this->currentCode(), $now));
        $this->refused('passcode-short', fn () => Settings::changePasswordAction($this->user(), 'correct horse battery', 'short', $this->currentCode(), $now));
        $this->refused('passcode-same', fn () => Settings::changePasswordAction($this->user(), 'correct horse battery', 'correct horse battery', $this->currentCode(), $now));
        $this->refused('mfa-code', fn () => Settings::changePasswordAction($this->user(), 'correct horse battery', 'new-passcode-1', '000000', $now));
        Settings::changePasswordAction($this->user(), 'correct horse battery', 'new-passcode-1', $this->currentCode(), $now);
        Assert::true(password_verify('new-passcode-1', (string) $this->user()['password_hash']), 'new passcode stored');
        Assert::same(0, (int) $this->user()['mfa_failed_attempts'], 'failures reset');
    }

    public function testFiveWrongCodesLockPasscodeChanges(): void
    {
        $now = time();
        for ($i = 0; $i < Settings::MFA_MAX_FAILURES; $i++) {
            $this->refused('mfa-code', fn () => Settings::changePasswordAction($this->user(), 'correct horse battery', 'new-passcode-1', '000000', $now));
        }
        Assert::true($this->user()['mfa_locked_until'] !== null, 'locked after five failures');
        $this->refused('mfa-locked', fn () => Settings::changePasswordAction($this->user(), 'correct horse battery', 'new-passcode-1', $this->currentCode(), $now));
        Assert::true(password_verify('correct horse battery', (string) $this->user()['password_hash']), 'passcode unchanged while locked');
    }

    public function testPasscodeChangeRequiresAuthenticatorEnrolled(): void
    {
        Db::run('UPDATE users SET mfa_enabled = 0 WHERE id = ?', [$this->customer]);
        $this->refused('mfa-required', fn () => Settings::changePasswordAction($this->user(), 'correct horse battery', 'new-passcode-1', '123456', time()));
    }

    public function testUsernameIsClaimedOnceAndFollowsTheRules(): void
    {
        $this->refused('username-at', fn () => Settings::claimUsername($this->customer, 'ivy@example.test'));
        $this->refused('username-length', fn () => Settings::claimUsername($this->customer, 'ab'));
        $this->refused('username-chars', fn () => Settings::claimUsername($this->customer, '.bad'));
        $this->refused('username-taken', fn () => Settings::claimUsername($this->customer, 'Admin'));
        Assert::same('Jordan.Lee', Settings::claimUsername($this->customer, 'Jordan.Lee'));
        Assert::same('jordan.lee', Db::one('SELECT username_normalized FROM users WHERE id = ?', [$this->customer])['username_normalized']);
        $this->refused('username-exists', fn () => Settings::claimUsername($this->customer, 'Another'));
        $other = Support::user();
        $this->refused('username-taken', fn () => Settings::claimUsername($other, 'JORDAN.LEE'));
    }
}
