<?php
/**
 * CI only, private. Replays ONE captured setup-QR render through the app's encoder in a fresh PHP process.
 *
 * Arguments: <capture file> <out dir for replayed SVGs and key files> <secret dir with the served SVG captures>.
 * The capture holds the exact input text the server gave the encoder, the options it used, the output it returned,
 * and the code version. Nothing of it is printed: the output line holds booleans and the site/origin labels only.
 * The replayed SVG is written to the private out dir, so qr-independent.py can decode it with the same key check.
 */
declare(strict_types=1);

require __DIR__ . '/../../app/bootstrap.php';

[, $captureFile, $outDir, $secretDir] = array_pad($argv, 4, '');
$cap = json_decode((string) file_get_contents($captureFile), true, 512, JSON_THROW_ON_ERROR);
$text = (string) $cap['text'];
$stored = (string) $cap['out'];

// The encoder itself, in this fresh process (no capture or probe environment is set here).
$replay = \Fmb\Qr::dataUri($text, 'replay', (string) $cap['origin']);

$prefix = 'data:image/svg+xml;base64,';
$svgOf = static function (string $dataUri) use ($prefix): string {
    return str_starts_with($dataUri, $prefix) ? (string) base64_decode(substr($dataUri, strlen($prefix)), true) : '';
};
$storedSvg = $svgOf($stored);
$replaySvg = $svgOf($replay);

// Does the browser-captured SVG (the page's img source) equal what the server returned?
$servedShas = [];
foreach (glob($secretDir . '/qr-*.svg') ?: [] as $file) {
    $servedShas[hash('sha256', (string) file_get_contents($file))] = true;
}

// A numeric name: qr-independent.py reads only numbered files. Derived from the capture's name, so it is stable.
$n = (string) abs(crc32(basename($captureFile)));
$label = 'replay ' . (string) $cap['site'] . ' ' . (string) $cap['origin'];
if (preg_match('~otpauth://totp/([^?]*)\?secret=([A-Z2-7]+)~', $text, $m) === 1) {
    $key = $m[2];
} else {
    $key = '';
}
file_put_contents($outDir . '/qr-' . $n . '.svg', $replaySvg);
file_put_contents($outDir . '/qr-' . $n . '-key.json', json_encode(['label' => $label, 'key' => $key], JSON_THROW_ON_ERROR));

// Groups: the request start time identifies one request; the pid one process. Hashes are 8-hex prefixes of SHA-256:
// they show equality between captures without revealing the input (a random secret) or the output.
// Token-level difference between the stored and replayed SVG (counts only). Tokens are the SVG's '<'-separated parts.
$storedTok = explode('<', $storedSvg);
$replayTok = explode('<', $replaySvg);
$tokDiff = abs(count($storedTok) - count($replayTok));
for ($i = 0, $n = min(count($storedTok), count($replayTok)); $i < $n; $i++) {
    if ($storedTok[$i] !== $replayTok[$i]) {
        $tokDiff++;
    }
}
$stages = is_array($cap['stages'] ?? null) ? $cap['stages'] : [];

printf(
    "%s: version=%s mask=%s matrixFp=%s svgTokenDiff=%d req=%s pid=%s replayEqualsServed=%s servedSrcIsServerOutput=%s encoderOptionsMatch=%s codeVersionRecorded=%s textSha=%s storedOutSha=%s replayOutSha=%s php=%s\n",
    $label,
    (string) ($stages['version'] ?? ''),
    (string) ($stages['mask'] ?? ''),
    (string) ($stages['matrixFp'] ?? ''),
    $tokDiff,
    (string) ($cap['req'] ?? ''),
    (string) ($cap['pid'] ?? ''),
    $replay === $stored ? 'yes' : 'no',
    isset($servedShas[hash('sha256', $storedSvg)]) ? 'yes' : 'no',
    ($cap['settings'] ?? null) === \Fmb\Qr::SETTINGS ? 'yes' : 'no',
    ((string) $cap['code']) !== '' ? 'yes' : 'no',
    substr(hash('sha256', $text), 0, 8),
    substr(hash('sha256', $stored), 0, 8),
    substr(hash('sha256', $replay), 0, 8),
    PHP_VERSION
);
