<?php
/** @var array $groups @var string $mode @var string $q @var array $earliest @var array|null $notice @var string $csrf */
use Fmb\BusinessCalendar;
use Fmb\Money;

$isRealLife = $mode === 'REAL_LIFE';
$methodLabel = ['ACH' => 'ACH', 'WIRE' => 'Wire', 'BILL_PAY' => 'Bill pay', 'MOBILE_DEPOSIT' => 'Mobile deposit', 'CARD' => 'Card', 'INTERNAL' => 'Internal', 'QUICK_PAY' => 'Quick Pay'];
?>
<h1 class="text-2xl font-bold text-bank-navy">Payment approvals</h1>
<p class="mb-4 text-sm text-gray-700">
  <?php if ($isRealLife): ?>
    <strong>Real-life mode:</strong> approved customer payments are scheduled for the posting day you choose. Balances do not change until that day.
  <?php else: ?>
    <strong>Normal mode:</strong> approving a customer payment posts it immediately.
  <?php endif; ?>
  Direct admin credits always post immediately when approved.
</p>

<?php if (!empty($notice)): ?>
  <div role="status" class="mb-4 rounded border px-4 py-3 text-sm <?= $notice['error'] ? 'border-bank-red bg-red-50 text-bank-redDark' : 'border-teal-600 bg-teal-50 text-teal-900' ?>"><?= e($notice['text']) ?></div>
<?php endif; ?>

<form method="get" action="/admin" class="mb-5 flex flex-wrap items-end gap-2">
  <label class="flex-1 min-w-[220px] text-sm font-semibold">Search customers
    <input type="search" name="q" value="<?= e($q) ?>" maxlength="120" placeholder="Name, email or username"
           class="mt-1 w-full rounded border border-bank-line px-3 py-2">
  </label>
  <button class="rounded bg-bank-blue px-4 py-2 font-semibold text-white">Search</button>
</form>

<?php if ($groups === []): ?>
  <p class="rounded bg-white p-4 text-sm shadow-panel">Nothing is waiting for review.</p>
<?php endif; ?>

<?php foreach ($groups as $g):
    $pending = $g['status'] === 'PENDING_APPROVAL';
    $method = (string) ($g['payment_method'] ?? '');
    $minDate = $earliest[$method] ?? null;
?>
  <article class="mb-4 rounded bg-white p-4 shadow-panel" data-group="<?= e($g['group_key']) ?>">
    <div class="flex flex-wrap items-start justify-between gap-2">
      <div>
        <h2 class="font-semibold"><?= e($g['customer_name']) ?> <span class="text-xs font-normal text-gray-500"><?= e($g['customer_email']) ?></span></h2>
        <p class="text-sm"><?= e($g['description']) ?> · <?= e($methodLabel[$method] ?? ($method ?: 'Transfer')) ?></p>
        <p class="text-xs text-gray-500">Status: <?= $pending ? 'Pending review' : 'Processing · posts ' . e(BusinessCalendar::formatEastern(new DateTimeImmutable((string) $g['scheduled_for'], new DateTimeZone('UTC')))) ?></p>
      </div>
      <p class="font-mono text-lg"><?= e(Money::format((int) $g['amount'], true)) ?></p>
    </div>

    <?php if ($pending): ?>
      <form method="post" action="/admin/payments/review" class="mt-3 flex flex-wrap items-end gap-2">
        <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
        <input type="hidden" name="group" value="<?= e($g['group_key']) ?>">
        <?php if ($isRealLife && $minDate !== null): ?>
          <label class="text-sm">Posting day (ET)
            <input type="date" name="posting_date" min="<?= e($minDate) ?>" class="mt-1 rounded border border-bank-line px-2 py-1">
          </label>
          <label class="text-sm">Reason for a later date
            <input name="reason" maxlength="500" class="mt-1 rounded border border-bank-line px-2 py-1">
          </label>
        <?php endif; ?>
        <button name="action" value="approve" class="rounded <?= $isRealLife ? 'bg-teal-700 hover:bg-teal-800' : 'bg-bank-blue hover:bg-bank-blueDark' ?> px-3 py-2 text-sm font-semibold text-white">
          <?= $isRealLife ? 'Approve and schedule' : 'Approve and post now' ?>
        </button>
        <button name="action" value="reject" class="rounded border border-bank-red px-3 py-2 text-sm font-semibold text-bank-redDark">Decline</button>
      </form>
    <?php endif; ?>
  </article>
<?php endforeach; ?>
