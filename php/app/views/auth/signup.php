<?php
/** Original SignupForm (src/components/AuthForms.tsx): enrollment is handled by the bank. */
?>
<div class="border border-gray-300 bg-white shadow-panel">
  <div class="border-b border-gray-200 bg-bank-sand px-6 py-4">
    <h1 class="text-[19px] font-bold text-bank-navy">Enrollment is handled by your bank</h1>
    <p class="mt-0.5 text-[11.5px] text-gray-600">
      Already enrolled? <a href="<?= e(url('/login')) ?>" class="font-semibold text-bank-link underline underline-offset-2">Sign in</a>
    </p>
  </div>
  <div class="space-y-5 px-6 py-6">
    <p class="text-[13px] leading-relaxed text-gray-700">
      To open an account, contact FMB — visit a branch, or call Support. Online self-enrollment is not available.
    </p>
    <div class="flex flex-wrap gap-3">
      <a href="<?= e(url('/help')) ?>" class="inline-flex h-9 items-center rounded bg-bank-navy px-4 text-[12px] font-bold text-white hover:bg-bank-navyDark">Contact Support</a>
      <a href="<?= e(url('/login')) ?>" class="inline-flex h-9 items-center rounded border border-gray-400 bg-white px-4 text-[12px] font-bold text-bank-navy hover:bg-gray-50">Sign in</a>
    </div>
  </div>
</div>
