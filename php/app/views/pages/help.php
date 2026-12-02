<?php
/** Original: src/app/(app)/help/page.tsx. Copy and structure reproduced from the source. */
use Fmb\Icons;

$faqs = [
    ['Why did I land on the sign-in page?', 'A protected page needs a valid session. For your protection we sign you out after 10 minutes of inactivity, and you will need to sign in again. Ordinary account, activity, transfer and service links keep you signed in while you are using them; the mobile Sign out control is inside the Menu.'],
    ['Can I send money to another member?', 'Use Send money / Quick Pay to send funds to another FMB member. Payments appear in account activity as they are processed.'],
    ['How can I receive money?', 'Use Receive money to request funds from another member. If they choose to pay, the transfer appears in account activity as it is processed.'],
    ['How does mobile check deposit work?', 'Check images stay on your device. Your deposit appears in account activity as it is processed.'],
    ['How do ACH deposits and bill payments work?', 'Deposit and bill payment details appear in account activity as they are processed.'],
    ['Where are statements and card controls?', 'Open Services from the bottom navigation (or Menu from the top), then choose Statements & documents or Cards & products. They are also available from the desktop navigation.'],
    ['How do I open another account or get a card?', 'Use Open an account from Account Summary or Services. You can apply for business checking and savings, extra personal accounts, a debit card on a checking account, or a credit card. Each application is reviewed; after approval the product appears below your existing accounts (cards in the Cards section). An administrator can also credit deposit accounts and credit cards.'],
    ['Why does older activity keep appearing?', 'If generated history was included when the account was approved, the same pattern of payroll, bills, transfers, debits and credits continues after opening so the ledger stays current as days pass. An administrator can pause or resume that generated activity, delete individual entries, or lock an account and record a reason.'],
];
$links = [
    ['Send or transfer', '/transfers'],
    ['Receive money', '/receive'],
    ['Mobile deposit', '/mobile-deposit'],
    ['Bill Pay', '/bill-pay'],
];
?>
<div class="mb-5 border-b border-gray-300 pb-4">
  <div class="flex flex-col justify-between gap-3 sm:flex-row sm:items-end">
    <div>
      <h1 class="text-[24px] font-bold leading-tight text-bank-navy">Help &amp; Support</h1>
      <p class="mt-1 text-[12px] text-gray-500">Answers about FMB services and account activity.</p>
    </div>
  </div>
</div>
<div class="grid gap-5 lg:grid-cols-[minmax(0,1fr)_300px]">
  <section class="border border-gray-300 bg-white shadow-panel">
    <header class="flex items-center justify-between border-b border-gray-200 bg-gray-50 px-5 py-3">
      <h2 class="text-[15px] font-bold text-bank-navy">Common questions</h2>
    </header>
    <div class="divide-y divide-gray-200 p-0">
      <?php foreach ($faqs as [$question, $answer]): ?>
        <details class="group px-4 py-3.5 sm:px-5">
          <summary class="flex cursor-pointer list-none items-center justify-between gap-3 text-[12.5px] font-semibold text-gray-900">
            <span class="flex items-center gap-2"><?= Icons::svg('CircleHelp', 'h-4 w-4 shrink-0 text-bank-navy') ?><?= e($question) ?></span>
            <span class="text-gray-400 group-open:rotate-180">⌄</span>
          </summary>
          <p class="mt-3 pl-6 text-[11.5px] leading-relaxed text-gray-600"><?= e($answer) ?></p>
        </details>
      <?php endforeach; ?>
    </div>
  </section>
  <aside class="space-y-4">
    <section class="border border-gray-300 bg-white shadow-panel">
      <header class="flex items-center justify-between border-b border-gray-200 bg-gray-50 px-5 py-3">
        <h2 class="text-[15px] font-bold text-bank-navy">Go to a service</h2>
      </header>
      <div class="space-y-2 p-4">
        <?php foreach ($links as [$label, $href]): ?>
          <a href="<?= e(url($href)) ?>" class="block text-[11.5px] font-semibold text-bank-link underline underline-offset-2"><?= e($label) ?></a>
        <?php endforeach; ?>
      </div>
    </section>
    <div class="border border-gray-300 bg-gray-50 p-4 text-[11px] leading-relaxed text-gray-600">
      <h2 class="flex items-center gap-2 text-[12px] font-bold text-bank-navy"><?= Icons::svg('MessageCircleQuestion', 'h-4 w-4') ?> About support</h2>
      <p class="mt-2">Contact us through Help &amp; Support for help with your account, transfers, deposits and other services.</p>
      <a href="<?= e(url('/services')) ?>" class="mt-3 inline-flex items-center gap-1 font-semibold text-bank-link underline underline-offset-2"><?= Icons::svg('BookOpen', 'h-3.5 w-3.5') ?> View all services</a>
    </div>
  </aside>
</div>
