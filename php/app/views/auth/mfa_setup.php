<?php
/**
 * Original: src/components/MfaForms.tsx (TotpSetupForm), rendered by src/app/(auth)/mfa/setup/page.tsx.
 * Variables: $secret (the pending setup key), $error (string|null), $csrf, $email (masked-free account email).
 *
 * The QR image is generated on this server (Fmb\Qr, php-qrcode) from the provisioning URI, as the original does.
 */
$emailText = isset($email) ? (string) $email : '';
?>
<div class="border border-gray-300 bg-white shadow-panel">
  <div class="border-b border-gray-200 bg-bank-sand px-6 py-4">
    <h1 class="text-[19px] font-bold text-bank-navy">Set up Google Authenticator</h1>
    <p class="mt-0.5 text-[11.5px] text-gray-600">One authenticator device is linked to <?= e($emailText) ?>.</p>
  </div>
  <div class="space-y-5 px-6 py-6">
    <ol class="list-decimal space-y-2 pl-5 text-[11.5px] leading-relaxed text-gray-700">
      <li>Open Google Authenticator on your phone and add a new account.</li>
      <li>Scan this QR code, or enter the setup key manually.</li>
      <li>Enter the current six-digit code from the app to finish setup.</li>
    </ol>
    <div class="flex flex-col items-center gap-3 border border-gray-200 bg-gray-50 p-4">
      <img src="<?= e($qrDataUrl) ?>" alt="Authenticator setup QR code" width="220" height="220" class="h-[220px] w-[220px] border border-gray-300 bg-white p-2">
      <div class="w-full text-center">
        <p class="text-[10px] font-bold uppercase tracking-wide text-gray-500">Manual setup key</p>
        <code data-testid="totp-secret" class="mt-1 inline-block select-all break-all rounded border border-gray-300 bg-white px-3 py-2 font-mono text-[13px] font-bold tracking-[0.16em] text-bank-navy"><?= e($secret) ?></code>
      </div>
    </div>
    <?php if (!empty($error)): ?>
      <div role="alert" class="flex items-start gap-2.5 border-l-4 border-y border-r border-bank-red bg-red-50 px-4 py-2.5 text-[13px] text-bank-redDark"><div><p class="mb-0.5 font-bold">Authenticator setup</p><?= e($error) ?></div></div>
    <?php endif; ?>
    <form method="post" action="<?= e(url('/mfa/setup')) ?>" class="space-y-4">
      <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
      <div class="w-full">
        <label for="six-digit-authenticator-code" class="mb-1 block text-[12px] font-bold text-gray-700">Six-digit authenticator code</label>
        <div class="relative">
          <input id="six-digit-authenticator-code" name="code" type="text" value="" inputmode="numeric" pattern="[0-9]{6}" minlength="6" maxlength="6" placeholder="123456" autocomplete="one-time-code" required
                 class="h-10 w-full rounded border bg-white px-3 text-[16px] text-gray-900 placeholder:text-gray-400 focus:outline-none focus:ring-2 sm:text-[14px] border-gray-400 focus:border-bank-blue focus:ring-blue-100">
        </div>
      </div>
      <button type="submit" class="inline-flex h-11 w-full items-center justify-center gap-2 rounded bg-bank-red px-7 text-[14px] font-semibold text-white border border-bank-red hover:bg-bank-redDark focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-offset-1 focus-visible:ring-bank-red">Verify and enable authenticator</button>
    </form>
    <p class="border-l-4 border-bank-red bg-gray-50 px-3 py-2 text-[10.5px] leading-relaxed text-gray-600">
      Keep your setup key private. If you lose your phone, an administrator must reset your authenticator.
    </p>
  </div>
</div>
