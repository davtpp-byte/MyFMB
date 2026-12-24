<?php
/**
 * Original: src/app/(app)/receive/page.tsx and src/components/RequestMoneyForm.tsx.
 * The request form has a review step (Review request, then Edit or Send request), as in the original.
 *
 * @var array $accounts @var array $incoming @var array $outgoing @var ?array $notice @var ?array $review
 * @var array $values @var string $csrf
 */
use Fmb\Icons;
use Fmb\Money;
use Fmb\Ui;

$hidden = static fn (string $name, string $value): string => '<input type="hidden" name="' . e($name) . '" value="' . e($value) . '">';
$csrfField = '<input type="hidden" name="_csrf" value="' . e($csrf) . '">';
$actionUrl = e(url('/receive/action'));
$v = static fn (string $key): string => (string) ($values[$key] ?? '');

$status = static function (string $s): string {
    if ($s === 'PENDING_APPROVAL') {
        return 'Pending';
    }
    if ($s === 'PROCESSING' || $s === 'PROCESSING_APPROVAL') {
        return 'Processing';
    }
    return str_replace('_', ' ', strtolower($s));
};

// Notice (original Alert tones: success, info, error).
$noticeHtml = '';
if ($notice !== null) {
    $tone = $notice['error'] ? 'error' : ($notice['tone'] === 'info' ? 'info' : 'success');
    $noticeHtml = '<div role="' . ($notice['error'] ? 'alert' : 'status') . '">' . Ui::alert($tone, $notice['title'], e($notice['body'])) . '</div>';
}

// Request form: the entry step, then the review step.
$accountOptions = array_map(static fn (array $a): array => [(string) $a['id'], $a['name'] . ' — ' . Money::format((int) $a['balance'])], $accounts);
$firstId = $accounts === [] ? '' : (string) $accounts[0]['id'];
if ($accounts === []) {
    $formHtml = '<p class="text-[12px] text-gray-600">No active account is available to receive a request.</p>';
} elseif ($review === null) {
    // Hidden fields go last: space-y-4 adds its margin to the element after a hidden input, which would push the first
    // visible field down 16px (the original's first child is the select).
    $formHtml = '<form method="POST" action="' . $actionUrl . '" class="space-y-4">'
        . Ui::select('accountId', 'Deposit into', $accountOptions, $v('accountId') !== '' ? $v('accountId') : $firstId, true)
        . Ui::input('recipientEmail', 'Request from member', ['type' => 'email', 'placeholder' => 'member@example.com', 'hint' => 'The person must have a FMB account.', 'required' => true, 'value' => $v('recipientEmail')])
        . Ui::input('amount', 'Amount', ['inputmode' => 'decimal', 'placeholder' => '$0.00', 'required' => true, 'value' => $v('amount')])
        . Ui::input('memo', 'Reason (optional)', ['placeholder' => 'e.g. Dinner split', 'maxlength' => 120, 'value' => $v('memo') === 'Money request' ? '' : $v('memo')])
        . Ui::button('Review request', 'navy', 'lg', 'w-full', 'submit', '', Icons::svg('HandCoins', 'h-4 w-4'))
        . $csrfField . $hidden('action', 'request')
        . '</form>';
} else {
    $selected = '';
    foreach ($accounts as $a) {
        if ((string) $a['id'] === $review['accountId']) {
            $selected = $a['name'];
        }
    }
    // Mirrors the review block in RequestMoneyForm (src/components/RequestMoneyForm.tsx): its own row sizes and the
    // amount without the 15px size used by the transfer review.
    $row = static fn (string $label, string $value, bool $strong = false): string => '<div class="flex items-start justify-between gap-4"><span class="text-gray-500">' . e($label) . '</span>'
        . '<span class="max-w-[70%] text-right ' . ($strong ? 'font-bold tabular-nums text-bank-navy' : 'font-semibold text-gray-900') . '">' . e($value) . '</span></div>';
    $summary = '<div class="border border-gray-300 bg-white"><div class="flex items-center gap-2 border-b border-gray-200 bg-gray-50 px-4 py-3">'
        . Icons::svg('CheckCircle2', 'h-4 w-4 text-bank-red') . '<h2 class="text-[13px] font-bold text-bank-navy">Review your request</h2></div>'
        . '<div class="space-y-3 px-4 py-4 text-[12px]">'
        . $row('Request from', $review['recipientEmail'])
        . $row('Deposit into', $selected !== '' ? $selected : 'Account')
        . $row('Amount', Money::format((int) (Money::parse($review['amount']) ?? 0)), true)
        . $row('Reason', $review['memo'])
        . '<p class="border-t border-gray-200 pt-3 text-[10.5px] leading-relaxed text-gray-600">If the recipient chooses to pay, the transfer will appear in account activity as it is processed.</p>'
        . '</div></div>';
    $formHtml = '<form method="POST" action="' . $actionUrl . '" class="space-y-4">' . $csrfField . $hidden('action', 'request') . $hidden('step', 'submit')
        . $summary
        . $hidden('accountId', $review['accountId']) . $hidden('recipientEmail', $review['recipientEmail']) . $hidden('amount', $review['amount']) . $hidden('memo', $review['memo'])
        . '<div class="grid grid-cols-2 gap-3">'
        . Ui::button('Edit', 'outline', 'md', '', 'submit', 'name="step" value="edit"', Icons::svg('ArrowLeft', 'h-4 w-4'))
        . Ui::button('Send request', 'navy', 'md', '', 'submit', '', Icons::svg('Send', 'h-4 w-4'))
        . '</div></form>';
}

// Incoming requests with Pay and Decline (original: payMoneyRequestAction, closeMoneyRequestAction).
$incomingHtml = '';
if ($incoming === []) {
    $incomingHtml = '<p class="px-5 py-8 text-center text-[12px] text-gray-500">No one has requested money from you.</p>';
} else {
    $rows = '';
    foreach ($incoming as $r) {
        $name = trim($r['first_name'] . ' ' . $r['last_name']);
        $open = $r['status'] === 'OPEN';
        $memo = $r['memo'] !== null && $r['memo'] !== '' ? '<p class="mt-1 text-[11px] text-gray-600">' . e($r['memo']) . '</p>' : '';
        $controls = '';
        if ($open) {
            $payOptions = array_map(static fn (array $a): array => [(string) $a['id'], $a['name'] . ' — ' . Money::format((int) $a['balance'])], $accounts);
            $pay = $accounts !== []
                ? '<form method="POST" action="' . $actionUrl . '" class="space-y-2">' . $csrfField . $hidden('action', 'pay') . $hidden('requestId', (string) $r['id'])
                    . Ui::select('accountId', 'Pay from', $payOptions, $firstId, true)
                    . '<label class="flex items-start gap-2 text-[10.5px] leading-relaxed text-gray-600"><input type="checkbox" name="confirm" value="yes" required class="mt-0.5"> My balance updates when the payment is processed.</label>'
                    . Ui::button('Submit payment', 'navy', 'sm', 'w-full')
                    . '</form>'
                : '<p class="text-[11px] text-gray-500">No active account is available to make this payment.</p>';
            $decline = '<form method="POST" action="' . $actionUrl . '" class="self-end">' . $csrfField . $hidden('action', 'decline') . $hidden('requestId', (string) $r['id'])
                . Ui::button('Decline', 'outline', 'sm', 'w-full') . '</form>';
            $controls = '<div class="grid gap-2 sm:grid-cols-[minmax(0,1fr)_auto]">' . $pay . $decline . '</div>';
        }
        $rows .= '<div class="space-y-3 px-4 py-4 sm:px-5">'
            . '<div class="flex items-start justify-between gap-4"><div class="min-w-0">'
            . '<p class="truncate text-[13px] font-semibold text-gray-900">' . e($name) . '</p>'
            . '<p class="mt-0.5 text-[10.5px] text-gray-500">' . e($r['email']) . ' · ' . e(date('M j, Y', strtotime($r['created_at'] . ' UTC'))) . '</p>'
            . $memo . '<p class="mt-1 text-[10px] text-gray-500">Ref. ' . e($r['reference']) . '</p></div>'
            . '<div class="shrink-0 text-right"><p class="text-[15px] font-bold tabular-nums text-gray-900">' . e(Money::format((int) $r['amount'])) . '</p>'
            . '<p class="mt-1 text-[10px] font-semibold ' . ($open ? 'text-bank-link' : 'text-gray-500') . '">' . e($status($r['status'])) . '</p></div></div>'
            . $controls . '</div>';
    }
    $incomingHtml = '<div class="divide-y divide-gray-200">' . $rows . '</div>';
}

// Outgoing requests with Cancel (original: closeMoneyRequestAction, side=requester).
$outgoingHtml = '';
if ($outgoing === []) {
    $outgoingHtml = '<p class="px-5 py-8 text-center text-[12px] text-gray-500">Requests you send will appear here.</p>';
} else {
    $rows = '';
    foreach ($outgoing as $r) {
        $name = trim($r['first_name'] . ' ' . $r['last_name']);
        $open = $r['status'] === 'OPEN';
        $cancel = $open
            ? '<form method="POST" action="' . $actionUrl . '">' . $csrfField . $hidden('action', 'cancel') . $hidden('requestId', (string) $r['id'])
                . '<button type="submit" class="text-[10px] font-semibold text-bank-link underline underline-offset-2">Cancel</button></form>'
            : '';
        $memo = $r['memo'] !== null && $r['memo'] !== '' ? ' · ' . e($r['memo']) : '';
        $rows .= '<div class="flex items-center justify-between gap-4 px-4 py-3.5 sm:px-5">'
            . '<div class="min-w-0"><p class="truncate text-[12.5px] font-semibold text-gray-900">' . e($name) . ' · ' . e(Money::format((int) $r['amount'])) . '</p>'
            . '<p class="mt-0.5 truncate text-[10.5px] text-gray-500">' . e($r['recipient_email']) . ' · Into ' . e($r['account_name']) . ' · ' . e(date('M j, Y', strtotime($r['created_at'] . ' UTC'))) . $memo . '</p>'
            . '<p class="mt-0.5 text-[10px] text-gray-500">Ref. ' . e($r['reference']) . '</p></div>'
            . '<div class="flex shrink-0 flex-col items-end gap-1"><span class="text-[10px] font-semibold ' . ($open ? 'text-bank-link' : 'text-gray-500') . '">' . e($status($r['status'])) . '</span>' . $cancel . '</div></div>';
    }
    $outgoingHtml = '<div class="divide-y divide-gray-200">' . $rows . '</div>';
}
?>
<div class="space-y-5">
  <?= Ui::pageHeader('Receive money', 'Request funds from another FMB member.', '<a href="' . e(url('/transfer?tab=send')) . '" class="text-[11.5px] font-semibold text-bank-link underline underline-offset-2">Send money instead</a>') ?>
  <?= $noticeHtml ?>
  <?= Ui::alert('info', 'FMB member transfers', 'Payment requests appear in account activity as they are processed. Balances update when processing is complete.') ?>

  <div class="grid gap-5 lg:grid-cols-[minmax(0,1fr)_minmax(0,1.2fr)]">
    <?= Ui::panel('Request money', $formHtml, '', 'p-4 sm:p-5') ?>
    <?= Ui::panel('Requests sent to you', $incomingHtml, '', 'p-0') ?>
  </div>

  <?= Ui::panel('Requests you sent', $outgoingHtml, '', 'p-0') ?>
</div>
