<?php
/** Original: src/app/(app)/services/page.tsx. Copy and structure reproduced from the source. */
use Fmb\Icons;

$services = [
    ['/products', 'Open an account or apply for a card', 'Apply for business checking, extra savings, a debit card or a credit card. New products appear after approval.', 'Landmark'],
    ['/transfer?tab=transfer', 'Transfer between accounts', 'Move money between your checking and savings accounts.', 'ArrowLeftRight'],
    ['/transfer?tab=send', 'Send money', 'Send money to another FMB member using Quick Pay.', 'ArrowUpRight'],
    ['/receive', 'Receive money', 'Request money from another FMB member.', 'HandCoins'],
    ['/mobile-deposit', 'Mobile deposit', 'Submit check details for mobile deposit; images stay on your device.', 'Camera'],
    ['/transfer?tab=deposit', 'Add funds from bank', 'Add funds to your account using an available deposit option.', 'Landmark'],
    ['/bill-pay', 'Bill Pay', 'Save billers and schedule payments.', 'ReceiptText'],
    ['/cards', 'Card services', 'View issued cards, freeze or unfreeze them, and adjust spending limits.', 'CreditCard'],
    ['/transactions', 'Account activity', 'Search your account activity and track transactions.', 'FileText'],
    ['/statements', 'Statements & documents', 'Review and print monthly account summaries.', 'FileText'],
    ['/linked-accounts', 'Linked accounts', 'Add external accounts for transfers.', 'Landmark'],
    ['/help', 'Help & support', 'Read answers about transfers, deposits, sessions and service limits.', 'FileText'],
    ['/settings', 'Profile & security settings', 'Manage your profile and sign-in settings.', 'Settings'],
];
?>
<div class="mb-5 border-b border-gray-300 pb-4">
  <div class="flex flex-col justify-between gap-3 sm:flex-row sm:items-end">
    <div>
      <h1 class="text-[24px] font-bold leading-tight text-bank-navy">Services</h1>
      <p class="mt-1 text-[12px] text-gray-500">Choose a banking task or manage your account.</p>
    </div>
  </div>
</div>
<div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
  <?php foreach ($services as [$href, $title, $body, $icon]): ?>
    <a href="<?= e(url($href)) ?>" class="group block">
      <section class="h-full border border-gray-300 bg-white shadow-panel transition-colors group-hover:border-bank-link">
        <div class="flex h-full items-start gap-3 p-4">
          <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-full bg-bank-sand text-bank-navy"><?= Icons::svg($icon, 'h-5 w-5') ?></span>
          <span class="min-w-0">
            <span class="block text-[13px] font-bold text-bank-link group-hover:underline"><?= e($title) ?></span>
            <span class="mt-1 block text-[11px] leading-relaxed text-gray-600"><?= e($body) ?></span>
          </span>
        </div>
      </section>
    </a>
  <?php endforeach; ?>
</div>
<p class="mt-5 border-t border-gray-200 pt-3 text-[10.5px] leading-relaxed text-gray-500">
  Request details and balance updates appear in account activity.
</p>
