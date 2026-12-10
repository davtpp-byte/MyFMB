<?php
declare(strict_types=1);

namespace Fmb;

/**
 * Local QR code rendering for the authenticator setup page.
 *
 * Mirrors the original (src/app/(auth)/mfa/setup/page.tsx): QRCode.toDataURL(uri, { errorCorrectionLevel: "M",
 * margin: 1, width: 220 }). The image is generated on this server from the provisioning URI and returned as an
 * SVG data URL, so the setup secret is never sent to an external QR service.
 *
 * The steps are the ones QRCode::render() runs (mode selection, matrix with mask search, output), called one by one
 * so the CI-only probe can record each stage. The output is the same as render().
 */
final class Qr
{
    /** The encoder options (the QROptions below are built from these). Recorded by the CI-only capture and compared on replay. */
    public const SETTINGS = [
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
        $options = new \chillerlan\QRCode\QROptions([
            'eccLevel' => \chillerlan\QRCode\Common\EccLevel::M,
            'quietzoneSize' => 1,
            'outputBase64' => true,
        ]);
        $qr = new \chillerlan\QRCode\QRCode($options);
        foreach (\chillerlan\QRCode\Common\Mode::INTERFACES as $dataInterface) {
            if ($dataInterface::validateString($text)) {
                $qr->addSegment(new $dataInterface($text));
                break;
            }
        }
        $matrix = $qr->getQRMatrix();
        $out = $qr->renderMatrix($matrix);
        if (QrProbe::captureEnabled()) {
            // CI only, private: the exact input and output bytes, replayed by the visual job. Never uploaded.
            QrProbe::capture($site, $origin, $text, $settings, $out, [
                'version' => $matrix->getVersion()?->getVersionNumber(),
                'mask' => $matrix->getMaskPattern()?->getPattern(),
                // HMAC of the matrix bits (keyed in CI); equal fingerprints mean equal module grids.
                'matrixFp' => QrProbe::fingerprint(json_encode($matrix->getMatrix(), JSON_THROW_ON_ERROR)),
            ]);
        }
        if (QrProbe::enabled()) {
            QrProbe::record($site, $origin, $text, $settings, $out, [
                'matrixFp' => QrProbe::fingerprint(json_encode($matrix->getMatrix(), JSON_THROW_ON_ERROR)),
                'version' => $matrix->getVersion()?->getVersionNumber(),
                'mask' => $matrix->getMaskPattern()?->getPattern(),
            ]);
        }
        return $out;
    }
}
