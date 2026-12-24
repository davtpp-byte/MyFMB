<?php
/**
 * Original: src/app/(app)/accounts/[id]/page.tsx (Account Details). Header with actions, the details box with the
 * account icon and balance, the 30-day summary, and the account activity list (TransactionList, dense).
 *
 * @var array $account @var array $transactions @var int $monthIn @var int $monthOut @var array $user
 */
use Fmb\Icons;
use Fmb\Ledger;
use Fmb\Money;
use Fmb\Overview;
use Fmb\Ui;

$type = (string) $account['type'];
$number = preg_replace('/\s/', '', (string) $account['account_number']);
$long = (string) preg_replace('/(\d{4})(?=\d)/', '$1 ', $number);
$last4 = substr($number, -4);
$isCredit = $type === 'CREDIT';
$balance = $isCredit ? abs((int) $account['balance']) : (int) ($account['available'] ?? $account['balance']);
$apy = Overview::apyText(isset($account['apy_bps']) ? (int) $account['apy_bps'] : null);
$hasCards = count($account['cards']) > 0;

$badgeTone = $account['status'] === 'ACTIVE' ? 'bg-emerald-100 text-emerald-800' : 'bg-amber-100 text-amber-800';
$actions = '<span class="inline-flex items-center gap-1 rounded px-2 py-0.5 text-[10px] font-bold uppercase tracking-wide ' . $badgeTone . '">' . e($account['status']) . '</span>'
    . '<a href="' . e(url('/transfer?tab=transfer&from=' . (int) $account['id'])) . '" class="inline-flex h-9 items-center rounded border border-gray-400 bg-white px-4 text-[12px] font-bold text-bank-navy hover:bg-gray-50">Transfer funds</a>'
    . ($hasCards ? '<a href="' . e(url('/cards')) . '" class="inline-flex h-9 items-center rounded bg-bank-red px-4 text-[12px] font-bold text-white hover:bg-bank-redDark">' . Icons::svg('CreditCard', 'mr-1.5 h-3.5 w-3.5') . ' Card settings</a>' : '');
?>
<a href="<?= e(url('/dashboard')) ?>" class="mb-4 inline-flex items-center gap-1.5 text-[12px] font-semibold text-bank-link underline underline-offset-2 hover:text-bank-blueDark"><?= Icons::svg('ArrowLeft', 'h-3.5 w-3.5') ?> Back to Account Summary</a>

<?= Ui::pageHeader(
    (string) $account['name'],
    'Account number ending in ' . $last4 . ' · Routing ' . $account['routing_number'],
    $actions
) ?>

<div class="border border-gray-300 bg-white shadow-panel">
  <div class="border-b border-gray-200 bg-bank-navy px-6 py-5 text-white">
    <div class="flex items-center gap-3">
      <span class="flex h-10 w-10 items-center justify-center rounded border border-white/25 bg-white/10"><?= Icons::svg(Overview::accountIconName($type), 'h-5 w-5') ?></span>
      <div>
        <p class="text-[11px] uppercase tracking-wide text-white/70"><?= $isCredit ? 'Current balance' : 'Available balance' ?></p>
        <p class="text-[26px] font-bold leading-tight"><?= e(Money::format($balance)) ?></p>
      </div>
    </div>
  </div>
  <dl class="grid grid-cols-2 gap-x-8 gap-y-4 px-6 py-5 sm:grid-cols-4">
    <div>
      <dt class="text-[10.5px] font-bold uppercase tracking-wide text-gray-500">Account number</dt>
      <dd class="mt-1 text-[13px] font-semibold tabular-nums text-gray-900"><?= e($long) ?></dd>
    </div>
    <div>
      <dt class="text-[10.5px] font-bold uppercase tracking-wide text-gray-500">Routing number</dt>
      <dd class="mt-1 text-[13px] font-semibold tabular-nums text-gray-900"><?= e($account['routing_number']) ?></dd>
    </div>
    <div>
      <dt class="text-[10.5px] font-bold uppercase tracking-wide text-gray-500">Account type</dt>
      <dd class="mt-1 text-[13px] font-semibold text-gray-900"><?= e(Overview::accountTypeLabel($type)) ?></dd>
    </div>
    <?php if ($apy !== null): ?>
      <div>
        <dt class="text-[10.5px] font-bold uppercase tracking-wide text-gray-500">Interest rate</dt>
        <dd class="mt-1 text-[13px] font-semibold text-bank-red"><?= e($apy) ?>% APY</dd>
      </div>
    <?php else: ?>
      <div>
        <dt class="text-[10.5px] font-bold uppercase tracking-wide text-gray-500">Status</dt>
        <dd class="mt-1 text-[13px] font-semibold text-gray-900"><?= e($account['status']) ?></dd>
      </div>
    <?php endif; ?>
  </dl>
</div>

<div class="mt-5 grid gap-5 sm:grid-cols-3">
  <div class="border border-gray-300 bg-white p-4 shadow-panel">
    <p class="text-[10.5px] font-bold uppercase tracking-wide text-gray-500">Deposits (30 days)</p>
    <p class="mt-1 text-[18px] font-bold tabular-nums text-emerald-700"><?= e(Money::format($monthIn, true)) ?></p>
  </div>
  <div class="border border-gray-300 bg-white p-4 shadow-panel">
    <p class="text-[10.5px] font-bold uppercase tracking-wide text-gray-500">Withdrawals (30 days)</p>
    <p class="mt-1 text-[18px] font-bold tabular-nums text-gray-900">-<?= e(Money::format($monthOut)) ?></p>
  </div>
  <div class="border border-gray-300 bg-white p-4 shadow-panel">
    <p class="text-[10.5px] font-bold uppercase tracking-wide text-gray-500">Total transactions</p>
    <p class="mt-1 text-[18px] font-bold tabular-nums text-bank-navy"><?= count($transactions) ?></p>
  </div>
</div>

<?= Ui::panel(
    'Account activity',
    Ledger::list($transactions, true, 'No activity yet', 'Deposits and transfers will appear here.'),
    '<a href="' . e(url('/transactions?account=' . (int) $account['id'])) . '" class="text-[11.5px] font-semibold text-bank-link underline underline-offset-2">Search &amp; filter &gt;</a>',
    'px-2 pb-2'
) ?>
