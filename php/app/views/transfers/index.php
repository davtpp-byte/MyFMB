<?php
/** @var array $accounts @var array|null $notice @var string $csrf */
use Fmb\Money;

$typeLabel = static fn (string $t): string => ucfirst(strtolower(str_replace('_', ' ', $t)));
?>
<h1 class="text-2xl font-bold text-bank-navy">Transfers</h1>
<p class="mb-5 text-sm text-gray-700">Move money between your own accounts. Transfers post immediately and do not need approval.</p>

<?php if (!empty($notice)): ?>
  <div role="<?= $notice['error'] ? 'alert' : 'status' ?>" class="mb-4 rounded border px-4 py-3 text-sm <?= $notice['error'] ? 'border-bank-red bg-red-50 text-bank-redDark' : 'border-teal-600 bg-teal-50 text-teal-900' ?>"><?= e($notice['text']) ?></div>
<?php endif; ?>

<?php if (count($accounts) < 2): ?>
  <p class="rounded bg-white p-4 text-sm shadow-panel">You need at least two active accounts to make a transfer.</p>
<?php else: ?>
  <form method="post" action="<?= e(url('/transfers')) ?>" class="space-y-3 rounded bg-white p-4 shadow-panel" data-transfer-form>
    <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
    <div class="grid gap-3 sm:grid-cols-2">
      <label class="block text-sm font-semibold">From
        <select name="fromId" required class="mt-1 w-full rounded border border-bank-line px-3 py-2">
          <option value="" disabled selected>Choose an account</option>
          <?php foreach ($accounts as $a): ?>
            <option value="<?= (int) $a['id'] ?>"><?= e($a['name']) ?> · <?= e($typeLabel((string) $a['type'])) ?> · <?= e(substr((string) $a['account_number'], -4)) ?> · <?= e(Money::format((int) $a['balance'])) ?></option>
          <?php endforeach; ?>
        </select>
      </label>
      <label class="block text-sm font-semibold">To
        <select name="toId" required class="mt-1 w-full rounded border border-bank-line px-3 py-2">
          <option value="" disabled selected>Choose an account</option>
          <?php foreach ($accounts as $a): ?>
            <option value="<?= (int) $a['id'] ?>"><?= e($a['name']) ?> · <?= e($typeLabel((string) $a['type'])) ?> · <?= e(substr((string) $a['account_number'], -4)) ?></option>
          <?php endforeach; ?>
        </select>
      </label>
    </div>
    <label class="block text-sm font-semibold">Amount (USD)
      <input name="amount" required inputmode="decimal" placeholder="100.00" class="mt-1 w-full rounded border border-bank-line px-3 py-2 sm:max-w-xs">
    </label>
    <button class="rounded bg-bank-blue px-4 py-2 text-sm font-semibold text-white hover:bg-bank-blueDark">Transfer now</button>
  </form>
<?php endif; ?>
