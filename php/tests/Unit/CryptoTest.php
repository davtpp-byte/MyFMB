<?php
declare(strict_types=1);

namespace FmbTest;

use Fmb\Crypto;
use RuntimeException;

final class CryptoTest
{
    public function testRoundTripAndTamperDetection(): void
    {
        $key = random_bytes(32);
        $cipher = Crypto::encrypt('JBSWY3DPEHPK3PXP', $key);
        Assert::true(str_starts_with($cipher, 'v1:'));
        Assert::same('JBSWY3DPEHPK3PXP', Crypto::decrypt($cipher, $key));
        Assert::true($cipher !== Crypto::encrypt('JBSWY3DPEHPK3PXP', $key), 'random IV per message');

        $raw = base64_decode(substr($cipher, 3), true);
        $raw[strlen($raw) - 1] = chr(ord($raw[strlen($raw) - 1]) ^ 1);
        Assert::throws(RuntimeException::class, fn () => Crypto::decrypt('v1:' . base64_encode($raw), $key), 'tampered ciphertext');
        Assert::throws(RuntimeException::class, fn () => Crypto::decrypt($cipher, random_bytes(32)), 'wrong key');
        Assert::throws(RuntimeException::class, fn () => Crypto::decrypt('plain', $key), 'unknown format');
    }
}
