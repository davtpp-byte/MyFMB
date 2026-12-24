<?php
declare(strict_types=1);

namespace Fmb;

/** RFC 6238 TOTP (Google Authenticator-compatible): SHA-1, 30-second step, 6 digits, ±1 step window. */
final class Totp
{
    private const BASE32 = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    public static function generateSecret(): string
    {
        return self::base32Encode(random_bytes(20));
    }

    public static function base32Encode(string $bytes): string
    {
        $out = '';
        $bits = 0;
        $value = 0;
        for ($i = 0, $n = strlen($bytes); $i < $n; $i++) {
            $value = (($value << 8) | ord($bytes[$i])) & 0xFFFF;
            $bits += 8;
            while ($bits >= 5) {
                $out .= self::BASE32[($value >> ($bits - 5)) & 31];
                $bits -= 5;
            }
        }
        if ($bits > 0) {
            $out .= self::BASE32[($value << (5 - $bits)) & 31];
        }
        return $out;
    }

    public static function base32Decode(string $secret): string
    {
        $text = strtoupper((string) preg_replace('/[\s-]/', '', $secret));
        $bits = 0;
        $value = 0;
        $out = '';
        for ($i = 0, $n = strlen($text); $i < $n; $i++) {
            $idx = strpos(self::BASE32, $text[$i]);
            if ($idx === false) {
                continue;
            }
            $value = (($value << 5) | $idx) & 0xFFFF;
            $bits += 5;
            if ($bits >= 8) {
                $out .= chr(($value >> ($bits - 8)) & 255);
                $bits -= 8;
            }
        }
        return $out;
    }

    public static function codeAt(string $secret, int $step): string
    {
        $key = self::base32Decode($secret);
        $msg = pack('J', $step); // 64-bit big-endian counter
        $digest = hash_hmac('sha1', $msg, $key, true);
        $offset = ord($digest[19]) & 0x0f;
        $code = ((ord($digest[$offset]) & 0x7f) << 24)
            | (ord($digest[$offset + 1]) << 16)
            | (ord($digest[$offset + 2]) << 8)
            | ord($digest[$offset + 3]);
        return str_pad((string) ($code % 1_000_000), 6, '0', STR_PAD_LEFT);
    }

    public static function currentStep(?int $unixTime = null): int
    {
        return intdiv($unixTime ?? time(), 30);
    }

    /**
     * Returns the matched time step (used for replay protection) or null.
     * Steps at or before $afterStep are rejected so a code can be used only once.
     */
    public static function verify(string $secret, string $code, ?int $afterStep = null, ?int $unixTime = null): ?int
    {
        $cleaned = (string) preg_replace('/\D/', '', $code);
        if (strlen($cleaned) !== 6) {
            return null;
        }
        $now = self::currentStep($unixTime);
        foreach ([$now, $now - 1, $now + 1] as $step) {
            if ($afterStep !== null && $step <= $afterStep) {
                continue;
            }
            if (hash_equals(self::codeAt($secret, $step), $cleaned)) {
                return $step;
            }
        }
        return null;
    }

    public static function provisioningUri(string $accountLabel, string $secret, string $issuer = 'FMB'): string
    {
        return 'otpauth://totp/' . rawurlencode($issuer . ':' . $accountLabel)
            . '?secret=' . $secret . '&issuer=' . rawurlencode($issuer)
            . '&algorithm=SHA1&digits=6&period=30';
    }
}
