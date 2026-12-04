<?php
/**
 * Admin workspace (src/app/(app)/admin/page.tsx). The view comes from ?view=; each view shows its own panels.
 * @var array $groups @var array $scheduledGroups @var int $postingErrors @var string $mode @var string $q @var string $view @var string $filter
 * @var array $summary @var int $pendingTotal @var string $telegramMode @var ?string $heartbeat @var array $earliest @var ?array $notice
 * @var string $csrf @var string $adminEmail @var int $customerId @var array $selectedCustomers @var array $selectedAccounts
 * @var array $enrollments @var array $customers @var array $creditAccounts @var array $externals @var array $productApps
 */
use Fmb\BusinessCalendar;
use Fmb\Csrf;
use Fmb\Money;

$isRealLife = $mode === 'REAL_LIFE';
$methodLabel = ['ACH' => 'ACH', 'WIRE' => 'Wire', 'BILL_PAY' => 'Bill pay', 'MOBILE_DEPOSIT' => 'Mobile deposit', 'CARD' => 'Card', 'INTERNAL' => 'Internal', 'QUICK_PAY' => 'Quick Pay'];
$sections = [
    ['id' => 'overview', 'label' => 'Overview'],
    ['id' => 'approvals', 'label' => 'Approvals'],
    ['id' => 'customers', 'label' => 'Customers'],
    ['id' => 'scheduled', 'label' => 'Scheduled payments'],
    ['id' => 'bulk', 'label' => 'Bulk payments'],
    ['id' => 'telegram', 'label' => 'Telegram & worker'],
];
$sectionHref = static function (string $id) use ($customerId): string {
    if ($id === 'telegram') {
        return url('/admin/telegram');
    }
    return url('/admin?view=' . $id . ($customerId > 0 && $id === 'customers' ? '&customer=' . $customerId : ''));
};
$filters = ['all' => 'All', 'payments' => 'Transactions', 'enrollments' => 'Enrollments', 'products' => 'Account & card applications', 'external' => 'External accounts'];
$telegramLabel = $telegramMode === 'mock' ? 'local simulator' : ($telegramMode === 'live' ? 'configured' : 'not configured');
$heartbeatLabel = $heartbeat !== null && $heartbeat !== ''
    ? BusinessCalendar::formatEastern(new DateTimeImmutable((string) $heartbeat, new DateTimeZone('UTC')))
    : 'not yet';
$showPayments = $view === 'approvals' && in_array($filter, ['all', 'payments'], true);
$showEnrollments = $view === 'approvals' && in_array($filter, ['all', 'enrollments'], true);
$showProducts = $view === 'approvals' && in_array($filter, ['all', 'products'], true);
$showExternal = $view === 'approvals' && in_array($filter, ['all', 'external'], true);
?>
<div data-admin-mode="<?= e($mode) ?>" class="space-y-6 rounded-lg border-2 p-3 sm:p-5 <?= $isRealLife ? 'border-teal-600 bg-teal-50' : 'border-gray-200 bg-white' ?>">
<?= \Fmb\Ui::pageHeader('Admin workspace', 'Signed in as ' . $adminEmail . ' · ' . $pendingTotal . ' item' . ($pendingTotal === 1 ? '' : 's') . ' awaiting review') ?>

<?php if (!empty($notice)): ?>
  <div role="status" class="mb-4 rounded border px-4 py-3 text-sm <?= $notice['error'] ? 'border-bank-red bg-red-50 text-bank-redDark' : 'border-teal-600 bg-teal-50 text-teal-900' ?>"><?= e($notice['text']) ?></div>
<?php endif; ?>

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
<div class="<?= $view === 'overview' ? 'grid' : 'hidden' ?> grid-cols-2 gap-3 lg:grid-cols-4" data-testid="admin-summary">
  <?php foreach ($summary as $item): ?>
    <a href="<?= e(url($item['href'])) ?>" class="block border border-gray-300 bg-white px-4 py-3 shadow-panel hover:border-bank-navy">
      <p class="text-[10px] font-bold uppercase tracking-wide text-gray-500"><?= e($item['label']) ?></p>
      <p class="mt-1 text-[26px] font-bold leading-none tabular-nums <?= $item['count'] > 0 ? 'text-bank-navy' : 'text-gray-400' ?>"><?= (int) $item['count'] ?></p>
      <p class="mt-1.5 text-[10.5px] text-gray-500"><?= $item['count'] > 0 ? 'Needs review' : 'All clear' ?></p>
    </a>
  <?php endforeach; ?>
</div>

<nav aria-label="Admin sections" class="sticky top-0 z-10 rounded border border-gray-300 bg-white p-2 shadow-panel">
  <label class="block text-xs font-bold text-bank-navy md:hidden">Admin section
    <select aria-label="Admin section" data-admin-section-select class="mt-1 block w-full rounded border p-2">
      <?php foreach ($sections as $sec): ?>
        <option value="<?= e($sectionHref($sec['id'])) ?>" <?= $view === $sec['id'] ? 'selected' : '' ?>><?= e($sec['label']) ?></option>
      <?php endforeach; ?>
    </select>
  </label>
  <div class="hidden flex-wrap gap-1 md:flex">
    <?php foreach ($sections as $sec): $active = $view === $sec['id']; ?>
      <a href="<?= e($sectionHref($sec['id'])) ?>" <?= $active ? 'aria-current="page"' : '' ?> class="rounded px-3 py-2 text-xs font-semibold <?= $active ? 'bg-bank-navy text-white' : 'text-bank-navy hover:bg-bank-sand' ?>"><?= e($sec['label']) ?></a>
    <?php endforeach; ?>
  </div>
</nav>

<?php if ($view === 'overview'): ?>
  <div class="grid gap-4 md:grid-cols-2">
    <?= \Fmb\Ui::panel('Review requests', '<p class="text-sm text-gray-600">' . (int) $pendingTotal . ' requests need attention. Review payments, enrollments, product applications and linked external accounts in one focused queue.</p><a href="' . e(url('/admin?view=approvals')) . '" class="mt-4 inline-block text-sm font-bold text-bank-link underline">Open approvals →</a>') ?>
    <?= \Fmb\Ui::panel('Manage a customer', '<p class="text-sm text-gray-600">Find a customer, review their accounts, record a direct payment, or manage access. Only the selected customer\'s controls are shown.</p><a href="' . e(url('/admin?view=customers')) . '" class="mt-4 inline-block text-sm font-bold text-bank-link underline">Find a customer →</a>') ?>
    <?= \Fmb\Ui::panel('Scheduled payments', '<p class="text-sm text-gray-600">' . count($scheduledGroups) . ' payments processing. ' . (int) $postingErrors . ' entries need attention.</p><a href="' . e(url('/admin?view=scheduled')) . '" class="mt-4 inline-block text-sm font-bold text-bank-link underline">View schedule →</a>') ?>
    <?= \Fmb\Ui::panel('Automation status', '<p class="text-sm text-gray-600">Telegram: ' . e($telegramLabel) . '. Worker last ran: ' . e($heartbeatLabel) . '.</p><a href="' . e(url('/admin/telegram')) . '" class="mt-4 inline-block text-sm font-bold text-bank-link underline">Telegram &amp; worker →</a>') ?>
  </div>
<?php endif; ?>

<?php if ($view === 'customers'): ?>
  <div class="border-b border-gray-300 pb-2 pt-3">
    <h2 class="text-[18px] font-bold text-bank-navy">Customers &amp; security</h2>
    <p class="mt-0.5 text-[11.5px] text-gray-500">Lock access, pause generated history and reset authenticators.</p>
  </div>
  <section aria-label="Customer selection" class="relative rounded border border-gray-300 bg-white p-4 shadow-panel">
    <form method="get" action="<?= e(url('/admin')) ?>">
      <input type="hidden" name="view" value="customers">
      <label for="customer-search" class="block text-sm font-bold text-bank-navy">Find a customer</label>
      <p class="mb-2 mt-1 text-xs text-gray-500">Select a customer to manage their accounts.</p>
      <div class="flex gap-2">
        <select id="customer-search" data-admin-customer-select name="customer" class="w-full rounded border border-gray-300 px-3 py-2.5 text-sm">
          <option value="">Choose a customer</option>
          <?php foreach ($customers as $c): ?>
            <option value="<?= (int) $c['id'] ?>" <?= (int) $c['id'] === $customerId ? 'selected' : '' ?>><?= e($c['first_name'] . ' ' . $c['last_name'] . ' · ' . $c['email']) ?></option>
          <?php endforeach; ?>
        </select>
        <button class="rounded border border-bank-navy px-4 text-sm font-semibold text-bank-navy">Open</button>
      </div>
      <?php if (($selectedCustomers ?? []) !== []): $sc = $selectedCustomers[0]; ?>
        <p class="mt-3 text-xs text-gray-600">Managing <strong><?= e($sc['first_name'] . ' ' . $sc['last_name']) ?></strong> · <?= e($sc['email']) ?></p>
      <?php endif; ?>
    </form>
  </section>

  <?php if ($customerId > 0 && $selectedAccounts !== []): ?>
    <?php
      $accountCards = '';
      foreach ($selectedAccounts as $a) {
          $accountCards .= '<a href="' . e(url('/admin?view=customers&customer=' . $customerId . '&account=' . (int) $a['id'])) . '" class="rounded border p-3 text-xs"><strong class="block text-bank-navy">' . e($a['name']) . ' · •••• ' . e(substr((string) $a['account_number'], -4)) . '</strong><span class="mt-1 block text-gray-500">' . e($a['status']) . ' · Posted balance ' . e(Money::format((int) $a['balance'])) . '</span></a>';
      }
    ?>
    <?= \Fmb\Ui::panel('Customer accounts', '<div class="grid gap-3 sm:grid-cols-2">' . $accountCards . '</div>', '', 'p-4') ?>
  <?php endif; ?>

  <?php
    $accessBody = '';
    if (($selectedCustomers ?? []) === []) {
        $accessBody = '<div class="px-5 py-6 text-center text-[11px] text-gray-500">No approved customers to manage.</div>';
    } else {
        $c = $selectedCustomers[0];
        $paused = (int) $c['history_paused'] === 1;
        $locked = (int) $c['access_locked'] === 1;
        $csrfField = '<input type="hidden" name="_csrf" value="' . e($csrf) . '">';
        $accessBody = '<article class="px-4 py-4 sm:px-5" data-customer="' . (int) $c['id'] . '" data-account-count="' . (int) $c['account_count'] . '" data-history-rows="' . (int) $c['history_rows'] . '">'
            . '<div class="flex flex-wrap items-start justify-between gap-3"><div>'
            . '<p class="text-[12.5px] font-bold text-gray-900">' . e($c['first_name'] . ' ' . $c['last_name']) . ' · ' . e($c['email']) . '</p>'
            . '<p class="mt-1 flex flex-wrap gap-1.5 text-[10px]">'
            . '<span class="border px-1.5 py-0.5 font-bold uppercase ' . ($paused ? 'border-amber-300 bg-amber-50 text-amber-900' : 'border-emerald-200 bg-emerald-50 text-emerald-900') . '">History ' . ($paused ? 'paused' : 'running') . '</span>'
            . '<span class="border px-1.5 py-0.5 font-bold uppercase ' . ($locked ? 'border-red-300 bg-red-50 text-red-900' : 'border-gray-200 bg-gray-50 text-gray-700') . '">' . ($locked ? 'Locked' : 'Access open') . '</span>'
            . '</p>'
            . ($locked && trim((string) $c['lock_reason']) !== '' ? '<p class="mt-2 max-w-xl text-[11px] leading-relaxed text-gray-700">Lock reason: ' . e($c['lock_reason']) . '</p>' : '')
            . '</div>'
            . '<form method="post" action="' . e(url('/admin/customers/history')) . '">' . $csrfField
            . '<input type="hidden" name="userId" value="' . (int) $c['id'] . '"><input type="hidden" name="paused" value="' . ($paused ? 'no' : 'yes') . '">'
            . '<button class="h-8 rounded border border-gray-400 bg-white px-3 text-[12px] font-semibold text-bank-navy hover:bg-gray-50">' . ($paused ? 'Resume history' : 'Pause history') . '</button></form>'
            . '</div>';
        if ($locked) {
            $accessBody .= '<form method="post" action="' . e(url('/admin/customers/unlock')) . '" class="mt-3">' . $csrfField
                . '<input type="hidden" name="userId" value="' . (int) $c['id'] . '">'
                . '<button class="h-8 rounded bg-bank-navy px-3 text-[12px] font-semibold text-white hover:bg-bank-navyDark">Unlock account</button></form>';
        } else {
            $accessBody .= '<form method="post" action="' . e(url('/admin/customers/lock')) . '" class="mt-3 space-y-2">' . $csrfField
                . '<input type="hidden" name="userId" value="' . (int) $c['id'] . '">'
                . '<label class="block text-[12px] font-semibold text-bank-navy">Lockout reason<textarea name="lockReason" required minlength="8" maxlength="280" placeholder="Suspicious login attempts from an unrecognized device." class="mt-1 block w-full rounded border border-gray-300 px-3 py-2 text-sm"></textarea></label>'
                . '<label class="flex items-start gap-2 text-[10.5px] leading-relaxed text-gray-600"><input type="checkbox" name="confirm" value="yes" required class="mt-0.5 h-3.5 w-3.5">Lock this customer out of online banking. They will see this reason at sign-in.</label>'
                . '<button class="h-8 rounded border border-gray-400 bg-white px-3 text-[12px] font-semibold text-bank-navy hover:bg-gray-50">Lock account</button></form>';
        }
        $accessBody .= '</article>';
    }
  ?>
  <?= \Fmb\Ui::panel('Customer access & generated history' . ($customerId > 0 ? ' · ' . count($selectedCustomers) : ''), $accessBody, '', 'p-0') ?>
<?php endif; ?>

<?php if ($view === 'scheduled'): ?>
  <div class="border-b border-gray-300 pb-2 pt-3">
    <h2 class="text-[18px] font-bold text-bank-navy">Scheduled payments</h2>
    <p class="mt-0.5 text-[11.5px] text-gray-500">Eastern Time · business days only. Balances change only after successful posting. Overdue entries are retried automatically by the worker.</p>
  </div>
  <?php if ($scheduledGroups === []): ?>
    <?= \Fmb\Ui::panel('All clear', '<p class="text-sm text-gray-500">No payments are waiting to post.</p>') ?>
  <?php endif; ?>
  <?php foreach ($scheduledGroups as $g):
      $when = $g['scheduled_for'] ? BusinessCalendar::formatEastern(new DateTimeImmutable((string) $g['scheduled_for'], new DateTimeZone('UTC'))) : 'not set';
      $body = '<p class="text-sm">' . e(Money::format((int) $g['amount'], true)) . ' · ' . e($g['description']) . '</p>'
            . '<p class="mt-1 text-xs text-gray-500">Processing · posts ' . e($when) . '</p>'
            . (!empty($g['posting_error']) ? '<p class="mt-2 text-xs font-semibold text-bank-redDark">Posting needs attention. The worker will retry.</p>' : '');
  ?>
    <?= \Fmb\Ui::panel($g['customer_name'] . ' · ' . $g['customer_email'], $body, '', 'p-4') ?>
  <?php endforeach; ?>
<?php endif; ?>

<?php if ($view === 'approvals'): ?>
  <div class="border-b border-gray-300 pb-2 pt-3">
    <h2 class="text-[18px] font-bold text-bank-navy">Approvals</h2>
    <p class="mt-0.5 text-[11.5px] text-gray-500"><?= $isRealLife ? 'Real-life mode: customer payments follow the approved posting schedule. Direct admin payments and non-payment approvals are immediate.' : 'Normal mode: new approvals take effect immediately. Existing scheduled payments keep their approved dates.' ?></p>
  </div>
  <nav aria-label="Approval filters" class="mt-3 flex flex-wrap gap-2">
    <?php foreach ($filters as $fid => $flabel): $on = $filter === $fid; ?>
      <a href="<?= e(url('/admin?view=approvals&filter=' . $fid)) ?>" <?= $on ? 'aria-current="page"' : '' ?> class="rounded px-3 py-2 text-xs font-semibold <?= $on ? 'bg-bank-navy text-white' : 'text-bank-navy hover:bg-bank-sand' ?>"><?= e($flabel) ?></a>
    <?php endforeach; ?>
  </nav>
<?php endif; ?>

<?php if ($showPayments): ?>
<h2 id="payments" class="mb-1 text-xl font-bold text-bank-navy">Transactions needing review</h2>
<p class="mb-4 text-sm text-gray-700">
  <?php if ($isRealLife): ?>
    <strong>Real-life mode:</strong> approved customer payments are scheduled for the posting day you choose. Balances do not change until that day.
  <?php else: ?>
    <strong>Normal mode:</strong> approving a customer payment posts it immediately.
  <?php endif; ?>
  Direct admin credits always post immediately when approved.
</p>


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

<?php endif; ?>
<?php if ($showEnrollments): ?>
<section id="enrollments" aria-labelledby="enrollments-heading" class="mt-10">
  <h2 id="enrollments-heading" class="mb-1 text-xl font-bold text-bank-navy">Enrollment applications · <?= count($enrollments ?? []) ?></h2>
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

<?php endif; ?>
<?php if ($showExternal): ?>
<section id="linked" aria-labelledby="linked-heading" class="mt-10">
  <h2 id="linked-heading" class="mb-1 text-xl font-bold text-bank-navy">External-account review and verification</h2>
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

<?php endif; ?>
<?php if ($showProducts): ?>
<section id="products" aria-labelledby="products-heading" class="mt-10">
  <h2 id="products-heading" class="mb-1 text-xl font-bold text-bank-navy">Account and card applications · <?= count($productApps ?? []) ?></h2>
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

<?php endif; ?>
<?php if ($view === 'bulk'): ?>
  <div class="border-b border-gray-300 pb-2 pt-3">
    <h2 class="text-[18px] font-bold text-bank-navy">Payments</h2>
    <p class="mt-0.5 text-[11.5px] text-gray-500">Record a confirmed payment to one or all customers. It still needs approval before it posts.</p>
  </div>
<?php endif; ?>
<?php if ($view === 'bulk'): ?>
<section id="credit" aria-labelledby="credit-heading" class="mt-10">
  <h2 id="credit-heading" class="mb-1 text-xl font-bold text-bank-navy">Send a payment to customer(s)</h2>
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

<?php endif; ?>
</div>
