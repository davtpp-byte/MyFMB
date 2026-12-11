<?php
declare(strict_types=1);

/** Child process used by ConcurrencyTest: runs one posting pass against the shared test database. */
require __DIR__ . '/../../app/bootstrap.php';
require __DIR__ . '/Support.php';

use Fmb\Db;
use Fmb\Payments;

$dsn = getenv('FMB_TEST_DSN') ?: '';
Db::setConnection(Db::open($dsn, (string) getenv('FMB_TEST_USER'), (string) getenv('FMB_TEST_PASSWORD')));
$results = Payments::postDue(new DateTimeImmutable(getenv('FMB_CHILD_NOW') ?: 'now', new DateTimeZone('UTC')));
echo json_encode(array_count_values(array_column($results, 'status'))), "\n";
