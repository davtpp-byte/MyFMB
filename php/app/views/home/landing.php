<?php
/**
 * Public homepage (src/app/page.tsx, LandingPage). Standalone document: the original renders it under the root
 * layout (src/app/layout.tsx), not the banking shell. Copy, classes and anchors follow the original.
 *
 * @var bool $signedIn
 */
use Fmb\Icons;

$nav = ['Checking', 'Savings & CDs', 'Credit Cards', 'Mortgage', 'Auto Loans', 'Investing', 'Small Business'];
$tiles = [
    ['icon' => 'Landmark', 'title' => 'Checking accounts', 'body' => 'Manage everyday spending with convenient account access and a debit card.', 'link' => 'Explore checking'],
    ['icon' => 'PiggyBank', 'title' => 'Savings & CDs', 'body' => 'Organize your savings and plan for the goals that matter to you.', 'link' => 'Explore savings'],
    ['icon' => 'CreditCard', 'title' => 'Credit cards', 'body' => 'Find card features for everyday purchases, travel, and recurring expenses.', 'link' => 'Explore cards'],
    ['icon' => 'House', 'title' => 'Home loans', 'body' => 'Explore options and guidance for planning your next home purchase.', 'link' => 'Explore home loans'],
];
$features = [
    ['Everyday accounts', 'Keep track of balances and recent activity.'],
    ['Savings tools', 'Organize savings around your plans and goals.'],
    ['Card services', 'Review card details and manage everyday purchases.'],
    ['Account insights', 'Find statements, transactions, and helpful account details.'],
];
$footer = [
    ['Personal', ['Checking', 'Savings & CDs', 'Credit Cards', 'Mortgage', 'Auto Loans', 'Home Equity']],
    ['Business & Wealth', ['Small Business', 'Commercial Banking', 'Wealth Management', 'FMB Investing', 'Private Bank', 'Retirement']],
    ['Support', ['Help & Support', 'Contact Us', 'Find a Location', 'Schedule an Appointment', 'Accessibility', 'Report Fraud']],
    ['About Us', ['Our Story', 'Investor Relations', 'Newsroom', 'Careers', 'Corporate Social Responsibility', 'Security Center']],
];
$explore = $signedIn ? 'View your accounts' : 'Enroll';
$explorePath = $signedIn ? '/dashboard' : '/signup';
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
  <meta name="theme-color" content="#002855">
  <meta name="description" content="Explore checking, savings, cards, and helpful account tools from FMB.">
  <title>FMB — Retail Banking</title>
  <link rel="icon" href="<?= e(url('/assets/favicon.svg')) ?>" type="image/svg+xml">
  <link rel="stylesheet" href="<?= e(url('/assets/app.css')) ?>">
</head>
<body>
<div class="min-h-screen bg-white">
  <!-- UTILITY BAR -->
  <div class="border-b border-gray-200 bg-gray-100">
    <div class="mx-auto flex h-9 max-w-[1180px] items-center justify-between px-4">
      <nav class="hidden items-center gap-1 text-[11px] text-gray-600 sm:flex">
        <a href="#products" class="flex items-center gap-1.5 px-2.5 py-1 hover:text-bank-navy hover:underline"><?= Icons::svg('Landmark', 'h-3 w-3') ?> Products</a>
        <a href="#security" class="px-2.5 py-1 hover:text-bank-navy hover:underline">Help &amp; Support</a>
        <a href="#security" class="px-2.5 py-1 hover:text-bank-navy hover:underline">Contact Us</a>
        <a href="#how" class="px-2.5 py-1 hover:text-bank-navy hover:underline">Schedule an Appointment</a>
      </nav>
      <div class="flex items-center gap-3">
        <div class="hidden items-center gap-1.5 rounded border border-gray-300 bg-white px-2 py-1 sm:flex">
          <?= Icons::svg('Search', 'h-3 w-3 text-gray-500') ?>
          <input class="w-32 bg-transparent text-[11px] text-gray-700 placeholder:text-gray-400 focus:outline-none" placeholder="How can we help?" aria-label="How can we help?">
        </div>
        <span class="text-[11px] text-gray-500">EN | ES</span>
      </div>
    </div>
  </div>

  <!-- HEADER -->
  <header class="border-b border-gray-200 bg-white">
    <div class="mx-auto flex max-w-[1180px] items-center justify-between px-4 py-3.5">
      <a href="<?= e(url('/')) ?>"><span class="inline-flex items-center gap-2.5"><img src="<?= e(url('/assets/fmb-logo.svg')) ?>" alt="FMB" width="195" height="30" class="h-[30px] w-auto"></span></a>
      <nav class="hidden items-center gap-0.5 lg:flex">
        <?php foreach ($nav as $item): ?>
          <a href="#products" class="px-3 py-2 text-[13px] font-semibold text-gray-700 hover:text-bank-red"><?= e($item) ?></a>
        <?php endforeach; ?>
      </nav>
      <div class="flex items-center gap-2 sm:gap-2.5">
        <?php if ($signedIn): ?>
          <a href="<?= e(url('/dashboard')) ?>" class="inline-flex h-9 shrink-0 items-center gap-1.5 whitespace-nowrap rounded bg-bank-red px-4 text-[13px] font-bold text-white hover:bg-bank-redDark sm:px-5">My account <?= Icons::svg('ArrowRight', 'h-3.5 w-3.5 shrink-0') ?></a>
        <?php else: ?>
          <a href="<?= e(url('/login')) ?>" class="inline-flex h-9 shrink-0 items-center justify-center whitespace-nowrap rounded border border-gray-400 bg-white px-3.5 text-[13px] font-bold leading-none text-bank-navy hover:bg-gray-50 sm:px-4">Log in</a>
          <a href="<?= e(url('/signup')) ?>" class="inline-flex h-9 shrink-0 items-center justify-center whitespace-nowrap rounded bg-bank-red px-3.5 text-center text-[13px] font-bold leading-tight text-white hover:bg-bank-redDark sm:px-5"><span>Enroll</span></a>
        <?php endif; ?>
      </div>
    </div>
  </header>

  <!-- HERO -->
  <section class="border-b border-gray-200 bg-bank-sand">
    <div class="mx-auto grid max-w-[1180px] items-stretch gap-0 px-4 lg:grid-cols-[1.15fr_1fr]">
      <div class="py-10 pr-0 lg:py-14 lg:pr-12">
        <p class="text-[12px] font-bold uppercase tracking-[0.18em] text-bank-red">Everyday banking, made simple</p>
        <h1 class="mt-3 text-[34px] font-bold leading-[1.15] tracking-tight text-bank-navy sm:text-[42px]">Make your money easier to manage.</h1>
        <p class="mt-4 max-w-xl text-[15px] leading-relaxed text-gray-700">Bring everyday spending, savings, and plans for what comes next together with clear, convenient account tools.</p>
        <div class="mt-7 flex flex-wrap items-center gap-3">
          <a href="<?= e(url($explorePath)) ?>" class="inline-flex h-11 items-center rounded bg-bank-red px-7 text-[14px] font-bold text-white hover:bg-bank-redDark"><?= e($explore) ?></a>
          <a href="#features" class="inline-flex h-11 items-center rounded border border-bank-navy bg-white px-7 text-[14px] font-bold text-bank-navy hover:bg-gray-50">Explore features</a>
        </div>
      </div>
      <div class="relative min-h-[320px] lg:min-h-full">
        <img src="<?= e(url('/assets/hero-couple.jpg')) ?>" alt="Customers reviewing their finances at home" class="absolute inset-0 h-full w-full object-cover">
        <div class="absolute bottom-5 left-5 right-5 border border-gray-300 bg-white p-5 shadow-dropdown">
          <p class="text-[11px] font-bold uppercase tracking-[0.14em] text-gray-500">Everyday account tools</p>
          <p class="mt-1.5 text-[24px] font-bold leading-tight text-bank-navy">A clear view of what matters.</p>
          <p class="mt-1.5 text-[11px] text-gray-500">Manage your accounts and stay connected to your plans.</p>
        </div>
      </div>
    </div>
  </section>

  <!-- PRODUCT TILES -->
  <section id="products" class="mx-auto max-w-[1180px] px-4 py-12">
    <h2 class="text-[22px] font-bold text-bank-navy">Explore our products</h2>
    <div class="mt-6 grid gap-5 sm:grid-cols-2 lg:grid-cols-4">
      <?php foreach ($tiles as $t): ?>
        <div class="flex flex-col border border-gray-300 bg-white p-5 shadow-panel">
          <div class="flex h-10 w-10 items-center justify-center rounded border border-bank-sand bg-bank-sand text-bank-navy"><?= Icons::svg($t['icon'], 'h-5 w-5') ?></div>
          <h3 class="mt-3.5 text-[15px] font-bold text-bank-navy"><?= e($t['title']) ?></h3>
          <p class="mt-1.5 flex-1 text-[12.5px] leading-relaxed text-gray-600"><?= e($t['body']) ?></p>
          <a href="#features" class="mt-3 inline-flex items-center gap-1 text-[12.5px] font-semibold text-bank-link underline underline-offset-2 hover:text-bank-blueDark"><?= e($t['link']) ?> <?= Icons::svg('ChevronRight', 'h-3.5 w-3.5') ?></a>
        </div>
      <?php endforeach; ?>
    </div>
  </section>

  <!-- EVERYDAY FEATURES -->
  <section id="features" class="border-y border-gray-200 bg-gray-50">
    <div class="mx-auto max-w-[1180px] px-4 py-12">
      <div class="flex flex-wrap items-end justify-between gap-4">
        <div>
          <h2 class="text-[22px] font-bold text-bank-navy">Tools for everyday life</h2>
          <p class="mt-1 text-[12px] text-gray-500">Straightforward ways to stay organized and plan ahead.</p>
        </div>
        <a href="<?= e(url($explorePath)) ?>" class="text-[12.5px] font-semibold text-bank-link underline underline-offset-2 hover:text-bank-blueDark"><?= e($explore) ?></a>
      </div>
      <div class="mt-6 overflow-x-auto border border-gray-300 bg-white">
        <table class="w-full text-left text-[13px]">
          <thead>
            <tr class="border-b border-gray-300 bg-bank-sand text-[11px] uppercase tracking-wide text-bank-navy">
              <th class="px-5 py-3 font-bold">Feature</th>
              <th class="px-5 py-3 font-bold">How it helps</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($features as [$product, $detail]): ?>
              <tr class="border-b border-gray-200 last:border-0 hover:bg-gray-50">
                <td class="px-5 py-3.5 font-semibold text-bank-navy"><?= e($product) ?></td>
                <td class="px-5 py-3.5 text-gray-600"><?= e($detail) ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>
  </section>

  <!-- SECURITY -->
  <section id="security" class="mx-auto max-w-[1180px] px-4 py-12">
    <div class="grid gap-10 lg:grid-cols-2">
      <div>
        <h2 class="text-[22px] font-bold text-bank-navy">Your security is our priority</h2>
        <p class="mt-3 max-w-xl text-[13.5px] leading-relaxed text-gray-600">We use advanced encryption, 24/7 fraud monitoring, and zero-liability protection to help keep your accounts safe. If something doesn't look right, our fraud specialists are available around the clock.</p>
        <div class="mt-6 grid grid-cols-2 gap-4">
          <?php foreach ([
              ['Shield', 'Zero liability', "You're never responsible for unauthorized transactions."],
              ['Lock', 'Secure sign-in', 'Multi-factor authentication, encrypted sessions, and automatic sign-out when you are idle.'],
              ['Phone', '24/7 support', 'Real people, any time — including holidays.'],
              ['Users', 'Fraud alerts', 'Instant notifications when we spot unusual activity.'],
          ] as [$icon, $title, $body]): ?>
            <div class="border border-gray-300 bg-white p-4">
              <?= Icons::svg($icon, 'h-5 w-5 text-bank-red') ?>
              <h3 class="mt-2.5 text-[13px] font-bold text-bank-navy"><?= e($title) ?></h3>
              <p class="mt-1 text-[11.5px] leading-relaxed text-gray-600"><?= e($body) ?></p>
            </div>
          <?php endforeach; ?>
        </div>
      </div>

      <div id="how" class="border border-gray-300 bg-white shadow-panel">
        <img src="<?= e(url('/assets/promo-advisor.jpg')) ?>" alt="Financial advisor meeting with clients" class="h-56 w-full object-cover">
        <div class="p-6">
          <p class="text-[11px] font-bold uppercase tracking-[0.16em] text-bank-red">FMB Wealth</p>
          <h3 class="mt-2 text-[19px] font-bold leading-snug text-bank-navy">Guidance from advisors who know your name</h3>
          <p class="mt-2.5 text-[12.5px] leading-relaxed text-gray-600">From your first savings account to retirement planning, our advisors are here with personalized strategies — in branch, by phone, or online.</p>
          <div class="mt-4 flex flex-wrap gap-3">
            <a href="<?= e(url($signedIn ? '/settings' : '/signup')) ?>" class="inline-flex h-10 items-center rounded bg-bank-navy px-5 text-[12.5px] font-bold text-white hover:bg-bank-navyDark">Meet an advisor</a>
            <a href="#products" class="inline-flex h-10 items-center rounded border border-gray-400 bg-white px-5 text-[12.5px] font-bold text-bank-navy hover:bg-gray-50">Learn more</a>
          </div>
        </div>
      </div>
    </div>
  </section>

  <!-- HOW IT WORKS -->
  <section class="border-y border-gray-200 bg-bank-sand">
    <div class="mx-auto max-w-[1180px] px-4 py-12">
      <h2 class="text-[22px] font-bold text-bank-navy">Getting started with FMB</h2>
      <div class="mt-7 grid gap-5 md:grid-cols-3">
        <?php foreach ([
            ['1', 'Users', 'Enroll', 'Share a few basic details to get started.'],
            ['2', 'Briefcase', 'Set up your account', 'Choose how to organize your everyday spending and savings.'],
            ['3', 'Calculator', 'Stay in control', 'Review account activity and manage everyday financial tasks.'],
        ] as [$n, $icon, $title, $body]): ?>
          <div class="border border-gray-300 bg-white p-6">
            <div class="flex h-8 w-8 items-center justify-center rounded bg-bank-red text-[13px] font-bold text-white"><?= e($n) ?></div>
            <h3 class="mt-3.5 flex items-center gap-2 text-[15px] font-bold text-bank-navy"><?= Icons::svg($icon, 'h-4 w-4 text-bank-navy') ?> <?= e($title) ?></h3>
            <p class="mt-1.5 text-[12.5px] leading-relaxed text-gray-600"><?= e($body) ?></p>
          </div>
        <?php endforeach; ?>
      </div>
    </div>
  </section>

  <!-- CTA BAND -->
  <section class="bg-bank-navy">
    <div class="mx-auto flex max-w-[1180px] flex-col items-start justify-between gap-6 px-4 py-11 md:flex-row md:items-center">
      <div>
        <h2 class="text-[24px] font-bold text-white">Ready to experience better banking?</h2>
        <p class="mt-1.5 text-[13.5px] text-white/75">Explore account features and everyday tools from FMB.</p>
      </div>
      <div class="flex flex-wrap gap-3">
        <a href="<?= e(url($explorePath)) ?>" class="inline-flex h-11 items-center rounded bg-bank-red px-7 text-[14px] font-bold text-white hover:bg-bank-redDark"><?= e($explore) ?></a>
        <a href="<?= e(url($signedIn ? '/transfer' : '/login')) ?>" class="inline-flex h-11 items-center rounded border border-white/40 px-7 text-[14px] font-bold text-white hover:bg-white/10"><?= $signedIn ? 'Make a transfer' : 'Log in' ?></a>
      </div>
    </div>
  </section>

  <!-- FOOTER -->
  <footer class="border-t border-gray-200 bg-gray-100">
    <div class="mx-auto max-w-[1180px] px-4 py-10">
      <div class="grid gap-8 sm:grid-cols-2 lg:grid-cols-4">
        <?php foreach ($footer as [$title, $links]): ?>
          <div>
            <h3 class="text-[12px] font-bold uppercase tracking-wider text-bank-navy"><?= e($title) ?></h3>
            <ul class="mt-3 space-y-2">
              <?php foreach ($links as $l): ?>
                <li><a href="#products" class="text-[12px] text-gray-600 hover:text-bank-navy hover:underline"><?= e($l) ?></a></li>
              <?php endforeach; ?>
            </ul>
          </div>
        <?php endforeach; ?>
      </div>
      <div class="mt-10 border-t border-gray-300 pt-6">
        <div class="flex flex-wrap items-center gap-x-6 gap-y-2 text-[11px] font-bold text-bank-navy"><span>© 2026 FMB.</span></div>
        <p class="mt-4 text-[10px] text-gray-500">Privacy Policy · Terms of Use · Accessibility · Service Agreement · Your Privacy Choices</p>
      </div>
    </div>
  </footer>
</div>
</body>
</html>
