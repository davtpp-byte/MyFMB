<?php
declare(strict_types=1);

namespace Fmb\Controllers;

use Fmb\Cards;
use Fmb\Db;
use Fmb\Guard;
use Fmb\Http;
use Fmb\PaymentException;
use Fmb\Settings;
use Fmb\View;

/** Cards, settings (profile, passcode, Username / User ID) and transaction receipts. */
final class ServicesController
{
    public static function cards(): void
    {
        $user = Guard::requireUser();
        $cards = Cards::forUser((int) $user['id']);
        // Original: the last 10 card purchases across the accounts that carry a card (all statuses).
        $accountIds = array_values(array_unique(array_map(static fn (array $c): int => (int) $c['account_id'], $cards)));
        $purchases = [];
        if ($accountIds !== []) {
            $in = implode(',', array_fill(0, count($accountIds), '?'));
            $purchases = Db::all(
                "SELECT id, amount, type, category, description, counterparty, payment_method, status, reference, scheduled_for, posted_at, balance_after, is_history, created_at
                 FROM transactions WHERE account_id IN ($in) AND type = 'CARD_PURCHASE' ORDER BY created_at DESC, id DESC LIMIT 10",
                $accountIds
            );
        }
        self::send('cards/index', 'Card Services — FMB', $user, [
            'cards' => $cards,
            'purchases' => $purchases,
            'notice' => self::notice(),
            'noticeCard' => Http::query('card'),
        ]);
    }

    public static function toggleCard(array $params): void
    {
        $user = Guard::requireUser();
        Guard::requireCsrf();
        try {
            $status = Cards::toggle((int) $user['id'], (string) ($params['id'] ?? ''));
            Http::redirect('/cards');
        } catch (PaymentException $e) {
            Http::redirect('/cards');
        }
    }

    public static function cardLimit(array $params): void
    {
        $user = Guard::requireUser();
        Guard::requireCsrf();
        try {
            Cards::setDailyLimit((int) $user['id'], (string) ($params['id'] ?? ''), (string) Http::post('dailyLimit'));
            Http::redirect('/cards?notice=card-limit&card=' . rawurlencode((string) ($params['id'] ?? '')));
        } catch (PaymentException $e) {
            Http::redirect('/cards?error=' . rawurlencode($e->codeName) . '&card=' . rawurlencode((string) ($params['id'] ?? '')));
        }
    }

    public static function settings(): void
    {
        $user = Guard::requireUser();
        $fresh = Db::one('SELECT id, email, first_name, last_name, phone, username, mfa_enabled FROM users WHERE id = ?', [(int) $user['id']]);
        self::send('settings/index', 'Customer Service & Settings — FMB', $user, [
            'profile' => $fresh,
            'notice' => self::notice(),
            'noticeForm' => Http::query('form'),
        ]);
    }

    public static function profile(): void
    {
        $user = Guard::requireUser();
        Guard::requireCsrf();
        try {
            Settings::updateProfile($user, (string) Http::post('firstName'), (string) Http::post('lastName'), (string) Http::post('phone'));
            Http::redirect('/settings?notice=profile-saved&form=profile');
        } catch (PaymentException $e) {
            Http::redirect('/settings?error=' . rawurlencode($e->codeName) . '&form=profile');
        }
    }

    public static function passcode(): void
    {
        $user = Guard::requireUser();
        Guard::requireCsrf();
        try {
            Settings::changePasswordAction(
                $user,
                (string) ($_POST['currentPassword'] ?? ''),
                (string) ($_POST['newPassword'] ?? ''),
                (string) Http::post('totpCode'),
                time()
            );
            Http::redirect('/settings?notice=passcode-changed&form=passcode');
        } catch (PaymentException $e) {
            Http::redirect('/settings?error=' . rawurlencode($e->codeName) . '&form=passcode');
        }
    }

    public static function username(): void
    {
        $user = Guard::requireUser();
        Guard::requireCsrf();
        try {
            $name = Settings::claimUsername((int) $user['id'], (string) Http::post('username'));
            Http::redirect('/settings?notice=username-set&form=username&name=' . rawurlencode($name));
        } catch (PaymentException $e) {
            Http::redirect('/settings?error=' . rawurlencode($e->codeName) . '&form=username');
        }
    }

    /** Receipt for one transaction the signed-in customer owns. Anything else is a 404. */
    public static function receipt(array $params): void
    {
        $user = Guard::requireUser();
        $id = (string) ($params['id'] ?? '');
        if (!ctype_digit($id)) {
            Http::abort(404);
        }
        $row = Db::one(
            "SELECT t.*, a.name AS account_name, a.type AS account_type, a.account_number, u.first_name, u.last_name
             FROM transactions t JOIN accounts a ON a.id = t.account_id JOIN users u ON u.id = a.user_id
             WHERE t.id = ? AND a.user_id = ?",
            [(int) $id, (int) $user['id']]
        );
        if ($row === null) {
            Http::abort(404);
        }
        // Original: a bill-pay receipt looks up the payment by confirmation number (the reference), for this user.
        $bill = null;
        if (($row['payment_method'] ?? null) === 'BILL_PAY' && !empty($row['reference'])) {
            $bill = Db::one('SELECT scheduled_for, frequency, memo FROM bill_payments WHERE user_id = ? AND confirmation_number = ?', [(int) $user['id'], $row['reference']]);
        }
        self::send('transactions/receipt', 'Transaction receipt — FMB', $user, [
            'txn' => $row,
            'bill' => $bill,
            'statusLabels' => DashboardController::STATUS_LABELS,
        ]);
    }

    /** @return array{text:string,error:bool}|null */
    private static function notice(): ?array
    {
        $notice = Http::query('notice');
        $error = Http::query('error');
        if ($notice !== null) {
            return match ($notice) {
                'card-limit' => ['text' => 'Your daily limit has been updated.', 'error' => false],
                'profile-saved' => ['text' => 'Your profile has been updated.', 'error' => false],
                'passcode-changed' => ['text' => 'Your passcode has been changed.', 'error' => false],
                'username-set' => ['text' => 'Your Username / User ID is now ' . (Http::query('name') ?? '') . '. You can sign in with it or your email.', 'error' => false],
                default => null,
            };
        }
        if ($error !== null) {
            return match ($error) {
                'card-not-found' => ['text' => 'Card not found.', 'error' => true],
                'card-limit' => ['text' => 'Enter a valid daily limit.', 'error' => true],
                'profile-name' => ['text' => 'Names must be 100 characters or fewer.', 'error' => true],
                'profile-phone' => ['text' => 'Enter a valid phone number, or leave it blank.', 'error' => true],
                'mfa-required' => ['text' => 'Set up Google Authenticator before changing your passcode. Sign out and sign in again to enroll.', 'error' => true],
                'mfa-locked' => ['text' => 'Too many incorrect codes. Try again in a few minutes.', 'error' => true],
                'passcode-current' => ['text' => 'Your current passcode is incorrect.', 'error' => true],
                'passcode-short' => ['text' => 'Your new passcode must be at least 8 characters.', 'error' => true],
                'passcode-same' => ['text' => 'Choose a new passcode that is different from your current one.', 'error' => true],
                'mfa-code' => ['text' => "That authenticator code didn't match. Enter the current six-digit code from Google Authenticator.", 'error' => true],
                'username-required' => ['text' => 'Enter a Username / User ID.', 'error' => true],
                'username-at' => ['text' => 'Your Username / User ID cannot contain "@". Email addresses are entered separately.', 'error' => true],
                'username-length' => ['text' => 'Your Username / User ID must be 3–32 characters.', 'error' => true],
                'username-chars' => ['text' => 'Use only letters, numbers, periods, underscores and hyphens, starting and ending with a letter or number.', 'error' => true],
                'username-taken' => ['text' => 'That Username / User ID is not available. Choose another.', 'error' => true],
                'username-exists' => ['text' => 'You already have a Username / User ID.', 'error' => true],
                'unavailable' => ['text' => 'That could not be completed. Nothing was changed.', 'error' => true],
                default => ['text' => 'That could not be completed. Nothing was changed.', 'error' => true],
            };
        }
        return null;
    }

    /** @param array<string,mixed> $user */
    private static function send(string $template, string $title, array $user, array $data): void
    {
        http_response_code(200);
        header('Content-Type: text/html; charset=utf-8');
        echo View::page($title, $template, $data + ['user' => $user], [
            'user' => $user,
            'mode' => 'NORMAL',
            'admin' => $user['role'] === 'ADMIN',
        ]);
    }
}
