<?php
declare(strict_types=1);

/*
 * Usage (SSH, from the application folder):
 *   php bin/migrate.php            apply pending schema migrations
 *   php bin/migrate.php --status   list pending migrations without changing anything
 * Never seeds data. Never drops tables. Safe to re-run.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require __DIR__ . '/../app/bootstrap.php';

use Fmb\Db;
use Fmb\Migrator;

try {
    $migrator = new Migrator(Db::connect(), FMB_APP_ROOT . '/migrations');
    if (in_array('--status', $argv, true)) {
        $pending = $migrator->pending();
        echo $pending === [] ? "No pending migrations.\n" : 'Pending: ' . implode(', ', $pending) . "\n";
        exit(0);
    }
    $ran = $migrator->migrate();
    echo $ran === [] ? "Database is up to date.\n" : 'Applied: ' . implode(', ', $ran) . "\n";
    exit(0);
} catch (Throwable $e) {
    // Print only the exception class: messages can contain connection details.
    fwrite(STDERR, 'Migration failed (' . get_class($e) . "). Check the database settings and logs.\n");
    \Fmb\Logger::error('migration failed', ['class' => get_class($e)]);
    exit(1);
}
