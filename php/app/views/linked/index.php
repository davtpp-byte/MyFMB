<?php
/** @var array $externals @var array $accounts @var array|null $notice @var string $csrf */
use Fmb\Money;

$statusText = static fn (string $s): string => match ($s) {
    'PENDING_APPROVAL' => 'Waiting for review',
    'CHALLENGE_ACTIVE' => 'Verification in progress',
    'VERIFIED' => 'Verified',
    'REJECTED' => 'Rejected',
    default => $s,
};
$verified = array_values(array_filter($externals, static fn (array $x): bool => $x['status'] === 'VERIFIED'));
?>
<h1 class="text-2xl font-bold text-bank-navy">Linked accounts</h1>
<p class="mb-3 text-sm text-gray-700">Add an account at another bank, verify it, then withdraw to it. Withdrawals wait for an administrator's approval.</p>
<p class="mb-5 rounded border border-amber-400 bg-amber-100 px-3 py-2 text-sm font-semibold text-amber-950" data-simulated-verification>Simulated: no real deposit is sent to your bank. Verification amounts are issued by an administrator, who shares them with you separately.</p>

<?php if (!empty($notice)): ?>
  <div role="<?= $notice['error'] ? 'alert' : 'status' ?>" class="mb-4 rounded border px-4 py-3 text-sm <?= $notice['error'] ? 'border-bank-red bg-red-50 text-bank-redDark' : 'border-teal-600 bg-teal-50 text-teal-900' ?>"><?= e($notice['text']) ?></div>
<?php endif; ?>

<section aria-labelledby="add-heading" class="mb-8">
  <h2 id="add-heading" class="mb-2 text-xl font-bold text-bank-navy">Add an external account</h2>
  <form method="post" action="<?= e(url('/linked-accounts')) ?>" class="grid gap-3 rounded bg-white p-4 shadow-panel sm:grid-cols-2" data-link-form>
    <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
    <label class="text-sm font-semibold">Bank or credit union
      <input name="institutionName" required minlength="2" maxlength="80" autocomplete="off" class="mt-1 w-full rounded border border-bank-line px-3 py-2">
    </label>
    <label class="text-sm font-semibold">Account nickname
      <input name="nickname" required minlength="2" maxlength="60" autocomplete="off" class="mt-1 w-full rounded border border-bank-line px-3 py-2">
    </label>
    <label class="text-sm font-semibold">Account type
      <select name="accountType" class="mt-1 w-full rounded border border-bank-line px-3 py-2">
        <option value="CHECKING">Checking</option>
        <option value="SAVINGS">Savings</option>
      </select>
    </label>
    <label class="text-sm font-semibold">Account number
      <input name="accountNumber" required inputmode="numeric" pattern="[0-9]{4,17}" minlength="4" maxlength="17" autocomplete="off" class="mt-1 w-full rounded border border-bank-line px-3 py-2">
    </label>
    <label class="text-sm font-semibold">Routing number
      <input name="routingNumber" required inputmode="numeric" pattern="[0-9]{9}" minlength="9" maxlength="9" autocomplete="off" class="mt-1 w-full rounded border border-bank-line px-3 py-2">
    </label>
    <p class="text-xs text-gray-600 sm:col-span-2">Only the last four digits of the account number are kept. The routing number is checked and not stored. You can save up to five external accounts.</p>
    <div class="sm:col-span-2"><button class="rounded bg-bank-blue px-4 py-2 text-sm font-semibold text-white hover:bg-bank-blueDark">Save external account</button></div>
  </form>
</section>

<section aria-labelledby="list-heading" class="mb-8">
  <h2 id="list-heading" class="mb-2 text-xl font-bold text-bank-navy">Your external accounts</h2>
  <?php if ($externals === []): ?>
    <p class="rounded bg-white p-4 text-sm shadow-panel">No external accounts yet.</p>
  <?php endif; ?>
  <?php foreach ($externals as $x): ?>
    <article class="mb-3 rounded bg-white p-4 shadow-panel" data-external="<?= (int) $x['id'] ?>" data-external-status="<?= e($x['status']) ?>">
      <h3 class="font-semibold"><?= e($x['nickname']) ?> <span class="text-sm font-normal text-gray-600"><?= e($x['institution_name']) ?> · <?= e(ucfirst(strtolower((string) $x['account_type']))) ?> · •••• <?= e($x['account_mask']) ?></span></h3>
      <p class="mt-1 text-xs font-bold uppercase text-gray-700"><?= e($statusText((string) $x['status'])) ?></p>
      <?php if ($x['status'] === 'CHALLENGE_ACTIVE'): ?>
        <form method="post" action="<?= e(url('/linked-accounts/' . ((int) $x['id']) . '/verify')) ?>" class="mt-3 flex flex-wrap items-end gap-3" data-verify-form>
          <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
          <label class="text-sm font-semibold">First amount
            <input name="amount1" required inputmode="decimal" autocomplete="off" placeholder="0.07" class="mt-1 rounded border border-bank-line px-3 py-2">
          </label>
          <label class="text-sm font-semibold">Second amount
            <input name="amount2" required inputmode="decimal" autocomplete="off" placeholder="0.32" class="mt-1 rounded border border-bank-line px-3 py-2">
          </label>
          <button class="rounded bg-bank-navy px-3 py-2 text-sm font-semibold text-white hover:bg-bank-navyDark">Verify</button>
        </form>
        <p class="mt-2 text-xs text-gray-600">Enter the two amounts the administrator shared, from $0.01 to $0.99. Five attempts are allowed.<?php if (!empty($x['microdeposit_expires_at'])): ?> Expires <?= e(substr((string) $x['microdeposit_expires_at'], 0, 16)) ?> UTC.<?php endif; ?></p>
      <?php endif; ?>
    </article>
  <?php endforeach; ?>
</section>

<section aria-labelledby="withdraw-heading" class="mb-8">
  <h2 id="withdraw-heading" class="mb-2 text-xl font-bold text-bank-navy">Withdraw to a verified account</h2>
  <?php if ($verified === []): ?>
    <p class="rounded bg-white p-4 text-sm shadow-panel">Verify an external account first.</p>
  <?php elseif ($accounts === []): ?>
    <p class="rounded bg-white p-4 text-sm shadow-panel">You have no active account to withdraw from.</p>
  <?php else: ?>
    <form method="post" action="<?= e(url('/linked-accounts/withdraw')) ?>" class="grid gap-3 rounded bg-white p-4 shadow-panel sm:grid-cols-2" data-withdraw-form>
      <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
      <label class="text-sm font-semibold">From
        <select name="accountId" class="mt-1 w-full rounded border border-bank-line px-3 py-2">
          <?php foreach ($accounts as $a): ?><option value="<?= (int) $a['id'] ?>"><?= e($a['name']) ?> · <?= e(Money::format((int) $a['balance'])) ?></option><?php endforeach; ?>
        </select>
      </label>
      <label class="text-sm font-semibold">To
        <select name="destinationId" class="mt-1 w-full rounded border border-bank-line px-3 py-2">
          <?php foreach ($verified as $x): ?><option value="<?= (int) $x['id'] ?>"><?= e($x['nickname']) ?> · •••• <?= e($x['account_mask']) ?></option><?php endforeach; ?>
        </select>
      </label>
      <label class="text-sm font-semibold">Amount (USD)
        <input name="amount" required inputmode="decimal" placeholder="0.00" class="mt-1 w-full rounded border border-bank-line px-3 py-2">
      </label>
      <label class="text-sm font-semibold">Method
        <select name="paymentMethod" class="mt-1 w-full rounded border border-bank-line px-3 py-2">
          <option value="ACH">ACH</option>
          <option value="WIRE">Wire</option>
        </select>
      </label>
      <div class="sm:col-span-2"><button class="rounded bg-bank-blue px-4 py-2 text-sm font-semibold text-white hover:bg-bank-blueDark">Submit withdrawal for approval</button></div>
    </form>
  <?php endif; ?>
</section>
