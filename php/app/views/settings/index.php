<?php
/** @var array $profile @var array|null $notice @var string $csrf */
?>
<h1 class="text-2xl font-bold text-bank-navy">Settings</h1>
<p class="mb-5 text-sm text-gray-700">Keep your contact details current, and change your passcode.</p>

<?php if (!empty($notice)): ?>
  <div role="<?= $notice['error'] ? 'alert' : 'status' ?>" class="mb-4 rounded border px-4 py-3 text-sm <?= $notice['error'] ? 'border-bank-red bg-red-50 text-bank-redDark' : 'border-teal-600 bg-teal-50 text-teal-900' ?>"><?= e($notice['text']) ?></div>
<?php endif; ?>

<section aria-labelledby="profile-heading" class="mb-8">
  <h2 id="profile-heading" class="mb-2 text-xl font-bold text-bank-navy">Profile</h2>
  <form method="post" action="<?= e(url('/settings/profile')) ?>" class="grid gap-3 rounded bg-white p-4 shadow-panel sm:grid-cols-2" data-profile-form>
    <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
    <label class="block text-sm font-semibold">First name
      <input name="firstName" maxlength="100" value="<?= e($profile['first_name']) ?>" class="mt-1 w-full rounded border border-bank-line px-3 py-2">
    </label>
    <label class="block text-sm font-semibold">Last name
      <input name="lastName" maxlength="100" value="<?= e($profile['last_name']) ?>" class="mt-1 w-full rounded border border-bank-line px-3 py-2">
    </label>
    <label class="block text-sm font-semibold">Phone (optional)
      <input name="phone" inputmode="tel" maxlength="32" value="<?= e((string) $profile['phone']) ?>" class="mt-1 w-full rounded border border-bank-line px-3 py-2">
    </label>
    <p class="text-sm text-gray-600 sm:col-span-2">Email: <?= e($profile['email']) ?></p>
    <div><button class="rounded bg-bank-blue px-4 py-2 text-sm font-semibold text-white hover:bg-bank-blueDark">Save profile</button></div>
  </form>
</section>

<section aria-labelledby="username-heading" class="mb-8">
  <h2 id="username-heading" class="mb-2 text-xl font-bold text-bank-navy">Username / User ID</h2>
  <?php if (!empty($profile['username'])): ?>
    <p class="rounded bg-white p-4 text-sm shadow-panel">Your Username / User ID is <span class="font-mono font-semibold" data-username><?= e($profile['username']) ?></span>. You can sign in with it or your email.</p>
  <?php else: ?>
    <form method="post" action="<?= e(url('/settings/username')) ?>" class="grid gap-3 rounded bg-white p-4 shadow-panel sm:max-w-md" data-username-form>
      <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
      <label class="block text-sm font-semibold">Choose a Username / User ID
        <input name="username" required minlength="3" maxlength="32" autocomplete="off" class="mt-1 w-full rounded border border-bank-line px-3 py-2">
      </label>
      <p class="text-xs text-gray-600">3–32 characters: letters, numbers, periods, underscores and hyphens. You can sign in with it or your email. You can set this once.</p>
      <div><button class="rounded bg-bank-blue px-4 py-2 text-sm font-semibold text-white hover:bg-bank-blueDark">Save Username / User ID</button></div>
    </form>
  <?php endif; ?>
</section>

<section aria-labelledby="passcode-heading" class="mb-8">
  <h2 id="passcode-heading" class="mb-2 text-xl font-bold text-bank-navy">Change passcode</h2>
  <?php if ((int) $profile['mfa_enabled'] !== 1): ?>
    <p class="rounded bg-white p-4 text-sm shadow-panel">Set up Google Authenticator before you can change your passcode. Sign out and sign in again to enrol.</p>
  <?php else: ?>
    <form method="post" action="<?= e(url('/settings/passcode')) ?>" class="grid gap-3 rounded bg-white p-4 shadow-panel sm:max-w-md" data-passcode-form>
      <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
      <label class="block text-sm font-semibold">Current passcode
        <input type="password" name="currentPassword" required autocomplete="current-password" class="mt-1 w-full rounded border border-bank-line px-3 py-2">
      </label>
      <label class="block text-sm font-semibold">New passcode (at least 8 characters)
        <input type="password" name="newPassword" required minlength="8" autocomplete="new-password" class="mt-1 w-full rounded border border-bank-line px-3 py-2">
      </label>
      <label class="block text-sm font-semibold">Current code from Google Authenticator
        <input name="totpCode" required inputmode="numeric" pattern="[0-9]{6}" maxlength="6" autocomplete="one-time-code" class="mt-1 w-full rounded border border-bank-line px-3 py-2">
      </label>
      <div><button class="rounded bg-bank-blue px-4 py-2 text-sm font-semibold text-white hover:bg-bank-blueDark">Change passcode</button></div>
    </form>
  <?php endif; ?>
</section>
