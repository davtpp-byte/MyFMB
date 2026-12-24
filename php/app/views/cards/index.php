<?php
/**
 * Original: src/app/(app)/cards/page.tsx (Card Services) with CardVisual and CardControls from
 * src/components/CardsClient.tsx. The number reveal is a small script in shell.js; lock and limit are the same
 * server actions as the original, posted as forms.
 *
 * @var array $cards @var array $purchases @var ?array $notice @var ?string $noticeCard @var string $csrf @var array $user
 */
use Fmb\Icons;
use Fmb\Ledger;
use Fmb\Money;
use Fmb\Ui;

$badge = static fn (string $tone, string $label): string => '<span class="inline-flex items-center gap-1 rounded px-2 py-0.5 text-[10px] font-bold uppercase tracking-wide '
    . ['red' => 'bg-red-100 text-bank-red', 'green' => 'bg-emerald-100 text-emerald-800'][$tone] . '">' . e($label) . '</span>';
$holder = trim(($user['first_name'] ?? '') . ' ' . ($user['last_name'] ?? ''));
$money = static fn (int $cents): string => Money::format($cents);
$dollars = static fn (int $cents): string => number_format($cents / 100, 2, '.', '');

$actions = '<a href="' . e(url('/products')) . '" class="inline-flex h-9 items-center rounded bg-bank-red px-4 text-[12px] font-bold text-white hover:bg-bank-redDark">Apply for a card</a>';
echo Ui::pageHeader(
    'Card Services',
    'Manage FMB debit and credit cards. New cards appear here after approval.',
    $actions
);

if ($cards === []) {
    echo Ui::panel(null, '<div class="py-10 text-center">'
        . '<div class="mx-auto flex h-12 w-12 items-center justify-center rounded border border-gray-300 bg-gray-50 text-gray-400">' . Icons::svg('CreditCard', 'h-5 w-5') . '</div>'
        . '<h2 class="mt-3 text-[15px] font-bold text-bank-navy">No card issued</h2>'
        . '<p class="mx-auto mt-1.5 max-w-sm text-[12px] text-gray-500">Apply for a Visa debit card on a checking account, or a credit card with its own balance. It shows below your accounts after an administrator approves it.</p>'
        . '<a href="' . e(url('/products')) . '" class="mt-4 inline-flex h-9 items-center rounded bg-bank-navy px-4 text-[12px] font-bold text-white hover:bg-bank-navyDark">Browse cards</a>'
        . '</div>');
} else {
    echo '<div class="space-y-8">';
    foreach ($cards as $card) {
        $id = (int) $card['id'];
        $frozen = $card['status'] === 'FROZEN';
        $credit = $card['kind'] === 'CREDIT';
        $last4 = (string) $card['last4'];
        $cardBg = $frozen ? 'bg-gray-600' : 'bg-bank-navy';
        $lock = $frozen
            ? 'border border-emerald-700 bg-white text-emerald-800 hover:bg-emerald-50'
            : 'border border-bank-red bg-bank-red text-white hover:bg-bank-redDark';

        $visual = '<div class="relative aspect-[1.6/1] w-full max-w-[420px] overflow-hidden border border-gray-700 p-7 text-white shadow-dropdown ' . $cardBg . '" data-card-visual data-full-number="4532 9101 4473 ' . e($last4) . '">'
            . '<div class="absolute inset-0 opacity-[0.12]" style="background-image:repeating-linear-gradient(135deg, transparent 0 14px, rgba(255,255,255,0.35) 14px 15px)"></div>'
            . '<div class="relative flex h-full flex-col justify-between">'
            . '<div class="flex items-start justify-between"><div>'
            . '<p class="text-[12px] font-bold uppercase tracking-[0.22em]">FMB</p>'
            . '<p class="mt-0.5 text-[10px] uppercase tracking-[0.18em] text-white/70">' . e($card['brand']) . ' ' . ($credit ? 'Credit' : 'Debit') . '</p>'
            . ($frozen ? '<span class="mt-2 inline-flex items-center gap-1 border border-white/40 px-2 py-0.5 text-[9.5px] font-bold uppercase tracking-wider">' . Icons::svg('LockKeyhole', 'h-3 w-3') . ' Frozen</span>' : '')
            . '</div>'
            . '<button type="button" data-card-reveal class="flex h-8 w-8 items-center justify-center rounded border border-white/30 transition-colors hover:bg-white/10" title="Show number" aria-label="Show number">'
            . '<span data-icon-eye>' . Icons::svg('Eye', 'h-3.5 w-3.5') . '</span><span data-icon-eye-off hidden>' . Icons::svg('EyeOff', 'h-3.5 w-3.5') . '</span></button>'
            . '</div>'
            . '<div><div class="flex items-center gap-3">'
            . '<div class="h-7 w-10 rounded-sm border border-yellow-200/60 bg-gradient-to-br from-yellow-100 to-yellow-300"></div>'
            . '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" class="opacity-80"><path d="M6 8c3.5-3.5 8.5-3.5 12 0M8.5 11c2-2 5-2 7 0M11 14c.7-.7 1.8-.7 2.5 0" stroke="white" stroke-width="1.8" stroke-linecap="round"></path></svg>'
            . '</div>'
            . '<p class="mt-4 font-mono text-[17px] tracking-[0.14em]" data-card-number data-masked="•••• •••• •••• ' . e($last4) . '">•••• •••• •••• ' . e($last4) . '</p>'
            . '<div class="mt-3 flex items-end justify-between">'
            . '<div><p class="text-[8.5px] uppercase tracking-[0.18em] text-white/60">Card holder</p><p class="text-[12px] font-semibold uppercase tracking-wide">' . e($holder) . '</p></div>'
            . '<div class="text-right"><p class="text-[8.5px] uppercase tracking-[0.18em] text-white/60">Expires</p><p class="text-[12px] font-semibold">09/29</p></div>'
            . '<div class="text-right"><p class="text-[8.5px] uppercase tracking-[0.18em] text-white/60">CVV</p><p class="text-[12px] font-semibold">•••</p></div>'
            . '</div></div></div></div>';

        $toggle = '<form method="post" action="' . e(url('/cards/' . $id . '/toggle')) . '" class="border border-gray-300 bg-white p-5 shadow-panel">'
            . '<input type="hidden" name="_csrf" value="' . e($csrf) . '">'
            . '<div class="flex items-center justify-between gap-4"><div>'
            . '<h3 class="text-[13px] font-bold text-bank-navy">Lock or unlock your card</h3>'
            . '<p class="mt-1 text-[11.5px] text-gray-600">' . e($frozen
                ? 'Your card is currently locked. New purchases are being declined.'
                : 'Lock your card instantly to block new purchases. Unlock anytime.') . '</p></div>'
            . '<button type="submit" class="inline-flex h-9 shrink-0 items-center gap-2 whitespace-nowrap rounded px-4 text-[12px] font-bold ' . $lock . '">'
            . Icons::svg($frozen ? 'Unlock' : 'Lock', 'h-3.5 w-3.5') . e($frozen ? 'Unlock card' : 'Lock card') . '</button>'
            . '</div></form>';

        $noticeHtml = '';
        if ($notice !== null && (string) $noticeCard === (string) $id) {
            // role on the existing wrapper (the original Alert has none); the markup and classes are unchanged.
            $noticeHtml = '<div role="' . ($notice['error'] ? 'alert' : 'status') . '" class="mt-3">' . Ui::alert($notice['error'] ? 'error' : 'success', null, e($notice['text'])) . '</div>';
        }
        $limit = '<form method="post" action="' . e(url('/cards/' . $id . '/limit')) . '" class="border border-gray-300 bg-white p-5 shadow-panel">'
            . '<input type="hidden" name="_csrf" value="' . e($csrf) . '">'
            . '<h3 class="text-[13px] font-bold text-bank-navy">Daily purchase limit</h3>'
            . '<p class="mt-1 text-[11.5px] text-gray-600">Current limit: <span class="font-semibold text-gray-800">' . e($money((int) $card['daily_limit'])) . '</span></p>'
            . '<div class="mt-3 flex items-end gap-3"><div class="flex-1">'
            . Ui::input('dailyLimit', 'New daily limit', ['value' => $dollars((int) $card['daily_limit']), 'inputmode' => 'decimal'])
            . '</div>' . Ui::button('Update limit', 'navy', 'md', 'h-10') . '</div>'
            . $noticeHtml . '</form>';

        $balance = $credit ? abs((int) $card['account_balance']) : (int) $card['spent_today'];
        $line = $credit ? (int) ($card['credit_limit'] ?? 0) : (int) $card['daily_limit'];

        echo '<div class="grid min-w-0 grid-cols-1 gap-6 lg:grid-cols-[minmax(0,1fr)_minmax(0,1.1fr)]">'
            . '<div class="min-w-0"><div class="mb-3 flex items-center justify-between gap-2">'
            . '<h2 class="text-[15px] font-bold text-bank-navy">' . e($card['account_name']) . '</h2>'
            . $badge($frozen ? 'red' : 'green', $frozen ? 'Locked' : 'Active')
            . '</div>' . $visual
            . '<div class="mt-5"><div class="space-y-5">' . $toggle . $limit . '</div></div>'
            . '</div>'
            . '<div class="min-w-0 space-y-5">'
            . '<div class="grid grid-cols-2 gap-5">'
            . '<div class="border border-gray-300 bg-white p-4 shadow-panel"><p class="text-[10.5px] font-bold uppercase tracking-wide text-gray-500">' . ($credit ? 'Current balance' : 'Spent today') . '</p>'
            . '<p class="mt-1 text-[18px] font-bold tabular-nums text-gray-900">' . e($money($balance)) . '</p></div>'
            . '<div class="border border-gray-300 bg-white p-4 shadow-panel"><p class="text-[10.5px] font-bold uppercase tracking-wide text-gray-500">' . ($credit ? 'Credit line' : 'Daily limit') . '</p>'
            . '<p class="mt-1 text-[18px] font-bold tabular-nums text-gray-900">' . e($money($line)) . '</p></div>'
            . '</div>'
            . '<div class="border-l-4 border-bank-red bg-gray-50 p-4"><h3 class="flex items-center gap-2 text-[12.5px] font-bold text-bank-navy">'
            . Icons::svg('ShieldCheck', 'h-4 w-4 text-bank-red') . ' Zero liability protection</h3>'
            . '<p class="mt-1.5 text-[11.5px] leading-relaxed text-gray-600">You\'re never responsible for unauthorized transactions on your card. Report a lost or stolen card immediately and we\'ll block it and issue a replacement.</p></div>'
            . '<div class="border-l-4 border-bank-blue bg-gray-50 p-4"><h3 class="flex items-center gap-2 text-[12.5px] font-bold text-bank-navy">'
            . Icons::svg('Snowflake', 'h-4 w-4 text-bank-blue') . ' Instant card lock</h3>'
            . '<p class="mt-1.5 text-[11.5px] leading-relaxed text-gray-600">Misplaced your card? Lock it in one click — recurring payments pause and new purchases are declined until you unlock it.</p></div>'
            . '</div></div>';
    }

    echo Ui::panel('Recent card purchases', Ledger::list($purchases, true, 'No card purchases yet', 'Card purchases will appear here.'), '', 'px-2 pb-2');
    echo '</div>';
}
