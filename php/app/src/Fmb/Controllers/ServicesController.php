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
        self::send('cards/index', 'Card Services — FMB', $user, [
            'cards' => Cards::forUser((int) $user['id']),
            'notice' => self::notice(),
        ]);
    }

    public static function toggleCard(array $params): void
    {
        $user = Guard::requireUser();
        Guard::requireCsrf();
        try {
            $status = Cards::toggle((int) $user['id'], (string) ($params['id'] ?? ''));
            Http::redirect('/cards?notice=' . ($status === 'FROZEN' ? 'card-frozen' : 'card-unfrozen'));
        } catch (PaymentException $e) {
            Http::redirect('/cards?error=' . rawurlencode($e->codeName));
        }
    }

    public static function cardLimit(array $params): void
    {
        $user = Guard::requireUser();
        Guard::requireCsrf();
        try {
            Cards::setDailyLimit((int) $user['id'], (string) ($params['id'] ?? ''), (string) Http::post('dailyLimit'));
            Http::redirect('/cards?notice=card-limit');
        } catch (PaymentException $e) {
            Http::redirect('/cards?error=' . rawurlencode($e->codeName));
        }
    }

    public static function settings(): void
    {
        $user = Guard::requireUser();
        $fresh = Db::one('SELECT id, email, first_name, last_name, phone, username, mfa_enabled FROM users WHERE id = ?', [(int) $user['id']]);
        self::send('settings/index', 'Customer Service & Settings — FMB', $user, [
            'profile' => $fresh,
            'notice' => self::notice(),
        ]);
    }

    public static function profile(): void
    {
        $user = Guard::requireUser();
        Guard::requireCsrf();
        try {
            Settings::updateProfile($user, (string) Http::post('firstName'), (string) Http::post('lastName'), (string) Http::post('phone'));
            Http::redirect('/settings?notice=profile-saved');
        } catch (PaymentException $e) {
            Http::redirect('/settings?error=' . rawurlencode($e->codeName));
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
            Http::redirect('/settings?notice=passcode-changed');
        } catch (PaymentException $e) {
            Http::redirect('/settings?error=' . rawurlencode($e->codeName));
        }
    }

    public static function username(): void
    {
        $user = Guard::requireUser();
        Guard::requireCsrf();
        try {
            $name = Settings::claimUsername((int) $user['id'], (string) Http::post('username'));
            Http::redirect('/settings?notice=username-set&name=' . rawurlencode($name));
        } catch (PaymentException $e) {
            Http::redirect('/settings?error=' . rawurlencode($e->codeName));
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
        self::send('transactions/receipt', 'Transaction receipt — FMB', $user, [
            'txn' => $row,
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
                'card-frozen' => ['text' => 'Card frozen. Purchases and withdrawals on it are declined until you unfreeze it.', 'error' => false],
                'card-unfrozen' => ['text' => 'Card unfrozen. It can be used again.', 'error' => false],
                'card-limit' => ['text' => 'Daily limit updated.', 'error' => false],
                'profile-saved' => ['text' => 'Profile saved.', 'error' => false],
                'passcode-changed' => ['text' => 'Your passcode was changed.', 'error' => false],
                'username-set' => ['text' => 'Your Username / User ID is now ' . (Http::query('name') ?? '') . '. You can sign in with it or your email.', 'error' => false],
                default => null,
            };
        }
        if ($error !== null) {
            return match ($error) {
                'card-not-found' => ['text' => 'That card could not be found.', 'error' => true],
                'card-limit' => ['text' => 'Enter a daily limit greater than $0.00.', 'error' => true],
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
