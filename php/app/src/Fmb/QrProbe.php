<?php
declare(strict_types=1);

namespace Fmb;

/**
 * CI-only diagnostic for the setup QR encoder. Active only when FMB_QR_PROBE_KEY and FMB_QR_PROBE_LOG are set
 * (the visual-parity job sets them; production never does). Writes one JSON line per Qr::dataUri call:
 * a keyed fingerprint (HMAC-SHA256 with a per-run key that is not kept after the run) of the exact input text,
 * of the encoder options and of the output, plus lengths, the call site and the worker process id.
 * It never writes the text, the secret, the provisioning URI or the image.
 */
final class QrProbe
{
    public static function record(string $site, string $origin, string $text, array $options, string $out): void
    {
        $key = getenv('FMB_QR_PROBE_KEY');
        $log = getenv('FMB_QR_PROBE_LOG');
        if (!is_string($key) || $key === '' || !is_string($log) || $log === '') {
            return;
        }
        $line = [
            'site' => $site,
            'origin' => $origin,
            'pid' => getmypid(),
            'phpVersion' => PHP_VERSION,
            'inLen' => strlen($text),
            'inFp' => substr(hash_hmac('sha256', $text, $key), 0, 16),
            'optFp' => substr(hash_hmac('sha256', (string) json_encode($options), $key), 0, 16),
            'outLen' => strlen($out),
            'outFp' => substr(hash_hmac('sha256', $out, $key), 0, 16),
        ];
        file_put_contents($log, json_encode($line) . "\n", FILE_APPEND | LOCK_EX);
    }
}
