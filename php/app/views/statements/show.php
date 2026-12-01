<?php
/** @var array $account @var string $period @var array $rows @var int $opening @var int $credits @var int $debits @var int $closing @var bool $simulated */
use Fmb\Money;
?>
<p class="mb-2 text-sm"><a class="bank-link" href="<?= e(url('/statements')) ?>">← All statements</a></p>
<div role="note" data-simulated-statement class="mb-4 rounded border-2 border-amber-500 bg-amber-100 px-3 py-2 text-sm font-bold text-amber-950">
  SIMULATED STATEMENT — FICTIONAL DATA. This is not a real bank statement.<?php if ($simulated): ?> It includes generated demo activity marked Simulated below.<?php endif; ?>
</div>
<h1 class="text-2xl font-bold text-bank-navy">Statement: <?= e($account['name']) ?></h1>
<p class="mb-5 text-sm text-gray-600">•••• <?= e(substr((string) $account['account_number'], -4)) ?> · period <?= e($period) ?> (UTC)</p>

<dl class="mb-6 grid gap-3 sm:grid-cols-4">
  <div class="rounded bg-white p-4 shadow-panel"><dt class="text-xs uppercase tracking-wide text-gray-600">Opening</dt><dd class="font-mono text-lg" data-testid="statement-opening"><?= e(Money::format($opening)) ?></dd></div>
  <div class="rounded bg-white p-4 shadow-panel"><dt class="text-xs uppercase tracking-wide text-gray-600">Credits</dt><dd class="font-mono text-lg"><?= e(Money::format($credits, true)) ?></dd></div>
  <div class="rounded bg-white p-4 shadow-panel"><dt class="text-xs uppercase tracking-wide text-gray-600">Debits</dt><dd class="font-mono text-lg"><?= e(Money::format($debits, true)) ?></dd></div>
  <div class="rounded bg-white p-4 shadow-panel"><dt class="text-xs uppercase tracking-wide text-gray-600">Closing</dt><dd class="font-mono text-lg" data-testid="statement-closing"><?= e(Money::format($closing)) ?></dd></div>
</dl>

<h2 class="mb-2 text-lg font-semibold text-bank-navy">Activity</h2>
<?php if ($rows === []): ?>
  <p class="rounded bg-white p-4 text-sm shadow-panel">No posted activity in this period.</p>
<?php else: ?>
  <div class="overflow-x-auto relative rounded bg-white shadow-panel">
    <table class="w-full min-w-[480px] text-sm" data-testid="statement-rows">
      <thead class="bg-bank-sand text-left text-xs uppercase tracking-wide text-bank-navy">
        <tr><th class="px-3 py-2">Date</th><th class="px-3 py-2">Description</th><th class="px-3 py-2 text-right">Amount</th></tr>
      </thead>
      <tbody>
        <?php foreach ($rows as $r): ?>
          <tr class="border-t border-bank-line">
            <td class="px-3 py-2 whitespace-nowrap"><?= e(substr((string) $r['created_at'], 0, 10)) ?></td>
            <td class="px-3 py-2"><?= e($r['description']) ?><?php if (!empty($r['is_history'])): ?><span class="ml-1 inline-block rounded border border-amber-400 bg-amber-100 px-1.5 py-px align-middle text-[10px] font-bold uppercase tracking-wide text-amber-950" title="Generated demo activity. Fictional, not a real transaction.">Simulated</span><?php endif; ?></td>
            <td class="px-3 py-2 text-right font-mono"><?= e(Money::format((int) $r['amount'], true)) ?></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
<?php endif; ?>
<p class="mt-4 text-xs text-gray-600">Opening + credits + debits = closing. Statements are generated from posted activity only; pending and scheduled items are not shown.</p>
