<?php
declare(strict_types=1);

namespace Fmb\Controllers;

use DateTimeImmutable;
use DateTimeZone;
use Fmb\Guard;
use Fmb\Http;
use Fmb\LinkedAccounts;
use Fmb\MobileDeposit;
use Fmb\Notices;
use Fmb\PaymentException;
use Fmb\View;

/** Linked accounts (add, verify with microdeposit amounts, withdraw to a verified destination) and mobile deposit. */
final class MoneyController
{
    public static function linked(): void
    {
        $user = Guard::requireUser();
        self::send('linked/index', 'Linked Accounts — FMB', $user, [
            'externals' => LinkedAccounts::listFor((int) $user['id']),
            'accounts' => MobileDeposit::activeAccounts((int) $user['id']),
            'notice' => self::notice(),
        ]);
    }

    public static function addLinked(): void
    {
        $user = Guard::requireUser();
        Guard::requireCsrf();
        try {
            LinkedAccounts::add(
                (int) $user['id'],
                (string) Http::post('institutionName'),
                (string) Http::post('nickname'),
                (string) Http::post('accountType'),
                preg_replace('/\D/', '', (string) Http::post('accountNumber')) ?? '',
                preg_replace('/\D/', '', (string) Http::post('routingNumber')) ?? ''
            );
            Http::redirect('/linked-accounts?notice=external-added');
        } catch (PaymentException $e) {
            Http::redirect('/linked-accounts?error=' . rawurlencode($e->codeName));
        }
    }

    /** @param array<string,string> $params */
    public static function verifyLinked(array $params): void
    {
        $user = Guard::requireUser();
        Guard::requireCsrf();
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        try {
            $code = LinkedAccounts::verify(
                (int) $user['id'],
                (int) ($params['id'] ?? 0),
                (string) Http::post('amount1'),
                (string) Http::post('amount2'),
                $now
            );
            if ($code === 'verified') {
                Http::redirect('/linked-accounts?notice=external-verified');
            }
            Http::redirect('/linked-accounts?error=' . rawurlencode($code));
        } catch (PaymentException $e) {
            Http::redirect('/linked-accounts?error=' . rawurlencode($e->codeName));
        }
    }

    public static function withdraw(): void
    {
        $user = Guard::requireUser();
        Guard::requireCsrf();
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        try {
            LinkedAccounts::withdraw(
                (int) $user['id'],
                (string) Http::post('accountId'),
                (string) Http::post('destinationId'),
                (string) Http::post('amount'),
                (string) Http::post('paymentMethod'),
                $now
            );
            Http::redirect('/linked-accounts?notice=withdraw-submitted');
        } catch (PaymentException $e) {
            Http::redirect('/linked-accounts?error=' . rawurlencode($e->codeName));
        }
    }

    public static function deposit(): void
    {
        $user = Guard::requireUser();
        self::send('mobile-deposit/index', 'Mobile Deposit — FMB', $user, [
            'accounts' => MobileDeposit::activeAccounts((int) $user['id']),
            'notice' => self::notice(),
        ]);
    }

    public static function submitDeposit(): void
    {
        $user = Guard::requireUser();
        Guard::requireCsrf();
        $step = (string) Http::post('step');
        $accountId = (string) Http::post('accountId');
        $amount = (string) Http::post('amount');
        $checkNumber = (string) Http::post('checkNumber');
        if ($step === 'review') {
            // Original: the Review step shows the entered details; nothing is written until Submit deposit.
            try {
                MobileDeposit::validate($accountId, $amount, $checkNumber);
            } catch (PaymentException $e) {
                self::send('mobile-deposit/index', 'Mobile Deposit — FMB', $user, [
                    'accounts' => MobileDeposit::activeAccounts((int) $user['id']),
                    'notice' => ['text' => Notices::get($e->codeName, true)['text'] ?? 'That could not be completed. Nothing was changed.', 'error' => true],
                    'values' => ['accountId' => $accountId, 'amount' => $amount, 'checkNumber' => $checkNumber],
                    'review' => null,
                ]);
                return;
            }
            $accounts = MobileDeposit::activeAccounts((int) $user['id']);
            self::send('mobile-deposit/index', 'Mobile Deposit — FMB', $user, [
                'accounts' => $accounts,
                'notice' => null,
                'values' => ['accountId' => $accountId, 'amount' => $amount, 'checkNumber' => $checkNumber],
                'review' => true,
            ]);
            return;
        }
        if ($step === 'edit') {
            Http::redirect('/mobile-deposit');
        }
        try {
            MobileDeposit::submit((int) $user['id'], $accountId, $amount, $checkNumber);
            // Original mobileDepositAction: the deposit is pending and the customer lands on the dashboard toast.
            Http::redirect('/dashboard?toast=mobile-deposit');
        } catch (PaymentException $e) {
            Http::redirect('/mobile-deposit?error=' . rawurlencode($e->codeName));
        }
    }

    /** @return array{text:string,error:bool}|null */
    private static function notice(): ?array
    {
        $notice = Http::query('notice');
        $error = Http::query('error');
        if ($notice !== null) {
            return Notices::get($notice, false);
        }
        if ($error !== null) {
            return Notices::get($error, true) ?? ['text' => 'That could not be completed. Nothing was changed.', 'error' => true];
        }
        return null;
    }

    /** @param array<string,mixed> $user */
    private static function send(string $template, string $title, array $user, array $data): void
    {
        http_response_code(200);
        header('Content-Type: text/html; charset=utf-8');
        echo View::page($title, $template, $data + ['user' => $user, 'statusLabels' => DashboardController::STATUS_LABELS], [
            'user' => $user,
            'mode' => 'NORMAL',
            'admin' => $user['role'] === 'ADMIN',
        ]);
    }
}
