<?php
/**
 * Original: src/app/(app)/dashboard/page.tsx (Account Summary). Mobile and desktop layouts are both
 * rendered and switched with md: breakpoints, as in the original.
 *
 * @var array $user @var array $overview (Overview::build) @var array $accounts (accountsFor) @var ?string $toast (?toast= kind)
 */
use Fmb\Charts;
use Fmb\Icons;
use Fmb\Ledger;
use Fmb\Money;
use Fmb\Overview;
use Fmb\Ui;

$d = $overview;
$deposit = $d['accounts'];
$gradient = 'background: linear-gradient(90deg, #D8232A 0 60%, #002855 60% 100%)';
$lastFour = static fn (string $n): string => substr($n, -4);
$mask = static fn (string $n): string => strlen($n) <= 4 ? $n : '•••• ' . substr($n, -4);
$plural = count($deposit) === 1 ? '' : 's';
$cardList = $d['cards'];
$hasNoApy = static fn (?int $bps): bool => Overview::apyText($bps) === null;
$donut = array_map(static fn (array $c): array => [
    'category' => $c['category'], 'label' => $c['label'], 'total' => $c['total'], 'color' => $c['color'],
], $d['spendingByCategory']);
$savingsRate = $d['savingsRate'];
$savings = $d['savingsAccount'];
$savingsApy = $savings !== null ? Overview::apyText(isset($savings['apy_bps']) ? (int) $savings['apy_bps'] : null) : null;
$pending = (int) $d['pendingApplications'];
$incomeDelta = (int) $d['incomeDelta'];
$spendingDelta = (int) $d['spendingDelta'];
$recentAll = $d['recentTransactions'];
?>
<div>
  <?php
  // Original: Toast (src/components/transactions.tsx) with the kinds the transfer and deposit redirects use.
  $toastMessages = [
      'deposit' => 'Your deposit request is pending. Your balance will update when it is complete.',
      'mobile-deposit' => 'Your mobile deposit request is pending. No check image was retained.',
      'withdraw' => 'Your external transfer request is pending.',
      'transfer' => 'Your internal transfer request is pending. Balances will update when it is complete.',
      'send' => 'Your Quick Pay request is pending.',
  ];
  $toastKind = (string) ($toast ?? '');
  if (isset($toastMessages[$toastKind])): ?>
    <div data-toast-banner class="mb-5 flex items-start gap-2.5 border border-amber-300 bg-amber-50 px-4 py-3 text-[12.5px] text-amber-950">
      <?= Icons::svg('Clock3', 'mt-0.5 h-4 w-4 shrink-0 text-amber-800') ?>
      <p><strong class="font-bold">Request submitted. </strong><?= e($toastMessages[$toastKind]) ?></p>
    </div>
  <?php endif; ?>
  <?php if ($pending > 0): ?>
    <p class="mb-4 border-l-4 border-amber-500 bg-amber-50 px-3 py-2 text-[12px] leading-relaxed text-amber-950">
      <?= $pending === 1 ? '1 product application is' : e($pending) . ' product applications are' ?> awaiting review.
      <a href="<?= e(url('/products')) ?>" class="font-semibold text-bank-link underline underline-offset-2">View applications &gt;</a>
    </p>
  <?php endif; ?>

  <?php if (empty($user['username'])): ?>
    <p data-testid="username-prompt" class="mb-4 border-l-4 border-bank-blue bg-blue-50/60 px-3 py-2 text-[12px] leading-relaxed text-gray-700">
      Choose a Username / User ID to sign in with. Your email keeps working in the meantime.
      <a href="<?= e(url('/settings')) ?>" class="font-semibold text-bank-link underline underline-offset-2">Choose one in Settings &gt;</a>
    </p>
  <?php endif; ?>

  <!-- Page title -->
  <div class="mb-4 flex items-end justify-between md:mb-5">
    <div>
      <p class="mb-0.5 text-[11px] font-medium text-gray-500 md:hidden">Welcome, <?= e($user['first_name']) ?></p>
      <h1 class="text-[23px] font-bold text-bank-navy"><span class="md:hidden">Accounts</span><span class="hidden md:inline">Account Summary</span></h1>
    </div>
    <p class="hidden text-[11px] text-gray-500 md:block">As of <?= e($d['monthLabel']) ?></p>
  </div>

  <!-- Mobile account view: grouped balances and plain, bank-style activity rows. -->
  <div class="mb-5 space-y-4 md:hidden">
    <form action="<?= e(url('/transactions')) ?>" method="get" class="flex h-12 items-center gap-2 rounded-[24px] border border-gray-200 bg-white px-4 shadow-sm">
      <?= Icons::svg('Search', 'h-5 w-5 shrink-0 text-gray-500') ?>
      <input name="q" aria-label="Search activity" placeholder="How can we help?" class="min-w-0 flex-1 border-0 bg-transparent p-0 text-[14px] text-gray-900 outline-none placeholder:text-gray-500 focus:ring-0">
      <button type="submit" class="text-[11px] font-semibold text-bank-link">Search</button>
    </form>

    <div class="flex items-center justify-between px-1 text-[11px] text-gray-600">
      <span>Total across <?= count($deposit) ?> account<?= $plural ?></span>
      <strong class="text-[13px] tabular-nums text-gray-900"><?= e(Money::format($d['totalBalance'])) ?></strong>
    </div>

    <section class="overflow-hidden rounded-[14px] border border-gray-200 bg-white shadow-panel">
      <div class="h-[5px]" style="<?= $gradient ?>"></div>
      <div class="flex items-center justify-between px-4 py-3.5">
        <h2 class="text-[18px] font-bold text-gray-900">Banking</h2>
        <a href="<?= e(url('/products')) ?>" class="text-[11px] font-semibold text-bank-link">Open account</a>
      </div>
      <div class="border-t border-gray-200">
        <?php foreach ($deposit as $a): ?>
          <a href="<?= e(url('/accounts/' . (int) $a['id'])) ?>" class="flex items-center gap-2 border-b border-gray-200 px-4 py-3.5 last:border-0 hover:bg-gray-50">
            <span class="min-w-0 flex-1">
              <span class="mb-1 block text-[10px] font-medium uppercase tracking-wide text-gray-500">FMB</span>
              <span class="block text-[14px] font-medium leading-tight text-gray-900"><?= e($a['name']) ?> · <?= e($lastFour((string) $a['account_number'])) ?></span>
              <span class="mt-1 block text-[10.5px] text-gray-500"><?= Overview::apyText(isset($a['apy_bps']) ? (int) $a['apy_bps'] : null) !== null ? e(Overview::apyText((int) $a['apy_bps'])) . '% APY · ' : '' ?><?= e(Overview::accountTypeLabel((string) $a['type'])) ?> · Available balance</span>
            </span>
            <span class="shrink-0 text-right text-[15px] font-medium tabular-nums text-gray-900"><?= e(Money::format((int) ($a['available'] ?? $a['balance']))) ?></span>
            <?= Icons::svg('ChevronRight', 'h-5 w-5 shrink-0 text-gray-400') ?>
          </a>
        <?php endforeach; ?>
      </div>
    </section>

    <section class="overflow-hidden rounded-[14px] border border-gray-200 bg-white shadow-panel">
      <div class="h-[5px]" style="<?= $gradient ?>"></div>
      <div class="flex items-center justify-between px-4 py-3.5">
        <h2 class="text-[18px] font-bold text-gray-900">Cards</h2>
        <a href="<?= e(url('/products')) ?>" class="text-[11px] font-semibold text-bank-link">Apply</a>
      </div>
      <?php if ($cardList === []): ?>
        <a href="<?= e(url('/products')) ?>" class="block border-t border-gray-200 px-4 py-4 text-[13px] text-gray-600 hover:bg-gray-50">
          Apply for a debit or credit card. It appears here after approval.
        </a>
      <?php else: ?>
        <div class="border-t border-gray-200">
          <?php foreach ($cardList as $c): $credit = $c['kind'] === 'CREDIT'; ?>
            <a href="<?= e(url($credit ? '/accounts/' . (int) $c['account_id'] : '/cards')) ?>" class="flex items-center gap-2 border-b border-gray-200 px-4 py-3.5 last:border-0 hover:bg-gray-50">
              <span class="min-w-0 flex-1">
                <span class="mb-1 block text-[10px] font-medium uppercase tracking-wide text-gray-500">FMB</span>
                <span class="block text-[14px] font-medium leading-tight text-gray-900"><?= e($credit ? $c['account_name'] . ' · ' . $c['last4'] : $c['brand'] . ' debit card · ' . $c['last4']) ?></span>
                <span class="mt-1 block text-[10.5px] text-gray-500"><?= $c['status'] === 'FROZEN' ? 'Temporarily locked' : ($credit ? 'Current balance' : 'Linked to ' . e($c['account_name'])) ?></span>
              </span>
              <?php if ($credit): ?>
                <span class="shrink-0 text-right text-[15px] font-medium tabular-nums text-gray-900"><?= e(Money::format(abs((int) $c['account_balance']))) ?></span>
              <?php endif; ?>
              <?= Icons::svg('ChevronRight', 'h-5 w-5 shrink-0 text-gray-400') ?>
            </a>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </section>

    <?= Ui::panel('Recent activity', Ledger::list(array_slice($recentAll, 0, 6), true), Ui::seeAll('/transactions'), 'p-0') ?>

    <?php
    $monthBox = static fn (string $label, string $value, string $valueClass, string $sub): string =>
        '<div class="border border-gray-200 bg-white p-3"><p class="text-[10px] font-semibold uppercase tracking-wide text-gray-500">' . e($label)
        . '</p><p class="mt-1 text-[15px] font-bold tabular-nums ' . $valueClass . '">' . e($value) . '</p><p class="mt-1 text-[10px] text-gray-500">' . e($sub) . '</p></div>';
    $mobileMonth = '<div class="grid grid-cols-2 gap-3">'
        . $monthBox('Money in', Money::format($d['monthIncome'], true), 'text-emerald-700', abs($incomeDelta) . '% vs last month')
        . $monthBox('Money out', Money::format($d['monthSpending']), 'text-gray-900', abs($spendingDelta) . '% vs last month')
        . '<div class="col-span-2 border border-gray-200 bg-white p-3"><div class="flex items-center justify-between">'
        . '<span class="text-[10px] font-semibold uppercase tracking-wide text-gray-500">Savings rate</span>'
        . '<span class="text-[15px] font-bold tabular-nums text-bank-navy">' . e($savingsRate !== null ? $savingsRate . '%' : '—') . '</span></div>'
        . '<p class="mt-1 text-[10px] text-gray-500">' . e($savings !== null ? 'High-Yield Savings · ' . $savingsApy . '% APY' : 'Open a savings account') . '</p></div>'
        . '</div>';
    echo Ui::panel('This month', $mobileMonth, '', 'p-3');
    echo Ui::panel('Balance history · 8 weeks', Charts::area($d['balanceHistory']), '<span class="text-[10px] text-gray-500">All accounts</span>');
    ?>

    <?php
    if ($donut === []) {
        $spendBody = '<p class="py-4 text-center text-[12px] text-gray-500">No spending to report yet.</p>';
    } else {
        $spendBody = '<div class="flex justify-center">' . Charts::donut($donut) . '</div><div class="mt-2 space-y-1.5">';
        foreach (array_slice($donut, 0, 4) as $item) {
            $spendBody .= '<div class="flex items-center justify-between text-[11px]"><span class="flex items-center gap-1.5 text-gray-600">'
                . '<span class="h-2.5 w-2.5 rounded-sm" style="background-color: ' . e($item['color']) . '"></span>' . e($item['label']) . '</span>'
                . '<span class="font-semibold tabular-nums text-gray-800">' . e(Money::format($item['total'])) . '</span></div>';
        }
        $spendBody .= '</div>';
    }
    echo Ui::panel('Spending by category', $spendBody, '<span class="text-[10px] text-gray-500">Last 30 days</span>');

    $quick = [
        ['/transfer?tab=transfer', 'Transfer'],
        ['/transfer?tab=send', 'Send money'],
        ['/receive', 'Receive money'],
        ['/mobile-deposit', 'Deposit a check'],
        ['/bill-pay', 'Pay a bill'],
        ['/services', 'All services'],
        ['/help', 'Help & support'],
    ];
    $quickBody = '<div class="grid grid-cols-2 gap-2">';
    foreach ($quick as [$href, $label]) {
        $quickBody .= '<a href="' . e(url($href)) . '" class="flex min-h-11 items-center justify-center border border-gray-200 bg-white px-2 text-center text-[11px] font-semibold text-bank-link hover:bg-gray-50">' . e($label) . '</a>';
    }
    echo Ui::panel('Quick links', $quickBody . '</div>', '', 'p-3');
    ?>
  </div>

  <!-- Desktop layout -->
  <div class="hidden gap-6 md:grid md:grid-cols-[1fr_290px]">
    <div class="space-y-6">
      <?php
      $rows = '';
      foreach ($deposit as $a) {
          $icon = Icons::svg(Overview::accountIconName((string) $a['type']), 'h-4 w-4');
          $apy = Overview::apyText(isset($a['apy_bps']) ? (int) $a['apy_bps'] : null);
          $rows .= '<tr class="border-b border-gray-100 last:border-0 hover:bg-gray-50">'
              . '<td class="px-5 py-4"><a href="' . e(url('/accounts/' . (int) $a['id'])) . '" class="flex items-center gap-3">'
              . '<span class="flex h-9 w-9 items-center justify-center rounded border border-bank-sand bg-bank-sand text-bank-navy">' . $icon . '</span>'
              . '<span><span class="block font-bold text-bank-link underline underline-offset-2">' . e($a['name']) . '</span>'
              . '<span class="mt-0.5 block text-[11px] text-gray-500">' . e($mask((string) $a['account_number']))
              . ' · ' . e(Overview::accountTypeLabel((string) $a['type'])) . ($apy !== null ? ' · ' . e($apy) . '% APY' : '') . '</span></span></a></td>'
              . '<td class="hidden px-3 py-4 sm:table-cell"><div class="flex flex-col gap-0.5 text-[11px]">'
              . '<a href="' . e(url('/accounts/' . (int) $a['id'])) . '" class="font-semibold text-bank-link underline underline-offset-2">Account details</a>'
              . '<a href="' . e(url('/transactions?account=' . (int) $a['id'])) . '" class="font-semibold text-bank-link underline underline-offset-2">Recent activity</a>'
              . '</div></td>'
              . '<td class="px-5 py-4 text-right"><span class="block text-[15px] font-bold tabular-nums text-gray-900">' . e(Money::format((int) ($a['available'] ?? $a['balance']))) . '</span>'
              . '<span class="mt-0.5 block text-[10.5px] text-gray-500">Available balance</span></td></tr>';
      }
      $accountsTable = '<table class="w-full text-left text-[13px]"><thead><tr class="border-b border-gray-200 bg-gray-50 text-[10.5px] uppercase tracking-wide text-gray-500">'
          . '<th class="px-5 py-2.5 font-semibold">Account</th><th class="hidden px-3 py-2.5 font-semibold sm:table-cell">Details</th>'
          . '<th class="px-5 py-2.5 text-right font-semibold">Balance</th></tr></thead><tbody>' . $rows . '</tbody></table>'
          . '<div class="border-t border-gray-200 bg-gray-50 px-5 py-2.5 text-right text-[12px]"><span class="text-gray-600">Total: </span>'
          . '<span class="text-[14px] font-bold tabular-nums text-bank-navy">' . e(Money::format($d['totalBalance'])) . '</span></div>';
      echo Ui::panel('Banking accounts', $accountsTable, '<a href="' . e(url('/products')) . '" class="text-[11.5px] font-semibold text-bank-link underline underline-offset-2">Open a new account</a>', 'p-0');

      if ($cardList === []) {
          $cardsBody = '<p class="px-5 py-6 text-[12px] text-gray-500">No cards yet. Apply for a debit or credit card — it shows here after approval.</p>';
      } else {
          $cardsBody = '<div class="divide-y divide-gray-100">';
          foreach ($cardList as $c) {
              $credit = $c['kind'] === 'CREDIT';
              $cardsBody .= '<a href="' . e(url($credit ? '/accounts/' . (int) $c['account_id'] : '/cards')) . '" class="flex items-center justify-between gap-3 px-5 py-4 hover:bg-gray-50">'
                  . '<span class="flex items-center gap-3"><span class="flex h-9 w-9 items-center justify-center rounded border border-bank-sand bg-bank-sand text-bank-navy">'
                  . Icons::svg('CreditCard', 'h-4 w-4') . '</span><span>'
                  . '<span class="block font-bold text-bank-link underline underline-offset-2">' . e($credit ? $c['account_name'] : $c['brand'] . ' debit card') . '</span>'
                  . '<span class="mt-0.5 block text-[11px] text-gray-500">' . e($credit ? $c['brand'] . ' credit · ' . $c['last4'] : 'Linked to ' . $c['account_name'] . ' · ' . $c['last4'])
                  . ($c['status'] === 'FROZEN' ? ' · Locked' : '') . '</span></span></span>';
              $cardsBody .= $credit
                  ? '<span class="text-right"><span class="block text-[15px] font-bold tabular-nums text-gray-900">' . e(Money::format(abs((int) $c['account_balance']))) . '</span><span class="mt-0.5 block text-[10.5px] text-gray-500">Current balance</span></span>'
                  : '<span class="text-[11px] font-semibold text-bank-link">Manage</span>';
              $cardsBody .= '</a>';
          }
          $cardsBody .= '</div>';
      }
      echo Ui::panel('Cards', $cardsBody, '<a href="' . e(url('/products')) . '" class="text-[11.5px] font-semibold text-bank-link underline underline-offset-2">Apply for a card</a>', 'p-0');
      ?>

      <!-- Snapshot row -->
      <div class="grid gap-5 sm:grid-cols-3">
        <div class="border border-gray-300 bg-white p-4 shadow-panel">
          <p class="text-[10.5px] font-bold uppercase tracking-wide text-gray-500">Money in this month</p>
          <p class="mt-1 text-[19px] font-bold tabular-nums text-emerald-700"><?= e(Money::format($d['monthIncome'], true)) ?></p>
          <p class="mt-1 flex items-center gap-1 text-[11px] font-semibold <?= $incomeDelta >= 0 ? 'text-emerald-700' : 'text-bank-red' ?>">
            <?= Icons::svg($incomeDelta >= 0 ? 'TrendingUp' : 'TrendingDown', 'h-3 w-3') ?>
            <?= e(abs($incomeDelta)) ?>% vs last month
          </p>
        </div>
        <div class="border border-gray-300 bg-white p-4 shadow-panel">
          <p class="text-[10.5px] font-bold uppercase tracking-wide text-gray-500">Money out this month</p>
          <p class="mt-1 text-[19px] font-bold tabular-nums text-gray-900"><?= e(Money::format($d['monthSpending'])) ?></p>
          <p class="mt-1 flex items-center gap-1 text-[11px] font-semibold <?= $spendingDelta <= 0 ? 'text-emerald-700' : 'text-bank-red' ?>">
            <?= Icons::svg($spendingDelta <= 0 ? 'TrendingDown' : 'TrendingUp', 'h-3 w-3') ?>
            <?= e(abs($spendingDelta)) ?>% vs last month
          </p>
        </div>
        <div class="border border-gray-300 bg-white p-4 shadow-panel">
          <p class="text-[10.5px] font-bold uppercase tracking-wide text-gray-500">Savings rate</p>
          <p class="mt-1 text-[19px] font-bold tabular-nums text-bank-navy"><?= e($savingsRate !== null ? $savingsRate . '%' : '—') ?></p>
          <p class="mt-1 text-[11px] text-gray-500"><?= e($savings !== null ? 'High-Yield Savings at ' . $savingsApy . '% APY' : 'Open a savings account') ?></p>
        </div>
      </div>

      <?= Ui::panel('Balance history — last 8 weeks', Charts::area($d['balanceHistory']), '<span class="text-[11px] text-gray-500">All accounts</span>') ?>

      <?= Ui::panel('Recent account activity', Ledger::list($recentAll, true), Ui::seeAll('/transactions', 'View all activity'), 'px-2 pb-2') ?>
    </div>

    <!-- Right sidebar -->
    <aside class="space-y-5">
      <?php
      $wants = [
          ['/transfer?tab=deposit', 'ArrowRight', 'Add funds from bank'],
          ['/mobile-deposit', 'Camera', 'Deposit a check'],
          ['/transfer?tab=transfer', 'Send', 'Transfer between accounts'],
          ['/transfer?tab=send', 'Send', 'Send money'],
          ['/receive', 'HandCoins', 'Request money'],
          ['/bill-pay', 'ReceiptText', 'Pay a bill'],
          ['/services', 'Info', 'All services'],
          ['/products', 'Landmark', 'Open an account or apply for a card'],
          ['/cards', 'CreditCard', 'Manage my card'],
          ['/statements', 'Info', 'View statements'],
      ];
      $wantsBody = '<ul class="divide-y divide-gray-100">';
      foreach ($wants as [$href, $icon, $label]) {
          $wantsBody .= '<li><a href="' . e(url($href)) . '" class="flex items-center gap-2.5 px-4 py-2.5 text-[12px] font-semibold text-bank-link hover:bg-gray-50 hover:underline">'
              . Icons::svg($icon, 'h-3.5 w-3.5 text-bank-navy') . e($label) . '</a></li>';
      }
      echo Ui::panel("I'd like to…", $wantsBody . '</ul>', '', 'p-0');

      if ($donut === []) {
          $spendBody = '<p class="py-4 text-center text-[12px] text-gray-500">No spending to report yet.</p>';
      } else {
          $spendBody = '<div class="flex justify-center">' . Charts::donut($donut) . '</div><div class="mt-3 space-y-1.5">';
          foreach (array_slice($donut, 0, 5) as $item) {
              $spendBody .= '<div class="flex items-center justify-between text-[11px]"><span class="flex items-center gap-1.5 text-gray-600">'
                  . '<span class="h-2.5 w-2.5 shrink-0 rounded-sm" style="background-color: ' . e($item['color']) . '"></span>' . e($item['label']) . '</span>'
                  . '<span class="font-semibold tabular-nums text-gray-800">' . e(Money::format($item['total'])) . '</span></div>';
          }
          $spendBody .= '</div>';
      }
      echo Ui::panel('Spending by category', $spendBody, '<span class="text-[10.5px] text-gray-500">Last 30 days</span>');
      ?>

      <div class="border border-gray-300 bg-bank-sand p-4 text-[11px] leading-relaxed text-gray-700">
        <strong class="block text-bank-navy">Need help?</strong>
        Browse answers about sign-in, transfers and deposits. No live support desk is available.
        <a href="<?= e(url('/help')) ?>" class="mt-2 inline-block font-semibold text-bank-link underline underline-offset-2">Help &amp; support &gt;</a>
      </div>
    </aside>
  </div>
</div>
