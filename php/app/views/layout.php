<?php
/**
 * Page shell. Markup, classes and wording follow the original Next.js shell:
 *   signed-in pages  -> src/components/AppShell.tsx
 *   sign-in pages    -> src/app/(auth)/layout.tsx
 *   root layout      -> src/app/layout.tsx (body carries no classes; globals.css styles it)
 *
 * @var string $title @var string $content @var array|null $user @var string $mode @var bool $isAdmin @var array|null $flash
 */
use Fmb\Csrf;
use Fmb\Http;
use Fmb\Icons;

$signedIn = $user !== null;
$tabs = [
    ['href' => '/dashboard', 'label' => 'Accounts Overview'],
    ['href' => '/transfers', 'label' => 'Transfers'],
    ['href' => '/bill-pay', 'label' => 'Bill Pay'],
    ['href' => '/cards', 'label' => 'Card Services'],
    ['href' => '/statements', 'label' => 'Statements & Documents'],
    ['href' => '/transactions', 'label' => 'Account Activity'],
    ['href' => '/services', 'label' => 'Services'],
    ['href' => '/settings', 'label' => 'Settings'],
];
if ($isAdmin) {
    $tabs[] = ['href' => '/admin', 'label' => 'Admin approvals'];
}
// Same order and icons as MORE_LINKS in AppShell.tsx.
$moreLinks = [
    ['href' => '/transfers', 'label' => 'Send money', 'icon' => 'Send'],
    ['href' => '/receive', 'label' => 'Receive money', 'icon' => 'HandCoins'],
    ['href' => '/mobile-deposit', 'label' => 'Deposit a check', 'icon' => 'Camera'],
    ['href' => '/transfers', 'label' => 'Add funds from bank', 'icon' => 'Landmark'],
    ['href' => '/bill-pay', 'label' => 'Pay bills', 'icon' => 'ReceiptText'],
    ['href' => '/products', 'label' => 'Open an account', 'icon' => 'Landmark'],
    ['href' => '/cards', 'label' => 'Cards & products', 'icon' => 'CreditCard'],
    ['href' => '/transactions', 'label' => 'Recent activity', 'icon' => 'History'],
    ['href' => '/statements', 'label' => 'Statements & documents', 'icon' => 'FileText'],
    ['href' => '/linked-accounts', 'label' => 'Linked accounts', 'icon' => 'Landmark'],
    ['href' => '/services', 'label' => 'All services', 'icon' => 'Menu'],
    ['href' => '/help', 'label' => 'Help & support', 'icon' => 'HelpCircle'],
    ['href' => '/settings', 'label' => 'Services & settings', 'icon' => 'Settings'],
];
if ($isAdmin) {
    $moreLinks[] = ['href' => '/admin', 'label' => 'Admin approvals', 'icon' => 'ShieldCheck'];
}
$currentPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$basePath = rtrim(Http::basePath(), '/');
if ($basePath !== '' && str_starts_with($currentPath, $basePath)) {
    $currentPath = substr($currentPath, strlen($basePath)) ?: '/';
}
$isActive = static function (string $href) use ($currentPath): bool {
    return $currentPath === $href || str_starts_with($currentPath, $href . '/');
};
$fullName = $signedIn ? trim(($user['first_name'] ?? '') . ' ' . ($user['last_name'] ?? '')) : '';
$logo = static function (string $class): string {
    return '<span class="inline-flex items-center gap-2.5"><img src="' . e(url('/assets/fmb-logo.svg')) . '" alt="FMB" width="195" height="30" class="' . e($class) . '"></span>';
};
$csrfField = '<input type="hidden" name="_csrf" value="' . e(Csrf::token()) . '">';
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
  <meta name="theme-color" content="#002855">
  <meta name="robots" content="noindex">
  <title><?= e($title) ?></title>
  <link rel="icon" href="<?= e(url('/assets/favicon.svg')) ?>" type="image/svg+xml">
  <link rel="stylesheet" href="<?= e(url('/assets/app.css')) ?>">
</head>
<body>
<?php if (!$signedIn): ?>
  <!-- src/app/(auth)/layout.tsx -->
  <div class="flex min-h-screen flex-col bg-bank-bg">
    <header class="border-b border-gray-200 bg-white">
      <div class="mx-auto flex max-w-[1180px] items-center justify-between px-4 py-3.5">
        <a href="<?= e(url('/login')) ?>"><?= $logo('h-[30px] w-auto') ?></a>
        <nav class="flex items-center gap-4 text-[11.5px] text-gray-600">
          <a href="<?= e(url('/login')) ?>#security" class="hover:text-bank-navy hover:underline">Help &amp; Support</a>
          <a href="<?= e(url('/login')) ?>#security" class="hover:text-bank-navy hover:underline">Contact Us</a>
          <a href="<?= e(url('/login')) ?>#rates" class="hover:text-bank-navy hover:underline">Locations</a>
        </nav>
      </div>
    </header>

    <main class="mx-auto flex w-full max-w-[1180px] flex-1 px-4 py-10">
      <div class="grid w-full gap-8 lg:grid-cols-[1.4fr_1fr]">
        <div>
          <?php if (!empty($flash)): ?>
            <div role="status" class="mb-4 border-l-4 border-y border-r px-4 py-2.5 text-[13px] <?= $flash['error'] ? 'border-bank-red bg-red-50 text-bank-red' : 'border-emerald-600 bg-emerald-50 text-emerald-800' ?>"><?= e($flash['text']) ?></div>
          <?php endif; ?>
          <?= $content ?>
        </div>

        <aside class="space-y-5">
          <div class="border border-gray-300 bg-white p-5 shadow-panel">
            <h2 class="flex items-center gap-2 text-[14px] font-bold text-bank-navy"><?= Icons::svg('Lock', 'h-4 w-4 text-bank-red') ?> Secure sign-in</h2>
            <p class="mt-2 text-[12px] leading-relaxed text-gray-600">We protect your sign-in session and sign you out after 10 minutes of inactivity. We'll never ask for your full password, PIN, or Social Security number by email or text.</p>
          </div>
          <div class="border border-gray-300 bg-white p-5 shadow-panel">
            <h2 class="flex items-center gap-2 text-[14px] font-bold text-bank-navy"><?= Icons::svg('Shield', 'h-4 w-4 text-bank-red') ?> Account security</h2>
            <p class="mt-2 text-[12px] leading-relaxed text-gray-600">We monitor accounts for suspicious activity and protect your information. Contact us immediately if you notice anything unusual.</p>
            <a href="<?= e(url('/login')) ?>#security" class="mt-3 inline-block text-[12px] font-semibold text-bank-link underline underline-offset-2 hover:text-bank-blueDark">Read security information</a>
          </div>
        </aside>
      </div>
    </main>

    <footer class="border-t border-gray-200 bg-white">
      <div class="mx-auto flex max-w-[1180px] flex-wrap items-center gap-x-6 gap-y-2 px-4 py-6 text-[10.5px] text-gray-500">
        <span>© 2026 FMB.</span>
        <span class="ml-auto">Privacy · Terms · Accessibility</span>
      </div>
    </footer>
  </div>
<?php else: ?>
  <!-- src/components/AppShell.tsx -->
  <div class="flex min-h-screen flex-col bg-bank-bg" data-shell>
    <header class="sticky top-0 z-30 border-b border-gray-300 bg-white">
      <div class="mx-auto flex max-w-[1180px] items-center justify-between px-3 py-2.5 sm:px-4 md:py-3">
        <!-- Desktop web header -->
        <div class="hidden w-full items-center justify-between md:flex">
          <a href="<?= e(url('/dashboard')) ?>" aria-label="FMB Account Summary" class="flex items-center gap-4">
            <?= $logo('h-[30px] w-auto') ?>
            <span class="border-l border-gray-300 pl-4 text-[13px] font-semibold text-gray-600">Online Banking</span>
          </a>
          <div class="flex items-center gap-4 text-[11.5px]">
            <a href="<?= e(url('/help')) ?>" class="flex items-center gap-1 text-gray-600 hover:text-bank-navy hover:underline"><?= Icons::svg('HelpCircle', 'h-3.5 w-3.5') ?> Help</a>
            <div class="text-right">
              <p class="font-semibold text-bank-navy">Welcome, <?= e($fullName) ?></p>
              <p class="text-[10px] text-gray-500">Online Banking · Secure session</p>
            </div>
            <form method="post" action="<?= e(url('/logout')) ?>">
              <?= $csrfField ?>
              <button type="submit" title="Sign out" class="inline-flex h-8 items-center gap-1.5 rounded border border-gray-400 bg-white px-3 text-[11.5px] font-bold text-bank-navy hover:bg-gray-50"><?= Icons::svg('LogOut', 'h-3.5 w-3.5') ?> Sign out</button>
            </form>
          </div>
        </div>

        <!-- Compact mobile app header -->
        <div class="flex w-full items-center justify-between md:hidden">
          <button type="button" data-sheet-open aria-label="Open menu" class="flex min-h-11 min-w-11 flex-col items-center justify-center text-gray-600">
            <?= Icons::svg('Menu', 'h-5 w-5') ?>
            <span class="mt-0.5 text-[9px]">Menu</span>
          </button>
          <a href="<?= e(url('/dashboard')) ?>" aria-label="FMB accounts"><?= $logo('h-6 w-auto') ?></a>
          <div class="flex items-center gap-1">
            <a href="<?= e(url('/transactions')) ?>" aria-label="Recent activity" class="flex min-h-11 min-w-10 flex-col items-center justify-center text-gray-600">
              <?= Icons::svg('History', 'h-5 w-5') ?>
              <span class="mt-0.5 text-[8px]">Activity</span>
            </a>
            <a href="<?= e(url('/cards')) ?>" aria-label="Cards and products" class="flex min-h-11 min-w-10 flex-col items-center justify-center text-gray-600">
              <?= Icons::svg('CreditCard', 'h-5 w-5') ?>
              <span class="mt-0.5 text-[8px]">Products</span>
            </a>
          </div>
        </div>
      </div>
    </header>

    <!-- Desktop banking navigation. Mobile uses the bottom app dock below. -->
    <nav class="hidden border-b border-gray-300 bg-bank-navy md:block" aria-label="Online Banking">
      <div class="mx-auto flex max-w-[1180px] gap-0 overflow-x-auto px-4">
        <?php foreach ($tabs as $tab): $active = $isActive($tab['href']); ?>
          <a href="<?= e(url($tab['href'])) ?>" class="whitespace-nowrap border-b-[3px] px-4 py-3 text-[12.5px] font-semibold transition-colors <?= $active ? 'border-bank-red bg-bank-navyDark text-white' : 'border-transparent text-white/75 hover:bg-white/10 hover:text-white' ?>"><?= e($tab['label']) ?></a>
        <?php endforeach; ?>
      </div>
    </nav>

    <main class="flex-1">
      <div class="mx-auto max-w-[1180px] px-3 pb-28 pt-4 sm:px-4 md:py-7 md:pb-7">
        <?php $holdNotices = ($signedIn && empty($isAdmin)) ? \Fmb\AccountHolds::customerNotices((int) $user['id']) : []; ?>
        <?php foreach ($holdNotices as $hn): ?>
          <div role="status" class="mb-4 border-l-4 border-y border-r border-bank-red bg-red-50 px-4 py-2.5 text-[13px] text-bank-red">
            <strong>Outgoing payments are on hold on <?= e($hn['name']) ?> (account ending <?= e($hn['last4']) ?>).</strong> Reason: <?= e($hn['reason']) ?> Deposits and credits are still accepted.
          </div>
        <?php endforeach; ?>
        <?php if (!empty($flash)): ?>
          <div role="status" class="mb-4 border-l-4 border-y border-r px-4 py-2.5 text-[13px] <?= $flash['error'] ? 'border-bank-red bg-red-50 text-bank-red' : 'border-emerald-600 bg-emerald-50 text-emerald-800' ?>"><?= e($flash['text']) ?></div>
        <?php endif; ?>
        <?= $content ?>
      </div>
    </main>

    <footer class="hidden border-t border-gray-300 bg-white md:block">
      <div class="mx-auto flex max-w-[1180px] flex-wrap items-center gap-x-6 gap-y-2 px-4 py-5 text-[10.5px] text-gray-500">
        <span>© 2026 FMB.</span>
        <nav class="ml-auto flex flex-wrap gap-4" aria-label="Footer links">
          <a href="<?= e(url('/help')) ?>" class="hover:text-bank-link hover:underline">Help &amp; support</a>
          <a href="<?= e(url('/services')) ?>" class="hover:text-bank-link hover:underline">Services</a>
          <a href="<?= e(url('/settings')) ?>" class="hover:text-bank-link hover:underline">Settings</a>
        </nav>
      </div>
    </footer>
    <footer class="border-t border-gray-200 bg-white px-4 py-3 text-center text-[10px] leading-relaxed text-gray-500 md:hidden">
      <p>© 2026 FMB.</p>
      <nav class="mt-2 flex justify-center gap-4" aria-label="Footer links">
        <a href="<?= e(url('/help')) ?>" class="font-semibold text-bank-link underline underline-offset-2">Help</a>
        <a href="<?= e(url('/services')) ?>" class="font-semibold text-bank-link underline underline-offset-2">Services</a>
        <a href="<?= e(url('/settings')) ?>" class="font-semibold text-bank-link underline underline-offset-2">Settings</a>
      </nav>
    </footer>

    <!-- Services sheet (mobile). Opened by the header Menu button or the dock Services button. -->
    <button type="button" hidden data-sheet-backdrop class="fixed inset-0 z-30 bg-black/30 md:hidden" aria-label="Close services menu"></button>
    <div hidden data-sheet class="fixed inset-x-3 bottom-[70px] z-40 max-h-[calc(100dvh-6rem)] overflow-y-auto border border-gray-300 bg-white shadow-dropdown md:hidden" role="dialog" aria-label="More banking services">
      <div class="flex items-center justify-between border-b border-gray-200 px-4 py-3">
        <div>
          <p class="text-[13px] font-bold text-bank-navy">Menu &amp; services</p>
          <p class="text-[10px] text-gray-500">Signed in as <?= e($fullName) ?></p>
        </div>
        <button type="button" data-sheet-close aria-label="Close menu" class="p-2 text-gray-500"><?= Icons::svg('X', 'h-4 w-4') ?></button>
      </div>
      <div class="grid grid-cols-1 divide-y divide-gray-100">
        <?php foreach ($moreLinks as $item): ?>
          <a href="<?= e(url($item['href'])) ?>" class="flex min-h-11 items-center gap-3 px-4 py-3 text-[12px] font-semibold text-bank-link"><?= Icons::svg($item['icon'], 'h-4 w-4 text-bank-navy') ?> <?= e($item['label']) ?></a>
        <?php endforeach; ?>
      </div>
      <div class="border-t border-gray-200 p-3">
        <form method="post" action="<?= e(url('/logout')) ?>">
          <?= $csrfField ?>
          <button type="submit" class="flex min-h-11 w-full items-center justify-center gap-2 border border-gray-300 bg-white px-4 text-[12px] font-semibold text-gray-700 hover:bg-gray-50"><?= Icons::svg('LogOut', 'h-4 w-4') ?> Sign out</button>
        </form>
      </div>
    </div>

    <!-- Mobile bottom dock: MobileNavLink and the Services button in AppShell.tsx -->
    <nav class="fixed inset-x-0 bottom-0 z-40 border-t border-gray-300 bg-white shadow-[0_-3px_12px_rgba(0,0,0,0.08)] md:hidden" aria-label="Mobile banking">
      <div class="mx-auto grid max-w-[520px] grid-cols-4" style="padding-bottom: env(safe-area-inset-bottom)">
        <?php
        $accountsActive = $currentPath === '/dashboard' || str_starts_with($currentPath, '/accounts');
        // Mirrors AppShell.tsx: the dock is driven by the path and, on /transfer, by ?tab= (default: transfer).
        $transferTab = (string) ($_GET['tab'] ?? '');
        $mobileTransferTab = $currentPath === '/transfer' && $transferTab === 'deposit' ? 'deposit' : 'transfer';
        $transferActive = ($currentPath === '/transfer' && $mobileTransferTab === 'transfer') || $currentPath === '/transfers';
        $depositActive = $currentPath === '/mobile-deposit' || ($currentPath === '/transfer' && $mobileTransferTab === 'deposit');
        $servicePaths = ['/receive', '/mobile-deposit', '/services', '/bill-pay', '/cards', '/products', '/transactions', '/statements', '/linked-accounts', '/help', '/settings', '/admin'];
        $serviceActive = false;
        foreach ($servicePaths as $sp) { if ($isActive($sp)) { $serviceActive = true; break; } }
        $dockLink = static function (string $href, string $label, string $icon, bool $active): string {
            return '<a href="' . e(url($href)) . '"' . ($active ? ' aria-current="page"' : '') . ' class="flex min-h-[58px] flex-col items-center justify-center gap-1 border-t-[3px] px-1 text-[9.5px] font-semibold ' . ($active ? 'border-bank-red text-bank-navy' : 'border-transparent text-gray-500') . '">' . Icons::svg($icon, 'h-[17px] w-[17px]') . $label . '</a>';
        };
        echo $dockLink('/dashboard', 'Accounts', 'House', $accountsActive);
        echo $dockLink('/transfer?tab=transfer', 'Pay &amp; Transfer', 'ArrowLeftRight', $transferActive);
        echo $dockLink('/mobile-deposit', 'Deposit', 'ArrowDownToLine', $depositActive);
        ?>
        <button type="button" data-sheet-toggle aria-expanded="false" class="flex min-h-[58px] flex-col items-center justify-center gap-1 border-t-[3px] px-1 text-[9.5px] font-semibold <?= $serviceActive ? 'border-bank-red text-bank-navy' : 'border-transparent text-gray-500' ?>"><span class="contents"><span data-icon-menu><?= Icons::svg('Menu', 'h-[17px] w-[17px]') ?></span><span data-icon-x hidden><?= Icons::svg('X', 'h-[17px] w-[17px]') ?></span></span>Services</button>
      </div>
    </nav>
  </div>
  <!-- Idle watchdog dialog: IdleSession.tsx. shell.js shows it after 9 minutes of inactivity and signs out at 10. -->
  <div hidden data-idle-root data-idle-expire="<?= e(url('/session/expire')) ?>" data-idle-touch="<?= e(url('/session/touch')) ?>" data-idle-login="<?= e(url('/login?notice=idle')) ?>" data-idle-csrf="<?= e(Csrf::token()) ?>">
  <div class="fixed inset-0 z-[80] flex items-center justify-center bg-black/50 p-4" role="presentation">
    <div role="dialog" aria-modal="true" aria-labelledby="idle-session-title" class="w-full max-w-md border border-gray-300 bg-white shadow-panel">
      <div class="border-b border-gray-200 bg-bank-sand px-5 py-3.5">
        <h2 id="idle-session-title" class="text-[16px] font-bold text-bank-navy">Are you still there?</h2>
      </div>
      <div class="space-y-4 px-5 py-4">
        <p class="text-[13px] leading-relaxed text-gray-700">For your protection, we sign you out after 10 minutes of inactivity.</p>
        <p class="text-[13px] font-semibold text-bank-navy" aria-live="polite">Your session will end in <span data-idle-remaining>10 minutes</span>.</p>
        <div class="flex flex-wrap justify-end gap-2 pt-1">
          <button type="button" data-idle-signout class="inline-flex h-10 items-center justify-center gap-2 rounded border border-gray-400 bg-white px-5 text-[13px] font-semibold text-bank-navy hover:bg-gray-50">Sign out</button>
          <button type="button" data-idle-stay class="inline-flex h-10 items-center justify-center gap-2 rounded border border-bank-red bg-bank-red px-5 text-[13px] font-semibold text-white hover:bg-bank-redDark">Stay signed in</button>
        </div>
      </div>
    </div>
  </div>
  </div>
<?php endif; ?>
  <script src="<?= e(url('/assets/shell.js')) ?>" defer></script>
</body>
</html>
