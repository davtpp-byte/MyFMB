<?php
declare(strict_types=1);

namespace Fmb;

/**
 * Masked contact hints for the MFA chooser. Mirrors src/lib/mfa-contact.ts exactly: only the last four
 * digits of a phone number and a masked email are ever rendered.
 */
final class MfaContact
{
    private const BULLETS = "\u{2022}\u{2022}\u{2022}";
    private const MIN_PHONE_DIGITS_TO_MASK = 8;

    /** @return array{phoneLastFour: ?string, emailMasked: ?string} */
    public static function hints(?string $email, ?string $phone): array
    {
        return ['phoneLastFour' => self::phoneLastFour($phone), 'emailMasked' => self::maskEmail($email)];
    }

    public static function phoneLastFour(?string $phone): ?string
    {
        if ($phone === null || $phone === '') {
            return null;
        }
        $digits = preg_replace('/\D/', '', $phone) ?? '';
        if (strlen($digits) < self::MIN_PHONE_DIGITS_TO_MASK) {
            return null;
        }
        return substr($digits, -4);
    }

    public static function maskEmail(?string $email): ?string
    {
        if ($email === null) {
            return null;
        }
        $trimmed = trim($email);
        $at = strrpos($trimmed, '@');
        if ($at === false || $at < 1 || $at === strlen($trimmed) - 1) {
            return null;
        }
        $local = substr($trimmed, 0, $at);
        $domain = substr($trimmed, $at + 1);
        if (preg_match('/\s/', $trimmed) || !str_contains($domain, '.')) {
            return null;
        }
        $first = mb_substr($local, 0, 1);
        return (mb_strlen($local) > 1 ? $first : '') . self::BULLETS . '@' . $domain;
    }
}
