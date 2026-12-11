<?php
declare(strict_types=1);

/*
 * Backfill standard history for existing customers who have no completed activity yet.
 *
 *   php bin/backfill-history.php                       dry run (default): prints the plan, writes nothing
 *   php bin/backfill-history.php --email=ops@x.example dry run for one customer
 *   php bin/backfill-history.php --apply               writes the plan
 *   php bin/backfill-history.php --apply --email=...   writes for one customer
 *
 * Unlike the original TypeScript script, this never replaces existing activity. A customer with completed
 * transactions is reported as SKIP_HAS_ACTIVITY and left untouched, so re-running is safe.
 * All generated history is simulated and is labelled as such in the customer's statements.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require __DIR__ . '/../app/bootstrap.php';

use Fmb\Backfill;
use Fmb\Money;

$apply = in_array('--apply', $argv, true);
$email = null;
foreach ($argv as $arg) {
    if (str_starts_with($arg, '--email=')) {
        $email = strtolower(trim(substr($arg, 8)));
    }
}
$unknown = array_filter(array_slice($argv, 1), static fn (string $a): bool => !in_array($a, ['--apply'], true) && !str_starts_with($a, '--email='));
if ($unknown !== []) {
    fwrite(STDERR, "Unknown option. Usage: php bin/backfill-history.php [--apply] [--email=address]\n");
    exit(2);
}

$now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
$rows = $apply ? Backfill::apply($now, $email) : Backfill::plan($email);

echo $apply ? "APPLY mode: changes are written.\n" : "DRY RUN: nothing is written. Re-run with --apply to write.\n";
$counts = [];
foreach ($rows as $row) {
    $counts[$row['status']] = ($counts[$row['status']] ?? 0) + 1;
    $line = sprintf("%-20s %s (%s)", $row['status'], $row['email'], $row['role']);
    if ($row['summary'] !== null) {
        $line .= sprintf(' — simulated ending checking %s, savings %s',
            Money::format((int) $row['summary']['checkingEnding']),
            Money::format((int) $row['summary']['savingsEnding']));
    }
    echo $line . "\n";
}
echo "Summary: " . json_encode($counts) . " over " . count($rows) . " customer(s).\n";
exit(($counts['FAILED'] ?? 0) > 0 ? 1 : 0);
