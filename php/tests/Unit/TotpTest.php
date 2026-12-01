<?php
declare(strict_types=1);

namespace FmbTest;

use Fmb\Totp;

/** RFC 6238 Appendix B vectors (SHA-1, 8 digits) reduced to the 6-digit form used by authenticator apps. */
final class TotpTest
{
    private const RFC_SECRET_B32 = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ'; // ASCII "12345678901234567890"

    public function testRfc6238VectorsSixDigits(): void
    {
        // T=59 -> 94287082 (8 digits) -> 287082 ; T=1111111109 -> 07081804 -> 081804
        Assert::same('287082', Totp::codeAt(self::RFC_SECRET_B32, intdiv(59, 30)));
        Assert::same('081804', Totp::codeAt(self::RFC_SECRET_B32, intdiv(1111111109, 30)));
        Assert::same('050471', Totp::codeAt(self::RFC_SECRET_B32, intdiv(1111111111, 30)));
    }

    public function testBase32RoundTrip(): void
    {
        $bytes = random_bytes(20);
        Assert::same($bytes, Totp::base32Decode(Totp::base32Encode($bytes)));
        Assert::same(self::RFC_SECRET_B32, Totp::base32Encode('12345678901234567890'));
    }

    public function testVerifyAcceptsWindowAndReturnsStep(): void
    {
        $t = 1_700_000_000;
        $step = Totp::currentStep($t);
        $secret = Totp::generateSecret();
        Assert::same($step, Totp::verify($secret, Totp::codeAt($secret, $step), null, $t));
        Assert::same($step - 1, Totp::verify($secret, Totp::codeAt($secret, $step - 1), null, $t), 'previous step in window');
        Assert::same($step + 1, Totp::verify($secret, Totp::codeAt($secret, $step + 1), null, $t), 'next step in window');
        Assert::null(Totp::verify($secret, Totp::codeAt($secret, $step + 2), null, $t), 'outside window');
    }

    public function testCodeCannotBeReplayed(): void
    {
        $t = 1_700_000_000;
        $step = Totp::currentStep($t);
        $secret = Totp::generateSecret();
        $code = Totp::codeAt($secret, $step);
        $matched = Totp::verify($secret, $code, null, $t);
        Assert::same($step, $matched);
        Assert::null(Totp::verify($secret, $code, $matched, $t), 'replay of the same step is rejected');
    }

    public function testMalformedCodesRejected(): void
    {
        $secret = Totp::generateSecret();
        Assert::null(Totp::verify($secret, '12345'));
        Assert::null(Totp::verify($secret, 'abcdef'));
        Assert::null(Totp::verify($secret, ''));
    }

    public function testProvisioningUriIsWellFormed(): void
    {
        $uri = Totp::provisioningUri('ada@example.com', 'ABCDEFGH');
        Assert::true(str_starts_with($uri, 'otpauth://totp/FMB%3Aada%40example.com?secret=ABCDEFGH'), $uri);
        Assert::true(str_contains($uri, 'algorithm=SHA1&digits=6&period=30'));
    }
}
