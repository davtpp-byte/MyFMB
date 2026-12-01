<?php
/** @var array $account @var array $transactions @var array $statusLabels */
use Fmb\Money;
?>
<p class="mb-2 text-sm"><a class="bank-link" href="<?= e(url('/dashboard')) ?>">← Accounts</a></p>
<h1 class="text-2xl font-bold text-bank-navy"><?= e($account['name']) ?></h1>
<p class="mb-5 text-sm text-gray-600">•••• <?= e(substr((string) $account['account_number'], -4)) ?> · <?= e(str_replace('_', ' ', $account['type'])) ?></p>

<dl class="mb-6 grid gap-3 sm:grid-cols-2">
  <div class="rounded bg-white p-4 shadow-panel"><dt class="text-xs uppercase tracking-wide text-gray-600">Posted balance</dt><dd class="font-mono text-xl"><?= e(Money::format((int) $account['balance'])) ?></dd></div>
  <div class="rounded bg-white p-4 shadow-panel"><dt class="text-xs uppercase tracking-wide text-gray-600">Available</dt><dd class="font-mono text-xl"><?= e(Money::format((int) $account['available'])) ?></dd></div>
</dl>

<h2 class="mb-2 text-lg font-semibold text-bank-navy">Activity</h2>
<p class="mb-2 text-xs text-gray-600">Rows marked <strong>Simulated</strong> are fictional demo activity generated for this demonstration account.</p>
<?php if ($transactions === []): ?>
  <p class="rounded bg-white p-4 text-sm shadow-panel">No activity on this account.</p>
<?php else: ?>
  <div class="overflow-x-auto relative rounded bg-white shadow-panel">
    <table class="w-full min-w-[560px] text-sm">
      <thead class="bg-bank-sand text-left text-xs uppercase tracking-wide text-bank-navy">
        <tr><th class="px-3 py-2">Date</th><th class="px-3 py-2">Description</th><th class="px-3 py-2">Status</th><th class="px-3 py-2 text-right">Amount</th></tr>
      </thead>
      <tbody>
        <?php foreach ($transactions as $t): ?>
          <tr class="border-t border-bank-line">
            <td class="px-3 py-2 whitespace-nowrap"><?= e(substr((string) $t['created_at'], 0, 10)) ?></td>
            <td class="px-3 py-2"><?= e($t['description']) ?><?php if (!empty($t['is_history'])): ?><span class="ml-1 inline-block rounded border border-amber-400 bg-amber-100 px-1.5 py-px align-middle text-[10px] font-bold uppercase tracking-wide text-amber-950" title="Generated demo activity. Fictional, not a real transaction.">Simulated</span><?php endif; ?><?php if (!empty($t['counterparty'])): ?><div class="text-xs text-gray-500"><?= e($t['counterparty']) ?></div><?php endif; ?></td>
            <td class="px-3 py-2"><?= e($statusLabels[$t['status']] ?? $t['status']) ?><?php if ($t['status'] === 'PROCESSING' && !empty($t['scheduled_for'])): ?><div class="text-xs text-gray-500">Posts <?= e(\Fmb\BusinessCalendar::formatEastern(new DateTimeImmutable((string) $t['scheduled_for'], new DateTimeZone('UTC')))) ?></div><?php endif; ?></td>
            <td class="px-3 py-2 text-right font-mono"><?= e(Money::format((int) $t['amount'], true)) ?></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
<?php endif; ?>
