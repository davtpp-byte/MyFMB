<?php
/**
 * Authenticator step of the original TotpLoginForm (src/components/MfaForms.tsx, AuthenticatorStep).
 * Only the authenticator-app method is ported; the original's SMS, email and app-approval cards are
 * not offered because the PHP backend does not implement them (see the parity checklist, section 7).
 *
 * @var string $csrf @var string|null $error
 */
?>
<div class="border border-gray-300 bg-white shadow-panel" data-testid="mfa-authenticator-step">
  <div class="border-b border-gray-200 bg-bank-sand px-6 py-4">
    <h1 class="text-[19px] font-bold text-bank-navy">Verify your sign-in</h1>
    <p class="mt-0.5 text-[11.5px] text-gray-600">Sign-in verification for your FMB account.</p>
  </div>

  <div class="space-y-4 px-6 py-6">
    <div data-testid="mfa-verification-notice" class="flex items-start gap-2.5 border-l-4 border-y border-r border-bank-blue bg-blue-50 px-4 py-2.5 text-[13px] text-bank-navy">
      <div>
        <p class="mb-0.5 font-bold">Verification</p>
        You selected: <span data-testid="mfa-selected-destination">Authenticator app</span>. Enter the current six-digit code from Authenticator for your account.
      </div>
    </div>

    <?php if (!empty($error)): ?>
      <div role="alert" class="flex items-start gap-2.5 border-l-4 border-y border-r border-bank-red bg-red-50 px-4 py-2.5 text-[13px] text-bank-red">
        <div><p class="mb-0.5 font-bold">Sign-in verification</p><?= e($error) ?></div>
      </div>
    <?php endif; ?>

    <form method="post" action="<?= e(url('/mfa/verify')) ?>" class="space-y-4" aria-label="Verification">
      <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
      <div class="w-full">
        <label for="mfa-code" class="mb-1 block text-[12px] font-bold text-gray-700">Six-digit authenticator code</label>
        <input id="mfa-code" name="code" inputmode="numeric" pattern="[0-9 ]{6,8}" maxlength="8" required autocomplete="one-time-code" placeholder="123456"
               class="h-10 w-full rounded border border-gray-400 bg-white px-3 text-[16px] tracking-widest text-gray-900 placeholder:text-gray-400 focus:border-bank-blue focus:outline-none focus:ring-2 focus:ring-blue-100 sm:text-[14px]">
      </div>
      <button type="submit" class="inline-flex h-11 w-full items-center justify-center gap-2 rounded border border-bank-red bg-bank-red px-7 text-[14px] font-semibold text-white hover:bg-bank-redDark focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-bank-red focus-visible:ring-offset-1">Verify and sign in</button>
    </form>

    <a href="<?= e(url('/login')) ?>" class="inline-flex h-10 w-full items-center justify-center rounded border border-gray-400 bg-white px-5 text-[13px] font-semibold text-bank-navy hover:bg-gray-50">Back to sign in</a>
  </div>
</div>
