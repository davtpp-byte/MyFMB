<?php
/**
 * Original: src/app/(app)/settings/page.tsx and src/components/SettingsForms.tsx (ProfileForm, PasswordForm, UsernameForm).
 *
 * Each form posts to its own action. The result (error or success) is shown inside the form that was submitted,
 * as in the original, using the `form` query parameter set by the controller.
 *
 * @var array $profile @var ?array $notice @var ?string $noticeForm @var string $csrf
 */
use Fmb\Icons;
use Fmb\Ui;

$noticeFor = static function (string $form, string $errorTitle) use ($notice, $noticeForm): string {
    if ($notice === null || $noticeForm !== $form) {
        return '';
    }
    return $notice['error']
        ? '<div role="alert">' . Ui::alert('error', $errorTitle, e($notice['text'])) . '</div>'
        : '<div role="status">' . Ui::alert('success', 'Success', e($notice['text'])) . '</div>';
};

$firstName = (string) ($profile['first_name'] ?? '');
$lastName = (string) ($profile['last_name'] ?? '');
$phone = (string) ($profile['phone'] ?? '');
$email = (string) ($profile['email'] ?? '');
$username = $profile['username'] ?? null;
$mfaEnabled = (int) ($profile['mfa_enabled'] ?? 0) === 1;

// ProfileForm
$profileForm = '<form method="POST" action="' . e(url('/settings/profile')) . '" class="space-y-4" data-profile-form>'
    . '<input type="hidden" name="_csrf" value="' . e($csrf) . '">'
    . $noticeFor('profile', 'Error')
    . '<div class="grid gap-4 sm:grid-cols-2">'
    . Ui::input('firstName', 'First name', ['value' => $firstName, 'maxlength' => 100, 'required' => true])
    . Ui::input('lastName', 'Last name', ['value' => $lastName, 'maxlength' => 100, 'required' => true])
    . '</div>'
    . Ui::input('phone', 'Phone (optional)', ['value' => $phone, 'placeholder' => '+1 (555) 000-0000', 'inputmode' => 'tel', 'maxlength' => 32])
    . Ui::input('email', 'Email address', ['value' => $email, 'disabled' => true, 'hint' => 'Contact customer service to change your sign-in email.'])
    . Ui::button('Save changes', 'navy', 'md')
    . '</form>';

// PasswordForm (passcode change, confirmed with the authenticator code)
$passwordForm = '<form method="POST" action="' . e(url('/settings/passcode')) . '" class="space-y-4" data-passcode-form>'
    . '<input type="hidden" name="_csrf" value="' . e($csrf) . '">'
    . $noticeFor('passcode', 'Error')
    . Ui::passwordInput('currentPassword', 'Current passcode', 'current password', ['autocomplete' => 'current-password', 'required' => true])
    . Ui::passwordInput('newPassword', 'New passcode', 'new password', ['autocomplete' => 'new-password', 'placeholder' => 'At least 8 characters', 'required' => true])
    . Ui::input('totpCode', 'Authenticator code', [
        'inputmode' => 'numeric', 'autocomplete' => 'one-time-code', 'pattern' => '[0-9 ]{6,7}', 'maxlength' => 7,
        'placeholder' => '6-digit code', 'hint' => "Enter the current code from Google Authenticator to confirm it's you.", 'required' => true,
    ])
    . Ui::button('Update passcode', 'navy', 'md')
    . '</form>';

// UsernameForm: read-only once set; a customer without one chooses it here (once).
if (!empty($username)) {
    $usernameBlock = '<div class="space-y-2">' . $noticeFor('username', 'Username / User ID')
        . Ui::input('username_display', 'Username / User ID', [
            'value' => (string) $username, 'readonly' => true, 'hint' => 'Your sign-in username. Email sign-in keeps working.',
            'data-testid' => 'username-current',
        ]) . '</div>';
} else {
    $usernameBlock = '<form method="POST" action="' . e(url('/settings/username')) . '" class="space-y-3" data-username-form data-testid="username-form">'
        . '<input type="hidden" name="_csrf" value="' . e($csrf) . '">'
        . '<p class="text-[11.5px] leading-relaxed text-gray-600">You do not have a Username / User ID yet. You can keep signing in with your email; choose a username to sign in with it as well. You can only set it once here.</p>'
        . $noticeFor('username', 'Username / User ID')
        . Ui::input('username', 'Choose a Username / User ID', [
            'autocomplete' => 'username', 'autocapitalize' => 'none', 'autocorrect' => 'off', 'spellcheck' => 'false',
            'minlength' => 3, 'maxlength' => 32, 'hint' => '3-32 characters: letters, numbers, periods, underscores, hyphens. Not case-sensitive; no @.', 'required' => true,
        ])
        . Ui::button('Save username', 'navy', 'md')
        . '</form>';
}

// Two-step verification status (Badge: green Enabled / amber Not set up).
$mfaText = $mfaEnabled
    ? 'A six-digit code is required every time you sign in and whenever you change your passcode. Lost your phone? Contact customer service to have your authenticator reset.'
    : 'You will be asked to set up Authenticator code the next time you sign in.';
$mfaPanel = '<div class="flex items-start gap-3">' . Icons::svg('Smartphone', 'mt-0.5 h-4 w-4 shrink-0 text-bank-navy')
    . '<div class="min-w-0 flex-1"><p class="flex flex-wrap items-center gap-2 text-[12px] font-semibold text-gray-900">Two-step verification '
    . ($mfaEnabled ? Ui::badge('green', 'Enabled') : Ui::badge('amber', 'Not set up'))
    . '</p><p class="mt-1 text-[11px] leading-relaxed text-gray-600">' . e($mfaText) . '</p></div></div>';

// Quick links (original QUICK_LINKS, same order and copy).
$quickLinks = [
    ['/statements', 'Statements & documents', 'View and print your monthly statements.', 'FileText'],
    ['/cards', 'Card services', 'Freeze a card or change its daily limit.', 'CreditCard'],
    ['/linked-accounts', 'Linked accounts', 'Manage external accounts used for transfers.', 'Landmark'],
    ['/help', 'Help & support', 'Contact customer service or get security guidance.', 'LifeBuoy'],
];
$linksHtml = '';
foreach ($quickLinks as [$href, $label, $body, $icon]) {
    $linksHtml .= '<a href="' . e(url($href)) . '" class="flex items-start gap-3 px-5 py-3 hover:bg-gray-50">'
        . Icons::svg($icon, 'mt-0.5 h-4 w-4 shrink-0 text-bank-navy')
        . '<span><span class="block text-[12px] font-semibold text-gray-900">' . e($label) . '</span>'
        . '<span class="mt-0.5 block text-[11px] text-gray-600">' . e($body) . '</span></span></a>';
}

$externalPanel = '<div class="flex items-start gap-3">' . Icons::svg('Landmark', 'mt-0.5 h-4 w-4 shrink-0 text-bank-navy')
    . '<div><p class="text-[12px] font-semibold text-gray-900">Connect an external bank account</p>'
    . '<p class="mt-1 text-[11px] text-gray-600">View connected accounts and manage transfer destinations.</p>'
    . '<a href="' . e(url('/linked-accounts')) . '" class="mt-2 inline-block text-[11px] font-semibold text-bank-link underline underline-offset-2">Manage linked accounts &gt;</a>'
    . '</div></div>';

$securityBox = '<div class="border-l-4 border-bank-red bg-gray-50 p-4">'
    . '<h3 class="flex items-center gap-2 text-[12.5px] font-bold text-bank-navy">' . Icons::svg('ShieldCheck', 'h-4 w-4 text-bank-red') . ' Security Center</h3>'
    . '<p class="mt-1.5 text-[11.5px] leading-relaxed text-gray-600">We monitor accounts for suspicious activity. Visit Help &amp; Support for security guidance and help with your account.</p>'
    . '<a href="' . e(url('/help')) . '" class="mt-2 inline-block text-[11px] font-semibold text-bank-link underline underline-offset-2">Help &amp; support &gt;</a>'
    . '</div>';

$left = Ui::panel('Profile information', $profileForm);
$right = '<div class="space-y-5">'
    . Ui::panel('Sign-in & passcode', '<div class="space-y-6">' . $usernameBlock . $passwordForm . '</div>')
    . Ui::panel('Two-step verification', $mfaPanel)
    . Ui::panel('Quick links', $linksHtml, '', 'divide-y divide-gray-100 p-0')
    . Ui::panel('External accounts', $externalPanel)
    . $securityBox
    . '</div>';

echo Ui::pageHeader('Customer Service & Settings', 'Manage your profile, sign-in credentials, and account preferences.')
    . '<div class="grid gap-6 lg:grid-cols-2">' . $left . $right . '</div>';
