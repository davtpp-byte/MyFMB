<?php
// Diagnostic (CI only): does the encoder's output for one input depend on what this process rendered before?
// Fixed TEST inputs only (no real secret). One mode per process:
//   cold    render A once, first in the process
//   after-b render B (a different length), then A
//   repeat  render A nine times and count distinct outputs
// Usage: php qr-sequence.php <cold|after-b|repeat>
declare(strict_types=1);

require __DIR__ . '/../../app/bootstrap.php';

$secret = 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP';
$a = "otpauth://totp/FMB%3Aqr-sequence%40example.test?secret={$secret}&issuer=FMB&algorithm=SHA1&digits=6&period=30";
$b = "otpauth://totp/FMB%3Aq%40example.test?secret={$secret}&issuer=FMB&algorithm=SHA1&digits=6&period=30";
$mode = $argv[1] ?? 'cold';
$h = static fn (string $s): string => substr(hash('sha256', $s), 0, 12);

if ($mode === 'cold') {
    echo "seq mode=cold lenA=", strlen($a), " outA=", $h(\Fmb\Qr::dataUri($a)), "\n";
} elseif ($mode === 'after-b') {
    $bOut = \Fmb\Qr::dataUri($b);
    echo "seq mode=after-b lenA=", strlen($a), " lenB=", strlen($b), " outB=", $h($bOut), " outA=", $h(\Fmb\Qr::dataUri($a)), "\n";
} else {
    $seen = [];
    for ($i = 0; $i < 9; $i++) {
        $seen[$h(\Fmb\Qr::dataUri($a))] = true;
    }
    echo "seq mode=repeat lenA=", strlen($a), " distinctOverNine=", count($seen), "\n";
}
