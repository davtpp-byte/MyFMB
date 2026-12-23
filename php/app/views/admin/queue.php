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
    ['id' => 'enroll', 'label' => 'Enroll customer'],
    ['id' => 'administrators', 'label' => 'Administrators'],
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
<section aria-label="Current approval mode" data-admin-mode="<?= e($mode) ?>" class="rounded-lg border-2 p-4 sm:p-5 <?= $isRealLife ? 'border-teal-700 bg-teal-100' : 'border-gray-300 bg-white' ?>">
  <div class="mb-3 flex flex-wrap items-center justify-between gap-2">
    <h2 class="text-base font-bold <?= $isRealLife ? 'text-teal-950' : 'text-bank-navy' ?>"><?= $isRealLife ? 'Real-life mode · Scheduled customer payments' : 'Normal mode · Immediate posting on approval' ?></h2>
    <span class="rounded border bg-white px-2 py-1 text-[10px] font-bold uppercase text-gray-600">Your browser session only</span>
  </div>
  <form method="post" action="<?= e(url('/admin/mode')) ?>">
    <input type="hidden" name="_csrf" value="<?= e(Csrf::token()) ?>">
    <div role="group" aria-label="Admin experience" class="flex flex-wrap gap-2">
      <button type="submit" name="mode" value="NORMAL" aria-pressed="<?= $isRealLife ? 'false' : 'true' ?>" class="rounded border-2 px-4 py-2 text-sm font-bold disabled:opacity-50 <?= $isRealLife ? 'border-gray-400 bg-white text-bank-navy' : 'border-bank-navy bg-bank-navy text-white' ?>">Normal mode</button>
      <button type="submit" name="mode" value="REAL_LIFE" aria-pressed="<?= $isRealLife ? 'true' : 'false' ?>" class="rounded border-2 px-4 py-2 text-sm font-bold disabled:opacity-50 <?= $isRealLife ? 'border-teal-900 bg-teal-900 text-white' : 'border-teal-700 bg-white text-teal-900' ?>">Real-life mode</button>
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
    <form method="get" action="<?= e(url('/admin')) ?>" class="mb-4 flex flex-wrap items-end gap-2">
      <input type="hidden" name="view" value="customers">
      <label class="min-w-[220px] flex-1 text-sm font-bold text-bank-navy">Search customers
        <input type="search" name="q" value="<?= e($searchQuery) ?>" maxlength="120" placeholder="Name, email or username" class="mt-1 w-full rounded border border-gray-300 px-3 py-2 text-sm font-normal">
      </label>
      <button class="rounded bg-bank-blue px-4 py-2 text-sm font-semibold text-white hover:bg-bank-blueDark">Search</button>
    </form>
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

  <?php if ($searchQuery !== ''): ?>
    <section aria-label="Customer matches" class="mt-3 rounded border border-gray-300 bg-white shadow-panel">
      <?php if ($customerMatches === []): ?>
        <p class="px-4 py-4 text-sm text-gray-500">No approved customers match "<?= e($searchQuery) ?>".</p>
      <?php else: ?>
        <ul class="divide-y divide-gray-200">
          <?php foreach (array_slice($customerMatches, 0, 30) as $cm): ?>
            <li><a href="<?= e(url('/admin?view=customers&customer=' . (int) $cm['id'])) ?>" class="block px-4 py-3 text-sm hover:bg-bank-sand"><strong><?= e($cm['first_name'] . ' ' . $cm['last_name']) ?></strong> · <?= e($cm['email']) ?><?php if (!empty($cm['username'])): ?> · <?= e($cm['username']) ?><?php endif; ?></a></li>
          <?php endforeach; ?>
        </ul>
        <?php if (count($customerMatches) > 30): ?><p class="px-4 py-2 text-xs text-gray-500">Showing the first 30 matches. Refine the search to narrow the list.</p><?php endif; ?>
      <?php endif; ?>
    </section>
  <?php endif; ?>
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

  <div class="mt-6 border-b border-gray-300 pb-2 pt-3">
    <h2 class="text-[18px] font-bold text-bank-navy">Authenticator management · <?= count($authenticatorUsers) ?></h2>
  </div>
  <div class="rounded border border-gray-300 bg-white shadow-panel">
    <?php if ($authenticatorUsers === []): ?>
      <div class="px-5 py-6 text-center text-[11px] text-gray-500">No enrolled authenticators need management.</div>
    <?php else: ?>
      <?php foreach ($authenticatorUsers as $au): ?>
        <article class="flex flex-wrap items-center justify-between gap-3 border-b border-gray-200 px-4 py-3 sm:px-5">
          <div>
            <p class="text-[12px] font-bold text-gray-900"><?= e($au['first_name'] . ' ' . $au['last_name']) ?> · <?= e($au['email']) ?></p>
            <p class="mt-0.5 text-[10px] text-gray-500"><?= $au['role'] === 'ADMIN' ? 'Administrator' : 'Customer' ?> · one authenticator enrolled</p>
          </div>
          <form method="post" action="<?= e(url('/admin/authenticator/reset')) ?>" class="flex flex-wrap items-center gap-2">
            <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
            <input type="hidden" name="userId" value="<?= (int) $au['id'] ?>">
            <label class="flex items-center gap-1.5 text-[9.5px] text-gray-600">
              <input type="checkbox" name="confirm" value="yes" required class="h-3.5 w-3.5 accent-[#b3202e]"> Reset after verifying request
            </label>
            <button class="h-8 rounded border border-gray-400 bg-white px-3 text-[12px] font-semibold text-bank-navy hover:bg-gray-50">Reset authenticator</button>
          </form>
        </article>
      <?php endforeach; ?>
    <?php endif; ?>
    <div class="border-t border-gray-200 bg-gray-50 px-4 py-2.5 text-[10px] leading-relaxed text-gray-600">There is no email or SMS recovery code. After a reset, the user must enroll a new authenticator at next sign-in.</div>
  </div>

  <?php if ($customerId > 0): ?>
    <?php $holdAccounts = \Fmb\AccountHolds::accountsFor($customerId); ?>
    <div class="mt-6 border-b border-gray-300 pb-2 pt-3">
      <h2 class="text-[18px] font-bold text-bank-navy">Outgoing-funds hold</h2>
      <p class="mt-0.5 text-[11.5px] text-gray-500">Stops payments and transfers out of an account. The customer can still sign in and receive credits. There is no automatic expiry.</p>
    </div>
    <div class="rounded border border-gray-300 bg-white p-4 shadow-panel sm:p-5">
      <?php if ($holdAccounts === []): ?>
        <p class="text-[11px] text-gray-500">This customer has no accounts.</p>
      <?php else: ?>
        <ul class="mb-4 space-y-1 text-[12px]">
          <?php foreach ($holdAccounts as $ha): ?>
            <li class="flex flex-wrap items-center justify-between gap-2 border-b border-gray-100 py-1.5">
              <span><?= e($ha['name']) ?> · ••••<?= e(substr($ha['account_number'], -4)) ?></span>
              <span class="font-semibold <?= $ha['held'] ? 'text-bank-red' : 'text-gray-600' ?>"><?= $ha['held'] ? 'Outgoing payments on hold' : 'Active' ?></span>
              <?php if ($ha['held']): $shown = \Fmb\AccountHolds::activeHold($ha['id']); ?>
                <span class="w-full text-[11px] text-gray-600">Customer-visible reason: <?= e($shown['reason'] ?? '') ?></span>
              <?php endif; ?>
            </li>
          <?php endforeach; ?>
        </ul>

        <form method="post" action="<?= e(url('/admin/holds/place')) ?>" class="space-y-3" data-hold-form>
          <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
          <input type="hidden" name="customerId" value="<?= (int) $customerId ?>">
          <input type="hidden" name="accountSet" value="<?= e(\Fmb\AccountHolds::fingerprint(array_column($holdAccounts, 'id'))) ?>">
          <fieldset class="space-y-2 text-[12px]">
            <legend class="mb-1 text-xs font-bold text-bank-navy">Apply to</legend>
            <label class="flex items-center gap-2"><input type="radio" name="scope" value="single" checked class="accent-[#b3202e]">
              <span>One account:</span>
              <select name="accountId" class="rounded border border-gray-300 p-1.5 text-[12px]">
                <?php foreach ($holdAccounts as $ha): ?>
                  <option value="<?= (int) $ha['id'] ?>" <?= (int) $ha['id'] === $selectedAccountId ? 'selected' : '' ?>><?= e($ha['name']) ?> · ••••<?= e(substr($ha['account_number'], -4)) ?></option>
                <?php endforeach; ?>
              </select>
            </label>
            <label class="flex items-center gap-2"><input type="radio" name="scope" value="all" class="accent-[#b3202e]"> All this customer's accounts (<?= count($holdAccounts) ?> existing)</label>
          </fieldset>
          <div class="rounded border border-gray-200 bg-gray-50 p-2 text-[11px] text-gray-600">
            <p class="font-semibold text-gray-700">Preview: accounts that the "All" option would hold</p>
            <ul class="mt-1 list-inside list-disc">
              <?php foreach ($holdAccounts as $ha): ?>
                <li><?= e($ha['name']) ?> · ••••<?= e(substr($ha['account_number'], -4)) ?><?= $ha['held'] ? ' (already on hold, unchanged)' : '' ?></li>
              <?php endforeach; ?>
            </ul>
          </div>
          <label class="block text-xs font-bold text-bank-navy">Reason shown to the customer (1–1000 characters)
            <textarea name="holdReason" required maxlength="1000" rows="2" class="mt-1 block w-full rounded border border-gray-300 p-2 text-sm font-normal"></textarea>
          </label>
          <div class="grid gap-2 sm:grid-cols-2">
            <label class="block text-xs font-bold text-bank-navy">Your password
              <input type="password" name="password" required autocomplete="current-password" class="mt-1 block w-full rounded border border-gray-300 p-2 text-sm font-normal">
            </label>
            <label class="block text-xs font-bold text-bank-navy">Authenticator code (required unless you opted out of MFA)
              <input type="text" name="totpCode" inputmode="numeric" autocomplete="one-time-code" maxlength="6" class="mt-1 block w-full rounded border border-gray-300 p-2 text-sm font-normal">
            </label>
          </div>
          <label class="flex items-center gap-1.5 text-[11px] text-gray-700"><input type="checkbox" name="confirm" value="yes" required class="h-3.5 w-3.5 accent-[#b3202e]"> I confirm the outgoing-funds hold for the selected accounts.</label>
          <button class="h-9 rounded bg-[#b3202e] px-4 text-[12px] font-semibold text-white hover:bg-[#9a1c27]">Place hold</button>
        </form>

        <?php foreach ($holdAccounts as $ha): if (!$ha['held']) { continue; } ?>
          <?php $activeHold = \Fmb\AccountHolds::activeHold($ha['id']); ?>
          <form method="post" action="<?= e(url('/admin/holds/release')) ?>" class="mt-5 space-y-2 border-t border-gray-200 pt-4">
            <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
            <input type="hidden" name="customerId" value="<?= (int) $customerId ?>">
            <input type="hidden" name="accountId" value="<?= (int) $ha['id'] ?>">
            <p class="text-[12px] font-semibold text-gray-800">Release hold on <?= e($ha['name']) ?> · ••••<?= e(substr($ha['account_number'], -4)) ?></p>
            <p class="text-[11px] text-gray-500">Customer-visible reason: <?= e($activeHold['reason'] ?? '') ?></p>
            <?php $overdue = \Fmb\AccountHolds::overdueDebits((int) $ha['id']); ?>
            <?php if ($overdue !== []): ?>
              <div class="rounded border border-amber-400 bg-amber-50 p-2 text-[11px] text-amber-900">
                <p class="font-semibold">Warning: <?= count($overdue) ?> scheduled debit(s) on this account are already overdue. They will post at the next posting run after this hold is released.</p>
                <ul class="mt-1 list-inside list-disc">
                  <?php foreach ($overdue as $od): ?>
                    <li>Entry #<?= (int) $od['id'] ?>: <?= e(number_format(abs($od['amount']) / 100, 2)) ?> due <?= e(substr($od['scheduled_for'], 0, 10)) ?></li>
                  <?php endforeach; ?>
                </ul>
                <input type="hidden" name="overdueSet" value="<?= e(\Fmb\AccountHolds::fingerprint(array_column($overdue, 'id'))) ?>">
                <label class="mt-2 flex items-center gap-1.5"><input type="checkbox" name="overdueAck" value="yes" required class="h-3.5 w-3.5 accent-[#b3202e]"> I acknowledge these overdue debits and that they will post after release.</label>
              </div>
            <?php endif; ?>
            <label class="block text-xs font-bold text-bank-navy">Release remark (required, 1–1000 characters)
              <textarea name="holdRemark" required maxlength="1000" rows="2" class="mt-1 block w-full rounded border border-gray-300 p-2 text-sm font-normal"></textarea>
            </label>
            <div class="grid gap-2 sm:grid-cols-2">
              <label class="block text-xs font-bold text-bank-navy">Your password
                <input type="password" name="password" required autocomplete="current-password" class="mt-1 block w-full rounded border border-gray-300 p-2 text-sm font-normal">
              </label>
              <label class="block text-xs font-bold text-bank-navy">Authenticator code (required unless you opted out of MFA)
                <input type="text" name="totpCode" inputmode="numeric" autocomplete="one-time-code" maxlength="6" class="mt-1 block w-full rounded border border-gray-300 p-2 text-sm font-normal">
              </label>
            </div>
            <label class="flex items-center gap-1.5 text-[11px] text-gray-700"><input type="checkbox" name="confirm" value="yes" required class="h-3.5 w-3.5 accent-[#b3202e]"> I confirm releasing this hold.</label>
            <button class="h-9 rounded border border-gray-400 bg-white px-4 text-[12px] font-semibold text-bank-navy hover:bg-gray-50">Release hold</button>
          </form>
        <?php endforeach; ?>
      <?php endif; ?>
    </div>
  <?php endif; ?>

  <?php if ($customerId > 0): ?>
    <div class="mt-6 border-b border-gray-300 pb-2 pt-3">
      <h2 class="text-[18px] font-bold text-bank-navy">Account activity</h2>
      <p class="mt-0.5 text-[11.5px] text-gray-500">Review and remove entries from a customer account.</p>
    </div>
    <div class="rounded border border-gray-300 bg-white shadow-panel">
      <div class="border-b border-gray-100 px-4 py-3 sm:px-5">
        <p class="text-[11px] leading-relaxed text-gray-600">Remove a posted or pending entry from any customer account. Posted balances are rebuilt from what remains. Linked internal transfers and Quick Pay pairs are removed together.</p>
        <form method="get" action="<?= e(url('/admin')) ?>" class="mt-3 flex flex-wrap items-end gap-2">
          <input type="hidden" name="view" value="customers">
          <input type="hidden" name="customer" value="<?= (int) $customerId ?>">
          <label class="min-w-[260px] flex-1 text-xs font-bold text-bank-navy">Customer account
            <select name="account" required class="mt-1 block w-full rounded border border-gray-300 p-2 text-sm font-normal">
              <option value="" disabled <?= $selectedAccountId > 0 ? '' : 'selected' ?>>Select an account</option>
              <?php foreach ($selectedAccounts as $sa): ?>
                <option value="<?= (int) $sa['id'] ?>" <?= (int) $sa['id'] === $selectedAccountId ? 'selected' : '' ?>><?= e($sa['name']) ?> · <?= e(\Fmb\Overview::accountTypeLabel((string) $sa['type'])) ?> · <?= e(substr((string) $sa['account_number'], -4)) ?></option>
              <?php endforeach; ?>
            </select>
          </label>
          <button class="rounded bg-bank-navy px-4 py-2 text-sm font-semibold text-white hover:bg-bank-navyDark">View activity</button>
        </form>
      </div>
      <?php if ($selectedAccountId <= 0): ?>
        <p class="px-5 py-6 text-center text-[11px] text-gray-500">Choose an account to review and delete activity.</p>
      <?php elseif ($activityRows === []): ?>
        <p class="px-5 py-6 text-center text-[11px] text-gray-500">No activity on this account.</p>
      <?php else: ?>
        <form method="post" action="<?= e(url('/admin/activity/delete')) ?>" data-activity-form>
          <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
          <input type="hidden" name="customerId" value="<?= (int) $customerId ?>">
          <input type="hidden" name="accountId" value="<?= (int) $selectedAccountId ?>">
          <div class="flex flex-wrap items-center gap-2 border-b border-gray-100 bg-gray-50 px-4 py-2 text-[11px] sm:px-5">
            <button type="button" data-activity-select-all class="h-7 rounded border border-gray-400 bg-white px-2.5 font-semibold text-bank-navy hover:bg-gray-50">Select all shown</button>
            <button type="button" data-activity-clear class="h-7 rounded border border-gray-400 bg-white px-2.5 font-semibold text-bank-navy hover:bg-gray-50">Clear</button>
            <span data-activity-count aria-live="polite" class="text-gray-600">0 selected</span>
          </div>
          <?php foreach ($activityRows as $row): ?>
            <label class="flex cursor-pointer items-start gap-3 border-b border-gray-100 px-4 py-3 sm:px-5">
              <input type="checkbox" name="transactionIds[]" value="<?= (int) $row['id'] ?>" data-activity-check class="mt-1 h-3.5 w-3.5 accent-[#b3202e]">
              <span class="min-w-0 flex-1">
                <span class="block text-[12px] font-semibold text-gray-900"><?= e(\Fmb\Ledger::description($row['description'])) ?></span>
                <span class="mt-0.5 block text-[10.5px] text-gray-500">
                  <?= e(\Fmb\Ledger::dateTime((string) $row['created_at'])) ?> · <?= e(str_replace('_', ' ', (string) $row['status'])) ?> · <?= e(\Fmb\Money::format((int) $row['amount'], true)) ?>
                  <?php if (!empty($row['counterparty'])): ?> · <?= e((string) \Fmb\Ledger::counterparty($row['counterparty'])) ?><?php endif; ?>
                </span>
              </span>
            </label>
          <?php endforeach; ?>
          <div class="flex flex-wrap items-center justify-between gap-3 px-4 py-3 sm:px-5">
            <label class="flex items-center gap-1.5 text-[11px] text-gray-700">
              <input type="checkbox" name="confirm" value="yes" required class="h-3.5 w-3.5 accent-[#b3202e]"> I understand the selected entries will be removed and cannot be restored.
            </label>
            <button type="submit" data-activity-submit disabled class="h-9 rounded bg-[#b3202e] px-4 text-[12px] font-semibold text-white hover:bg-[#9a1c27] disabled:cursor-not-allowed disabled:opacity-50">Delete selected</button>
          </div>
        </form>
      <?php endif; ?>
    </div>
  <?php endif; ?>
<?php endif; ?>

<?php if ($view === 'scheduled'): ?>
  <div class="border-b border-gray-300 pb-2 pt-3">
    <h2 class="text-[18px] font-bold text-bank-navy">Scheduled payments</h2>
    <p class="mt-0.5 text-[11.5px] text-gray-500">Eastern Time · business days only. Balances change only after successful posting. Overdue entries are retried automatically by the worker.</p>
  </div>
  <?php if ($scheduledGroups === []): ?>
    <?= \Fmb\Ui::panel('All clear', '<p class="text-sm text-gray-500">No payments are waiting to post.</p>', '', 'p-5') ?>
  <?php endif; ?>
  <?php foreach ($scheduledGroups as $g):
      $when = $g['scheduled_for'] ? BusinessCalendar::formatEastern(new DateTimeImmutable((string) $g['scheduled_for'], new DateTimeZone('UTC'))) : 'date unavailable';
      $gMode = $g['approval_mode'] === 'REAL_LIFE' ? 'Real-life mode' : ($g['approval_mode'] === 'NORMAL' ? 'Normal mode' : '');
      $gMethod = $methodLabel[(string) ($g['payment_method'] ?? '')] ?? (string) ($g['payment_method'] ?? '');
      $body = '<div class="flex flex-wrap justify-between gap-3 text-sm"><strong>' . e(\Fmb\Money::format((int) $g['amount'], true)) . '</strong><span>' . e($gMethod) . ' · Processing</span></div>'
            . '<p class="mt-2 text-xs text-gray-600">' . ($gMode !== '' ? e($gMode) . ' · ' : '') . 'Approved · Scheduled for ' . e($when) . '</p>'
            . (!empty($g['schedule_reason']) ? '<p class="mt-1 text-xs text-gray-500">Reason: ' . e($g['schedule_reason']) . '</p>' : '')
            . (!empty($g['posting_error']) ? '<p role="alert" class="mt-2 text-xs font-bold text-red-800">Posting delayed: ' . e($g['posting_error']) . '. The balance has not changed; automatic retry is pending.</p>' : '');
  ?>
    <?= \Fmb\Ui::panel($g['customer_name'] . ' · ' . (string) ($g['account_name'] ?? ''), $body, '', 'p-4') ?>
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
<div class="border-b border-gray-300 pb-2 pt-3" id="payments">
  <h2 class="text-[18px] font-bold text-bank-navy">Transactions needing review</h2>
  <p class="mt-0.5 text-[11.5px] text-gray-500">
    <?php if ($isRealLife): ?>
      <strong>Real-life mode:</strong> approved customer payments are scheduled for the posting day you choose. Balances do not change until that day.
    <?php else: ?>
      <strong>Normal mode:</strong> approving a customer payment posts it immediately.
    <?php endif; ?>
    Direct admin credits always post immediately when approved.
  </p>
</div>

<form method="get" action="<?= e(url('/admin')) ?>" class="mb-5 mt-4 flex flex-wrap items-end gap-2">
  <input type="hidden" name="view" value="approvals">
  <label class="flex-1 min-w-[220px] text-sm font-semibold">Search customers
    <input type="search" name="q" value="<?= e($q) ?>" maxlength="120" placeholder="Name, email or username"
           class="mt-1 w-full rounded border border-bank-line px-3 py-2">
  </label>
  <button class="rounded bg-bank-blue px-4 py-2 font-semibold text-white">Search</button>
</form>

<?php if ($groups === []): ?>
  <?= \Fmb\Ui::panel(null, '<div class="px-5 py-10 text-center"><p class="text-[13px] font-bold text-gray-800">No transactions to review</p><p class="mt-1 text-[11px] text-gray-500">New balance-changing requests will appear here.</p></div>', '', 'p-0') ?>
<?php endif; ?>

<?php if ($groups !== []): ?>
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
    $method = (string) ($g['payment_method'] ?? '');
    $minDate = $earliest[$method] ?? null;
    $rows = $g['rows'] ?? [];
    $isAdminPayment = str_starts_with((string) $g['group_key'], 'ref:adminach_') || str_starts_with((string) $g['group_key'], 'ref:adminwire_');
    $dateLabel = $isAdminPayment ? 'Activity date' : 'Submitted';
    $credits = 0;
    foreach ($rows as $r) { $credits += max(0, (int) $r['amount']); }
    if ($credits === 0) { $credits = abs((int) $g['amount']); }
?>
  <article class="mb-4 rounded bg-white px-4 py-4 shadow-panel sm:px-5" data-group="<?= e($g['group_key']) ?>">
    <label class="mb-2 inline-flex items-center gap-1 text-sm"><input type="checkbox" name="groups[]" value="<?= e($g['group_key']) ?>" form="bulk-review"> Select</label>
    <details>
      <summary class="cursor-pointer text-xs font-bold text-bank-navy">Review <?= e($methodLabel[$method] ?? ($method ?: 'payment')) ?> · <?= count($rows) ?> entries · <?= e(\Fmb\Money::format($credits)) ?> total credits</summary>
      <div class="mt-3">
        <div class="flex flex-wrap items-start justify-between gap-3">
          <div class="min-w-0">
            <p class="flex flex-wrap items-center gap-2 text-[13px] font-bold text-gray-900">
              <?= e(\Fmb\Ledger::description($g['description'])) ?>
              <?php if ($method !== ''): ?><span class="rounded-sm border border-gray-300 px-1.5 py-0.5 text-[9px] font-bold uppercase tracking-wide text-gray-600"><?= e($methodLabel[$method] ?? $method) ?></span><?php endif; ?>
            </p>
            <p class="mt-1 text-[10.5px] text-gray-500"><?= e($dateLabel) ?> <?= e(\Fmb\Ledger::dateTime((string) $g['created_at'])) ?> · <?= count($rows) === 1 ? '1 account entry' : count($rows) . ' linked account entries' ?></p>
          </div>
          <span class="shrink-0 border border-amber-300 bg-amber-50 px-2 py-1 text-[9.5px] font-bold uppercase text-amber-900">Needs review</span>
        </div>

        <div class="mt-3 divide-y divide-gray-100 border border-gray-200 bg-gray-50">
          <?php foreach ($rows as $r): ?>
            <div class="flex flex-wrap items-center justify-between gap-3 px-3 py-2.5 text-[11px]">
              <div class="min-w-0">
                <p class="font-semibold text-gray-800"><?= e($r['first_name'] . ' ' . $r['last_name']) ?> · <?= e($r['account_name']) ?></p>
                <p class="mt-0.5 truncate text-gray-500"><?= e((string) \Fmb\Ledger::counterparty($r['counterparty']) ?: $r['customer_email']) ?></p>
              </div>
              <p class="shrink-0 font-bold tabular-nums <?= (int) $r['amount'] > 0 ? 'text-emerald-800' : 'text-gray-900' ?>"><?= e(\Fmb\Money::format((int) $r['amount'], true)) ?></p>
            </div>
          <?php endforeach; ?>
        </div>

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
      </div>
    </details>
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
<?php if ($view === 'enroll'): ?>
  <div class="border-b border-gray-300 pb-2 pt-3">
    <h2 class="text-[18px] font-bold text-bank-navy">Enroll new customer</h2>
    <p class="mt-0.5 text-[11.5px] text-gray-500">Create a customer account directly.</p>
  </div>
  <section class="mt-4 rounded border border-gray-300 bg-white p-5 shadow-panel">
    <p class="mb-4 text-[11px] leading-relaxed text-gray-600">Create a customer account directly. This is the only way to enroll now that public self-enrollment is disabled. The customer can sign in immediately with the Username / User ID and passcode you set.</p>
    <form method="post" action="<?= e(url('/admin/customers/enroll')) ?>" class="space-y-3">
      <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
      <div class="grid gap-3 sm:grid-cols-2">
        <label class="block text-sm font-semibold">First name<input name="firstName" required autocomplete="given-name" placeholder="First name" class="mt-1 w-full rounded border border-bank-line px-3 py-2 font-normal"></label>
        <label class="block text-sm font-semibold">Last name<input name="lastName" required autocomplete="family-name" placeholder="Last name" class="mt-1 w-full rounded border border-bank-line px-3 py-2 font-normal"></label>
      </div>
      <div class="grid gap-3 sm:grid-cols-2">
        <label class="block text-sm font-semibold">Email address<input name="email" type="email" required autocomplete="email" placeholder="customer@example.com" class="mt-1 w-full rounded border border-bank-line px-3 py-2 font-normal"></label>
        <label class="block text-sm font-semibold">Username / User ID<input name="username" required autocapitalize="none" autocorrect="off" spellcheck="false" placeholder="e.g. sam.lee" class="mt-1 w-full rounded border border-bank-line px-3 py-2 font-normal"></label>
      </div>
      <div class="grid gap-3 sm:grid-cols-2">
        <label class="block text-sm font-semibold">Phone (optional)<input name="phone" type="tel" autocomplete="tel" placeholder="(555) 555-0100" class="mt-1 w-full rounded border border-bank-line px-3 py-2 font-normal"></label>
        <label class="block text-sm font-semibold">Temporary passcode<input name="password" type="password" required minlength="8" autocomplete="new-password" placeholder="At least 8 characters" class="mt-1 w-full rounded border border-bank-line px-3 py-2 font-normal"></label>
      </div>
      <label class="block text-sm font-semibold">Starting account history
        <select name="historyChoice" required class="mt-1 w-full rounded border border-bank-line px-3 py-2 font-normal">
          <option value="" disabled selected>Choose an option</option>
          <option value="include">Include generated history · Jan 2023–Oct 2026</option>
          <option value="none">No generated history · keep at $0</option>
        </select>
      </label>
      <button class="w-full rounded bg-bank-navy px-4 py-2.5 text-sm font-semibold text-white hover:bg-bank-navyDark">Enroll customer</button>
    </form>
  </section>
<?php endif; ?>

<?php if ($view === 'administrators'): ?>
  <div class="border-b border-gray-300 pb-2 pt-3">
    <h2 class="text-[18px] font-bold text-bank-navy">Administrators</h2>
    <p class="mt-0.5 text-[11.5px] text-gray-500">Grant or remove administrator access. Each change needs your password and a current authenticator code.</p>
  </div>
  <p class="mt-3 text-[11.5px] text-gray-700" data-testid="admin-usable-count">Usable administrators: <?= (int) $administrators['usable'] ?>. The last usable administrator cannot be removed.</p>
  <?php
  // An administrator who turned MFA off signs in and confirms with the password only; the server ignores the code then.
  $codeNeeded = empty($administrators['self']['optedOut']);
  $adminForm = static function (string $action, int $userId, string $button, string $intro) use ($csrf, $codeNeeded): string {
      return '<form method="post" action="' . e(url($action)) . '" class="mt-2 grid gap-2 sm:grid-cols-2">'
          . '<input type="hidden" name="_csrf" value="' . e($csrf) . '"><input type="hidden" name="userId" value="' . $userId . '">'
          . '<label class="block text-[12px] font-semibold text-bank-navy">Your password<input name="password" type="password" required autocomplete="current-password" class="mt-1 w-full rounded border border-bank-line px-3 py-2 font-normal"></label>'
          . '<label class="block text-[12px] font-semibold text-bank-navy">Authenticator code<input name="totpCode" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" ' . ($codeNeeded ? 'required ' : '') . 'autocomplete="one-time-code" class="mt-1 w-full rounded border border-bank-line px-3 py-2 font-normal"></label>'
          . '<label class="flex items-center gap-2 text-[12px] text-gray-700 sm:col-span-2"><input type="checkbox" name="confirm" value="yes" required> ' . e($intro) . '</label>'
          . '<button class="rounded bg-bank-navy px-4 py-2 text-[12px] font-semibold text-white hover:bg-bank-navyDark sm:col-span-2">' . e($button) . '</button>'
          . '</form>';
  };
  ?>
  <?php
  $self = $administrators['self'] ?? ['mfaOn' => false, 'optedOut' => false, 'pendingSecret' => null, 'qrDataUrl' => null, 'secretGroups' => ''];
  $ownForm = static function (string $action, string $button, string $intro) use ($csrf): string {
      return '<form method="post" action="' . e(url($action)) . '" class="mt-2 grid gap-2 sm:grid-cols-2">'
          . '<input type="hidden" name="_csrf" value="' . e($csrf) . '">'
          . '<label class="block text-[12px] font-semibold text-bank-navy">Your password<input name="password" type="password" required autocomplete="current-password" class="mt-1 w-full rounded border border-bank-line px-3 py-2 font-normal"></label>'
          . '<label class="block text-[12px] font-semibold text-bank-navy">Authenticator code<input name="totpCode" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" required autocomplete="one-time-code" class="mt-1 w-full rounded border border-bank-line px-3 py-2 font-normal"></label>'
          . '<label class="flex items-center gap-2 text-[12px] text-gray-700 sm:col-span-2"><input type="checkbox" name="confirm" value="yes" required> ' . e($intro) . '</label>'
          . '<button class="rounded bg-bank-navy px-4 py-2 text-[12px] font-semibold text-white hover:bg-bank-navyDark sm:col-span-2">' . e($button) . '</button>'
          . '</form>';
  };
  ?>
  <section aria-label="My sign-in protection" class="mt-3 rounded border border-gray-300 bg-white p-4 shadow-panel" data-testid="admin-own-mfa">
    <h3 class="text-[13px] font-bold text-bank-navy">My sign-in protection</h3>
    <?php if ($self['mfaOn']): ?>
      <p class="mt-2 text-[12px] text-gray-700">Authenticator protection is on for your account.</p>
      <div role="note" class="mt-2 rounded border border-bank-red bg-red-50 px-3 py-2 text-[12px] text-bank-redDark"><strong>Warning:</strong> turning MFA off reduces the protection of your account. Anyone who knows your password could sign in and change administrator access. You would then sign in with your password only.</div>
      <?= $ownForm('/admin/account/mfa/disable', 'Turn off MFA for my account', 'I understand this reduces my account protection.') ?>
    <?php elseif ($self['optedOut']): ?>
      <p class="mt-2 text-[12px] text-gray-700">Authenticator protection is off for your account, by your choice. You sign in with your password only.</p>
      <?php if ($self['pendingSecret'] === null): ?>
        <form method="post" action="<?= e(url('/admin/account/mfa/enable/start')) ?>" class="mt-2 grid gap-2 sm:grid-cols-2">
          <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
          <label class="block text-[12px] font-semibold text-bank-navy">Your password<input name="password" type="password" required autocomplete="current-password" class="mt-1 w-full rounded border border-bank-line px-3 py-2 font-normal"></label>
          <button class="self-end rounded bg-bank-navy px-4 py-2 text-[12px] font-semibold text-white hover:bg-bank-navyDark">Start turning MFA back on</button>
        </form>
      <?php else: ?>
        <p class="mt-2 text-[12px] text-gray-700">Scan this code with your authenticator app, then enter a current code. MFA is required again only after the code is accepted.</p>
        <div class="mt-2 flex flex-wrap items-start gap-4">
          <img src="<?= e((string) $self['qrDataUrl']) ?>" alt="Authenticator setup QR code" width="220" height="220" class="h-[220px] w-[220px] border border-gray-300 bg-white p-2">
          <p class="font-mono text-[12px] text-gray-700"><?= e((string) $self['secretGroups']) ?></p>
        </div>
        <form method="post" action="<?= e(url('/admin/account/mfa/enable/verify')) ?>" class="mt-2 grid gap-2 sm:grid-cols-2">
          <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
          <label class="block text-[12px] font-semibold text-bank-navy">Authenticator code<input name="totpCode" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" required autocomplete="one-time-code" class="mt-1 w-full rounded border border-bank-line px-3 py-2 font-normal"></label>
          <button class="self-end rounded bg-bank-navy px-4 py-2 text-[12px] font-semibold text-white hover:bg-bank-navyDark">Confirm and turn MFA on</button>
        </form>
      <?php endif; ?>
    <?php endif; ?>
  </section>
  <section aria-label="Current administrators" class="mt-3 rounded border border-gray-300 bg-white shadow-panel">
    <h3 class="border-b border-gray-300 px-4 py-2 text-[13px] font-bold text-bank-navy">Current administrators · <?= count($administrators['admins']) ?></h3>
    <?php if ($administrators['admins'] === []): ?>
      <p class="px-4 py-3 text-[12px] text-gray-600">No administrators.</p>
    <?php endif; ?>
    <?php foreach ($administrators['admins'] as $a):
        $usable = Fmb\AdminAdministrators::isUsable($a);
        $status = $usable ? 'Active' : ((int) $a['access_locked'] === 1 ? 'Locked' : ($a['enrollment_status'] !== 'APPROVED' ? 'Not approved' : 'Authenticator not enrolled'));
        $isSelf = $a['email'] === $adminEmail; ?>
      <div class="border-b border-gray-200 px-4 py-3 text-[12px]" data-admin-row="<?= (int) $a['id'] ?>">
        <p class="font-bold text-bank-navy"><?= e($a['first_name'] . ' ' . $a['last_name']) ?><?= $isSelf ? ' · you' : '' ?></p>
        <p class="text-gray-600"><?= e($a['email']) ?> · <?= e($status) ?></p>
        <details class="mt-2"><summary class="cursor-pointer font-semibold text-bank-navy">Remove administrator access</summary>
          <?= $adminForm('/admin/administrators/revoke', (int) $a['id'], 'Remove administrator access', 'I understand this user loses administrator access and their sessions end.') ?>
        </details>
      </div>
    <?php endforeach; ?>
  </section>
  <section aria-label="Customers who can become administrators" class="mt-3 rounded border border-gray-300 bg-white shadow-panel">
    <h3 class="border-b border-gray-300 px-4 py-2 text-[13px] font-bold text-bank-navy">Approved customers</h3>
    <?php if ($administrators['customers'] === []): ?>
      <p class="px-4 py-3 text-[12px] text-gray-600">No approved customers.</p>
    <?php endif; ?>
    <?php foreach ($administrators['customers'] as $c): $promotable = Fmb\AdminAdministrators::promotable($c); ?>
      <div class="border-b border-gray-200 px-4 py-3 text-[12px]" data-customer-row="<?= (int) $c['id'] ?>">
        <p class="font-bold text-bank-navy"><?= e($c['first_name'] . ' ' . $c['last_name']) ?></p>
        <p class="text-gray-600"><?= e($c['email']) ?> · <?= $promotable ? 'Eligible' : ((int) $c['access_locked'] === 1 ? 'Locked; unlock before promoting' : 'Enroll an authenticator before promoting') ?></p>
        <?php if ($promotable): ?>
          <details class="mt-2"><summary class="cursor-pointer font-semibold text-bank-navy">Make administrator</summary>
            <?= $adminForm('/admin/administrators/grant', (int) $c['id'], 'Make administrator', 'I understand this customer gets administrator access and their current sessions end.') ?>
          </details>
        <?php endif; ?>
      </div>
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
<!-- Original footnote (src/app/(app)/admin/page.tsx): the balance-changing rules, shown on every view. -->
<div class="border border-gray-200 bg-white px-4 py-3 text-[10.5px] leading-relaxed text-gray-500">All balance-changing requests, including admin-entered customer payments, remain unposted until approved. Direct admin payments post immediately upon approval. Normal-mode customer approvals post immediately; real-life-mode customer approvals follow their approved schedule. Switching modes never changes an existing schedule. Bulk payments are grouped for review. The shared customer account cannot access this page.</div>
</div>
