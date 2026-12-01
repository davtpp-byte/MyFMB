<?php
/** @var array $rows @var array $statusLabels */
use Fmb\Money;
?>
<h1 class="mb-1 text-2xl font-bold text-bank-navy">Transactions</h1>
<p class="mb-5 text-sm text-gray-600">Most recent 200 items across your accounts. Rows marked <strong>Simulated</strong> are fictional demo activity. Pending items await review; Processing items are approved and post on their scheduled date.</p>
<?php if ($rows === []): ?>
  <p class="rounded bg-white p-4 text-sm shadow-panel">No transactions yet.</p>
<?php else: ?>
  <div class="overflow-x-auto relative rounded bg-white shadow-panel">
    <table class="w-full min-w-[560px] text-sm">
      <thead class="bg-bank-sand text-left text-xs uppercase tracking-wide text-bank-navy">
        <tr><th class="px-3 py-2">Date</th><th class="px-3 py-2">Account</th><th class="px-3 py-2">Description</th><th class="px-3 py-2">Status</th><th class="px-3 py-2 text-right">Amount</th></tr>
      </thead>
      <tbody>
        <?php foreach ($rows as $t): ?>
          <tr class="border-t border-bank-line">
            <td class="px-3 py-2 whitespace-nowrap"><?= e(substr((string) $t['created_at'], 0, 10)) ?></td>
            <td class="px-3 py-2"><a class="bank-link" href="<?= e(url('/accounts/' . ((int) $t['account_id']))) ?>"><?= e($t['account_name']) ?></a></td>
            <td class="px-3 py-2"><?= e($t['description']) ?><?php if (!empty($t['is_history'])): ?><span class="ml-1 inline-block rounded border border-amber-400 bg-amber-100 px-1.5 py-px align-middle text-[10px] font-bold uppercase tracking-wide text-amber-950" title="Generated demo activity. Fictional, not a real transaction.">Simulated</span><?php endif; ?> <a class="bank-link ml-2 text-xs" href="<?= e(url('/transactions/' . ((int) $t['id']))) ?>" data-receipt>Receipt</a></td>
            <td class="px-3 py-2"><?= e($statusLabels[$t['status']] ?? $t['status']) ?></td>
            <td class="px-3 py-2 text-right font-mono"><?= e(Money::format((int) $t['amount'], true)) ?></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
<?php endif; ?>
