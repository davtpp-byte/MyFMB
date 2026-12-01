<?php
/** @var array $user @var array $accounts @var array $recent @var array $statusLabels */
use Fmb\Money;
?>
<h1 class="mb-1 text-2xl font-bold text-bank-navy">Welcome, <?= e($user['first_name']) ?></h1>
<p class="mb-5 text-sm text-gray-600">Balances are simulated demo balances. Available balance subtracts scheduled payments that are still processing.</p>

<section aria-labelledby="accounts-heading" class="mb-8">
  <h2 id="accounts-heading" class="mb-2 text-lg font-semibold text-bank-navy">Accounts</h2>
  <?php if ($accounts === []): ?>
    <p class="rounded bg-white p-4 text-sm shadow-panel">No accounts yet.</p>
  <?php else: ?>
    <div class="overflow-x-auto relative rounded bg-white shadow-panel">
      <table class="w-full min-w-[480px] text-sm">
        <thead class="bg-bank-sand text-left text-xs uppercase tracking-wide text-bank-navy">
          <tr><th class="px-3 py-2">Account</th><th class="px-3 py-2">Number</th><th class="px-3 py-2 text-right">Balance</th><th class="px-3 py-2 text-right">Available</th></tr>
        </thead>
        <tbody>
          <?php foreach ($accounts as $a): ?>
            <tr class="border-t border-bank-line">
              <td class="px-3 py-2"><a class="bank-link font-semibold" href="<?= e(url('/accounts/' . ((int) $a['id']))) ?>"><?= e($a['name']) ?></a><div class="text-xs text-gray-500"><?= e(str_replace('_', ' ', $a['type'])) ?></div></td>
              <td class="px-3 py-2 font-mono">•••• <?= e(substr((string) $a['account_number'], -4)) ?></td>
              <td class="px-3 py-2 text-right font-mono"><?= e(Money::format((int) $a['balance'])) ?></td>
              <td class="px-3 py-2 text-right font-mono"><?= e(Money::format((int) $a['available'])) ?></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</section>

<section aria-labelledby="recent-heading">
  <h2 id="recent-heading" class="mb-2 text-lg font-semibold text-bank-navy">Recent activity</h2>
  <?php if ($recent === []): ?>
    <p class="rounded bg-white p-4 text-sm shadow-panel">No activity yet.</p>
  <?php else: ?>
    <ul class="divide-y divide-bank-line rounded bg-white shadow-panel">
      <?php foreach ($recent as $t): ?>
        <li class="flex items-center justify-between gap-3 px-3 py-2 text-sm">
          <span class="min-w-0"><span class="block truncate font-medium"><?= e($t['description']) ?><?php if (!empty($t['is_history'])): ?><span class="ml-1 inline-block rounded border border-amber-400 bg-amber-100 px-1.5 py-px align-middle text-[10px] font-bold uppercase tracking-wide text-amber-950" title="Generated demo activity. Fictional, not a real transaction.">Simulated</span><?php endif; ?></span><span class="text-xs text-gray-500"><?= e($t['account_name']) ?> · <?= e($statusLabels[$t['status']] ?? $t['status']) ?></span></span>
          <span class="shrink-0 font-mono <?= (int) $t['amount'] < 0 ? 'text-bank-ink' : 'text-teal-800' ?>"><?= e(Money::format((int) $t['amount'], true)) ?></span>
        </li>
      <?php endforeach; ?>
    </ul>
  <?php endif; ?>
</section>
