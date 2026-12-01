<?php
/** @var array $cards @var array|null $notice @var string $csrf */
use Fmb\Money;

$kindLabel = static fn (string $k): string => $k === 'CREDIT' ? 'Credit card' : 'Debit card';
$statusLabel = static fn (string $s): string => $s === 'FROZEN' ? 'Frozen' : 'Active';
?>
<h1 class="text-2xl font-bold text-bank-navy">Cards</h1>
<p class="mb-5 text-sm text-gray-700">Freeze a card if you cannot find it, or set the most you can spend on it in one day.</p>

<?php if (!empty($notice)): ?>
  <div role="<?= $notice['error'] ? 'alert' : 'status' ?>" class="mb-4 rounded border px-4 py-3 text-sm <?= $notice['error'] ? 'border-bank-red bg-red-50 text-bank-redDark' : 'border-teal-600 bg-teal-50 text-teal-900' ?>"><?= e($notice['text']) ?></div>
<?php endif; ?>

<?php if ($cards === []): ?>
  <p class="rounded bg-white p-4 text-sm shadow-panel">You do not have a card yet. Apply for one under Products.</p>
<?php endif; ?>

<?php foreach ($cards as $c): $frozen = $c['status'] === 'FROZEN'; ?>
  <article class="mb-4 rounded bg-white p-4 shadow-panel" data-card="<?= (int) $c['id'] ?>">
    <div class="flex flex-wrap items-start justify-between gap-3">
      <div>
        <h2 class="font-semibold"><?= e($c['brand']) ?> <?= e($kindLabel((string) $c['kind'])) ?> ending <span class="font-mono">•••• <?= e($c['last4']) ?></span></h2>
        <p class="text-sm text-gray-700">Linked to <?= e($c['account_name']) ?></p>
        <p class="mt-1 text-xs font-bold uppercase <?= $frozen ? 'text-amber-900' : 'text-emerald-900' ?>" data-card-status><?= e($statusLabel((string) $c['status'])) ?></p>
      </div>
      <dl class="text-sm">
        <dt class="text-xs text-gray-500">Daily limit</dt>
        <dd class="font-mono" data-daily-limit><?= e(Money::format((int) $c['daily_limit'])) ?></dd>
        <dt class="mt-1 text-xs text-gray-500">Spent today</dt>
        <dd class="font-mono"><?= e(Money::format((int) $c['spent_today'])) ?></dd>
      </dl>
    </div>

    <div class="mt-4 flex flex-wrap items-end gap-3">
      <form method="post" action="<?= e(url('/cards/' . ((int) $c['id']) . '/toggle')) ?>">
        <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
        <button class="rounded border px-3 py-2 text-sm font-semibold <?= $frozen ? 'border-teal-600 text-teal-800 hover:bg-teal-50' : 'border-bank-red text-bank-redDark hover:bg-red-50' ?>" data-toggle-card>
          <?= $frozen ? 'Unfreeze card' : 'Freeze card' ?>
        </button>
      </form>
      <form method="post" action="<?= e(url('/cards/' . ((int) $c['id']) . '/limit')) ?>" class="flex flex-wrap items-end gap-2" data-limit-form>
        <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
        <label class="text-sm font-semibold">New daily limit (USD)
          <input name="dailyLimit" required inputmode="decimal" placeholder="500.00" class="mt-1 rounded border border-bank-line px-3 py-2">
        </label>
        <button class="rounded bg-bank-blue px-3 py-2 text-sm font-semibold text-white hover:bg-bank-blueDark">Save limit</button>
      </form>
    </div>
  </article>
<?php endforeach; ?>
