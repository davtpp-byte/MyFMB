<?php /** @var string $csrf @var string|null $error @var string|null $identifier */ ?>
<section class="mx-auto mt-6 max-w-md rounded bg-white p-6 shadow-panel">
  <h1 class="mb-1 text-2xl font-bold text-bank-navy">Sign in</h1>
  <p class="mb-5 text-sm text-gray-600">Use your email or username and your password. You will then confirm with your authenticator app.</p>

  <?php if (!empty($error)): ?>
    <div role="alert" class="mb-4 rounded border border-bank-red bg-red-50 px-3 py-2 text-sm text-bank-redDark"><?= e($error) ?></div>
  <?php endif; ?>

  <form method="post" action="<?= e(url('/login')) ?>" class="space-y-4" autocomplete="on">
    <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
    <label class="block text-sm font-semibold">Email or username
      <input name="identifier" required maxlength="190" autocomplete="username" value="<?= e($identifier ?? '') ?>"
             class="mt-1 w-full rounded border border-bank-line px-3 py-2 focus:border-bank-blue focus:outline-none">
    </label>
    <label class="block text-sm font-semibold">Password
      <input name="password" type="password" required maxlength="256" autocomplete="current-password"
             class="mt-1 w-full rounded border border-bank-line px-3 py-2 focus:border-bank-blue focus:outline-none">
    </label>
    <button class="w-full rounded bg-bank-blue px-4 py-2 font-semibold text-white hover:bg-bank-blueDark">Continue</button>
  </form>
</section>
