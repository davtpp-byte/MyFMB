<?php
/** @var array $accounts @var array|null $notice @var string $csrf */
use Fmb\Money;
use Fmb\MobileDeposit;
?>
<h1 class="text-2xl font-bold text-bank-navy">Mobile deposit</h1>
<p class="mb-3 text-sm text-gray-700">Enter the check details and submit. An administrator reviews the deposit; the balance changes when it is approved.</p>
<p class="mb-5 rounded border border-amber-400 bg-amber-100 px-3 py-2 text-sm font-semibold text-amber-950" data-simulated-deposit>Simulated: submitting this form does not deposit a check. Also, no check image is captured, uploaded or read. It records the amount and check number for an administrator to review, and your balance changes only after approval.</p>

<?php if (!empty($notice)): ?>
  <div role="<?= $notice['error'] ? 'alert' : 'status' ?>" class="mb-4 rounded border px-4 py-3 text-sm <?= $notice['error'] ? 'border-bank-red bg-red-50 text-bank-redDark' : 'border-teal-600 bg-teal-50 text-teal-900' ?>"><?= e($notice['text']) ?></div>
<?php endif; ?>

<?php if ($accounts === []): ?>
  <p class="rounded bg-white p-4 text-sm shadow-panel">No active accounts are available for deposit.</p>
<?php else: ?>
  <form method="post" action="<?= e(url('/mobile-deposit')) ?>" class="grid max-w-xl gap-3 rounded bg-white p-4 shadow-panel" data-deposit-form>
    <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
    <label class="text-sm font-semibold">Deposit into
      <select name="accountId" class="mt-1 w-full rounded border border-bank-line px-3 py-2">
        <?php foreach ($accounts as $a): ?><option value="<?= (int) $a['id'] ?>"><?= e($a['name']) ?> · <?= e(Money::format((int) $a['balance'])) ?></option><?php endforeach; ?>
      </select>
    </label>
    <label class="text-sm font-semibold">Check amount (USD)
      <input name="amount" required inputmode="decimal" placeholder="$0.00" class="mt-1 w-full rounded border border-bank-line px-3 py-2">
      <span class="text-xs font-normal text-gray-600">Up to <?= e(Money::format(MobileDeposit::MAX_CENTS)) ?> per deposit.</span>
    </label>
    <label class="text-sm font-semibold">Check number
      <input name="checkNumber" required minlength="4" maxlength="20" pattern="[A-Za-z0-9-]{4,20}" autocomplete="off" placeholder="e.g. 1042" class="mt-1 w-full rounded border border-bank-line px-3 py-2">
      <span class="text-xs font-normal text-gray-600">4–20 letters or numbers.</span>
    </label>
    <div><button class="rounded bg-bank-blue px-4 py-2 text-sm font-semibold text-white hover:bg-bank-blueDark">Submit deposit for review</button></div>
  </form>
<?php endif; ?>
