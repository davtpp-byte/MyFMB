<?php
/** @var array $payees @var array $payments @var array $accounts @var array $categories @var string $today @var array|null $notice @var ?string $confirmation @var string $csrf @var array $statusLabels */
use Fmb\Money;

$categoryLabel = static fn (string $c): string => ucfirst(strtolower(str_replace('_', ' ', $c)));
?>
<h1 class="text-2xl font-bold text-bank-navy">Bill pay</h1>
<p class="mb-5 text-sm text-gray-700">Save a biller, then pay it. A payment waits for review; it posts when an administrator approves it, following the bank's current posting mode.</p>

<?php if (!empty($notice)): ?>
  <div role="<?= $notice['error'] ? 'alert' : 'status' ?>" class="mb-4 rounded border px-4 py-3 text-sm <?= $notice['error'] ? 'border-bank-red bg-red-50 text-bank-redDark' : 'border-teal-600 bg-teal-50 text-teal-900' ?>"><?= e($notice['text']) ?><?php if (!empty($confirmation)): ?> Confirmation <span class="font-mono"><?= e($confirmation) ?></span><?php endif; ?></div>
<?php endif; ?>

<section aria-labelledby="pay-heading" class="mb-8">
  <h2 id="pay-heading" class="mb-2 text-xl font-bold text-bank-navy">Pay a biller</h2>
  <?php if ($payees === []): ?>
    <p class="mb-3 rounded bg-white p-4 text-sm shadow-panel">Save a biller first, below.</p>
  <?php elseif ($accounts === []): ?>
    <p class="mb-3 rounded bg-white p-4 text-sm shadow-panel">You have no active account to pay from.</p>
  <?php else: ?>
    <form method="post" action="<?= e(url('/bill-pay')) ?>" class="space-y-3 rounded bg-white p-4 shadow-panel" data-bill-form>
      <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
      <div class="grid gap-3 sm:grid-cols-2">
        <label class="block text-sm font-semibold">Biller
          <select name="payeeId" required class="mt-1 w-full rounded border border-bank-line px-3 py-2">
            <option value="" disabled selected>Choose a biller</option>
            <?php foreach ($payees as $p): ?>
              <option value="<?= (int) $p['id'] ?>"><?= e($p['name']) ?> · <?= e($p['account_mask']) ?></option>
            <?php endforeach; ?>
          </select>
        </label>
        <label class="block text-sm font-semibold">Pay from
          <select name="accountId" required class="mt-1 w-full rounded border border-bank-line px-3 py-2">
            <option value="" disabled selected>Choose an account</option>
            <?php foreach ($accounts as $a): ?>
              <option value="<?= (int) $a['id'] ?>"><?= e($a['name']) ?> · <?= e(substr((string) $a['account_number'], -4)) ?></option>
            <?php endforeach; ?>
          </select>
        </label>
        <label class="block text-sm font-semibold">Amount (USD)
          <input name="amount" required inputmode="decimal" placeholder="60.00" class="mt-1 w-full rounded border border-bank-line px-3 py-2">
        </label>
        <label class="block text-sm font-semibold">Pay on
          <input type="date" name="scheduledFor" value="<?= e($today) ?>" min="<?= e($today) ?>" class="mt-1 w-full rounded border border-bank-line px-3 py-2">
        </label>
        <label class="block text-sm font-semibold">Frequency
          <select name="frequency" class="mt-1 w-full rounded border border-bank-line px-3 py-2">
            <option value="ONCE">Once</option>
            <option value="MONTHLY">Monthly</option>
          </select>
        </label>
        <label class="block text-sm font-semibold">Memo (optional)
          <input name="memo" maxlength="500" autocomplete="off" class="mt-1 w-full rounded border border-bank-line px-3 py-2">
        </label>
      </div>
      <button class="rounded bg-bank-blue px-4 py-2 text-sm font-semibold text-white hover:bg-bank-blueDark">Submit payment for approval</button>
    </form>
  <?php endif; ?>
</section>

<section aria-labelledby="payees-heading" class="mb-8">
  <h2 id="payees-heading" class="mb-2 text-xl font-bold text-bank-navy">Saved billers</h2>
  <form method="post" action="<?= e(url('/bill-pay/payees')) ?>" class="mb-4 grid gap-3 rounded bg-white p-4 shadow-panel sm:grid-cols-2" data-payee-form>
    <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
    <label class="block text-sm font-semibold">Biller name
      <input name="name" required minlength="2" maxlength="120" autocomplete="off" class="mt-1 w-full rounded border border-bank-line px-3 py-2">
    </label>
    <label class="block text-sm font-semibold">Category
      <select name="category" class="mt-1 w-full rounded border border-bank-line px-3 py-2">
        <?php foreach ($categories as $c): ?>
          <option value="<?= e($c) ?>"><?= e($categoryLabel($c)) ?></option>
        <?php endforeach; ?>
      </select>
    </label>
    <label class="block text-sm font-semibold">Account number with the biller
      <input name="accountNumber" required inputmode="numeric" minlength="4" maxlength="40" autocomplete="off" class="mt-1 w-full rounded border border-bank-line px-3 py-2">
    </label>
    <div class="flex items-end">
      <button class="rounded border border-bank-blue px-4 py-2 text-sm font-semibold text-bank-blue hover:bg-bank-sand">Save biller</button>
    </div>
  </form>
  <?php if ($payees === []): ?>
    <p class="rounded bg-white p-4 text-sm shadow-panel">No billers saved yet.</p>
  <?php else: ?>
    <div class="overflow-x-auto relative rounded bg-white shadow-panel">
      <table class="w-full min-w-[480px] text-sm">
        <thead class="bg-bank-sand text-left text-xs uppercase tracking-wide text-bank-navy"><tr><th class="px-3 py-2">Biller</th><th class="px-3 py-2">Category</th><th class="px-3 py-2">Account</th></tr></thead>
        <tbody>
          <?php foreach ($payees as $p): ?>
            <tr class="border-t border-bank-line" data-payee="<?= (int) $p['id'] ?>"><td class="px-3 py-2"><?= e($p['name']) ?></td><td class="px-3 py-2"><?= e($categoryLabel((string) $p['category'])) ?></td><td class="px-3 py-2 font-mono"><?= e((string) $p['account_mask']) ?></td></tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</section>

<section aria-labelledby="history-heading" class="mb-8">
  <h2 id="history-heading" class="mb-2 text-xl font-bold text-bank-navy">Bill payments</h2>
  <?php if ($payments === []): ?>
    <p class="rounded bg-white p-4 text-sm shadow-panel">No bill payments yet.</p>
  <?php else: ?>
    <div class="overflow-x-auto relative rounded bg-white shadow-panel">
      <table class="w-full min-w-[640px] text-sm" data-bill-payments>
        <thead class="bg-bank-sand text-left text-xs uppercase tracking-wide text-bank-navy"><tr><th class="px-3 py-2">Confirmation</th><th class="px-3 py-2">Biller</th><th class="px-3 py-2">Amount</th><th class="px-3 py-2">Status</th></tr></thead>
        <tbody>
          <?php foreach ($payments as $b):
              $st = (string) ($b['txn_status'] ?? $b['status']);
              $label = $statusLabels[$st] ?? $st;
              if ($st === 'PROCESSING' && !empty($b['txn_scheduled_for'])) {
                  $label .= ' · posts ' . substr((string) $b['txn_scheduled_for'], 0, 10);
              }
          ?>
            <tr class="border-t border-bank-line" data-bill="<?= e($b['confirmation_number']) ?>">
              <td class="px-3 py-2 font-mono"><?= e($b['confirmation_number']) ?></td>
              <td class="px-3 py-2"><?= e($b['payee_name']) ?></td>
              <td class="px-3 py-2 font-mono">-<?= e(Money::format((int) $b['amount'])) ?></td>
              <td class="px-3 py-2"><?= e($label) ?></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</section>
