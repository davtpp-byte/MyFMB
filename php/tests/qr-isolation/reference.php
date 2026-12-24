<?php
/** Fresh CLI process (CI only): prints the sha256 of the QR output for the URI given as the argument. */
declare(strict_types=1);

require __DIR__ . '/../../app/bootstrap.php';

if (!isset($argv[1]) || !str_starts_with($argv[1], 'otpauth://totp/')) {
    fwrite(STDERR, "expected an otpauth URI\n");
    exit(2);
}
echo hash('sha256', \Fmb\Qr::dataUri($argv[1], 'isolation-reference', 'reference')), "\n";
