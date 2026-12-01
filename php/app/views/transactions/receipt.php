<?php
/** @var array $txn @var array $statusLabels */
use Fmb\Money;

$title = 'Transaction receipt';
$masked = '•••• ' . substr((string) $txn['account_number'], -4);
$when = substr((string) ($txn['posted_at'] ?: $txn['created_at']), 0, 16);
?>
<p class="mb-3 text-sm"><a class="bank-link" href="<?= e(url('/transactions')) ?>">← Back to transactions</a></p>
<article class="rounded bg-white p-6 shadow-panel" data-receipt-page>
  <?php if (!empty($txn['is_history'])): ?>
    <p class="mb-4 rounded border border-amber-400 bg-amber-100 px-3 py-2 text-sm font-semibold text-amber-950" data-simulated-receipt>Simulated: this is generated, fictional demo activity and is not a real payment.</p>
  <?php endif; ?>
  <h1 class="text-xl font-bold text-bank-navy"><?= e($title) ?></h1>
  <p class="mb-4 text-sm text-gray-600">FMB Demo Bank · fictional. Not a statement of a real account.</p>
  <dl class="grid gap-x-6 gap-y-3 text-sm sm:grid-cols-2">
    <div><dt class="text-xs uppercase text-gray-500">Amount</dt><dd class="font-mono text-lg" data-receipt-amount><?= e(Money::format((int) $txn['amount'], true)) ?></dd></div>
    <div><dt class="text-xs uppercase text-gray-500">Status</dt><dd data-receipt-status><?= e($statusLabels[$txn['status']] ?? $txn['status']) ?></dd></div>
    <div><dt class="text-xs uppercase text-gray-500">Description</dt><dd><?= e($txn['description']) ?></dd></div>
    <div><dt class="text-xs uppercase text-gray-500">Counterparty</dt><dd><?= e((string) ($txn['counterparty'] ?? '—')) ?></dd></div>
    <div><dt class="text-xs uppercase text-gray-500">Account</dt><dd><?= e($txn['account_name']) ?> <span class="font-mono text-gray-600"><?= e($masked) ?></span></dd></div>
    <div><dt class="text-xs uppercase text-gray-500">Date (UTC)</dt><dd><?= e($when) ?></dd></div>
    <?php if (!empty($txn['scheduled_for'])): ?>
      <div><dt class="text-xs uppercase text-gray-500">Scheduled to post</dt><dd><?= e(substr((string) $txn['scheduled_for'], 0, 16)) ?> UTC</dd></div>
    <?php endif; ?>
    <?php if ($txn['balance_after'] !== null): ?>
      <div><dt class="text-xs uppercase text-gray-500">Balance after</dt><dd class="font-mono"><?= e(Money::format((int) $txn['balance_after'])) ?></dd></div>
    <?php endif; ?>
    <div><dt class="text-xs uppercase text-gray-500">Payment type</dt><dd><?= e((string) ($txn['payment_method'] ?? '—')) ?></dd></div>
    <div class="sm:col-span-2"><dt class="text-xs uppercase text-gray-500">Reference</dt><dd class="break-all font-mono" data-receipt-reference><?= e((string) ($txn['reference'] ?? 'Transaction #' . $txn['id'])) ?></dd></div>
  </dl>
</article>
