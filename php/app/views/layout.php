<?php
/**
 * Page shell. Mirrors the original Next.js shell: src/components/AppShell.tsx for signed-in pages
 * and src/app/(auth)/layout.tsx for sign-in pages. Markup, classes and wording follow the original.
 *
 * @var string $title @var string $content @var array|null $user @var string $mode @var bool $isAdmin @var array|null $flash
 */
use Fmb\Csrf;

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
$moreLinks = [
    ['href' => '/transfers', 'label' => 'Send money'],
    ['href' => '/transfers', 'label' => 'Receive money'],
    ['href' => '/mobile-deposit', 'label' => 'Deposit a check'],
    ['href' => '/transfers', 'label' => 'Add funds from bank'],
    ['href' => '/bill-pay', 'label' => 'Pay bills'],
    ['href' => '/products', 'label' => 'Open an account'],
    ['href' => '/cards', 'label' => 'Cards & products'],
    ['href' => '/transactions', 'label' => 'Recent activity'],
    ['href' => '/statements', 'label' => 'Statements & documents'],
    ['href' => '/linked-accounts', 'label' => 'Linked accounts'],
    ['href' => '/services', 'label' => 'All services'],
    ['href' => '/help', 'label' => 'Help & support'],
    ['href' => '/settings', 'label' => 'Services & settings'],
];
if ($isAdmin) {
    $moreLinks[] = ['href' => '/admin', 'label' => 'Admin approvals'];
}
$isActive = static function (string $href): bool {
    $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
    $base = rtrim(\Fmb\Http::basePath(), '/');
    if ($base !== '' && str_starts_with($path, $base)) {
        $path = substr($path, strlen($base)) ?: '/';
    }
    return $path === $href || str_starts_with($path, $href . '/');
};
$fullName = $signedIn ? trim(($user['first_name'] ?? '') . ' ' . ($user['last_name'] ?? '')) : '';
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
  <meta name="robots" content="noindex">
  <meta name="theme-color" content="#002855">
  <title><?= e($title) ?></title>
  <link rel="icon" href="<?= e(url('/assets/favicon.svg')) ?>" type="image/svg+xml">
  <link rel="stylesheet" href="<?= e(url('/assets/app.css')) ?>">
</head>
<body class="min-h-screen bg-bank-bg font-sans text-bank-ink antialiased">
<?php if (!$signedIn): ?>
  <!-- Auth shell: src/app/(auth)/layout.tsx -->
  <div class="flex min-h-screen flex-col bg-bank-bg">
    <header class="border-b border-gray-200 bg-white">
      <div class="mx-auto flex max-w-[1180px] items-center justify-between px-4 py-3.5">
        <a href="<?= e(url('/login')) ?>"><img src="<?= e(url('/assets/fmb-logo.svg')) ?>" alt="FMB" width="195" height="30" class="h-[30px] w-auto"></a>
        <nav aria-label="Sign-in help" class="flex items-center gap-4 text-[11.5px] text-gray-600">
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
            <div role="status" class="mb-4 border-l-4 px-4 py-2.5 text-[13px] <?= $flash['error'] ? 'border-bank-red bg-red-50 text-bank-red' : 'border-emerald-600 bg-emerald-50 text-emerald-800' ?>"><?= e($flash['text']) ?></div>
          <?php endif; ?>
          <?= $content ?>
        </div>

        <aside class="space-y-5">
          <div class="border border-gray-300 bg-white p-5 shadow-panel">
            <h2 class="flex items-center gap-2 text-[14px] font-bold text-bank-navy">
              <svg class="h-4 w-4 text-bank-red" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><rect x="5" y="11" width="14" height="10" rx="2"/><path d="M8 11V7a4 4 0 0 1 8 0v4"/></svg>
              Secure sign-in
            </h2>
            <p class="mt-2 text-[12px] leading-relaxed text-gray-600">
              We protect your sign-in session and sign you out after 10 minutes of
              inactivity. We'll never ask for your full password, PIN, or Social Security
              number by email or text.
            </p>
          </div>
          <div class="border border-gray-300 bg-white p-5 shadow-panel">
            <h2 class="flex items-center gap-2 text-[14px] font-bold text-bank-navy">
              <svg class="h-4 w-4 text-bank-red" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></svg>
              Account security
            </h2>
            <p class="mt-2 text-[12px] leading-relaxed text-gray-600">
              We monitor accounts for suspicious activity and protect your information. Contact us immediately if you notice anything unusual.
            </p>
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
  <!-- Signed-in shell: src/components/AppShell.tsx -->
  <div class="flex min-h-screen flex-col bg-bank-bg">
    <header class="sticky top-0 z-30 border-b border-gray-300 bg-white">
      <div class="mx-auto flex max-w-[1180px] items-center justify-between px-3 py-2.5 sm:px-4 md:py-3">
        <!-- Desktop web header -->
        <div class="hidden w-full items-center justify-between md:flex">
          <a href="<?= e(url('/dashboard')) ?>" aria-label="FMB Account Summary" class="flex items-center gap-4">
            <img src="<?= e(url('/assets/fmb-logo.svg')) ?>" alt="FMB" width="195" height="30" class="h-[30px] w-auto">
            <span class="border-l border-gray-300 pl-4 text-[13px] font-semibold text-gray-600">Online Banking</span>
          </a>
          <div class="flex items-center gap-4 text-[11.5px]">
            <a href="<?= e(url('/help')) ?>" class="flex items-center gap-1 text-gray-600 hover:text-bank-navy hover:underline">Help</a>
            <div class="text-right">
              <p class="font-semibold text-bank-navy">Welcome, <?= e($fullName) ?></p>
              <p class="text-[10px] text-gray-500">Online Banking · Secure session</p>
            </div>
            <form method="post" action="<?= e(url('/logout')) ?>">
              <input type="hidden" name="_csrf" value="<?= e(Csrf::token()) ?>">
              <button type="submit" title="Sign out" class="inline-flex h-8 items-center gap-1.5 rounded border border-gray-400 bg-white px-3 text-[11.5px] font-bold text-bank-navy hover:bg-gray-50">Sign out</button>
            </form>
          </div>
        </div>

        <!-- Compact mobile app header. The menu is a details disclosure, so it works without scripts. -->
        <div class="flex w-full items-center justify-between md:hidden">
          <details class="relative">
            <summary aria-label="Open menu" class="flex min-h-11 min-w-11 cursor-pointer list-none flex-col items-center justify-center text-gray-600">
              <span class="text-[18px] leading-none" aria-hidden="true">☰</span>
              <span class="mt-0.5 text-[9px]">Menu</span>
            </summary>
            <div class="fixed inset-x-3 top-16 z-40 max-h-[calc(100dvh-6rem)] overflow-y-auto border border-gray-300 bg-white shadow-dropdown" role="dialog" aria-label="More banking services">
              <div class="border-b border-gray-200 px-4 py-3">
                <p class="text-[13px] font-bold text-bank-navy">Menu &amp; services</p>
                <p class="text-[10px] text-gray-500">Signed in as <?= e($fullName) ?></p>
              </div>
              <div class="grid grid-cols-1 divide-y divide-gray-100">
                <?php foreach ($moreLinks as $item): ?>
                  <a href="<?= e(url($item['href'])) ?>" class="flex min-h-11 items-center gap-3 px-4 py-3 text-[12px] font-semibold text-bank-link"><?= e($item['label']) ?></a>
                <?php endforeach; ?>
              </div>
              <div class="border-t border-gray-200 p-3">
                <form method="post" action="<?= e(url('/logout')) ?>">
                  <input type="hidden" name="_csrf" value="<?= e(Csrf::token()) ?>">
                  <button type="submit" class="flex min-h-11 w-full items-center justify-center border border-gray-300 bg-white px-4 text-[12px] font-semibold text-gray-700 hover:bg-gray-50">Sign out</button>
                </form>
              </div>
            </div>
          </details>
          <a href="<?= e(url('/dashboard')) ?>" aria-label="FMB accounts"><img src="<?= e(url('/assets/fmb-logo.svg')) ?>" alt="FMB" width="195" height="30" class="h-6 w-auto"></a>
          <div class="flex items-center gap-1">
            <a href="<?= e(url('/transactions')) ?>" aria-label="Recent activity" class="flex min-h-11 min-w-10 flex-col items-center justify-center text-[8px] text-gray-600">Activity</a>
            <a href="<?= e(url('/cards')) ?>" aria-label="Cards and products" class="flex min-h-11 min-w-10 flex-col items-center justify-center text-[8px] text-gray-600">Products</a>
          </div>
        </div>
      </div>
    </header>

    <!-- Desktop banking navigation. Mobile uses the bottom dock below. -->
    <nav class="hidden border-b border-gray-300 bg-bank-navy md:block" aria-label="Online Banking">
      <div class="mx-auto flex max-w-[1180px] gap-0 overflow-x-auto px-4">
        <?php foreach ($tabs as $tab): $active = $isActive($tab['href']); ?>
          <a href="<?= e(url($tab['href'])) ?>" <?= $active ? 'aria-current="page"' : '' ?> class="whitespace-nowrap border-b-[3px] px-4 py-3 text-[12.5px] font-semibold transition-colors <?= $active ? 'border-bank-red bg-bank-navyDark text-white' : 'border-transparent text-white/75 hover:bg-white/10 hover:text-white' ?>"><?= e($tab['label']) ?></a>
        <?php endforeach; ?>
      </div>
    </nav>

    <main class="flex-1">
      <div class="mx-auto max-w-[1180px] px-3 pb-28 pt-4 sm:px-4 md:py-7 md:pb-7">
        <?php if (!empty($flash)): ?>
          <div role="status" class="mb-4 border-l-4 px-4 py-2.5 text-[13px] <?= $flash['error'] ? 'border-bank-red bg-red-50 text-bank-red' : 'border-emerald-600 bg-emerald-50 text-emerald-800' ?>"><?= e($flash['text']) ?></div>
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

    <!-- Mobile bottom dock: src/components/AppShell.tsx MobileNavLink and the Services button -->
    <nav class="fixed inset-x-0 bottom-0 z-40 border-t border-gray-300 bg-white shadow-[0_-3px_12px_rgba(0,0,0,0.08)] md:hidden" aria-label="Mobile banking">
      <div class="mx-auto grid max-w-[520px] grid-cols-4">
        <?php
        $dock = [
            ['href' => '/dashboard', 'label' => 'Accounts', 'match' => '/dashboard'],
            ['href' => '/transfers', 'label' => 'Pay & Transfer', 'match' => '/transfers'],
            ['href' => '/mobile-deposit', 'label' => 'Deposit', 'match' => '/mobile-deposit'],
        ];
        foreach ($dock as $d): $active = $isActive($d['match']); ?>
          <a href="<?= e(url($d['href'])) ?>" <?= $active ? 'aria-current="page"' : '' ?> class="flex min-h-[58px] flex-col items-center justify-center gap-1 border-t-[3px] px-1 text-[9.5px] font-semibold <?= $active ? 'border-bank-red text-bank-navy' : 'border-transparent text-gray-500' ?>"><?= e($d['label']) ?></a>
        <?php endforeach; ?>
        <details class="group">
          <summary class="flex min-h-[58px] cursor-pointer list-none flex-col items-center justify-center gap-1 border-t-[3px] border-transparent px-1 text-[9.5px] font-semibold text-gray-500">Services</summary>
          <div class="fixed inset-x-3 bottom-[70px] z-40 max-h-[calc(100dvh-6rem)] overflow-y-auto border border-gray-300 bg-white shadow-dropdown" role="dialog" aria-label="More banking services">
            <div class="flex items-center justify-between border-b border-gray-200 px-4 py-3">
              <div>
                <p class="text-[13px] font-bold text-bank-navy">Menu &amp; services</p>
                <p class="text-[10px] text-gray-500">Signed in as <?= e($fullName) ?></p>
              </div>
            </div>
            <div class="grid grid-cols-1 divide-y divide-gray-100">
              <?php foreach ($moreLinks as $item): ?>
                <a href="<?= e(url($item['href'])) ?>" class="flex min-h-11 items-center gap-3 px-4 py-3 text-[12px] font-semibold text-bank-link"><?= e($item['label']) ?></a>
              <?php endforeach; ?>
            </div>
            <div class="border-t border-gray-200 p-3">
              <form method="post" action="<?= e(url('/logout')) ?>">
                <input type="hidden" name="_csrf" value="<?= e(Csrf::token()) ?>">
                <button type="submit" class="flex min-h-11 w-full items-center justify-center gap-2 border border-gray-300 bg-white px-4 text-[12px] font-semibold text-gray-700 hover:bg-gray-50">Sign out</button>
              </form>
            </div>
          </div>
        </details>
      </div>
    </nav>
  </div>
<?php endif; ?>
</body>
</html>
