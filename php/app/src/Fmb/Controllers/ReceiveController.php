<?php
declare(strict_types=1);

namespace Fmb\Controllers;

use DateTimeImmutable;
use DateTimeZone;
use Fmb\Db;
use Fmb\Guard;
use Fmb\Http;
use Fmb\MoneyRequests;
use Fmb\PaymentException;
use Fmb\View;

/**
 * Receive money (port of src/app/(app)/receive/page.tsx and requestMoneyAction / payMoneyRequestAction /
 * closeMoneyRequestAction). Notice codes are the original's /receive ?notice= values.
 */
final class ReceiveController
{
    /** Original notices (src/app/(app)/receive/page.tsx), keyed by ?notice=. */
    private const NOTICES = [
        'requested' => ['Request sent', 'The member can view and respond to your request.', 'success'],
        'paid' => ['Payment complete', 'The internal transfer was posted to both accounts.', 'success'],
        'declined' => ['Request declined', 'The request was declined. No funds were moved.', 'info'],
        'canceled' => ['Request canceled', 'Your open request was canceled.', 'info'],
        'insufficient' => ['Payment not sent', 'The selected account does not have enough available funds.', 'error'],
        'destination' => ['Payment not sent', 'The receiving account is no longer active.', 'error'],
        'account' => ['Choose an account', 'Select an active account that belongs to you.', 'error'],
        'unavailable' => ['Request unavailable', 'It may already have been paid, canceled or declined.', 'error'],
        'confirm' => ['Confirm payment', 'Select the confirmation box before paying a request.', 'error'],
        'error' => ['Payment not sent', 'We could not complete that request. Please try again.', 'error'],
    ];

    /** Our exception codes mapped onto the original notice codes. */
    private const ERRORS = [
        'account' => 'account',
        'insufficient' => 'insufficient',
        'destination' => 'destination',
        'request-unavailable' => 'unavailable',
        'request-amount' => 'error',
        'request-recipient' => 'error',
    ];

    public static function show(): void
    {
        $user = Guard::requireUser();
        self::render($user, ['notice' => self::notice(Http::query('notice')), 'values' => [], 'review' => null]);
    }

    /** POST /receive/action: request (review step first), pay, decline and cancel. */
    public static function action(): void
    {
        $user = Guard::requireUser();
        Guard::requireCsrf();
        $uid = (int) $user['id'];
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $action = (string) (Http::post('action') ?? '');

        try {
            if ($action === 'request') {
                $values = [
                    'accountId' => trim((string) (Http::post('accountId') ?? '')),
                    'recipientEmail' => strtolower(trim((string) (Http::post('recipientEmail') ?? ''))),
                    'amount' => trim((string) (Http::post('amount') ?? '')),
                    'memo' => trim((string) (Http::post('memo') ?? '')) ?: 'Money request',
                ];
                $step = (string) (Http::post('step') ?? '');
                if ($step === 'edit') {
                    // Edit: back to the entry step with the values kept (original: setReview(null)).
                    self::render($user, ['values' => $values, 'review' => null]);
                    return;
                }
                if ($step !== 'submit') {
                    // Review: the form shows the summary; nothing is written yet.
                    self::render($user, ['values' => $values, 'review' => $values]);
                    return;
                }
                MoneyRequests::create($uid, $values['accountId'], $values['recipientEmail'], $values['amount'], $values['memo'] === 'Money request' ? '' : $values['memo'], $now);
                Http::redirect('/receive?notice=requested');
            }
            if ($action === 'pay') {
                MoneyRequests::pay($uid, (int) Http::post('requestId'), trim((string) (Http::post('accountId') ?? '')), $now);
                if ((string) (Http::post('confirm') ?? '') !== 'yes') {
                    Http::redirect('/receive?notice=confirm');
                }
                Http::redirect('/receive?notice=paid');
            }
            if ($action === 'decline' || $action === 'cancel') {
                $side = $action === 'cancel' ? 'requester' : 'recipient';
                $closed = MoneyRequests::close($uid, (int) Http::post('requestId'), $side, $now);
                Http::redirect('/receive?notice=' . ($closed ? ($side === 'requester' ? 'canceled' : 'declined') : 'unavailable'));
            }
            Http::redirect('/receive');
        } catch (PaymentException $e) {
            Http::redirect('/receive?notice=' . (self::ERRORS[$e->codeName] ?? 'error'));
        }
    }

    /** @param array<string,mixed> $extra */
    private static function render(array $user, array $extra): void
    {
        $uid = (int) $user['id'];
        $accounts = Db::all(
            "SELECT id, name, balance FROM accounts WHERE user_id = ? AND status = 'ACTIVE' ORDER BY created_at, id",
            [$uid]
        );
        $lists = MoneyRequests::listFor($uid);
        http_response_code(200);
        header('Content-Type: text/html; charset=utf-8');
        echo View::page('Receive Money — FMB', 'receive/index', $extra + [
            'accounts' => $accounts,
            'incoming' => $lists['incoming'],
            'outgoing' => $lists['outgoing'],
            'formError' => null,
            'user' => $user,
        ], ['user' => $user, 'mode' => 'NORMAL', 'admin' => false]);
    }

    /** @return array{title:string,body:string,error:bool}|null */
    private static function notice(?string $code): ?array
    {
        if ($code === null || !isset(self::NOTICES[$code])) {
            return null;
        }
        [$title, $body, $tone] = self::NOTICES[$code];
        return ['title' => $title, 'body' => $body, 'error' => $tone === 'error', 'tone' => $tone];
    }
}
