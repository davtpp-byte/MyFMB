<?php /** @var string $csrf @var string|null $error */ ?>
<section class="mx-auto mt-6 max-w-md rounded bg-white p-6 shadow-panel">
  <h1 class="mb-1 text-2xl font-bold text-bank-navy">Enter your authenticator code</h1>
  <p class="mb-5 text-sm text-gray-600">Open your authenticator app and enter the current six-digit code for FMB.</p>

  <?php if (!empty($error)): ?>
    <div role="alert" class="mb-4 rounded border border-bank-red bg-red-50 px-3 py-2 text-sm text-bank-redDark"><?= e($error) ?></div>
  <?php endif; ?>

  <form method="post" action="<?= e(url('/mfa/verify')) ?>" class="space-y-4">
    <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
    <label class="block text-sm font-semibold">Six-digit code
      <input name="code" inputmode="numeric" pattern="[0-9 ]{6,8}" maxlength="8" required autocomplete="one-time-code"
             class="mt-1 w-full rounded border border-bank-line px-3 py-2 text-lg tracking-widest focus:border-bank-blue focus:outline-none">
    </label>
    <button class="w-full rounded bg-bank-blue px-4 py-2 font-semibold text-white hover:bg-bank-blueDark">Verify and sign in</button>
  </form>
  <p class="mt-4 text-sm"><a class="bank-link" href="<?= e(url('/login')) ?>">Start over</a></p>
</section>
