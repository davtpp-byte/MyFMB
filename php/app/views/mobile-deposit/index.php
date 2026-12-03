<?php
/**
 * Original: src/app/(app)/mobile-deposit/page.tsx and src/components/MobileDepositForm.tsx.
 * Review is server-rendered: "Review mobile deposit" posts step=review and shows the summary; "Edit details"
 * posts step=edit; "Submit deposit" posts step=submit (the only step that writes).
 *
 * Not ported: the front and back check image capture. The PHP port has no image storage, so the image
 * fields are not shown and no image is sent. Submitting does not deposit a check; the deposit is a pending
 * credit for administrator review.
 *
 * @var array $accounts @var ?array $notice @var string $csrf @var array $values @var ?bool $review
 */
use Fmb\Icons;
use Fmb\Money;
use Fmb\MobileDeposit;
use Fmb\Ui;

$v = static fn (string $key): string => (string) ($values[$key] ?? '');
$noticeHtml = '';
if (!empty($notice)) {
    $noticeHtml = '<div role="' . ($notice['error'] ? 'alert' : 'status') . '">'
        . Ui::alert($notice['error'] ? 'error' : 'success', $notice['error'] ? 'Check the deposit details' : null, e($notice['text'])) . '</div>';
}
$addFunds = '<a href="' . e(url('/transfer?tab=deposit')) . '" class="text-[11.5px] font-semibold text-bank-link underline underline-offset-2">Add funds from bank</a>';

$formBody = '';
if ($accounts === []) {
    $formBody = '<p class="py-5 text-center text-[12px] text-gray-600">No active accounts are available for deposit.</p>';
} elseif (!empty($review)) {
    $selectedName = '';
    foreach ($accounts as $a) {
        if ((string) $a['id'] === $v('accountId')) {
            $selectedName = (string) $a['name'];
        }
    }
    $amountCents = Money::parse($v('amount')) ?? 0;
    $hidden = static fn (string $name, string $value): string => '<input type="hidden" name="' . e($name) . '" value="' . e($value) . '">';
    $formBody = '<form method="POST" action="' . e(url('/mobile-deposit')) . '" class="space-y-5">'
        . '<input type="hidden" name="_csrf" value="' . e($csrf) . '">'
        . $hidden('accountId', $v('accountId')) . $hidden('amount', $v('amount')) . $hidden('checkNumber', $v('checkNumber'))
        . Ui::reviewSummary('Review your mobile deposit',
            Ui::reviewLine('Deposit to', $selectedName !== '' ? $selectedName : 'Account')
            . Ui::reviewLine('Amount', Money::format($amountCents), true)
            . Ui::reviewLine('Check number', $v('checkNumber'))
            . '<div class="border-t border-gray-200 pt-3 text-[10.5px] leading-relaxed text-gray-600">Confirming submits your deposit. The balance updates when processing is complete.</div>')
        . '<div class="grid grid-cols-2 gap-3">'
        . Ui::button('Edit details', 'outline', 'md', '', 'submit', 'name="step" value="edit"')
        . Ui::button('Submit deposit', 'navy', 'md', '', 'submit', 'name="step" value="submit"')
        . '</div></form>';
} else {
    $options = array_map(
        static fn (array $a): array => [(string) $a['id'], $a['name'] . ' — ' . Money::format((int) $a['balance'])],
        $accounts
    );
    $picked = $v('accountId') !== '' ? $v('accountId') : (string) $accounts[0]['id'];
    $formBody = '<form method="POST" action="' . e(url('/mobile-deposit')) . '" class="space-y-5" data-deposit-form>'
        . '<input type="hidden" name="_csrf" value="' . e($csrf) . '">' . '<input type="hidden" name="step" value="review">'
        . Ui::select('accountId', 'Deposit into', $options, $picked, true)
        . '<div class="grid gap-4 sm:grid-cols-2">'
        . Ui::input('amount', 'Check amount', ['inputmode' => 'decimal', 'placeholder' => '$0.00', 'min' => '1', 'value' => $v('amount'), 'required' => true])
        . Ui::input('checkNumber', 'Check number', ['placeholder' => 'e.g. 1042', 'maxlength' => 20, 'value' => $v('checkNumber'), 'required' => true, 'hint' => '4–20 letters or numbers'])
        . '</div>'
        . '<button type="submit" class="inline-flex h-11 w-full items-center justify-center rounded border border-bank-navy bg-bank-navy px-7 text-[14px] font-semibold text-white hover:bg-bank-navyDark">Review mobile deposit</button>'
        . '<p class="text-[10.5px] leading-relaxed text-gray-500">Keep your check until the deposit appears in account activity.</p>'
        . '</form>';
}

echo Ui::pageHeader('Mobile deposit', 'Review the details and submit a mobile check deposit.', $addFunds);
echo '<div class="mx-auto max-w-[760px]">' . Ui::panel('Deposit a check',
    Ui::alert('warn', 'Check images are not captured', 'This build records the check amount and number only. No check image is captured, uploaded or stored. Keep your check until the deposit appears in account activity.')
    . $noticeHtml . $formBody, '', 'p-4 sm:p-6') . '</div>';
