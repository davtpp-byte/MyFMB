<?php
/**
 * Original: src/app/(app)/transactions/page.tsx (Account Activity). Filters are a GET form, as in the original;
 * the rows come from the shared ledger (Ledger::list = TransactionList).
 *
 * @var array $rows @var array $filters @var array $accounts @var array $user
 */
use Fmb\Controllers\DashboardController;
use Fmb\Icons;
use Fmb\Ledger;
use Fmb\Money;
use Fmb\Ui;

$posted = array_values(array_filter($rows, static fn (array $t): bool => $t['status'] === 'COMPLETED'));
$totalIn = 0;
$totalOut = 0;
foreach ($posted as $t) {
    $amount = (int) $t['amount'];
    if ($amount > 0) {
        $totalIn += $amount;
    } elseif ($amount < 0) {
        $totalOut += -$amount;
    }
}
$count = count($rows);
$subtitle = $count . ' transaction' . ($count === 1 ? '' : 's') . ' · ' . Money::format($totalIn, true)
    . ' posted credits · -' . Money::format($totalOut) . ' posted debits';

$categoryOptions = [['ALL', 'All categories']];
foreach (DashboardController::CATEGORY_LIST as $value => $label) {
    $categoryOptions[] = [$value, $label];
}
$accountOptions = [['ALL', 'All accounts']];
foreach ($accounts as $a) {
    $accountOptions[] = [(string) $a['id'], (string) $a['name']];
}

$filterForm = '<form method="GET" action="' . e(url('/transactions')) . '" class="grid items-end gap-3 sm:grid-cols-2 lg:grid-cols-5">'
    . Ui::input('q', 'Search', ['value' => $filters['q'], 'placeholder' => 'Description or name', 'icon' => Icons::svg('Search', 'h-3.5 w-3.5')])
    . Ui::select('category', 'Category', $categoryOptions, $filters['category'])
    . Ui::select('type', 'Type', [['ALL', 'All types'], ['CREDIT', 'Credits (money in)'], ['DEBIT', 'Debits (money out)']], $filters['type'])
    . Ui::select('account', 'Account', $accountOptions, $filters['account'])
    . '<div>' . Ui::button('Search', 'navy', 'md', 'w-full') . '</div>'
    . '</form>';

echo Ui::pageHeader('Account Activity', $subtitle);
echo Ui::panel(null, $filterForm, '', 'p-4', 'mb-5');
echo Ui::panel(null, Ledger::list($rows, false, 'No matching transactions', 'Try adjusting your search criteria.'), '', 'p-0');
