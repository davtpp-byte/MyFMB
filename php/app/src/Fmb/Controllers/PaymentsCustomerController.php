<?php
declare(strict_types=1);

namespace Fmb\Controllers;

use DateTimeImmutable;
use DateTimeZone;
use Fmb\BillPay;
use Fmb\Db;
use Fmb\Guard;
use Fmb\Http;
use Fmb\LinkedAccounts;
use Fmb\Money;
use Fmb\PaymentException;
use Fmb\Transfers;
use Fmb\View;

/** Customer transfers between own accounts, and bill pay (payees, payments awaiting approval). */
final class PaymentsCustomerController
{
    /** Tabs in the original's order (src/components/MoneyForms.tsx TABS). */
    public const TABS = [
        'deposit' => 'Deposits & withdrawals',
        'withdraw' => 'Withdraw funds',
        'transfer' => 'Between my accounts',
        'send' => 'Quick Pay',
    ];

    /** The form fields the transfer page reads. */
    private const FIELDS = ['action', 'step', 'accountId', 'externalAccountId', 'amount', 'paymentMethod', 'fromId', 'toId', 'memo', 'recipientEmail', 'source'];

    /** Transfers page (src/app/(app)/transfer/page.tsx). ?tab= chooses the initial tab, as in the original. */
    public static function transfers(): void
    {
        $user = Guard::requireUser();
        $tab = self::tabFrom(Http::query('tab'));
        // ?from= preselects the source account on the transfer and Quick Pay forms (initialFromId in the original).
        $values = ['fromId' => trim((string) (Http::query('from') ?? ''))];
        self::renderTransfers($user, $tab, $values, null, self::notice(), null);
    }

    /**
     * Form submissions from the transfer page. Review steps re-render the page with the entered values
     * (no balance change). Submit steps write, as the original's server actions do.
     */
    public static function transferAction(): void
    {
        $user = Guard::requireUser();
        Guard::requireCsrf();
        $uid = (int) $user['id'];
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $action = (string) (Http::post('action') ?? '');
        if (!isset(self::TABS[$action])) {
            Http::redirect('/transfer');
        }
        $values = [];
        foreach (self::FIELDS as $field) {
            $values[$field] = trim((string) (Http::post($field) ?? ''));
        }
        $step = $values['step'] !== '' ? $values['step'] : 'review';

        if ($step === 'edit') {
            self::renderTransfers($user, $action, $values, null, null, null);
            return;
        }

        try {
            if ($action === 'deposit') {
                Transfers::depositRequest($uid, $values['accountId'], $values['amount'], $values['source'], $now);
                Http::redirect('/dashboard?toast=deposit');
            }
            if ($step === 'review') {
                $review = self::review($uid, $action, $values);
                self::renderTransfers($user, $action, $values, $review, null, null);
                return;
            }
            if ($action === 'withdraw') {
                LinkedAccounts::withdraw($uid, $values['accountId'], $values['externalAccountId'], $values['amount'], $values['paymentMethod'], $now);
                Http::redirect('/dashboard?toast=withdraw');
            }
            if ($action === 'transfer') {
                Transfers::internal($uid, $values['fromId'], $values['toId'], $values['amount'], $now);
                Http::redirect('/dashboard?toast=transfer');
            }
            Transfers::quickPay($uid, $values['fromId'], $values['recipientEmail'], $values['amount'], $now);
            Http::redirect('/dashboard?toast=send');
        } catch (PaymentException $e) {
            if ($step === 'review') {
                self::renderTransfers($user, $action, $values, null, null, $e->codeName);
                return;
            }
            Http::redirect('/transfer?tab=' . $action . '&error=' . rawurlencode($e->codeName));
        }
    }

    private static function tabFrom(?string $tab): string
    {
        return $tab !== null && isset(self::TABS[$tab]) ? $tab : 'deposit';
    }

    /**
     * Validates a review step without writing. Throws PaymentException with the same codes the submit path uses.
     *
     * @param array<string,string> $v
     * @return array<string,mixed>
     */
    private static function review(int $uid, string $action, array $v): array
    {
        if ($action === 'withdraw') {
            $account = self::ownedAccount($uid, $v['accountId']);
            if ($account === null) {
                throw new PaymentException('account');
            }
            if (!ctype_digit($v['externalAccountId'])) {
                throw new PaymentException('destination');
            }
            $dest = Db::one(
                "SELECT id, institution_name, nickname, account_type, account_mask FROM external_accounts WHERE id = ? AND user_id = ? AND status = 'VERIFIED'",
                [(int) $v['externalAccountId'], $uid]
            );
            if ($dest === null) {
                throw new PaymentException('destination');
            }
            if (!in_array($v['paymentMethod'], ['ACH', 'WIRE'], true)) {
                throw new PaymentException('withdraw-method');
            }
            self::positiveAmount($v['amount']);
            return ['account' => $account, 'destination' => $dest];
        }
        if ($action === 'transfer') {
            $from = self::ownedAccount($uid, $v['fromId']);
            $to = self::ownedAccount($uid, $v['toId']);
            if ($from === null || $to === null || $from['id'] === $to['id']) {
                throw new PaymentException('transfer-accounts');
            }
            self::positiveAmount($v['amount']);
            return ['from' => $from, 'to' => $to, 'memo' => $v['memo'] !== '' ? $v['memo'] : 'Transfer'];
        }
        // send (Quick Pay)
        $from = self::ownedAccount($uid, $v['fromId']);
        if ($from === null) {
            throw new PaymentException('transfer-accounts');
        }
        self::positiveAmount($v['amount']);
        $email = strtolower($v['recipientEmail']);
        if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new PaymentException('recipient');
        }
        return ['from' => $from, 'recipientEmail' => $email, 'memo' => $v['memo'] !== '' ? $v['memo'] : 'Quick Pay'];
    }

    /** @return array<string,mixed>|null */
    private static function ownedAccount(int $uid, string $id): ?array
    {
        if (!ctype_digit($id)) {
            return null;
        }
        $row = Db::one('SELECT id, name, balance, status FROM accounts WHERE id = ? AND user_id = ?', [(int) $id, $uid]);
        return $row !== null && $row['status'] !== 'CLOSED' ? $row : null;
    }

    private static function positiveAmount(string $text): void
    {
        $amount = Money::parse($text);
        if ($amount === null || $amount <= 0) {
            throw new PaymentException('amount');
        }
    }

    /**
     * @param array<string,mixed> $user
     * @param array<string,string> $values
     * @param array<string,mixed>|null $review
     */
    private static function renderTransfers(array $user, string $tab, array $values, ?array $review, ?array $notice, ?string $formError): void
    {
        $uid = (int) $user['id'];
        $all = Db::all('SELECT id, name, type, account_number, balance, status FROM accounts WHERE user_id = ? ORDER BY created_at ASC, id ASC', [$uid]);
        $active = array_values(array_filter($all, static fn (array $a): bool => $a['status'] !== 'CLOSED'));
        $externals = LinkedAccounts::listFor($uid);
        $verified = [];
        $unverified = 0;
        foreach ($externals as $x) {
            if ($x['status'] === 'VERIFIED') {
                $verified[] = $x;
            } elseif (in_array($x['status'], ['PENDING_APPROVAL', 'CHALLENGE_ACTIVE'], true)) {
                $unverified++;
            }
        }
        self::send('transfers/index', 'Transfers — FMB', $user, [
            'tab' => $tab,
            'tabs' => self::TABS,
            'allAccounts' => $all,
            'accounts' => $active,
            'verified' => $verified,
            'unverifiedCount' => $unverified,
            'savedCount' => count($externals),
            'values' => $values,
            'review' => $review,
            'formError' => $formError !== null ? self::errorNotice($formError)['text'] : null,
            'notice' => $notice ?? self::notice(),
        ]);
    }

    public static function transfer(): void
    {
        $user = Guard::requireUser();
        Guard::requireCsrf();
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        try {
            Transfers::internal((int) $user['id'], (string) Http::post('fromId'), (string) Http::post('toId'), (string) Http::post('amount'), $now);
            Http::redirect('/dashboard?toast=transfer');
        } catch (PaymentException $e) {
            Http::redirect('/transfers?error=' . rawurlencode($e->codeName));
        }
    }

    /** Original: src/app/(app)/bill-pay/page.tsx. The review step is a server round trip that writes nothing. */
    public static function billPay(): void
    {
        $user = Guard::requireUser();
        self::renderBillPay($user, [
            // The original keeps the form open in client state; add=1 opens it and add=0 closes it.
            'showAdd' => Http::query('add') === '1' ? true : (Http::query('add') === '0' ? false : null),
            'confirmation' => Http::query('confirmation'),
            'payeeNotice' => Http::query('notice') === 'payee-added' ? 'Biller saved.' : null,
            'payeeError' => Http::query('payeeError') !== null ? self::billError((string) Http::query('payeeError')) : null,
        ]);
    }

    public static function addPayee(): void
    {
        $user = Guard::requireUser();
        Guard::requireCsrf();
        try {
            BillPay::addPayee((int) $user['id'], (string) Http::post('name'), (string) Http::post('category'), (string) Http::post('accountNumber'));
            Http::redirect('/bill-pay?add=1&notice=payee-added');
        } catch (PaymentException $e) {
            Http::redirect('/bill-pay?add=1&payeeError=' . rawurlencode($e->codeName));
        }
    }

    /** "Review payment": validates the same rules the original's form checks, then shows the review. Writes nothing. */
    public static function billReview(): void
    {
        $user = Guard::requireUser();
        Guard::requireCsrf();
        $form = self::formFromPost();
        $error = self::reviewError((int) $user['id'], $form);
        self::renderBillPay($user, $error === null
            ? ['form' => $form, 'review' => $form]
            : ['form' => $form, 'paymentError' => $error]);
    }

    /** "Edit": the review's Back button returns to the form with the values kept. */
    public static function billEdit(): void
    {
        $user = Guard::requireUser();
        Guard::requireCsrf();
        self::renderBillPay($user, ['form' => self::formFromPost()]);
    }

    public static function pay(): void
    {
        $user = Guard::requireUser();
        Guard::requireCsrf();
        $form = self::formFromPost();
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        try {
            $result = BillPay::pay(
                (int) $user['id'],
                $form['payeeId'],
                $form['accountId'],
                $form['amount'],
                $form['scheduledFor'],
                $form['frequency'],
                $form['memo'],
                $now
            );
            Http::redirect('/bill-pay?confirmation=' . rawurlencode($result['confirmation']));
        } catch (PaymentException $e) {
            // Original: the error shows on the review, which stays open.
            self::renderBillPay($user, ['form' => $form, 'review' => $form, 'paymentError' => self::billError($e->codeName)]);
        }
    }

    /** @return array{payeeId:string,accountId:string,amount:string,scheduledFor:string,frequency:string,memo:string} */
    private static function formFromPost(): array
    {
        $frequency = (string) Http::post('frequency');
        return [
            'payeeId' => trim((string) Http::post('payeeId')),
            'accountId' => trim((string) Http::post('accountId')),
            'amount' => trim((string) Http::post('amount')),
            'scheduledFor' => trim((string) Http::post('scheduledFor')),
            'frequency' => $frequency === 'MONTHLY' ? 'MONTHLY' : 'ONCE',
            'memo' => trim((string) Http::post('memo')),
        ];
    }

    /** The checks the original's review step relies on (the form's required fields and minimum date). */
    private static function reviewError(int $userId, array $form): ?string
    {
        $payee = Db::one('SELECT id FROM bill_payees WHERE id = ? AND user_id = ?', [(int) $form['payeeId'], $userId]);
        if ($payee === null) {
            return self::billError('payee');
        }
        $account = Db::one("SELECT id FROM accounts WHERE id = ? AND user_id = ? AND status = 'ACTIVE'", [(int) $form['accountId'], $userId]);
        if ($account === null) {
            return self::billError('account');
        }
        $amount = Money::parse($form['amount']);
        if ($amount === null || $amount <= 0) {
            return self::billError('amount');
        }
        $today = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d');
        if ($form['scheduledFor'] === '' || $form['scheduledFor'] < $today) {
            return self::billError('bill-date');
        }
        return null;
    }

    /** Original messages (src/lib/actions.ts). The first two rules are PHP's own and are kept; see the docs. */
    private static function billError(string $code): string
    {
        return match ($code) {
            'payee-name' => 'Enter the biller name.',
            'payee-account' => 'Enter the biller account number (4–34 digits).',
            'payee' => 'Choose a saved biller.',
            'account' => 'Choose one of your accounts.',
            'amount' => 'Enter an amount greater than $0.',
            'bill-date' => 'Choose today or a later date.',
            'insufficient' => 'Insufficient funds for this payment.',
            default => 'This payment could not be scheduled.',
        };
    }

    /**
     * @param array<string,mixed> $state form, review, paymentError, showAdd, confirmation, payeeNotice, payeeError
     */
    private static function renderBillPay(array $user, array $state): void
    {
        $uid = (int) $user['id'];
        $payees = Db::all('SELECT id, name, category, account_mask, created_at FROM bill_payees WHERE user_id = ? ORDER BY created_at ASC, id ASC LIMIT 100', [$uid]);
        $accounts = self::activeAccounts($uid);
        $payments = Db::all(
            'SELECT b.id, b.amount, b.scheduled_for, b.frequency, b.memo, b.status, b.confirmation_number, b.created_at, p.name AS payee_name, a.name AS account_name
             FROM bill_payments b JOIN bill_payees p ON p.id = b.payee_id JOIN accounts a ON a.id = b.account_id
             WHERE b.user_id = ? ORDER BY b.scheduled_for ASC, b.created_at DESC LIMIT 12',
            [$uid]
        );
        $confirmed = null;
        if (!empty($state['confirmation'])) {
            $confirmed = Db::one(
                'SELECT b.amount, b.scheduled_for, b.memo, b.confirmation_number, p.name AS payee_name
                 FROM bill_payments b JOIN bill_payees p ON p.id = b.payee_id WHERE b.user_id = ? AND b.confirmation_number = ?',
                [$uid, (string) $state['confirmation']]
            );
        }
        $today = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d');
        $default = [
            'payeeId' => $payees !== [] ? (string) $payees[0]['id'] : '',
            'accountId' => $accounts !== [] ? (string) $accounts[0]['id'] : '',
            'amount' => '',
            'scheduledFor' => $today,
            'frequency' => 'ONCE',
            'memo' => '',
        ];
        self::send('bill-pay/index', 'Bill Pay — FMB', $user, [
            'payees' => $payees,
            'accounts' => $accounts,
            'payments' => $payments,
            'confirmed' => $confirmed,
            'today' => $today,
            'form' => $state['form'] ?? $default,
            'review' => $state['review'] ?? null,
            'paymentError' => $state['paymentError'] ?? null,
            'showAdd' => array_key_exists('showAdd', $state) && $state['showAdd'] !== null ? (bool) $state['showAdd'] : $payees === [],
            'payeeNotice' => $state['payeeNotice'] ?? null,
            'payeeError' => $state['payeeError'] ?? null,
        ]);
    }

    /** @return list<array<string,mixed>> */
    private static function activeAccounts(int $userId): array
    {
        return Db::all(
            "SELECT id, type, name, account_number, balance FROM accounts WHERE user_id = ? AND status = 'ACTIVE' ORDER BY created_at, id",
            [$userId]
        );
    }

    /** @return array{text:string,error:bool}|null */
    private static function notice(): ?array
    {
        $notice = Http::query('notice');
        $error = Http::query('error');
        if ($notice !== null) {
            return match ($notice) {
                'payee-added' => ['text' => 'Biller saved.', 'error' => false],
                'bill-submitted' => ['text' => 'Bill payment submitted for approval. It posts only after an administrator approves it.', 'error' => false],
                default => null,
            };
        }
        if ($error !== null) {
            return self::errorNotice($error);
        }
        return null;
    }

    /** @return array{text:string,error:bool} */
    public static function errorNotice(string $error): array
    {
        return match ($error) {
                'transfer-accounts' => ['text' => 'Choose two different accounts that you own.', 'error' => true],
                'transfer-amount' => ['text' => 'Enter an amount greater than $0.00.', 'error' => true],
                'insufficient' => ['text' => 'Insufficient funds for this payment. Nothing was changed.', 'error' => true],
                'balance-capacity' => ['text' => 'This would exceed the account balance limit.', 'error' => true],
                'account' => ['text' => 'That account is not active.', 'error' => true],
                'payee-name' => ['text' => 'Enter the biller name (2–120 characters).', 'error' => true],
                'payee-account' => ['text' => 'Enter the biller account number (4–34 digits).', 'error' => true],
                'payee' => ['text' => 'Choose a saved biller.', 'error' => true],
                'amount' => ['text' => 'Enter an amount greater than $0.00.', 'error' => true],
                'deposit-positive' => ['text' => 'Enter an amount greater than $0.00.', 'error' => true],
                'recipient' => ['text' => "Enter another FMB member's email.", 'error' => true],
                'recipient-account' => ['text' => 'That member has no active checking account.', 'error' => true],
                'destination' => ['text' => 'Choose a verified external destination.', 'error' => true],
                'withdraw-method' => ['text' => 'Choose ACH or wire.', 'error' => true],
                'bill-date' => ['text' => 'Choose today or a later date.', 'error' => true],
                default => ['text' => 'That could not be completed. Nothing was changed.', 'error' => true],
            };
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
