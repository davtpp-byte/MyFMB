<?php
declare(strict_types=1);

namespace Fmb;

/**
 * Local QR code rendering for the authenticator setup page.
 *
 * Mirrors the original (src/app/(auth)/mfa/setup/page.tsx): QRCode.toDataURL(uri, { errorCorrectionLevel: "M",
 * margin: 1, width: 220 }). The image is generated on this server from the provisioning URI and returned as an
 * SVG data URL, so the setup secret is never sent to an external QR service.
 */
final class Qr
{
    /** @return string a data: URL (image/svg+xml, base64) that can be used as an img src */
    public static function dataUri(string $text): string
    {
        $options = new \chillerlan\QRCode\QROptions([
            'eccLevel' => \chillerlan\QRCode\Common\EccLevel::M, // errorCorrectionLevel "M"
            'quietzoneSize' => 1,                                 // margin: 1 (modules)
            'outputBase64' => true,
        ]);
        return (new \chillerlan\QRCode\QRCode($options))->render($text);
    }
}
