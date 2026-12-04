<?php
/** @var array $groups @var string $mode @var string $q @var array $earliest @var array|null $notice @var string $csrf */
use Fmb\BusinessCalendar;
use Fmb\Csrf;
use Fmb\Money;

$isRealLife = $mode === 'REAL_LIFE';
$methodLabel = ['ACH' => 'ACH', 'WIRE' => 'Wire', 'BILL_PAY' => 'Bill pay', 'MOBILE_DEPOSIT' => 'Mobile deposit', 'CARD' => 'Card', 'INTERNAL' => 'Internal', 'QUICK_PAY' => 'Quick Pay'];
?>
<h1 class="text-2xl font-bold text-bank-navy">Approvals and customers</h1>
<!-- Original AdminModeSwitch (src/components/admin/AdminModeSwitch.tsx). The mode is per browser session. -->
<section aria-label="Current approval mode" data-admin-mode="<?= e($mode) ?>" class="mb-5 rounded-lg border-2 p-4 sm:p-5 <?= $isRealLife ? 'border-teal-700 bg-teal-100' : 'border-gray-300 bg-white' ?>">
  <div class="mb-3 flex flex-wrap items-center justify-between gap-2">
    <h2 class="text-base font-bold <?= $isRealLife ? 'text-teal-950' : 'text-bank-navy' ?>"><?= $isRealLife ? 'Real-life mode · Scheduled customer payments' : 'Normal mode · Immediate posting on approval' ?></h2>
    <span class="rounded border bg-white px-2 py-1 text-[10px] font-bold uppercase text-gray-600">Your browser session only</span>
  </div>
  <form method="post" action="<?= e(url('/admin/mode')) ?>">
    <input type="hidden" name="_csrf" value="<?= e(Csrf::token()) ?>">
    <div role="group" aria-label="Admin experience" class="flex flex-wrap gap-2">
      <button type="submit" name="mode" value="NORMAL" aria-pressed="<?= $isRealLife ? 'false' : 'true' ?>" class="rounded border-2 px-4 py-2 text-sm font-bold disabled:opacity-50 <?= $isRealLife ? 'border-gray-400 bg-white text-bank-navy' : 'border-bank-navy bg-bank-navy text-white' ?>">Normal</button>
      <button type="submit" name="mode" value="REAL_LIFE" aria-pressed="<?= $isRealLife ? 'true' : 'false' ?>" class="rounded border-2 px-4 py-2 text-sm font-bold disabled:opacity-50 <?= $isRealLife ? 'border-teal-900 bg-teal-900 text-white' : 'border-teal-700 bg-white text-teal-900' ?>">Real-life</button>
    </div>
  </form>
  <p class="mt-3 text-xs leading-relaxed text-gray-700"><?= $isRealLife ? 'Customer payments follow the posting date you approve, with Eastern-time cutoffs and business days.' : 'New payment approvals post immediately. No posting-date selection is required.' ?> Direct admin payments and non-payment approvals take effect immediately in both modes.</p>
  <p class="mt-1 text-xs font-semibold text-gray-700">Switching never changes an existing scheduled payment. Both modes use the same accounts and receive Telegram notifications; Telegram asks for its own explicit approval mode.</p>
</section>
<nav aria-label="Admin sections" class="mb-4 flex flex-wrap gap-3 text-sm font-semibold text-bank-blue">
  <a class="hover:underline" href="#payments">Payments</a>
  <a class="hover:underline" href="#enrollments">Enrollments</a>
  <a class="hover:underline" href="#linked">Linked accounts</a>
  <a class="hover:underline" href="#products">Products</a>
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

<form method="get" action="<?= e(url('/admin')) ?>" class="mb-5 flex flex-wrap items-end gap-2">
  <label class="flex-1 min-w-[220px] text-sm font-semibold">Search customers
    <input type="search" name="q" value="<?= e($q) ?>" maxlength="120" placeholder="Name, email or username"
           class="mt-1 w-full rounded border border-bank-line px-3 py-2">
  </label>
  <button class="rounded bg-bank-blue px-4 py-2 font-semibold text-white">Search</button>
</form>

<?php if ($groups === []): ?>
  <p class="rounded bg-white p-4 text-sm shadow-panel">Nothing is waiting for review.</p>
<?php endif; ?>

<?php $pendingCount = count(array_filter($groups, static fn ($g) => $g['status'] === 'PENDING_APPROVAL')); ?>
<?php if ($pendingCount > 0): ?>
  <form id="bulk-review" method="post" action="<?= e(url('/admin/payments/bulk')) ?>" class="mb-4 rounded bg-white p-4 shadow-panel" data-bulk-review>
    <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
    <p class="mb-3 text-sm font-semibold">Select payments below, then act on all of them at once.</p>
    <div class="flex flex-wrap items-end gap-2">
      <?php if ($isRealLife): ?>
        <label class="text-sm">Posting day for selected payments that need one (ET)
          <input type="date" name="posting_date" class="mt-1 rounded border border-bank-line px-2 py-1">
        </label>
        <label class="text-sm">Reason for a later date
          <input name="reason" maxlength="500" class="mt-1 rounded border border-bank-line px-2 py-1">
        </label>
      <?php endif; ?>
      <button name="action" value="approve" class="rounded bg-bank-blue px-3 py-2 text-sm font-semibold text-white">Approve selected</button>
      <button name="action" value="reject" class="rounded border border-bank-red px-3 py-2 text-sm font-semibold text-bank-redDark">Decline selected</button>
    </div>
  </form>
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
      <div class="flex items-center gap-3">
        <?php if ($pending): ?>
          <label class="inline-flex items-center gap-1 text-sm"><input type="checkbox" name="groups[]" value="<?= e($g['group_key']) ?>" form="bulk-review"> Select</label>
        <?php endif; ?>
        <p class="font-mono text-lg"><?= e(Money::format((int) $g['amount'], true)) ?></p>
      </div>
    </div>

    <?php if ($pending): ?>
      <form method="post" action="<?= e(url('/admin/payments/review')) ?>" class="mt-3 flex flex-wrap items-end gap-2">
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

<section id="credit" aria-labelledby="credit-heading" class="mt-10">
  <h2 id="credit-heading" class="mb-1 text-xl font-bold text-bank-navy">Record a payment to a customer</h2>
  <p class="mb-4 text-sm text-gray-700">Record a confirmed incoming payment. It is added to the approval queue above and posts only after an administrator approves it. Bulk credits add the same amount to every approved customer's checking account.</p>
  <?php if (($creditAccounts ?? []) === []): ?>
    <p class="rounded bg-white p-4 text-sm shadow-panel">There are no active customer accounts to credit.</p>
  <?php else: ?>
    <form method="post" action="<?= e(url('/admin/credits')) ?>" class="space-y-3 rounded bg-white p-4 shadow-panel" data-credit-form>
      <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
      <label class="block text-sm font-semibold">Recipient
        <select name="recipient" required class="mt-1 w-full rounded border border-bank-line px-3 py-2">
          <option value="" disabled selected>Select a customer account</option>
          <option value="ALL_CUSTOMERS">All approved customers · checking accounts (bulk)</option>
          <?php foreach ($creditAccounts as $ca): ?>
            <option value="<?= (int) $ca['id'] ?>"><?= e($ca['first_name'] . ' ' . $ca['last_name']) ?> — <?= e($ca['name']) ?> · <?= e(str_replace('_', ' ', (string) $ca['type'])) ?> · <?= e(substr((string) $ca['account_number'], -4)) ?></option>
          <?php endforeach; ?>
        </select>
      </label>
      <div class="grid gap-3 sm:grid-cols-2">
        <label class="block text-sm font-semibold">Payment method
          <select name="paymentMethod" required class="mt-1 w-full rounded border border-bank-line px-3 py-2">
            <option value="ACH">ACH</option>
            <option value="WIRE">Wire</option>
          </select>
        </label>
        <label class="block text-sm font-semibold">Amount (USD)
          <input name="amount" required inputmode="decimal" placeholder="250.00" class="mt-1 w-full rounded border border-bank-line px-3 py-2">
        </label>
        <label class="block text-sm font-semibold">Payment from (individual or organization)
          <input name="senderName" required minlength="2" maxlength="65" autocomplete="off" class="mt-1 w-full rounded border border-bank-line px-3 py-2">
        </label>
        <label class="block text-sm font-semibold">Source bank (optional)
          <input name="sourceName" maxlength="80" autocomplete="off" class="mt-1 w-full rounded border border-bank-line px-3 py-2">
        </label>
        <label class="block text-sm font-semibold">Source account last four (optional)
          <input name="sourceLast4" inputmode="numeric" pattern="[0-9]{4}" maxlength="4" autocomplete="off" class="mt-1 w-full rounded border border-bank-line px-3 py-2">
        </label>
        <label class="block text-sm font-semibold">Date shown in account activity
          <input type="date" name="activityDate" value="<?= e($today) ?>" required class="mt-1 w-full rounded border border-bank-line px-3 py-2">
        </label>
      </div>
      <label class="flex items-start gap-2 text-sm"><input type="checkbox" name="confirm" value="yes" required class="mt-0.5"> I confirmed these funds and details. This still needs approval.</label>
      <label class="flex items-start gap-2 text-sm"><input type="checkbox" name="bulkConfirm" value="yes" class="mt-0.5"> If bulk: I confirm the same amount goes to every approved customer's checking account.</label>
      <button class="rounded bg-bank-blue px-4 py-2 text-sm font-semibold text-white hover:bg-bank-blueDark">Submit for approval</button>
    </form>
  <?php endif; ?>
</section>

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
      <form method="post" action="<?= e(url('/admin/enrollment')) ?>" class="mt-3 grid gap-3 sm:grid-cols-[1fr_auto] sm:items-end">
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

<section id="linked" aria-labelledby="linked-heading" class="mt-10">
  <h2 id="linked-heading" class="mb-1 text-xl font-bold text-bank-navy">Linked accounts awaiting verification</h2>
  <p class="mb-4 text-sm text-gray-700">Start verification to create two simulated microdeposit amounts for the customer. While verification is in progress, the two amounts are shown here so you can share them with the customer. They are never written to the audit log or Telegram, and the challenge expires after 7 days. Five incorrect attempts lock the challenge.</p>
  <?php if (($externals ?? []) === []): ?>
    <p class="rounded bg-white p-4 text-sm shadow-panel">No linked accounts are waiting.</p>
  <?php endif; ?>
  <?php foreach (($externals ?? []) as $x): ?>
    <article class="mb-4 rounded bg-white p-4 shadow-panel" data-external-admin="<?= (int) $x['id'] ?>">
      <h3 class="font-semibold"><?= e($x['first_name'] . ' ' . $x['last_name']) ?> <span class="text-xs font-normal text-gray-500"><?= e($x['email']) ?></span></h3>
      <p class="text-sm"><?= e($x['nickname']) ?> · <?= e($x['institution_name']) ?> · <?= e(ucfirst(strtolower((string) $x['account_type']))) ?> · •••• <?= e($x['account_mask']) ?></p>
      <p class="text-xs text-gray-500">Status: <?= e($x['status'] === 'CHALLENGE_ACTIVE' ? 'Verification in progress' : 'Waiting for review') ?><?php if ($x['status'] === 'CHALLENGE_ACTIVE'): ?> · attempts used <?= (int) $x['microdeposit_attempts'] ?> of 5<?php endif; ?></p>
      <?php if ($x['status'] === 'CHALLENGE_ACTIVE'): ?>
      <p class="mt-2 text-sm font-semibold" data-microdeposit-amounts>Share with the customer: <?= e(\Fmb\Money::format((int) $x['microdeposit_amount1'])) ?> and <?= e(\Fmb\Money::format((int) $x['microdeposit_amount2'])) ?></p>
      <?php endif; ?>
      <form method="post" action="<?= e(url('/admin/external')) ?>" class="mt-3 flex flex-wrap gap-3">
        <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
        <input type="hidden" name="externalAccountId" value="<?= (int) $x['id'] ?>">
        <?php if ($x['status'] === 'PENDING_APPROVAL'): ?>
          <button name="decision" value="issue" class="rounded bg-bank-blue px-3 py-2 text-sm font-semibold text-white hover:bg-bank-blueDark">Start verification (simulated)</button>
        <?php endif; ?>
        <button name="decision" value="reject" class="rounded border border-bank-red px-3 py-2 text-sm font-semibold text-bank-redDark hover:bg-red-50">Reject</button>
      </form>
    </article>
  <?php endforeach; ?>
</section>

<section id="products" aria-labelledby="products-heading" class="mt-10">
  <h2 id="products-heading" class="mb-1 text-xl font-bold text-bank-navy">Product applications awaiting review</h2>
  <p class="mb-4 text-sm text-gray-700">Approving creates the account (and, for card products, the card) on the customer's accounts. Choose whether to add the standard generated history first; the history is simulated and labelled as such.</p>
  <?php if (($productApps ?? []) === []): ?>
    <p class="rounded bg-white p-4 text-sm shadow-panel">No product applications are waiting.</p>
  <?php endif; ?>
  <?php foreach (($productApps ?? []) as $app): $product = \Fmb\Products::byCode((string) $app['product_code']); ?>
    <article class="mb-4 rounded bg-white p-4 shadow-panel" data-application-admin="<?= (int) $app['id'] ?>">
      <h3 class="font-semibold"><?= e($app['first_name'] . ' ' . $app['last_name']) ?> <span class="text-xs font-normal text-gray-500"><?= e($app['email']) ?></span></h3>
      <p class="text-sm"><?= e($product['name'] ?? $app['product_code']) ?><?php if (!empty($app['nickname'])): ?> · <?= e($app['nickname']) ?><?php endif; ?></p>
      <form method="post" action="<?= e(url('/admin/products')) ?>" class="mt-3 flex flex-wrap items-end gap-3">
        <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
        <input type="hidden" name="applicationId" value="<?= (int) $app['id'] ?>">
        <?php if (($product['kind'] ?? '') !== 'DEBIT_CARD'): ?>
          <fieldset class="text-sm">
            <legend class="mb-1 font-semibold">Generated history</legend>
            <label class="mr-3"><input type="radio" name="historyChoice" value="include"> Include (simulated)</label>
            <label><input type="radio" name="historyChoice" value="none" checked> None</label>
          </fieldset>
        <?php endif; ?>
        <button name="decision" value="approve" class="rounded bg-bank-blue px-3 py-2 text-sm font-semibold text-white hover:bg-bank-blueDark">Approve</button>
        <button name="decision" value="reject" class="rounded border border-bank-red px-3 py-2 text-sm font-semibold text-bank-redDark hover:bg-red-50">Reject</button>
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
                <form method="post" action="<?= e(url('/admin/customers/history')) ?>">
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
