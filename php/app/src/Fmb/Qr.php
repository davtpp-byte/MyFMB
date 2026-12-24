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
 * Encoder: BaconQrCode 3.1.1 (BSD-2-Clause), vendored under php/app/lib/bacon (the matrix only; see dataUri). It replaces the earlier vendored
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

    /**
     * @param string $site   call-site label for the CI-only probe (never shown to users)
     * @param string $origin how the input was obtained, for the CI-only probe
     * @return string a data: URL (image/svg+xml, base64) that can be used as an img src
     */
    public static function dataUri(string $text, string $site = 'unlabelled', string $origin = ''): string
    {
        $settings = self::SETTINGS;
        // The URI's UTF-8 bytes, in byte mode, with no ECI header (the original's encoder adds none either).
        // The SVG is written here: BaconQrCode's SVG back end needs the xmlwriter extension, which the host may not load.
        $code = \BaconQrCode\Encoder\Encoder::encode($text, \BaconQrCode\Common\ErrorCorrectionLevel::M(), 'UTF-8', null, false);
        $svg = self::svg($code->getMatrix());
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

    /** Dark modules as one path, with a quiet zone of one module on every side (the original's margin: 1). */
    private static function svg(\BaconQrCode\Encoder\ByteMatrix $matrix): string
    {
        $modules = $matrix->getWidth();
        $size = $modules + 2;
        $path = '';
        for ($y = 0; $y < $modules; $y++) {
            for ($x = 0; $x < $modules; $x++) {
                if ($matrix->get($x, $y) === 1) {
                    $path .= 'M' . ($x + 1) . ' ' . ($y + 1) . 'h1v1h-1z';
                }
            }
        }
        return '<?xml version="1.0" encoding="UTF-8"?>'
            . '<svg xmlns="http://www.w3.org/2000/svg" width="' . $size . '" height="' . $size . '" viewBox="0 0 '
            . $size . ' ' . $size . '" shape-rendering="crispEdges">'
            . '<rect width="' . $size . '" height="' . $size . '" fill="#ffffff"/>'
            . '<path d="' . $path . '" fill="#000000"/></svg>';
    }
}
