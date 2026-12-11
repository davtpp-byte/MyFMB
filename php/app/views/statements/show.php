<?php
/**
 * Original: src/app/(app)/statements/[month]/page.tsx. One monthly statement across all accounts: letterhead,
 * accounts with current balances, credits / debits / net change, then every posted transaction in the month.
 *
 * @var array $statement @var array $accounts @var array $user
 */
use Fmb\Icons;
use Fmb\Ledger;
use Fmb\Money;
use Fmb\Payments;

$mask = static fn (string $n): string => strlen($n) <= 4 ? $n : '•••• ' . substr($n, -4);
$dateShort = static fn (string $utc): string => (new DateTimeImmutable($utc, new DateTimeZone('UTC')))->format('M j');
$inflow = (int) $statement['inflow'];
$outflow = (int) $statement['outflow'];
$txs = $statement['transactions'];
$generated = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('M j, Y');
$logo = '<span class="inline-flex items-center gap-2.5"><img src="' . e(url('/assets/fmb-logo.svg')) . '" alt="FMB" width="195" height="30" class="h-[30px] w-auto"></span>';
$name = trim(($user['first_name'] ?? '') . ' ' . ($user['last_name'] ?? ''));
?>
<div class="no-print mb-5 flex flex-col justify-between gap-3 sm:flex-row sm:items-center">
  <a href="<?= e(url('/statements')) ?>" class="inline-flex items-center gap-1.5 text-[12px] font-semibold text-bank-link underline underline-offset-2 hover:text-bank-blueDark"><?= Icons::svg('ArrowLeft', 'h-3.5 w-3.5') ?> Back to Statements &amp; Documents</a>
  <button type="button" data-print class="no-print inline-flex h-9 items-center gap-2 rounded border border-gray-400 bg-white px-4 text-[12px] font-bold text-bank-navy hover:bg-gray-50"><?= Icons::svg('Printer', 'h-3.5 w-3.5') ?> Print / Save PDF</button>
</div>

<div class="print-area mx-auto max-w-3xl border border-gray-300 bg-white shadow-panel">
  <div class="flex flex-col justify-between gap-3 border-b-2 border-bank-navy px-8 pb-5 pt-7 sm:flex-row sm:items-start">
    <div>
      <?= $logo ?>
      <p class="mt-1 text-[11px] uppercase tracking-[0.18em] text-bank-red">Monthly account statement</p>
    </div>
    <div class="text-right text-[12px]">
      <p class="font-bold text-gray-900"><?= e($statement['label']) ?></p>
      <p class="mt-1 text-gray-600"><?= e($name) ?></p>
      <p class="text-gray-600"><?= e($user['email'] ?? '') ?></p>
    </div>
  </div>

  <div class="px-8 py-6">
    <h2 class="text-[11px] font-bold uppercase tracking-[0.14em] text-gray-500">Accounts</h2>
    <table class="mt-2.5 w-full border border-gray-200 text-left text-[12px]">
      <tbody>
        <?php foreach ($accounts as $a): ?>
          <tr class="border-b border-gray-100 last:border-0">
            <td class="px-4 py-2.5">
              <p class="font-bold text-gray-900"><?= e($a['name']) ?></p>
              <p class="text-[10.5px] text-gray-500"><?= e($mask((string) $a['account_number'])) ?> · <?= e($a['type']) ?></p>
            </td>
            <td class="px-4 py-2.5 text-right font-bold tabular-nums text-gray-900"><?= e(Money::format((int) $a['balance'])) ?></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>

    <div class="mt-5 grid grid-cols-3 border border-gray-200">
      <div class="border-r border-gray-200 bg-emerald-50 px-4 py-3">
        <p class="text-[9.5px] font-bold uppercase tracking-wide text-emerald-800">Total credits</p>
        <p class="mt-0.5 text-[13px] font-bold tabular-nums text-emerald-800"><?= e(Money::format($inflow, true)) ?></p>
      </div>
      <div class="border-r border-gray-200 px-4 py-3">
        <p class="text-[9.5px] font-bold uppercase tracking-wide text-gray-500">Total debits</p>
        <p class="mt-0.5 text-[13px] font-bold tabular-nums text-gray-800">-<?= e(Money::format($outflow)) ?></p>
      </div>
      <div class="px-4 py-3">
        <p class="text-[9.5px] font-bold uppercase tracking-wide text-gray-500">Net change</p>
        <p class="mt-0.5 text-[13px] font-bold tabular-nums text-gray-800"><?= e(Money::format($inflow - $outflow, true)) ?></p>
      </div>
    </div>

    <h2 class="mt-6 text-[11px] font-bold uppercase tracking-[0.14em] text-gray-500">Transactions (<?= count($txs) ?>)</h2>
    <table class="mt-2.5 w-full border-collapse text-[11.5px]">
      <thead>
        <tr class="border-y border-gray-300 bg-gray-50 text-left text-[9.5px] uppercase tracking-wide text-gray-500">
          <th class="py-2 pr-3 font-bold">Date</th>
          <th class="py-2 pr-3 font-bold">Description</th>
          <th class="hidden py-2 pr-3 font-bold sm:table-cell">Category</th>
          <th class="py-2 text-right font-bold">Amount</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($txs as $t):
            $amount = (int) $t['amount'];
            $counterparty = Ledger::counterparty($t['counterparty'] ?? null);
            $adminCredit = Payments::isAdminCreditReference($t['reference'] ?? null);
        ?>
          <tr class="border-b border-gray-100">
            <td class="whitespace-nowrap py-2 pr-3 text-gray-600"><?= e($dateShort((string) $t['created_at'])) ?></td>
            <td class="py-2 pr-3">
              <p class="font-semibold text-gray-900"><?= e(Ledger::description($t['description'])) ?></p>
              <?php if (!$adminCredit && $counterparty !== null): ?>
                <p class="text-[10px] text-gray-500"><?= e($counterparty) ?></p>
              <?php endif; ?>
            </td>
            <td class="hidden py-2 pr-3 text-gray-600 sm:table-cell"><?= e($t['category']) ?></td>
            <td class="whitespace-nowrap py-2 text-right font-semibold tabular-nums <?= $amount > 0 ? 'text-emerald-700' : 'text-gray-900' ?>"><?= e(Money::format($amount, true)) ?></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>

    <div class="mt-8 border-t border-gray-200 pt-4">
      <p class="text-[9px] leading-relaxed text-gray-500">
        <strong class="text-gray-600">Important information about this statement:</strong> If
        you have questions about this statement, contact FMB. Generated on <?= e($generated) ?>.
      </p>
    </div>
  </div>
</div>
