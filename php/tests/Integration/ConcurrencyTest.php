<?php
declare(strict_types=1);

namespace FmbTest;

require_once __DIR__ . '/Support.php';

use DateTimeImmutable;
use DateTimeZone;
use Fmb\Db;
use Fmb\Payments;

/**
 * Several PHP processes post the same due payments at the same time. Each payment must post exactly
 * once and the balance must move by exactly the sum of the payments.
 */
final class ConcurrencyTest
{
    public function testParallelWorkersPostEachPaymentExactlyOnce(): void
    {
        if (getenv('FMB_TEST_CONCURRENCY') !== '1' || PHP_BINARY === '' || !is_executable(PHP_BINARY)) {
            throw new SkipTest('set FMB_TEST_CONCURRENCY=1 with a runnable PHP CLI to exercise this test');
        }
        Support::reset();
        $admin = Support::user('ADMIN');
        $customer = Support::user();
        $account = Support::account($customer, 1_000_000);
        $now = new DateTimeImmutable('2026-12-04 15:00:00', new DateTimeZone('America/New_York'));
        for ($i = 1; $i <= 20; $i++) {
            Support::pending($account, -1_000, "ref-c{$i}");
            Payments::approve($admin, "ref:ref-c{$i}", '2026-12-08', '', $now, 'REAL_LIFE');
        }
        $child = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/worker-child.php');
        $env = ['FMB_CHILD_NOW' => '2026-12-08 23:00:00'];
        $pipes = [];
        $procs = [];
        for ($p = 0; $p < 4; $p++) {
            $procs[] = proc_open($child, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes[$p], null, array_merge(getenv(), $env));
        }
        $outputs = [];
        foreach ($procs as $i => $proc) {
            $outputs[] = stream_get_contents($pipes[$i][1]);
            $err = stream_get_contents($pipes[$i][2]);
            if (proc_close($proc) !== 0) {
                throw new \RuntimeException('child failed: ' . trim($err));
            }
        }
        Assert::same(1_000_000 - 20_000, Support::balance($account), 'each payment debited exactly once');
        Assert::same(20, (int) Db::one("SELECT COUNT(*) AS n FROM transactions WHERE account_id = ? AND status = 'COMPLETED'", [$account])['n']);
        $posted = array_sum(array_map(static fn (string $line) => (int) (json_decode(trim($line), true)['posted'] ?? 0), $outputs));
        Assert::same(20, $posted, 'children reported 20 posts in total: ' . implode(' | ', $outputs));
    }
}
