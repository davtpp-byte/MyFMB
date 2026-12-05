<?php
declare(strict_types=1);

/*
 * Scheduled posting worker. Run from cPanel Cron Jobs every minute (see php/README.md):
 *   * * * * * /usr/local/bin/ea-php83 /home/USER/fmb-app/bin/worker.php >/dev/null 2>&1
 *
 * - Posts only scheduled payments whose posting time has arrived (never early).
 * - Then collects and sends administrator notifications (Telegram outbox). Delivery is off unless configured;
 *   a notification failure never blocks posting, and an invalid Telegram configuration sends nothing.
 * - Non-blocking file lock: an overlapping run exits immediately, so runs cannot pile up.
 * - Idempotent: rows are claimed under account locks; re-running is harmless.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require __DIR__ . '/../app/bootstrap.php';

use Fmb\Logger;
use Fmb\Payments;
use Fmb\Telegram\Outbox;

$lockDir = FMB_APP_ROOT . '/../storage/locks';
if (!is_dir($lockDir) && !@mkdir($lockDir, 0o750, true) && !is_dir($lockDir)) {
    fwrite(STDERR, "Cannot create lock directory.\n");
    exit(1);
}
$handle = fopen($lockDir . '/worker.lock', 'c');
if ($handle === false || !flock($handle, LOCK_EX | LOCK_NB)) {
    echo "Another worker run is active; exiting.\n";
    exit(0);
}

try {
    $results = Payments::postDue(new DateTimeImmutable('now', new DateTimeZone('UTC')));
    $counts = [];
    foreach ($results as $r) {
        $counts[$r['status']] = ($counts[$r['status']] ?? 0) + 1;
    }
    if ($results !== []) {
        Logger::info('worker run', ['counts' => json_encode($counts)]);
    }
    echo 'Worker finished: ' . ($counts === [] ? 'nothing due' : json_encode($counts)) . "\n";
    $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
    try {
        $queued = Outbox::collect($now);
        $sent = Outbox::dispatch($now);
        echo "Notifications: queued scans {$queued}, processed {$sent}\n";
    } catch (Throwable $e) {
        // Posting already finished above; a notification failure is reported but does not undo it.
        Logger::error('outbox run failed', ['class' => get_class($e)]);
        fwrite(STDERR, 'Notification run failed (' . get_class($e) . ").\n");
    }
    flock($handle, LOCK_UN);
    exit(0);
} catch (Throwable $e) {
    Logger::error('worker failed', ['class' => get_class($e)]);
    fwrite(STDERR, 'Worker failed (' . get_class($e) . ").\n");
    flock($handle, LOCK_UN);
    exit(1);
}
