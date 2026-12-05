<?php
/**
 * Original: src/app/(app)/transfer/page.tsx and src/components/MoneyForms.tsx (MoneyMovement and its four forms).
 * Tabs are GET buttons (name=tab), so ?tab= selects the tab with no script. Review steps are server-rendered:
 * "Review ..." posts step=review and shows the summary; "Edit" posts step=edit; the final button posts step=submit.
 *
 * @var string $tab @var array $tabs @var array $allAccounts @var array $accounts @var array $verified
 * @var int $unverifiedCount @var int $savedCount @var array $values @var ?array $review @var ?string $formError
 * @var ?array $notice @var string $csrf
 */
use Fmb\Icons;
use Fmb\Money;
use Fmb\Ui;

$v = static fn (string $key): string => (string) ($values[$key] ?? '');
$accountOptions = static fn (array $list): array => array_map(
    static fn (array $a): array => [(string) $a['id'], $a['name'] . ' — ' . Money::format((int) $a['balance'])],
    $list
);
$firstId = static fn (array $list): string => $list === [] ? '' : (string) $list[0]['id'];
$pickId = static fn (array $list, string $wanted, string $fallback): string => in_array($wanted, array_map(static fn (array $a): string => (string) $a['id'], $list), true) ? $wanted : $fallback;
$hidden = static fn (string $name, string $value): string => '<input type="hidden" name="' . e($name) . '" value="' . e($value) . '">';
$formOpen = static fn (string $action, string $extraAttrs = ''): string => '<form method="POST" action="' . e(url('/transfer/action')) . '" class="space-y-4"' . $extraAttrs . '>'
    . '<input type="hidden" name="_csrf" value="' . e($csrf) . '">' . $hidden('action', $action);
$errorTitle = ['deposit' => 'Deposit error', 'withdraw' => 'Withdrawal error', 'transfer' => 'Transfer error', 'send' => 'Quick Pay error'];
$tabIcons = ['deposit' => 'ArrowDownToLine', 'withdraw' => 'ArrowUpFromLine', 'transfer' => 'ArrowLeftRight', 'send' => 'Send'];

// Errors for this tab (a redirect with ?error= or an inline review error), shown inside the form as in the original.
$errorHtml = '';
if ($formError !== null) {
    $errorHtml = '<div role="alert">' . Ui::alert('error', $errorTitle[$tab], e($formError)) . '</div>';
} elseif ($notice !== null && $notice['error']) {
    $errorHtml = '<div role="alert">' . Ui::alert('error', $errorTitle[$tab], e($notice['text'])) . '</div>';
}
$noticeHtml = ($notice !== null && !$notice['error']) ? '<div role="status">' . Ui::alert('success', null, e($notice['text'])) . '</div>' : '';

// Original MoneyMovement: the four tabs (aria-pressed marks the active one).
$tabButtons = '';
foreach ($tabs as $id => $label) {
    $active = $id === $tab;
    $tabButtons .= '<button type="submit" name="tab" value="' . e($id) . '" aria-pressed="' . ($active ? 'true' : 'false') . '" class="flex shrink-0 items-center gap-1.5 border-b-[3px] px-3.5 py-2.5 text-[12px] font-semibold transition-colors '
        . ($active ? 'border-bank-red text-bank-navy' : 'border-transparent text-gray-500 hover:border-gray-300 hover:text-bank-navy') . '">'
        . Icons::svg($tabIcons[$id], 'h-3.5 w-3.5') . e($label) . '</button>';
}
$tabBar = '<form method="GET" action="' . e(url('/transfer')) . '" class="mb-5 flex gap-1 overflow-x-auto border-b border-gray-300 pb-px">' . $tabButtons . '</form>';

$body = '';

if ($tab === 'deposit') {
    // Stripe is not configured on this host, so the manual deposit request is the only branch (as in the original).
    $body = $errorHtml
        . '<form method="POST" action="' . e(url('/transfer/action')) . '" class="space-y-4">'
        . '<input type="hidden" name="_csrf" value="' . e($csrf) . '">' . $hidden('action', 'deposit') . $hidden('step', 'submit')
        . Ui::select('accountId', 'Deposit into', $accountOptions($accounts), $pickId($accounts, $v('accountId'), $firstId($accounts)), true)
        . Ui::input('amount', 'Amount', ['inputmode' => 'decimal', 'placeholder' => '$0.00', 'required' => true, 'value' => $v('amount')])
        . Ui::select('source', 'Source', [
            ['External bank ••1234', 'External bank ••1234'],
            ['External bank ••5678', 'External bank ••5678'],
            ['Payroll / Direct deposit', 'Payroll / Direct deposit'],
        ], $v('source') !== '' ? $v('source') : 'External bank ••1234')
        . '<div class="border border-gray-200 bg-gray-50 px-3.5 py-2.5 text-[11px] leading-relaxed text-gray-600">Your balance updates when the deposit has been processed.</div>'
        . Ui::button('Submit deposit request', 'navy', 'lg', 'w-full')
        . '</form>';
} elseif ($tab === 'withdraw') {
    if ($verified === []) {
        $link = '<a href="' . e(url('/linked-accounts')) . '" class="font-semibold underline underline-offset-2">Linked Accounts</a>';
        if ($unverifiedCount > 0) {
            $title = 'Verification is still in progress';
            $text = 'A saved destination must be verified before it can be selected. Check its status on ' . $link . '.';
        } elseif ($savedCount > 0) {
            $title = 'No verified destination is available';
            $text = 'This destination is unavailable. Add another account or check the status of your saved accounts on ' . $link . '.';
        } else {
            $title = 'Add an external account first';
            $text = 'Save an external destination before submitting an ACH or wire request. Visit ' . $link . '.';
        }
        $body = $errorHtml . Ui::alert('info', $title, $text);
    } elseif ($review === null) {
        $destOptions = [['', 'Select a saved destination', true]];
        foreach ($verified as $x) {
            $destOptions[] = [(string) $x['id'], Ui::externalNickname($x['nickname'], $x['account_type']) . ' · ' . Ui::institutionName($x['institution_name']) . ' · •••• ' . Ui::lastFour($x['account_mask'])];
        }
        $body = $errorHtml
            . '<form method="POST" action="' . e(url('/transfer/action')) . '" class="space-y-4">'
            . '<input type="hidden" name="_csrf" value="' . e($csrf) . '">' . $hidden('action', 'withdraw') . $hidden('step', 'review')
            . Ui::select('accountId', 'Withdraw from', $accountOptions($accounts), $pickId($accounts, $v('accountId'), $firstId($accounts)), true)
            . Ui::select('externalAccountId', 'Send to external account', $destOptions, $v('externalAccountId'), true)
            . Ui::select('paymentMethod', 'Transfer method', [['ACH', 'ACH transfer'], ['WIRE', 'Wire transfer']], $v('paymentMethod') !== '' ? $v('paymentMethod') : 'ACH', true)
            . Ui::input('amount', 'Amount', ['inputmode' => 'decimal', 'placeholder' => '$0.00', 'required' => true, 'value' => $v('amount')])
            . '<div class="border border-gray-200 bg-gray-50 px-3.5 py-2.5 text-[11px] leading-relaxed text-gray-600">Your balance updates when the transfer has been processed.</div>'
            . Ui::button('Review external transfer', 'navy', 'lg', 'w-full')
            . '</form>';
    } else {
        $acct = $review['account'];
        $dest = $review['destination'];
        $method = $values['paymentMethod'] === 'WIRE' ? 'Wire transfer' : 'ACH transfer';
        $summary = Ui::reviewLine('From', $acct['name'] . ' · ' . Money::format((int) $acct['balance']))
            . Ui::reviewLine('To', Ui::externalNickname($dest['nickname'], $dest['account_type']) . ' · ' . Ui::institutionName($dest['institution_name']) . ' · •••• ' . Ui::lastFour($dest['account_mask']))
            . Ui::reviewLine('Method', $method)
            . Ui::reviewLine('Amount', Money::format((int) Money::parse($values['amount'])), true)
            . Ui::reviewLine('Status', 'Pending');
        $body = $errorHtml . $formOpen('withdraw')
            . $hidden('accountId', $values['accountId']) . $hidden('externalAccountId', $values['externalAccountId'])
            . $hidden('amount', $values['amount']) . $hidden('paymentMethod', $values['paymentMethod'])
            . Ui::reviewSummary('Review external transfer', $summary)
            . '<div class="grid grid-cols-2 gap-3">'
            . Ui::button('Edit', 'outline', 'lg', '', 'submit', 'name="step" value="edit"', Icons::svg('ArrowLeft', 'h-4 w-4'))
            . Ui::button('Submit transfer', 'navy', 'lg', '', 'submit', 'name="step" value="submit"')
            . '</div><p class="text-center text-[10.5px] text-gray-500">Your balance updates when the transfer is complete.</p>'
            . '</form>';
    }
} elseif ($tab === 'transfer') {
    if ($review === null) {
        $fromSel = $pickId($accounts, $v('fromId'), $firstId($accounts));
        $toList = array_values(array_filter($accounts, static fn (array $a): bool => (string) $a['id'] !== $fromSel));
        $toSel = $pickId($toList, $v('toId'), $toList === [] ? '' : (string) $toList[0]['id']);
        // data-accounts lets shell.js rebuild the "to" list when "from" changes (the original filters it in the client).
        $toData = e(json_encode(array_map(static fn (array $a): array => ['id' => (string) $a['id'], 'label' => $a['name'] . ' — ' . Money::format((int) $a['balance'])], $accounts), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT));
        $body = $noticeHtml . $errorHtml
            . '<form method="POST" action="' . e(url('/transfer/action')) . '" class="space-y-4" data-transfer-form>'
            . '<input type="hidden" name="_csrf" value="' . e($csrf) . '">' . $hidden('action', 'transfer') . $hidden('step', 'review')
            . Ui::select('fromId', 'Transfer from', $accountOptions($accounts), $fromSel, true, 'data-transfer-from')
            . Ui::select('toId', 'Transfer to', $accountOptions($toList), $toSel, true, 'data-transfer-to data-accounts="' . $toData . '"')
            . Ui::input('amount', 'Amount', ['inputmode' => 'decimal', 'placeholder' => '$0.00', 'required' => true, 'value' => $v('amount')])
            . Ui::input('memo', 'Memo (optional)', ['placeholder' => 'e.g. Monthly savings', 'maxlength' => 120, 'value' => $v('memo')])
            . Ui::button('Review transfer', 'navy', 'lg', 'w-full')
            . '</form>';
    } else {
        $from = $review['from'];
        $to = $review['to'];
        $summary = Ui::reviewLine('From', $from['name'] . ' · Available ' . Money::format((int) $from['balance']))
            . Ui::reviewLine('To', (string) $to['name'])
            . Ui::reviewLine('Amount', Money::format((int) Money::parse($values['amount'])), true)
            . Ui::reviewLine('Memo', $review['memo'])
            . Ui::reviewLine('Status', 'Pending; balances update only when posted');
        $body = $noticeHtml . $errorHtml . $formOpen('transfer')
            . $hidden('fromId', (string) $from['id']) . $hidden('toId', (string) $to['id'])
            . $hidden('amount', $values['amount']) . $hidden('memo', $review['memo'])
            . Ui::reviewSummary('Review this transfer', $summary)
            . '<div class="grid grid-cols-2 gap-3">'
            . Ui::button('Edit', 'outline', 'lg', '', 'submit', 'name="step" value="edit"', Icons::svg('ArrowLeft', 'h-4 w-4'))
            . Ui::button('Submit transfer', 'navy', 'lg', '', 'submit', 'name="step" value="submit"')
            . '</div><p class="text-center text-[10.5px] text-gray-500">Balances update when the transfer is complete.</p>'
            . '</form>';
    }
} else {
    // send = Quick Pay
    if ($review === null) {
        $body = $errorHtml
            . '<form method="POST" action="' . e(url('/transfer/action')) . '" class="space-y-4">'
            . '<input type="hidden" name="_csrf" value="' . e($csrf) . '">' . $hidden('action', 'send') . $hidden('step', 'review')
            . Ui::select('fromId', 'Pay from', $accountOptions($accounts), $pickId($accounts, $v('fromId'), $firstId($accounts)), true)
            . Ui::input('recipientEmail', 'Recipient email', ['type' => 'email', 'placeholder' => 'recipient@example.com', 'hint' => 'Quick Pay is limited to other FMB member accounts.', 'required' => true, 'value' => $v('recipientEmail')])
            . Ui::input('amount', 'Amount', ['inputmode' => 'decimal', 'placeholder' => '$0.00', 'required' => true, 'value' => $v('amount')])
            . Ui::input('memo', 'Memo (optional)', ['placeholder' => 'e.g. Dinner split', 'maxlength' => 120, 'value' => $v('memo')])
            . Ui::button('Review Quick Pay', 'navy', 'lg', 'w-full')
            . '<p class="text-[10.5px] leading-relaxed text-gray-500">Quick Pay is limited to FMB members.</p>'
            . '</form>';
    } else {
        $from = $review['from'];
        $summary = Ui::reviewLine('Pay from', $from['name'] . ' · Available ' . Money::format((int) $from['balance']))
            . Ui::reviewLine('Recipient', $review['recipientEmail'])
            . Ui::reviewLine('Amount', Money::format((int) Money::parse($values['amount'])), true)
            . Ui::reviewLine('Memo', $review['memo'])
            . Ui::reviewLine('Status', 'Pending');
        $body = $errorHtml . $formOpen('send')
            . $hidden('fromId', (string) $from['id']) . $hidden('recipientEmail', $review['recipientEmail'])
            . $hidden('amount', $values['amount']) . $hidden('memo', $review['memo'])
            . Ui::reviewSummary('Review your Quick Pay', $summary)
            . '<div class="grid grid-cols-2 gap-3">'
            . Ui::button('Edit', 'outline', 'lg', '', 'submit', 'name="step" value="edit"', Icons::svg('ArrowLeft', 'h-4 w-4'))
            . Ui::button('Send Quick Pay', 'navy', 'lg', '', 'submit', 'name="step" value="submit"', Icons::svg('Send', 'h-4 w-4'))
            . '</div><p class="text-center text-[10.5px] text-gray-500">Your payment will appear in account activity as it is processed.</p>'
            . '</form>';
    }
}

// The "Make a transfer" panel (MoneyMovement) with the tab bar above the active form.
$panel = Ui::panel('Make a transfer', $tabBar . $body, '', 'p-6', 'min-w-0');

// Account balances (the original's aside table). The "Available now" label is the original's wording.
$rows = '';
foreach ($allAccounts as $a) {
    $rows .= '<tr class="border-b border-gray-100 last:border-0"><td class="px-4 py-3"><p class="font-semibold text-gray-900">' . e($a['name']) . '</p>'
        . '<p class="text-[10.5px] text-gray-500">Available now</p></td>'
        . '<td class="px-4 py-3 text-right font-bold tabular-nums text-gray-900">' . e(Money::format((int) $a['balance'])) . '</td></tr>';
}
$balances = Ui::panel('Account balances', '<table class="w-full text-left text-[12.5px]"><tbody>' . $rows . '</tbody></table>', '', 'p-0');
$protected = '<div class="border-l-4 border-bank-red bg-gray-50 p-4"><h3 class="flex items-center gap-2 text-[12.5px] font-bold text-bank-navy">'
    . Icons::svg('ShieldCheck', 'h-4 w-4 text-bank-red') . ' Transfers are protected</h3>'
    . '<p class="mt-1.5 text-[11.5px] leading-relaxed text-gray-600">Internal transfers and Quick Pay are checked against your available balance. Quick Pay is limited to FMB member accounts.</p></div>';
$rails = '<div class="border border-gray-200 bg-gray-50 p-4 text-[11px] leading-relaxed text-gray-600"><strong class="block text-gray-700">External payment rails</strong>External transfers can be sent by ACH or wire.</div>';

echo Ui::pageHeader('Transfers', 'Move money between your accounts or add and withdraw funds from an external account.');
echo '<div class="grid min-w-0 grid-cols-1 gap-6 lg:grid-cols-[minmax(0,1.5fr)_minmax(0,1fr)]">' . $panel
    . '<aside class="min-w-0 space-y-5">' . $balances . $protected . $rails . '</aside></div>';
