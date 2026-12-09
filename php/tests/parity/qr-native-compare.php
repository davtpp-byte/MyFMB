<?php
/**
 * CI only: for each served setup QR kept in PARITY_SECRET_DIR, rebuilds the provisioning URI from the key and label
 * the page displayed, encodes it natively with the app's own Qr::dataUri, and compares the bytes with the served SVG.
 * Prints one line of booleans and sizes per capture (no key, label, URI or image).
 */
declare(strict_types=1);

require __DIR__ . '/../../app/bootstrap.php';

$dir = $argv[1] ?? '';
if ($dir === '' || !is_dir($dir)) {
    echo "no secret-bearing QR files\n";
    exit(0);
}
$parts = [];
foreach (glob($dir . '/qr-*-key.json') ?: [] as $keyFile) {
    $seq = preg_replace('/^qr-(\d+)-key\.json$/', '$1', basename($keyFile));
    $data = json_decode((string) file_get_contents($keyFile), true);
    $svgFile = $dir . '/qr-' . $seq . '.svg';
    if (!is_array($data) || !isset($data['key'], $data['label']) || !is_file($svgFile)) {
        $parts[] = "seq=$seq: skipped";
        continue;
    }
    $uri = 'otpauth://totp/' . rawurlencode('FMB:' . $data['label']) . '?secret=' . $data['key']
        . '&issuer=FMB&algorithm=SHA1&digits=6&period=30';
    $served = (string) file_get_contents($svgFile);
    $native = \Fmb\Qr::dataUri($uri, 'native-compare', 'compare');
    $prefix = 'data:image/svg+xml;base64,';
    $nativeSvg = str_starts_with($native, $prefix) ? (string) base64_decode(substr($native, strlen($prefix))) : '';
    $parts[] = sprintf('seq=%s: servedBytes=%d nativeBytes=%d identical=%s', $seq, strlen($served), strlen($nativeSvg),
        $served === $nativeSvg ? 'yes' : 'no');
}
sort($parts);
echo implode(' | ', $parts), "\n";
