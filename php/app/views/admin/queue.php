<?php
/** @var array $groups @var string $mode @var string $q @var array $earliest @var array|null $notice @var string $csrf */
use Fmb\BusinessCalendar;
use Fmb\Money;

$isRealLife = $mode === 'REAL_LIFE';
$methodLabel = ['ACH' => 'ACH', 'WIRE' => 'Wire', 'BILL_PAY' => 'Bill pay', 'MOBILE_DEPOSIT' => 'Mobile deposit', 'CARD' => 'Card', 'INTERNAL' => 'Internal', 'QUICK_PAY' => 'Quick Pay'];
?>
<h1 class="text-2xl font-bold text-bank-navy">Approvals and customers</h1>
<nav aria-label="Admin sections" class="mb-4 flex flex-wrap gap-3 text-sm font-semibold text-bank-blue">
  <a class="hover:underline" href="#payments">Payments</a>
  <a class="hover:underline" href="#enrollments">Enrollments</a>
  <a class="hover:underline" href="#customers">Customers and history</a>
</nav>
<h2 id="payments" class="mb-1 text-xl font-bold text-bank-navy">Payment approvals</h2>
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

<section id="enrollments" aria-labelledby="enrollments-heading" class="mt-10">
  <h2 id="enrollments-heading" class="mb-1 text-xl font-bold text-bank-navy">Enrollments awaiting review</h2>
  <p class="mb-4 text-sm text-gray-700">Approving an enrollment requires a history choice. <strong>Include standard history</strong> adds fictional 2023–2026 activity to the customer's accounts so they have something to look at. <strong>No history</strong> leaves the accounts empty. Rejecting marks any pending activity as declined.</p>
  <?php if (($enrollments ?? []) === []): ?>
    <p class="rounded bg-white p-4 text-sm shadow-panel">No enrollments are waiting.</p>
  <?php endif; ?>
  <?php foreach (($enrollments ?? []) as $en): ?>
    <article class="mb-4 rounded bg-white p-4 shadow-panel" data-enrollment="<?= (int) $en['id'] ?>">
      <h3 class="font-semibold"><?= e($en['first_name'] . ' ' . $en['last_name']) ?> <span class="text-xs font-normal text-gray-500"><?= e($en['email']) ?></span></h3>
      <p class="text-xs text-gray-500">Submitted <?= e(substr((string) $en['created_at'], 0, 16)) ?> UTC</p>
      <form method="post" action="/admin/enrollment" class="mt-3 grid gap-3 sm:grid-cols-[1fr_auto] sm:items-end">
        <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
        <input type="hidden" name="userId" value="<?= (int) $en['id'] ?>">
        <fieldset class="text-sm">
          <legend class="mb-1 font-semibold">History for this customer</legend>
          <label class="mr-4 inline-flex items-center gap-1"><input type="radio" name="historyChoice" value="include"> Include standard history (fictional)</label>
          <label class="inline-flex items-center gap-1"><input type="radio" name="historyChoice" value="none"> No history</label>
        </fieldset>
        <div class="flex flex-wrap gap-2">
          <button name="decision" value="approve" class="rounded bg-bank-blue px-3 py-2 text-sm font-semibold text-white hover:bg-bank-blueDark">Approve</button>
          <button name="decision" value="reject" class="rounded border border-bank-red px-3 py-2 text-sm font-semibold text-bank-redDark">Reject</button>
        </div>
      </form>
    </article>
  <?php endforeach; ?>
</section>

<section id="customers" aria-labelledby="customers-heading" class="mt-10 mb-8">
  <h2 id="customers-heading" class="mb-1 text-xl font-bold text-bank-navy">Customers and history</h2>
  <p class="mb-4 text-sm text-gray-700">Pausing history stops the automatic posting of fictional activity for that customer. Existing rows are kept. Resuming continues from the last generated entry the next time the customer loads their dashboard.</p>
  <?php if (($customers ?? []) === []): ?>
    <p class="rounded bg-white p-4 text-sm shadow-panel">No approved customers yet.</p>
  <?php else: ?>
    <div class="overflow-x-auto relative rounded bg-white shadow-panel">
      <table class="w-full min-w-[640px] text-sm">
        <thead class="bg-bank-sand text-left text-xs uppercase tracking-wide text-bank-navy">
          <tr><th class="px-3 py-2">Customer</th><th class="px-3 py-2">Accounts</th><th class="px-3 py-2">Fictional rows</th><th class="px-3 py-2">History</th><th class="px-3 py-2"><span class="sr-only">Action</span></th></tr>
        </thead>
        <tbody>
          <?php foreach ($customers as $c): $paused = (int) $c['history_paused'] === 1; ?>
            <tr class="border-t border-bank-line" data-customer="<?= (int) $c['id'] ?>">
              <td class="px-3 py-2"><?= e($c['first_name'] . ' ' . $c['last_name']) ?><div class="text-xs text-gray-500"><?= e($c['email']) ?></div></td>
              <td class="px-3 py-2"><?= (int) $c['account_count'] ?></td>
              <td class="px-3 py-2"><?= (int) $c['history_rows'] ?></td>
              <td class="px-3 py-2"><span class="rounded border px-1.5 py-0.5 text-xs font-bold uppercase <?= $paused ? 'border-amber-300 bg-amber-50 text-amber-900' : 'border-emerald-200 bg-emerald-50 text-emerald-900' ?>"><?= $paused ? 'Paused' : 'Running' ?></span></td>
              <td class="px-3 py-2 text-right">
                <form method="post" action="/admin/customers/history">
                  <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
                  <input type="hidden" name="userId" value="<?= (int) $c['id'] ?>">
                  <input type="hidden" name="paused" value="<?= $paused ? 'no' : 'yes' ?>">
                  <button class="rounded border border-bank-blue px-3 py-1 text-xs font-semibold text-bank-blue hover:bg-bank-sand"><?= $paused ? 'Resume history' : 'Pause history' ?></button>
                </form>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</section>
