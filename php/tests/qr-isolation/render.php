<?php
/**
 * Isolation router (CI only): one request = one authenticator-setup render through the app's own classes.
 *
 * The secret is random and disposable (never a user's). Mode 'first' renders the setup URI as the first QR render
 * in the request, which is what GET /mfa/setup does. Mode 'after-other' renders an unrelated fixed text first, to
 * test whether an earlier render in the same worker changes the next one. The response carries the output hash and
 * the worker's identity: the PID, the process start time from /proc, and a userland counter. A userland static
 * persists for the life of the worker process (it is not reset per request), so the counter is a count of requests
 * this worker has served, not a proof of anything else.
 */
declare(strict_types=1);

require __DIR__ . '/../../app/bootstrap.php';

static $requestsInWorker = 0;
$requestsInWorker++;

$mode = (string) ($_GET['mode'] ?? 'first');
if (!in_array($mode, ['first', 'after-other', 'begin-crypto'], true)) {
    http_response_code(400);
    exit;
}

$secret = \Fmb\Totp::generateSecret();
if ($mode === 'begin-crypto') {
    // The same encrypt and decrypt round trip the setup 'begin' path does before it renders (disposable key).
    $key = random_bytes(32);
    $secret = \Fmb\Crypto::decrypt(\Fmb\Crypto::encrypt($secret, $key), $key);
}
$uri = \Fmb\Totp::provisioningUri('isolation@example.test', $secret);

if ($mode === 'after-other') {
    \Fmb\Qr::dataUri('otpauth://totp/isolation-warm?secret=JBSWY3DPEHPK3PXP', 'isolation-warm', 'warm');
}
$out = \Fmb\Qr::dataUri($uri, 'isolation', $mode === 'after-other' ? 'pending' : 'begin');

$stat = @file_get_contents('/proc/self/stat');
$startTicks = $stat !== false ? (explode(' ', $stat)[21] ?? null) : null;

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
echo json_encode([
    'mode' => $mode,
    'uri' => $uri,
    'outSha' => hash('sha256', $out),
    'pid' => getmypid(),
    'procStartTicks' => $startTicks,
    'requestsInWorker' => $requestsInWorker,
    'phpVersion' => PHP_VERSION,
], JSON_THROW_ON_ERROR);
