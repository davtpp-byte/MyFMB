<?php
declare(strict_types=1);

namespace Fmb;

use RuntimeException;

/**
 * AES-256-GCM envelope for secrets at rest (TOTP seeds, Plaid tokens, biller references).
 * Format: "v1:" . base64(iv[12] . tag[16] . ciphertext). The key is APP_ENCRYPTION_KEY,
 * a base64-encoded 32-byte value supplied through the host's config file or environment.
 */
final class Crypto
{
    private const CIPHER = 'aes-256-gcm';
    private const PREFIX = 'v1:';

    public static function key(): string
    {
        $raw = Env::get('APP_ENCRYPTION_KEY', '') ?? '';
        $key = base64_decode($raw, true);
        if ($key === false || strlen($key) !== 32) {
            throw new RuntimeException('APP_ENCRYPTION_KEY must be a base64-encoded 32-byte key.');
        }
        return $key;
    }

    public static function encrypt(string $plaintext, string $key): string
    {
        $iv = random_bytes(12);
        $tag = '';
        $ct = openssl_encrypt($plaintext, self::CIPHER, $key, OPENSSL_RAW_DATA, $iv, $tag, '', 16);
        if ($ct === false) {
            throw new RuntimeException('Encryption failed.');
        }
        return self::PREFIX . base64_encode($iv . $tag . $ct);
    }

    public static function decrypt(string $payload, string $key): string
    {
        if (!str_starts_with($payload, self::PREFIX)) {
            throw new RuntimeException('Unsupported ciphertext format.');
        }
        $raw = base64_decode(substr($payload, strlen(self::PREFIX)), true);
        if ($raw === false || strlen($raw) < 29) {
            throw new RuntimeException('Malformed ciphertext.');
        }
        $iv = substr($raw, 0, 12);
        $tag = substr($raw, 12, 16);
        $ct = substr($raw, 28);
        $pt = openssl_decrypt($ct, self::CIPHER, $key, OPENSSL_RAW_DATA, $iv, $tag);
        if ($pt === false) {
            throw new RuntimeException('Decryption failed.');
        }
        return $pt;
    }
}
