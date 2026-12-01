<?php /** @var string $csrf @var string|null $error @var string $secretGroups @var string $uri */ ?>
<section class="mx-auto mt-6 max-w-lg rounded bg-white p-6 shadow-panel">
  <h1 class="mb-1 text-2xl font-bold text-bank-navy">Set up your authenticator</h1>
  <p class="mb-4 text-sm text-gray-700">Add FMB to an authenticator app such as Google Authenticator. Enter the setup key, or open the link on a phone that has the app installed. Then enter the six-digit code the app shows.</p>

  <div class="mb-4 rounded border border-bank-line bg-bank-sand p-3">
    <div class="text-xs font-semibold uppercase tracking-wide text-gray-600">Setup key</div>
    <div class="mt-1 break-all font-mono text-lg tracking-widest" data-testid="totp-secret"><?= e($secretGroups) ?></div>
    <a class="mt-2 inline-block text-sm bank-link" href="<?= e($uri) ?>">Open in authenticator app</a>
  </div>

  <?php if (!empty($error)): ?>
    <div role="alert" class="mb-4 rounded border border-bank-red bg-red-50 px-3 py-2 text-sm text-bank-redDark"><?= e($error) ?></div>
  <?php endif; ?>

  <form method="post" action="<?= e(url('/mfa/setup')) ?>" class="space-y-4">
    <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
    <label class="block text-sm font-semibold">Six-digit code
      <input name="code" inputmode="numeric" pattern="[0-9 ]{6,8}" maxlength="8" required autocomplete="one-time-code"
             class="mt-1 w-full rounded border border-bank-line px-3 py-2 text-lg tracking-widest focus:border-bank-blue focus:outline-none">
    </label>
    <button class="w-full rounded bg-bank-blue px-4 py-2 font-semibold text-white hover:bg-bank-blueDark">Confirm and continue</button>
  </form>
</section>
