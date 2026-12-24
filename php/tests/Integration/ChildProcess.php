<?php

declare(strict_types=1);

namespace FmbTest;

require_once __DIR__ . '/../Assert.php';
require_once __DIR__ . '/Support.php';

use Fmb\Db;

/**
 * Helpers for two-process tests. A child runs hold-child.php on its own database connection. The parent can wait for
 * the database to report the child in LOCK WAIT (information_schema.innodb_trx), so the queue order of two children is
 * observed, not assumed from a sleep.
 */
final class ChildProcess
{
    /** @param array<string,mixed> $spec @return array{0:mixed,1:array<int,mixed>} */
    public static function start(array $spec): array
    {
        $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/hold-child.php') . ' ' . escapeshellarg(json_encode($spec, JSON_THROW_ON_ERROR));
        $process = proc_open($cmd . ' 2>&1', [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($process)) {
            throw new \RuntimeException('could not start the child process');
        }
        stream_set_blocking($pipes[1], false);
        return [$process, $pipes];
    }

    /** Waits up to $seconds for the child to exit; returns its output, or null if it is still running. */
    public static function finish(array $handle, float $seconds): ?string
    {
        [$process, $pipes] = $handle;
        $out = '';
        $until = microtime(true) + $seconds;
        do {
            $out .= (string) stream_get_contents($pipes[1]);
            $status = proc_get_status($process);
            if (!$status['running']) {
                $out .= (string) stream_get_contents($pipes[1]);
                break;
            }
            usleep(100_000);
        } while (microtime(true) < $until);
        if (proc_get_status($process)['running']) {
            return null;
        }
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);
        return $out;
    }

    public static function resultOf(?string $out): string
    {
        Assert::true($out !== null, 'the child finished');
        Assert::true(str_contains($out, 'CHILD-END'), 'child finished: ' . substr($out, 0, 300));
        preg_match('/RESULT:(\S+)/', $out, $m);
        return $m[1] ?? 'no-result';
    }

    /** Waits until at least $count transactions are waiting for a lock. Fails with a clear message otherwise. */
    public static function waitForLockWaits(int $count, float $seconds): void
    {
        $until = microtime(true) + $seconds;
        $seen = 0;
        do {
            $seen = (int) Db::one("SELECT COUNT(*) AS n FROM information_schema.innodb_trx WHERE trx_state = 'LOCK WAIT'")['n'];
            if ($seen >= $count) {
                return;
            }
            usleep(100_000);
        } while (microtime(true) < $until);
        throw new \RuntimeException("expected {$count} transaction(s) waiting for a lock, saw {$seen}");
    }
}
