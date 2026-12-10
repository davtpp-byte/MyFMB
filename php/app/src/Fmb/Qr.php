<?php
declare(strict_types=1);

namespace Fmb;

/**
 * Local QR code rendering for the authenticator setup page.
 *
 * Mirrors the original (src/app/(auth)/mfa/setup/page.tsx): QRCode.toDataURL(uri, { errorCorrectionLevel: "M",
 * margin: 1, width: 220 }). The image is generated on this server from the provisioning URI and returned as an SVG
 * data URL, so the setup secret is never sent to an external QR service.
 *
 * Encoder: BaconQrCode 3.1.1 (BSD-2-Clause), vendored under php/app/lib/bacon. It replaces the earlier vendored
 * chillerlan/php-qrcode encoder, whose first render in a worker request differed from its own repeat of the same
 * input (CI visual parity, 9da51cb through a5551e7).
 */
final class Qr
{
    /** Encoder settings. Recorded by the CI-only capture and compared on replay. */
    public const SETTINGS = [
        'encoder' => 'BaconQrCode 3.1.1',
        'eccLevel' => 'M',      // errorCorrectionLevel "M"
        'quietzoneSize' => 1,   // margin: 1 (modules)
        'outputBase64' => true,
    ];

    /** Total width of the SVG in its own units. The page scales the image with CSS, so this does not set the size. */
    private const WIDTH = 2048;

    /**
     * @param string $site   call-site label for the CI-only probe (never shown to users)
     * @param string $origin how the input was obtained, for the CI-only probe
     * @return string a data: URL (image/svg+xml, base64) that can be used as an img src
     */
    public static function dataUri(string $text, string $site = 'unlabelled', string $origin = ''): string
    {
        $settings = self::SETTINGS;
        $writer = new \BaconQrCode\Writer(new \BaconQrCode\Renderer\ImageRenderer(
            new \BaconQrCode\Renderer\RendererStyle\RendererStyle(self::WIDTH, 1),
            new \BaconQrCode\Renderer\Image\SvgImageBackEnd()
        ));
        // 'UTF-8': the provisioning URI is sent as its UTF-8 bytes, which authenticator apps read.
        $svg = $writer->writeString($text, 'UTF-8', \BaconQrCode\Common\ErrorCorrectionLevel::M());
        $out = 'data:image/svg+xml;base64,' . base64_encode($svg);
        if (QrProbe::captureEnabled()) {
            // CI only, private: the exact input and output bytes, replayed by the visual job. Never uploaded.
            QrProbe::capture($site, $origin, $text, $settings, $out);
        }
        if (QrProbe::enabled()) {
            QrProbe::record($site, $origin, $text, $settings, $out, [
                'matrixFp' => QrProbe::fingerprint($svg),
            ]);
        }
        return $out;
    }
}
