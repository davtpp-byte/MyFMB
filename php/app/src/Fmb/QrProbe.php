<?php
declare(strict_types=1);

namespace Fmb;

/**
 * CI-only diagnostic for the setup QR encoder. Active only when FMB_QR_PROBE_KEY and FMB_QR_PROBE_LOG are set
 * (the visual-parity job sets them; production never does). Writes one JSON line per Qr::dataUri call:
 * keyed fingerprints (HMAC-SHA256 with a per-run key that is deleted after the run) of the exact input text, the
 * encoder options, the module matrix and the output; the version and mask chosen; lengths; the call site; the
 * process id; and the runtime settings that could differ between requests. It never writes the text, the secret,
 * the provisioning URI or the image.
 */
final class QrProbe
{
    private static int $seq = 0;
    private static ?int $prevLen = null;

    public static function enabled(): bool
    {
        $key = getenv('FMB_QR_PROBE_KEY');
        $log = getenv('FMB_QR_PROBE_LOG');
        return is_string($key) && $key !== '' && is_string($log) && $log !== '';
    }

    /** CI only: the capture writes the exact input text, so it is enabled only by FMB_QR_CAPTURE_DIR (a private, deleted folder). */
    public static function captureEnabled(): bool
    {
        $dir = getenv('FMB_QR_CAPTURE_DIR');
        return is_string($dir) && $dir !== '';
    }

    /** @param array<string,mixed> $settings */
    /**
     * @param array<string,mixed> $stages the matrix stages of this call (version, mask, matrix fingerprint)
     */
    public static function capture(string $site, string $origin, string $text, array $settings, string $out, array $stages = []): void
    {
        $dir = (string) getenv('FMB_QR_CAPTURE_DIR');
        if (!is_dir($dir)) {
            mkdir($dir, 0700, true);
        }
        $name = sprintf('capture-%d-%s.json', getmypid(), bin2hex(random_bytes(6)));
        $payload = [
            'site' => $site,
            'origin' => $origin,
            'text' => $text,
            'settings' => $settings,
            'out' => $out,
            'php' => PHP_VERSION,
            'code' => (string) getenv('FMB_CODE_SHA'),
            // Groups the captures of one request (the request start time) and of one process (its pid).
            'stages' => $stages,
            'req' => isset($_SERVER['REQUEST_TIME_FLOAT']) ? sprintf('%.6f', (float) $_SERVER['REQUEST_TIME_FLOAT']) : '',
            'pid' => getmypid(),
        ];
        file_put_contents($dir . '/' . $name, json_encode($payload, JSON_THROW_ON_ERROR), LOCK_EX);
    }

    public static function fingerprint(string $bytes): string
    {
        return substr(hash_hmac('sha256', $bytes, (string) getenv('FMB_QR_PROBE_KEY')), 0, 16);
    }

    /** @param array<string,mixed> $stages */
    public static function record(string $site, string $origin, string $text, array $settings, string $out, array $stages): void
    {
        self::$seq++;
        $line = [
            'site' => $site,
            'origin' => $origin,
            'pid' => getmypid(),
            'seq' => self::$seq,
            'prevLen' => self::$prevLen,
            'phpVersion' => PHP_VERSION,
            'inLen' => strlen($text),
            'inFp' => self::fingerprint($text),
            'optFp' => self::fingerprint((string) json_encode($settings)),
            'matrixFp' => $stages['matrixFp'] ?? null,
            'version' => $stages['version'] ?? null,
            'mask' => $stages['mask'] ?? null,
            'outLen' => strlen($out),
            'outFp' => self::fingerprint($out),
            'env' => self::environment(),
        ];
        self::$prevLen = strlen($text);
        file_put_contents((string) getenv('FMB_QR_PROBE_LOG'), json_encode($line) . "\n", FILE_APPEND | LOCK_EX);
    }

    /**
     * Runtime settings that could differ between two renders in one process or between processes. Values only.
     *
     * @return array<string,mixed>
     */
    private static function environment(): array
    {
        return [
            'opcacheEnableCli' => (string) ini_get('opcache.enable_cli'),
            'opcacheJit' => (string) ini_get('opcache.jit'),
            'pcreJit' => (string) ini_get('pcre.jit'),
            'precision' => (string) ini_get('precision'),
            'serializePrecision' => (string) ini_get('serialize_precision'),
            'mbInternal' => (string) mb_internal_encoding(),
            'locale' => (string) setlocale(LC_ALL, '0'),
            'memoryLimit' => (string) ini_get('memory_limit'),
            'memoryUsed' => memory_get_usage(),
            'includedFiles' => count(get_included_files()),
            'iniSample' => self::iniSample(),
        ];
    }

    /** A few ini settings in this process (names and values; none is secret). */
    private static function iniSample(): string
    {
        $names = ['display_errors', 'log_errors', 'error_reporting', 'date.timezone', 'default_charset', 'zend.assertions'];
        $changed = [];
        foreach ($names as $name) {
            $value = (string) ini_get($name);
            if ($value !== '') {
                $changed[] = $name . '=' . $value;
            }
        }
        return implode(',', $changed);
    }
}
