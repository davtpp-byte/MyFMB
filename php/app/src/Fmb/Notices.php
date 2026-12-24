<?php
declare(strict_types=1);

namespace Fmb;

/**
 * Fixed text for notice and error codes from the linked-account, mobile-deposit, product and Telegram flows.
 * Redirects carry only these codes, never free text, so no customer data can appear in a URL.
 */
final class Notices
{
    /** @var array<string,array{0:string,1:bool}> code => [text, isError] */
    private const TEXT = [
        'external-added' => ['External destination added. Verification will appear here when available.', false],
        'challenge-issued' => ['Verification challenge started. Share the displayed amounts with the customer through a separate trusted channel.', false],
        'external-rejected' => ['Linked destination rejected.', false],
        'external-verified' => ['External account verified.', false],
        'deposit-submitted' => ['Mobile deposit submitted for approval. The balance updates after an administrator approves it.', false],
        'product-submitted' => ['Application submitted. The product will appear on your accounts after it is approved.', false],
        'product-approved' => ['Application approved. The product is now on the customer\'s accounts.', false],
        'product-approved-history' => ['Application approved. Generated history was added (simulated).', false],
        'product-rejected' => ['Application rejected.', false],
        'external-unavailable' => ['That destination is not waiting for this step. Refresh the page.', true],
        'external-institution' => ['Enter the bank or credit union name (2–80 characters, no account numbers).', true],
        'external-nickname' => ['Enter a nickname (2–60 characters, no account numbers).', true],
        'external-type' => ['Choose checking or savings.', true],
        'external-account' => ['Enter a 4–17 digit account number.', true],
        'external-routing' => ['Enter a 9-digit routing number.', true],
        'external-limit' => ['You can save up to five external accounts.', true],
        // Settings (original: src/lib/actions.ts updateProfileAction, changePasswordAction, setUsernameAction and src/lib/username.ts).
        'profile-name' => ['First and last names can be up to 100 characters.', true],
        'profile-phone' => ['Enter a valid phone number, or leave it blank.', true],
        'unavailable' => ["We couldn't find your profile.", true],
        'mfa-locked' => ['Too many incorrect codes. Try again in a few minutes.', true],
        'mfa-required' => ['Set up Google Authenticator before changing your passcode. Sign out and sign in again to enroll.', true],
        'passcode-current' => ['Your current passcode is incorrect.', true],
        'passcode-short' => ['Your new passcode must be at least 8 characters.', true],
        'passcode-same' => ['Choose a new passcode that is different from your current one.', true],
        'mfa-code' => ["That authenticator code didn't match. Enter the current six-digit code from Google Authenticator.", true],
        'username-required' => ['Enter a Username / User ID.', true],
        'username-at' => ['Your Username / User ID cannot contain "@". Email addresses are entered separately.', true],
        'username-length' => ['Your Username / User ID must be 3-32 characters.', true],
        'username-chars' => ['Use only letters, numbers, periods, underscores and hyphens, starting and ending with a letter or number.', true],
        'username-taken' => ['That Username / User ID is not available. Choose another.', true],
        'username-exists' => ['Your Username / User ID is already set and cannot be changed here.', true],
        'username-set' => ['Your Username / User ID has been set.', false],

        'external-duplicate' => ['That external account is already saved.', true],
        'microdeposit-expired' => ['The verification amounts have expired. Ask an administrator for a new challenge.', true],
        'microdeposit-attempts' => ['Too many incorrect amounts. An administrator must start a new verification.', true],
        'microdeposit-mismatch' => ['Those amounts didn\'t match. Check and try again.', true],
        'microdeposit-format' => ['Enter both amounts in dollars and cents, from $0.01 to $0.99.', true],
        'withdraw-method' => ['Choose ACH or wire.', true],
        'destination' => ['Choose a verified external destination.', true],
        'deposit-amount' => ['Enter an amount greater than $0 and up to $5,000.', true],
        'check-number' => ['Enter a check number of 4–20 letters or numbers.', true],
        'product-unavailable' => ['Choose a product to apply for.', true],
        'debit-account-required' => ['Choose the checking account this debit card should draw from.', true],
        'debit-account' => ['Choose a checking account for this debit card.', true],
        'debit-exists' => ['That account already has a debit card. Freeze it from Card Services if you need to replace it.', true],
        'product-pending' => ['You already have an application for this product awaiting review.', true],
        'product-history-choice' => ['Choose whether to add generated history before approving.', true],
        'product-history-error' => ['The application was approved, but the generated history could not be added. Check the logs.', true],
        'product-card-exists' => ['That account already has a debit card.', true],
        'enrollment-pending' => ['The customer enrollment is not approved.', true],
        'telegram-unavailable' => ['Telegram is not configured for this environment.', true],
        'account-held' => ['Outgoing payments are on hold for this account. Nothing was paid or moved. Deposits and credits are still accepted.', true],
        'hold-placed' => ['Outgoing-funds hold placed. The customer can still sign in and receive credits.', false],
        'hold-released' => ['Outgoing-funds hold released. Outgoing payments are allowed again.', false],
        'hold-reason' => ['Enter a customer-visible reason of 1 to 1000 characters. Nothing was changed.', true],
        'hold-remark' => ['Enter a remark of 1 to 1000 characters to release the hold. Nothing was changed.', true],
        'hold-account' => ['That account is not available for this customer. Nothing was changed.', true],
        'hold-unavailable' => ['That account has no active hold. Nothing was changed.', true],
        'hold-confirm' => ['Confirm the hold before it is applied. Nothing was changed.', true],
    ];

    /** @return array{text:string,error:bool}|null */
    public static function get(string $code, bool $error): ?array
    {
        $entry = self::TEXT[$code] ?? null;
        if ($entry === null || $entry[1] !== $error) {
            return null;
        }
        return ['text' => $entry[0], 'error' => $entry[1]];
    }
}
