<?php
/** Original: src/app/(auth)/enrollment/pending/page.tsx. Copy and structure reproduced from the source. */
use Fmb\Icons;
?>
<section class="border border-gray-300 bg-white shadow-panel">
  <div class="border-b border-gray-200 bg-bank-sand px-6 py-4">
    <h1 class="text-[19px] font-bold text-bank-navy">Enrollment received</h1>
    <p class="mt-0.5 text-[11.5px] text-gray-600">Your enrollment is being processed.</p>
  </div>
  <div class="space-y-4 px-6 py-6">
    <div class="flex items-start gap-3 border border-amber-200 bg-amber-50 px-4 py-3 text-[12px] leading-relaxed text-amber-950">
      <?= Icons::svg('Clock3', 'mt-0.5 h-4 w-4 shrink-0') ?>
      <p>You will be able to sign in once processing is complete. Please return to sign in later.</p>
    </div>
    <a href="<?= e(url('/login')) ?>" class="inline-flex h-11 w-full items-center justify-center rounded border border-bank-navy bg-bank-navy px-7 text-[14px] font-bold text-white hover:bg-bank-navyDark">Go to sign in</a>
  </div>
</section>
