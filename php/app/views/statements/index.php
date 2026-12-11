<?php
/**
 * Original: src/app/(app)/statements/page.tsx (Statements & Documents). One row per calendar month across all
 * accounts (getStatementsData). Markup and classes follow the original.
 *
 * @var array $statements
 */
use Fmb\Icons;
use Fmb\Money;
use Fmb\Ui;

$empty = '<div class="py-10 text-center"><p class="text-[13px] font-bold text-gray-700">No statements available</p>'
    . '<p class="mt-1 text-[12px] text-gray-500">Statements appear once your accounts have activity.</p></div>';

echo Ui::pageHeader(
    'Statements & Documents',
    'Monthly account statements are generated automatically. Select a statement to view or print.'
);

if ($statements === []) {
    echo Ui::panel(null, $empty);
} else {
$mobile = '<div class="divide-y divide-gray-100 sm:hidden">';
$table = '<table class="hidden w-full text-left text-[13px] sm:table"><thead><tr class="border-b border-gray-200 bg-gray-50 text-[10.5px] uppercase tracking-wide text-gray-500">'
    . '<th class="px-5 py-2.5 font-semibold">Statement period</th>'
    . '<th class="hidden px-3 py-2.5 font-semibold sm:table-cell">Transactions</th>'
    . '<th class="px-3 py-2.5 text-right font-semibold">Total in</th>'
    . '<th class="px-3 py-2.5 text-right font-semibold">Total out</th>'
    . '<th class="px-5 py-2.5 text-right font-semibold">Document</th></tr></thead><tbody>';

foreach ($statements as $s) {
    $href = e(url('/statements/' . $s['key']));
    $label = e($s['label']);
    $count = count($s['transactions']);
    $in = e(Money::format((int) $s['inflow'], true));
    $out = e(Money::format((int) $s['outflow']));

    $mobile .= '<article class="px-4 py-3.5"><div class="flex items-start justify-between gap-3">'
        . '<a href="' . $href . '" class="flex min-w-0 items-center gap-2.5 font-bold text-bank-link underline underline-offset-2">'
        . Icons::svg('FileText', 'h-4 w-4 shrink-0 text-bank-navy') . '<span class="truncate">' . $label . '</span></a>'
        . '<a href="' . $href . '" class="shrink-0 whitespace-nowrap text-[11.5px] font-semibold text-bank-link underline underline-offset-2">View &gt;</a></div>'
        . '<div class="mt-3 grid grid-cols-2 gap-3 text-[11.5px]">'
        . '<div><p class="text-[10px] font-semibold uppercase tracking-wide text-gray-500">Total in</p><p class="mt-1 font-semibold tabular-nums text-emerald-700">' . $in . '</p></div>'
        . '<div><p class="text-[10px] font-semibold uppercase tracking-wide text-gray-500">Total out</p><p class="mt-1 font-semibold tabular-nums text-gray-800">-' . $out . '</p></div>'
        . '<p class="col-span-2 text-[10.5px] text-gray-500">' . $count . ' transactions</p></div></article>';

    $table .= '<tr class="border-b border-gray-100 last:border-0 hover:bg-gray-50">'
        . '<td class="px-5 py-3.5"><a href="' . $href . '" class="flex items-center gap-2.5 font-bold text-bank-link underline underline-offset-2">'
        . Icons::svg('FileText', 'h-4 w-4 text-bank-navy') . $label . '</a></td>'
        . '<td class="hidden px-3 py-3.5 text-gray-600 sm:table-cell">' . $count . '</td>'
        . '<td class="px-3 py-3.5 text-right font-semibold tabular-nums text-emerald-700">' . $in . '</td>'
        . '<td class="px-3 py-3.5 text-right font-semibold tabular-nums text-gray-800">-' . $out . '</td>'
        . '<td class="px-5 py-3.5 text-right"><a href="' . $href . '" class="text-[11.5px] font-semibold text-bank-link underline underline-offset-2">View statement &gt;</a></td>'
        . '</tr>';
}
$mobile .= '</div>';
$table .= '</tbody></table>';

echo Ui::panel(null, $mobile . $table, '', 'p-0');
}
