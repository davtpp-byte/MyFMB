<?php
/** @var string $title @var string $content @var array|null $user @var string $mode @var bool $isAdmin @var array|null $flash */
use Fmb\Csrf;

$isRealLife = ($mode ?? 'NORMAL') === 'REAL_LIFE';
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="robots" content="noindex">
  <title><?= e($title) ?></title>
  <link rel="icon" href="<?= e(url('/assets/favicon.svg')) ?>" type="image/svg+xml">
  <link rel="stylesheet" href="<?= e(url('/assets/app.css')) ?>">
</head>
<body class="min-h-screen bg-bank-bg font-sans text-bank-ink">
  <?php if ($isAdmin && $user !== null): ?>
    <div class="<?= $isRealLife ? 'bg-teal-700 text-white' : 'bg-white text-bank-ink border-b border-bank-line' ?>" data-admin-mode="<?= e($mode) ?>">
      <div class="mx-auto flex max-w-6xl flex-wrap items-center justify-between gap-2 px-4 py-2 text-sm">
        <span class="font-bold tracking-wide <?= $isRealLife ? 'text-base uppercase' : '' ?>">
          <?= $isRealLife ? 'Real-life mode · scheduled posting' : 'Normal mode · immediate posting' ?>
        </span>
        <form method="post" action="<?= e(url('/admin/mode')) ?>" class="flex items-center gap-2">
          <input type="hidden" name="_csrf" value="<?= e(Csrf::token()) ?>">
          <input type="hidden" name="mode" value="<?= $isRealLife ? 'NORMAL' : 'REAL_LIFE' ?>">
          <button class="rounded border px-3 py-1 font-semibold <?= $isRealLife ? 'border-white text-white hover:bg-teal-600' : 'border-bank-blue text-bank-blue hover:bg-bank-sand' ?>">
            Switch to <?= $isRealLife ? 'Normal' : 'Real-life' ?> mode
          </button>
        </form>
      </div>
    </div>
  <?php endif; ?>

  <div role="note" data-fictional-banner class="border-b border-amber-400 bg-amber-100 px-4 py-2 text-center text-sm font-semibold text-amber-950">
    Demo bank: every balance, transaction and history entry shown here is fictional. Rows marked <span class="rounded border border-amber-500 bg-white px-1 text-[11px] uppercase">Simulated</span> are generated demo activity.
  </div>

  <header class="bg-bank-navy text-white">
    <div class="mx-auto flex max-w-6xl items-center justify-between px-4 py-3">
      <a href="<?= e(url($user ? '/dashboard' : '/login')) ?>" class="inline-flex items-center" aria-label="FMB home"><img src="<?= e(url('/assets/fmb-logo-white.svg')) ?>" alt="FMB" class="h-7 w-auto"></a>
      <?php if ($user !== null): ?>
        <nav aria-label="Main" class="flex flex-wrap items-center gap-4 text-sm">
          <a class="hover:underline" href="<?= e(url('/dashboard')) ?>">Accounts</a>
          <a class="hover:underline" href="<?= e(url('/transactions')) ?>">Transactions</a>
          <a class="hover:underline" href="<?= e(url('/statements')) ?>">Statements</a>
          <a class="hover:underline" href="<?= e(url('/transfers')) ?>">Transfers</a>
          <a class="hover:underline" href="<?= e(url('/bill-pay')) ?>">Bill pay</a>
          <a class="hover:underline" href="<?= e(url('/cards')) ?>">Cards</a>
          <a class="hover:underline" href="<?= e(url('/linked-accounts')) ?>">Linked accounts</a>
          <a class="hover:underline" href="<?= e(url('/mobile-deposit')) ?>">Mobile deposit</a>
          <a class="hover:underline" href="<?= e(url('/products')) ?>">Products</a>
          <a class="hover:underline" href="<?= e(url('/settings')) ?>">Settings</a>
          <?php if ($isAdmin): ?><a class="font-semibold text-red-200 hover:underline" href="<?= e(url('/admin')) ?>">Approvals</a><?php endif; ?>
          <form method="post" action="<?= e(url('/logout')) ?>" class="inline">
            <input type="hidden" name="_csrf" value="<?= e(Csrf::token()) ?>">
            <button class="rounded border border-white/60 px-3 py-1 hover:bg-bank-navyDark">Sign out</button>
          </form>
        </nav>
      <?php endif; ?>
    </div>
    <div class="h-1 bg-bank-red"></div>
  </header>

  <main class="mx-auto max-w-6xl px-4 py-6">
    <?php if (!empty($flash)): ?>
      <div role="status" class="mb-4 rounded border px-4 py-3 text-sm <?= $flash['error'] ? 'border-bank-red bg-red-50 text-bank-redDark' : 'border-teal-600 bg-teal-50 text-teal-900' ?>"><?= e($flash['text']) ?></div>
    <?php endif; ?>
    <?= $content ?>
  </main>

  <footer class="mx-auto max-w-6xl px-4 pb-8 pt-4 text-xs text-gray-600">
    FMB is a fictional product demonstration. Balances, statements and history are simulated and are not evidence of actual banking activity.
  </footer>
</body>
</html>
