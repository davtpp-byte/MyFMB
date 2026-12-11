<?php
/** @var string $csrf @var string|null $error @var string|null $identifier @var string|null $notice */
?>
<div class="border border-gray-300 bg-white shadow-panel">
  <div class="border-b border-gray-200 bg-bank-sand px-6 py-4">
    <h1 class="text-[19px] font-bold text-bank-navy">Sign in to Online Banking</h1>
    <p class="mt-0.5 text-[11.5px] text-gray-600">
      Not enrolled? <a href="<?= e(url('/signup')) ?>" class="font-semibold text-bank-link underline underline-offset-2">Enroll now</a>
    </p>
  </div>
  <form method="post" action="<?= e(url('/login')) ?>" class="space-y-4 px-6 py-6" autocomplete="on">
    <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
    <?php if (($notice ?? null) === 'mfa-enabled'): ?>
      <div role="status" class="flex items-start gap-2.5 border-l-4 border-y border-r border-bank-blue bg-blue-50 px-4 py-2.5 text-[13px] text-bank-navy">
        <div><p class="mb-0.5 font-bold">Authenticator protection is back on</p>Your sessions were ended. Sign in again with your password and a code from your authenticator app.</div>
      </div>
    <?php endif; ?>
    <?php if (($notice ?? null) === 'idle'): ?>
      <div class="flex items-start gap-2.5 border-l-4 border-y border-r border-bank-blue bg-blue-50 px-4 py-2.5 text-[13px] text-bank-navy">
        <div><p class="mb-0.5 font-bold">Signed out for security</p>You were signed out after 10 minutes of inactivity. Sign in again to continue.</div>
      </div>
    <?php endif; ?>
    <?php if (!empty($error)): ?>
      <div role="alert" class="flex items-start gap-2.5 border-l-4 border-y border-r border-bank-red bg-red-50 px-4 py-2.5 text-[13px] text-bank-red">
        <div><p class="mb-0.5 font-bold">Sign-in error</p><?= e($error) ?></div>
      </div>
    <?php endif; ?>
    <div class="w-full">
      <label for="login-username" class="mb-1 block text-[12px] font-bold text-gray-700">Username / User ID</label>
      <input id="login-username" name="identifier" type="text" required maxlength="190" autocomplete="username" autocapitalize="none" autocorrect="off" spellcheck="false"
             placeholder="Username or email" value="<?= e($identifier ?? '') ?>"
             class="h-10 w-full rounded border border-gray-400 bg-white px-3 text-[16px] text-gray-900 placeholder:text-gray-400 focus:border-bank-blue focus:outline-none focus:ring-2 focus:ring-blue-100 sm:text-[14px]">
      <p class="mt-1 text-[11px] text-gray-500">Existing members can still sign in with their email address.</p>
    </div>
    <div class="w-full">
      <label for="login-passcode" class="mb-1 block text-[12px] font-bold text-gray-700">Passcode</label>
      <div class="relative">
        <input id="login-passcode" name="password" type="password" required maxlength="256" autocomplete="current-password" placeholder="••••••••" autocapitalize="none" autocorrect="off" spellcheck="false" aria-controls="login-passcode"
               class="h-10 w-full rounded border border-gray-400 bg-white px-3 text-[16px] text-gray-900 placeholder:text-gray-400 focus:outline-none focus:ring-2 focus:border-bank-blue focus:ring-blue-100 sm:text-[14px] pr-16">
        <div class="absolute inset-y-0 right-1 flex items-center">
          <button type="button" data-password-toggle="login-passcode" aria-label="Show password" aria-controls="login-passcode" data-testid="password-toggle-login-passcode" class="h-8 rounded px-2 text-[12px] font-semibold text-bank-link underline underline-offset-2 hover:text-bank-blueDark focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-bank-blue focus-visible:ring-offset-1">Show</button>
        </div>
      </div>
    </div>
    <div class="flex items-center justify-between">
      <label class="flex items-center gap-2 text-[12px] text-gray-600">
        <input type="checkbox" class="h-3.5 w-3.5 rounded border-gray-400" checked> Save User ID
      </label>
      <details class="text-right">
        <summary class="cursor-pointer text-[12px] font-semibold text-bank-link underline underline-offset-2">Forgot your passcode?</summary>
        <p class="mt-1 max-w-[220px] text-[10.5px] leading-relaxed text-gray-500">Contact customer service if you need help resetting your passcode.</p>
      </details>
    </div>
    <button type="submit" class="inline-flex items-center justify-center gap-2 rounded font-semibold transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-bank-red focus-visible:ring-offset-1 disabled:cursor-not-allowed disabled:opacity-60 bg-bank-red text-white border border-bank-red hover:bg-bank-redDark focus-visible:ring-bank-red h-11 px-7 text-[14px] w-full">Log in securely</button>
  </form>
</div>
