<?php
// Diagnostic: is the setup QR encoder deterministic across PHP processes? Uses a fixed TEST secret (not a real key).
// Prints one line: the hash of the first render in this process, and how many distinct hashes 20 further renders give.
// Usage: php qr-determinism.php   (run many times; a changing first-render hash means the encoder is not stable)
declare(strict_types=1);

require __DIR__ . '/../../app/bootstrap.php';

$uri = 'otpauth://totp/FMB%3Aqr-determinism%40example.test?secret=JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP&issuer=FMB&algorithm=SHA1&digits=6&period=30';
$first = hash('sha256', \Fmb\Qr::dataUri($uri));
$more = [];
for ($i = 0; $i < 20; $i++) {
    $more[hash('sha256', \Fmb\Qr::dataUri($uri))] = true;
}
echo 'php ', PHP_VERSION, ' first=', substr($first, 0, 16), ' repeat-distinct=', count($more), ' repeat-matches-first=', var_export(isset($more[$first]) && count($more) === 1, true), "\n";
