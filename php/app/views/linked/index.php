<?php
/**
 * Original: src/app/(app)/linked-accounts/page.tsx and src/components/LinkedAccountsClient.tsx.
 *
 * Scope reduction (documented): manual external destinations only. The original's Plaid "Connect a bank" panel
 * is not ported and is not rendered. The "Connected bank accounts" list shows the empty state, as the original does
 * when no bank is linked.
 *
 * @var array $externals @var array $accounts @var ?array $notice @var string $csrf
 */
use Fmb\Icons;
use Fmb\Ui;

$statusLabel = static fn (string $s): string => match ($s) {
    'VERIFIED' => 'Verified',
    'CHALLENGE_ACTIVE' => 'Verification in progress',
    'REJECTED' => 'Unavailable',
    default => 'Processing',
};
$statusClass = static fn (string $s): string => match ($s) {
    'VERIFIED' => 'border-emerald-200 bg-emerald-50 text-emerald-800',
    'CHALLENGE_ACTIVE' => 'border-blue-200 bg-blue-50 text-blue-900',
    'REJECTED' => 'border-red-200 bg-red-50 text-bank-red',
    default => 'border-amber-300 bg-amber-50 text-amber-900',
};
$typeLabel = static fn (string $t): string => $t === 'SAVINGS' ? 'Savings' : 'Checking';

$noticeHtml = '';
if (!empty($notice)) {
    // Live region, as the original Alert in LinkedAccountsClient announces the result.
    $noticeHtml = '<div role="' . ($notice['error'] ? 'alert' : 'status') . '">' . Ui::alert($notice['error'] ? 'error' : 'success', $notice['error'] ? 'Could not save destination' : null, e($notice['text'])) . '</div>';
}

// Add an external account (original ExternalDestinationForm).
$addForm = '<form method="post" action="' . e(url('/linked-accounts')) . '" class="grid gap-3 sm:grid-cols-2" data-link-form>'
    . '<input type="hidden" name="_csrf" value="' . e($csrf) . '">'
    . Ui::input('institutionName', 'Bank or credit union', ['placeholder' => 'Example Credit Union', 'autocomplete' => 'off', 'minlength' => 2, 'maxlength' => 80, 'required' => true])
    . Ui::input('nickname', 'Account nickname', ['placeholder' => 'Personal checking', 'autocomplete' => 'off', 'minlength' => 2, 'maxlength' => 60, 'required' => true])
    . Ui::select('accountType', 'Account type', [['CHECKING', 'Checking'], ['SAVINGS', 'Savings']], 'CHECKING', true)
    . Ui::input('accountNumber', 'Account number', ['inputmode' => 'numeric', 'pattern' => '[0-9]{4,17}', 'minlength' => 4, 'maxlength' => 17, 'placeholder' => 'Enter account number', 'autocomplete' => 'off', 'required' => true])
    . Ui::input('routingNumber', 'Routing number', ['inputmode' => 'numeric', 'pattern' => '[0-9]{9}', 'minlength' => 9, 'maxlength' => 9, 'placeholder' => '9 digits', 'autocomplete' => 'off', 'required' => true])
    . '<div class="sm:col-span-2">' . Ui::button('Save external account', 'navy', 'md', '', 'submit', '', Icons::svg('Plus', 'h-4 w-4')) . '</div>'
    . '</form>';

$addPanel = '<p class="mb-4 border-l-4 border-bank-red bg-gray-50 px-3 py-2.5 text-[11px] leading-relaxed text-gray-600">'
    . 'Account and routing numbers are used only to check the entry and derive the last four digits. Full numbers are discarded and never stored.</p>'
    . $addForm;

// Saved destinations (original ExternalAccountCard).
$destinations = '';
if ($externals === []) {
    $destinations = '<div class="px-5 py-7 text-center">' . Icons::svg('Building2', 'mx-auto h-6 w-6 text-gray-400')
        . '<p class="mt-2 text-[12px] font-semibold text-gray-700">No external destinations saved</p>'
        . '<p class="mt-1 text-[11px] text-gray-500">Add an external account above to use it in Withdraw funds.</p></div>';
} else {
    $destinations = '<div class="divide-y divide-gray-100">';
    foreach ($externals as $x) {
        $status = (string) $x['status'];
        $card = '<article class="px-5 py-4" data-external="' . (int) $x['id'] . '" data-external-status="' . e($status) . '">'
            . '<div class="flex flex-wrap items-start justify-between gap-3"><div>'
            . '<p class="flex items-center gap-2 text-[13px] font-bold text-gray-900">' . Icons::svg('Building2', 'h-4 w-4 text-bank-navy') . ' ' . e((string) $x['nickname']) . '</p>'
            . '<p class="mt-1 text-[11px] text-gray-600">' . e((string) $x['institution_name']) . ' · ' . e($typeLabel((string) $x['account_type'])) . ' · •••• ' . e((string) $x['account_mask']) . '</p>'
            . '</div><span class="inline-flex items-center gap-1 border px-2 py-1 text-[9px] font-bold uppercase ' . $statusClass($status) . '">'
            . Icons::svg('CheckCircle2', 'h-3.5 w-3.5') . ' ' . e($statusLabel($status)) . '</span></div>';
        if ($status === 'PENDING_APPROVAL') {
            $card .= '<p class="mt-3 text-[11px] leading-relaxed text-gray-600">This destination is being processed and cannot be selected for a transfer yet.</p>';
        } elseif ($status === 'REJECTED') {
            $card .= '<p class="mt-3 text-[11px] leading-relaxed text-gray-600">This destination is unavailable and cannot be used. Contact support if you think this is an error.</p>';
        } elseif ($status === 'VERIFIED') {
            $card .= '<p class="mt-3 text-[11px] leading-relaxed text-gray-600">Verification is complete. This destination is ready to use for transfers.</p>';
        } elseif ($status === 'CHALLENGE_ACTIVE') {
            $expires = !empty($x['microdeposit_expires_at']) ? ' Expires ' . e(substr((string) $x['microdeposit_expires_at'], 0, 16)) . '.' : '';
            $card .= '<div class="mt-3 space-y-3 border border-blue-200 bg-blue-50 p-3">'
                . '<p class="text-[10.5px] leading-relaxed text-blue-950">Enter the two small deposit amounts associated with this account.' . $expires . '</p>'
                . '<form method="post" action="' . e(url('/linked-accounts/' . (int) $x['id'] . '/verify')) . '" class="grid gap-3 sm:grid-cols-[1fr_1fr_auto] sm:items-end" data-verify-form>'
                . '<input type="hidden" name="_csrf" value="' . e($csrf) . '">'
                . Ui::input('amount1', 'First amount', ['inputmode' => 'decimal', 'placeholder' => '0.07', 'autocomplete' => 'off', 'required' => true])
                . Ui::input('amount2', 'Second amount', ['inputmode' => 'decimal', 'placeholder' => '0.32', 'autocomplete' => 'off', 'required' => true])
                . Ui::button('Verify', 'navy', 'md')
                . '</form>'
                . '<p class="text-[10px] text-blue-900">Use amounts from $0.01 to $0.99. Five attempts are allowed.</p></div>';
        }
        $destinations .= $card . '</article>';
    }
    $destinations .= '</div>';
}

// Original empty state (src/components/LinkedAccountsClient.tsx): py-8 with the Building2 icon.
$banksPanel = '<div class="px-5 py-8 text-center">' . Icons::svg('Building2', 'mx-auto h-6 w-6 text-gray-400')
    . '<p class="mt-2 text-[12px] font-semibold text-gray-700">No external accounts linked</p>'
    . '<p class="mt-1 text-[11px] text-gray-500">Connected accounts will appear here.</p></div>';

echo Ui::pageHeader('Linked Accounts', 'Add and verify an external account to use as a transfer destination.',
    '<a href="' . e(url('/transfer?tab=deposit')) . '" class="inline-flex h-9 items-center border border-gray-400 bg-white px-3 text-[11.5px] font-bold text-bank-navy hover:bg-gray-50">Back to transfers</a>')
    . '<div class="space-y-5">'
    . $noticeHtml
    . Ui::panel('Add an external account', $addPanel, '', 'p-5')
    . Ui::panel('Saved transfer destinations', $destinations, '', 'p-0')
    . Ui::panel('Connected bank accounts', $banksPanel, '', 'p-0')
    . '</div>';
