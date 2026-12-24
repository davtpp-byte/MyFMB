<?php
declare(strict_types=1);

/*
 * Test runner. Usage:
 *   php tests/run.php                 unit tests (no database needed)
 *   FMB_TEST_DSN=... FMB_TEST_USER=... FMB_TEST_PASSWORD=... php tests/run.php --integration
 * Integration tests create and drop ONLY a database whose name starts with "fmb_test_" and
 * refuse to run against any other name, so they cannot touch a production schema.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require __DIR__ . '/../app/bootstrap.php';
require __DIR__ . '/Assert.php';
require __DIR__ . '/SkipTest.php';

$integration = in_array('--integration', $argv, true);
$dirs = $integration ? [__DIR__ . '/Integration'] : [__DIR__ . '/Unit'];
$passed = 0;
$skipped = 0;
$failed = [];
$started = microtime(true);

foreach ($dirs as $dir) {
    $files = glob($dir . '/*Test.php') ?: [];
    sort($files);
    foreach ($files as $file) {
        require_once $file;
        $class = 'FmbTest\\' . basename($file, '.php');
        if (!class_exists($class)) {
            $failed[] = "{$file}: class {$class} not found";
            continue;
        }
        $methods = array_filter(get_class_methods($class), static fn (string $m) => str_starts_with($m, 'test'));
        sort($methods);
        foreach ($methods as $method) {
            $instance = new $class();
            try {
                if (method_exists($instance, 'setUp')) {
                    $instance->setUp();
                }
                $instance->$method();
                $passed++;
                echo "  ok   {$class}::{$method}\n";
            } catch (\FmbTest\SkipTest $e) {
                $skipped++;
                echo "  skip {$class}::{$method}: " . $e->getMessage() . "\n";
            } catch (Throwable $e) {
                $failed[] = "{$class}::{$method}: " . $e->getMessage();
                echo "  FAIL {$class}::{$method}\n";
                if (getenv('GITHUB_ACTIONS') === 'true') {
                    // Annotation is visible in the Checks API even when raw job logs are unavailable.
                    $msg = str_replace(['%', "\r", "\n"], ['%25', '%0D', '%0A'], "{$class}::{$method}: " . $e->getMessage());
                    echo "::error title=Test failed::{$msg}\n";
                }
            } finally {
                if (method_exists($instance, 'tearDown')) {
                    try {
                        $instance->tearDown();
                    } catch (Throwable) {
                        // Teardown failures are reported with the test result above.
                    }
                }
            }
        }
    }
}

printf("\n%d passed, %d failed, %d skipped in %.2fs\n", $passed, count($failed), $skipped, microtime(true) - $started);
foreach ($failed as $line) {
    echo "  - {$line}\n";
}
exit($failed === [] && $passed > 0 ? 0 : 1);
