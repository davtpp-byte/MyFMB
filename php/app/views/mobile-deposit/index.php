<?php
/**
 * Original: src/app/(app)/mobile-deposit/page.tsx and src/components/MobileDepositForm.tsx.
 *
 * Browser behaviour (php/public/assets/shell.js, "Mobile deposit"): the front and back check images are chosen in the
 * browser and previewed locally. Review and Edit switch the form in place, so the values and image previews are kept.
 * Only the amount, check number, account and the two "image selected" flags are submitted, as in the original.
 *
 * Without JavaScript, "Review mobile deposit" posts step=review and the server shows the same review (images are
 * then not previewed). Submit deposit posts step=submit. The server validates every input and records the same
 * pending deposit in both cases; no check image is uploaded, read or stored.
 *
 * @var array $accounts @var ?array $notice @var string $csrf @var array $values @var ?bool $review
 */
use Fmb\Icons;
use Fmb\Money;
use Fmb\Ui;

$v = static fn (string $key): string => (string) ($values[$key] ?? '');

$noticeHtml = '';
if (!empty($notice)) {
    $noticeHtml = '<div role="' . ($notice['error'] ? 'alert' : 'status') . '">'
        . Ui::alert($notice['error'] ? 'error' : 'success', $notice['error'] ? 'Check the deposit details' : null, e($notice['text'])) . '</div>';
}
$addFunds = '<a href="' . e(url('/transfer?tab=deposit')) . '" class="text-[11.5px] font-semibold text-bank-link underline underline-offset-2">Add funds from bank</a>';

/** One image field, as CheckImageField in the original. The input has no name: the image itself is never submitted. */
$imageField = static function (string $side, string $label): string {
    return '<label class="block cursor-pointer rounded border border-dashed border-gray-400 bg-gray-50 p-3 hover:bg-gray-100" data-check-field="' . $side . '">'
        . '<span class="mb-2 flex items-center gap-2 text-[12px] font-semibold text-gray-800">'
        . '<span data-check-icon="camera">' . Icons::svg('Camera', 'h-4 w-4 text-bank-navy') . '</span>'
        . '<span data-check-icon="file" hidden>' . Icons::svg('FileImage', 'h-4 w-4 text-bank-navy') . '</span>'
        . e($label) . '</span>'
        . '<span data-check-empty class="block"><span class="flex h-32 flex-col items-center justify-center gap-1 rounded border border-gray-200 bg-white text-[10.5px] text-gray-500">'
        . Icons::svg('Camera', 'h-5 w-5') . ' Tap to capture or choose image</span></span>'
        . '<span data-check-preview hidden><span class="block overflow-hidden rounded border border-gray-200 bg-white">'
        . '<span class="relative block h-32 w-full"><img data-check-img alt="" class="absolute inset-0 h-full w-full object-contain"></span>'
        . '<span data-check-name class="block truncate border-t border-gray-100 px-2 py-1.5 text-[10px] text-gray-500"></span></span></span>'
        . '<input type="file" accept="image/*" capture="environment" required class="sr-only" data-check-input="' . $side . '">'
        . '</label>';
};

$body = '';
if ($accounts === []) {
    $body = '<p class="py-5 text-center text-[12px] text-gray-600">No active accounts are available for deposit.</p>';
} else {
    $picked = $v('accountId') !== '' ? $v('accountId') : (string) $accounts[0]['id'];
    $options = '';
    foreach ($accounts as $a) {
        $label = $a['name'] . ' — ' . Money::format((int) $a['balance']);
        $options .= '<option value="' . e((string) $a['id']) . '" data-name="' . e((string) $a['name']) . '"' . ((string) $a['id'] === $picked ? ' selected' : '') . '>' . e($label) . '</option>';
    }
    $selectHtml = '<div class="w-full"><label for="deposit-into" class="mb-1 block text-[12px] font-bold text-gray-700">Deposit into</label>'
        . '<select id="deposit-into" name="accountId" required data-deposit-account class="h-10 w-full rounded border border-gray-400 bg-white px-2.5 text-[16px] text-gray-900 focus:border-bank-blue focus:outline-none focus:ring-2 focus:ring-blue-100 sm:text-[14px]">'
        . $options . '</select></div>';

    $errorBox = '<div role="alert" data-deposit-error hidden>' . Ui::alert('error', 'Check the deposit details', '<span data-deposit-error-text></span>') . '</div>';

    $editHtml = '<div data-deposit-edit class="space-y-5">'
        . $selectHtml
        . '<div class="grid gap-4 sm:grid-cols-2">'
        . Ui::input('amount', 'Check amount', ['inputmode' => 'decimal', 'placeholder' => '$0.00', 'min' => '1', 'max' => '5000', 'value' => $v('amount'), 'required' => true])
        . Ui::input('checkNumber', 'Check number', ['placeholder' => 'e.g. 1042', 'maxlength' => 20, 'pattern' => '[A-Za-z0-9-]{4,20}', 'value' => $v('checkNumber'), 'required' => true, 'hint' => '4–20 letters or numbers'])
        . '</div>'
        . '<div class="grid gap-3 sm:grid-cols-2">' . $imageField('front', 'Front of check') . $imageField('back', 'Back of check') . '</div>'
        . '<button type="submit" name="step" value="review" class="inline-flex h-11 w-full items-center justify-center gap-2 rounded border border-bank-navy bg-bank-navy px-7 text-[14px] font-semibold text-white hover:bg-bank-navyDark focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-offset-1 focus-visible:ring-bank-navy">Review mobile deposit</button>'
        . '<p class="text-[10.5px] leading-relaxed text-gray-500">Keep your check until the deposit appears in account activity.</p>'
        . '</div>';

    // Review panel: the same rows as the original ReviewRow. The hidden fields carry the values to submit and start disabled.
    $hiddenField = static fn (string $name, string $attr = ''): string => '<input type="hidden" name="' . $name . '" disabled data-review-hidden="' . $name . '"' . $attr . '>';
    $reviewRow = static fn (string $label, string $value, string $dataAttr, bool $strong = false): string =>
        '<div class="flex items-start justify-between gap-4"><span class="text-gray-500">' . e($label) . '</span>'
        . '<span data-review="' . $dataAttr . '" class="text-right ' . ($strong ? 'font-bold tabular-nums text-bank-navy' : 'font-semibold text-gray-900') . '">' . e($value) . '</span></div>';
    $reviewHtml = '<div data-deposit-review hidden class="space-y-5">'
        . '<div class="border border-gray-300 bg-white">'
        . '<div class="flex items-center gap-2 border-b border-gray-200 bg-gray-50 px-4 py-3">' . Icons::svg('CheckCircle2', 'h-4 w-4 text-bank-red') . '<h2 class="text-[13px] font-bold text-bank-navy">Review your mobile deposit</h2></div>'
        . '<div class="space-y-3 px-4 py-4 text-[12px]">'
        . $reviewRow('Deposit to', 'Account', 'account')
        . $reviewRow('Amount', '$0.00', 'amount', true)
        . $reviewRow('Check number', '', 'number')
        . '<div class="border-t border-gray-200 pt-3 text-[10.5px] leading-relaxed text-gray-600">Confirming submits your deposit. The balance updates when processing is complete.</div>'
        . '</div></div>'
        . $hiddenField('accountId') . $hiddenField('amount') . $hiddenField('checkNumber')
        . $hiddenField('frontSelected') . $hiddenField('backSelected')
        . '<div class="grid grid-cols-2 gap-3">'
        . '<button type="submit" name="step" value="edit" data-deposit-edit-button class="inline-flex h-10 items-center justify-center rounded border border-gray-400 bg-white px-5 text-[13px] font-semibold text-bank-navy hover:bg-gray-50">Edit details</button>'
        . '<button type="submit" name="step" value="submit" class="inline-flex h-10 items-center justify-center rounded border border-bank-navy bg-bank-navy px-5 text-[13px] font-semibold text-white hover:bg-bank-navyDark">Submit deposit</button>'
        . '</div></div>';

    // Server-side review (no JavaScript): the values arrive as hidden fields with the same names.
    if (!empty($review)) {
        $selectedName = '';
        foreach ($accounts as $a) {
            if ((string) $a['id'] === $v('accountId')) {
                $selectedName = (string) $a['name'];
            }
        }
        $amountCents = Money::parse($v('amount')) ?? 0;
        $serverReview = '<div class="space-y-5">'
            . '<div class="border border-gray-300 bg-white">'
            . '<div class="flex items-center gap-2 border-b border-gray-200 bg-gray-50 px-4 py-3">' . Icons::svg('CheckCircle2', 'h-4 w-4 text-bank-red') . '<h2 class="text-[13px] font-bold text-bank-navy">Review your mobile deposit</h2></div>'
            . '<div class="space-y-3 px-4 py-4 text-[12px]">'
            . $reviewRow('Deposit to', $selectedName !== '' ? $selectedName : 'Account', 'account')
            . $reviewRow('Amount', Money::format($amountCents), 'amount', true)
            . $reviewRow('Check number', $v('checkNumber'), 'number')
            . '<div class="border-t border-gray-200 pt-3 text-[10.5px] leading-relaxed text-gray-600">Confirming submits your deposit. The balance updates when processing is complete.</div>'
            . '</div></div>'
            . '<input type="hidden" name="accountId" value="' . e($v('accountId')) . '">'
            . '<input type="hidden" name="amount" value="' . e($v('amount')) . '">'
            . '<input type="hidden" name="checkNumber" value="' . e($v('checkNumber')) . '">'
            . '<div class="grid grid-cols-2 gap-3">'
            . '<button type="submit" name="step" value="edit" class="inline-flex h-10 items-center justify-center rounded border border-gray-400 bg-white px-5 text-[13px] font-semibold text-bank-navy hover:bg-gray-50">Edit details</button>'
            . '<button type="submit" name="step" value="submit" class="inline-flex h-10 items-center justify-center rounded border border-bank-navy bg-bank-navy px-5 text-[13px] font-semibold text-white hover:bg-bank-navyDark">Submit deposit</button>'
            . '</div></div>';
        $body = '<form method="POST" action="' . e(url('/mobile-deposit')) . '">'
            . '<input type="hidden" name="_csrf" value="' . e($csrf) . '">' . $serverReview . '</form>';
    } else {
        // The hidden token goes last: a hidden input first in a space-y form pushes the next visible block down by 20px.
        $body = '<form method="POST" action="' . e(url('/mobile-deposit')) . '" class="space-y-5" data-deposit-form>'
            . $errorBox . $editHtml . $reviewHtml
            . '<input type="hidden" name="_csrf" value="' . e($csrf) . '"></form>';
    }
}

echo Ui::pageHeader('Mobile deposit', 'Review the details and submit a mobile check deposit.', $addFunds);
// Original: the alert, the notice and the form sit in one space-y-4 column.
echo '<div class="mx-auto max-w-[760px]">' . Ui::panel('Deposit a check',
    '<div class="space-y-4">'
    . Ui::alert('info', 'Check images stay on this device', 'Images are not uploaded or stored. Keep your check until the deposit appears in account activity.')
    . $noticeHtml . $body . '</div>', '', 'p-4 sm:p-6') . '</div>';
