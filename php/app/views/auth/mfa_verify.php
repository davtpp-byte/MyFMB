<?php
/**
 * Original TotpLoginForm (src/components/MfaForms.tsx): the method chooser and the verification step.
 *
 * Audit against the original: the only verification the original backend performs is the authenticator
 * code (verifyTotpLoginAction). Its SMS, email and app-approval cards are presentational: selecting one shows
 * its own text but the step still checks the authenticator code. This template reproduces that behaviour.
 *
 * @var string $csrf @var string|null $error @var array{phoneLastFour: ?string, emailMasked: ?string} $contact
 */
use Fmb\Csrf;
use Fmb\Icons;

$phone = $contact['phoneLastFour'] ?? null;
$email = $contact['emailMasked'] ?? null;
$noPhone = 'No phone number registered';
$noEmail = 'No email address registered';

$methods = [
    'authenticator' => [
        'label' => 'Authenticator app',
        'selected' => 'Authenticator app',
        'instructions' => 'Enter the current six-digit code from Authenticator for your account.',
    ],
    'sms' => [
        'label' => 'Text message to phone',
        'selected' => $phone ? 'Text message to phone ending in ' . $phone : 'Text message to phone (' . $noPhone . ')',
        'instructions' => 'Enter the six-digit code from your phone to verify.',
    ],
    'email' => [
        'label' => 'Email code',
        'selected' => $email ? 'Email code to ' . $email : 'Email code (' . $noEmail . ')',
        'instructions' => 'Enter the six-digit code from your email to verify.',
    ],
    'app' => [
        'label' => 'Approve in the FMB app',
        'selected' => 'Approve in the FMB app',
        'instructions' => 'Enter the current six-digit code from your account to verify your sign-in.',
    ],
];

$error = $error ?? null;
$showStep = !empty($error);
$initial = 'authenticator';
$card = static function (string $method, string $icon, bool $featured, bool $wide, string $body) use ($methods): string {
    $m = $methods[$method];
    $classes = 'flex w-full items-start gap-3 border p-3.5 text-left transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-bank-blue focus-visible:ring-offset-1 '
        . ($featured ? 'border-bank-blue bg-blue-50/60 hover:bg-blue-50' : 'border-gray-300 bg-white hover:border-bank-blue hover:bg-gray-50')
        . ($wide ? ' sm:col-span-2' : '');
    $testId = $method === 'app' ? 'mfa-method-app-approval' : 'mfa-method-' . $method;
    return '<button type="button" data-testid="' . $testId . '" data-mfa-choose="' . e($method) . '"'
        . ' data-selected="' . e($m['selected']) . '" data-instructions="' . e($m['instructions']) . '" class="' . $classes . '">'
        . '<span class="mt-0.5 flex h-8 w-8 shrink-0 items-center justify-center rounded-full border border-gray-200 bg-white text-bank-blue">' . Icons::svg($icon, 'h-4 w-4') . '</span>'
        . '<span class="min-w-0 flex-1"><span class="flex flex-wrap items-center gap-2"><span class="text-[12px] font-bold text-bank-navy">' . e($m['label']) . '</span></span>'
        . $body . '</span></button>';
};
$smsBody = '<span data-testid="mfa-sms-destination" class="mt-1 block text-[11px] leading-relaxed text-gray-700">'
    . ($phone ? 'Phone ending in <strong>' . e($phone) . '</strong>' : e($noPhone)) . '</span>';
$emailBody = '<span data-testid="mfa-email-destination" class="mt-1 block break-all text-[11px] leading-relaxed text-gray-700">'
    . ($email ? '<strong>' . e($email) . '</strong>' : e($noEmail)) . '</span>';
$appBody = '<span class="mt-1 block text-[10px] leading-relaxed text-gray-500">Approve this sign-in from your FMB app.</span>';
$authBody = '<span class="mt-1 block text-[10.5px] leading-relaxed text-gray-600">Enter the six-digit code from Authenticator.</span>';
?>
<div class="border border-gray-300 bg-white shadow-panel" data-mfa-root data-initial="<?= $showStep ? 'step' : 'chooser' ?>">
  <div class="border-b border-gray-200 bg-bank-sand px-6 py-4">
    <h1 data-mfa-title class="text-[19px] font-bold text-bank-navy"><?= $showStep ? 'Verify your sign-in' : 'Choose a verification method' ?></h1>
    <p class="mt-0.5 text-[11.5px] text-gray-600">Sign-in verification for your FMB account.</p>
  </div>

  <div class="space-y-5 px-6 py-6">
    <section data-mfa-chooser aria-labelledby="methods-heading" class="space-y-3" <?= $showStep ? 'hidden' : '' ?>>
      <h2 id="methods-heading" class="text-[10px] font-bold uppercase tracking-wide text-gray-500">Select how you want to verify</h2>
      <?= $card('authenticator', 'KeyRound', true, false, $authBody) ?>
      <div class="grid gap-3 sm:grid-cols-2">
        <?= $card('sms', 'Smartphone', false, false, $smsBody) ?>
        <?= $card('email', 'Mail', false, false, $emailBody) ?>
        <?= $card('app', 'ShieldCheck', false, true, $appBody) ?>
      </div>
    </section>

    <div data-mfa-step data-testid="mfa-authenticator-step" class="space-y-4" <?= $showStep ? '' : 'hidden' ?>>
      <div data-testid="mfa-verification-notice">
        <div class="flex items-start gap-2.5 border-l-4 border-y border-r border-bank-blue bg-blue-50 px-4 py-2.5 text-[13px] text-bank-navy">
          <div>
            <p class="mb-0.5 font-bold">Verification</p>
            You selected: <span data-testid="mfa-selected-destination" data-mfa-selected><?= e($methods[$initial]['selected']) ?></span>. <span data-mfa-instructions><?= e($methods[$initial]['instructions']) ?></span>
          </div>
        </div>
      </div>

      <?php if ($showStep && !empty($error)): ?>
        <div role="alert" class="flex items-start gap-2.5 border-l-4 border-y border-r border-bank-red bg-red-50 px-4 py-2.5 text-[13px] text-bank-red">
          <div><p class="mb-0.5 font-bold">Sign-in verification</p><?= e($error) ?></div>
        </div>
      <?php endif; ?>

      <form method="post" action="<?= e(url('/mfa/verify')) ?>" class="space-y-4" aria-label="Verification">
        <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
        <div class="w-full">
          <label for="mfa-code" class="mb-1 block text-[12px] font-bold text-gray-700">Six-digit authenticator code</label>
          <input id="mfa-code" name="code" type="text" inputmode="numeric" pattern="[0-9]{6}" minlength="6" maxlength="6" placeholder="123456" autocomplete="one-time-code" required
                 class="h-10 w-full rounded border border-gray-400 bg-white px-3 text-[16px] text-gray-900 placeholder:text-gray-400 focus:outline-none focus:ring-2 focus:border-bank-blue focus:ring-blue-100 sm:text-[14px]">
        </div>
        <button type="submit" class="inline-flex items-center justify-center gap-2 rounded font-semibold transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-bank-red focus-visible:ring-offset-1 disabled:cursor-not-allowed disabled:opacity-60 bg-bank-red text-white border border-bank-red hover:bg-bank-redDark focus-visible:ring-bank-red h-11 px-7 text-[14px] w-full">Verify and sign in</button>
      </form>

      <button type="button" data-mfa-back data-testid="mfa-back" class="inline-flex items-center justify-center gap-2 rounded font-semibold transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-gray-400 focus-visible:ring-offset-1 disabled:cursor-not-allowed disabled:opacity-60 border border-gray-400 bg-white text-bank-navy hover:bg-gray-50 focus-visible:ring-gray-400 h-10 px-5 text-[13px] w-full">Back to verification methods</button>
    </div>
  </div>
</div>
