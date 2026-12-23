<?php

declare(strict_types=1);

namespace FmbTest;

require_once __DIR__ . '/Support.php';

use Fmb\AccountHolds;
use Fmb\Db;

/**
 * Two-process checks. The parent holds a row lock on its own connection, starts a child process that needs the same
 * row, confirms the child is waiting, changes the state, commits, and then reads the child's outcome. The child
 * therefore decides on the state that was committed while it waited.
 */
final class AccountHoldsConcurrencyTest
{
    private int $admin;

    public function setUp(): void
    {
        Support::reset();
        $this->admin = Support::user('ADMIN');
        Db::run('UPDATE users SET admin_mfa_optout = 1 WHERE id = ?', [$this->admin]);
    }

    /** @param array<string,mixed> $spec */
    private function start(array $spec): mixed
    {
        $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/hold-child.php') . ' ' . escapeshellarg(json_encode($spec, JSON_THROW_ON_ERROR));
        $process = proc_open($cmd . ' 2>&1', [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($process)) {
            throw new \RuntimeException('could not start the hold child');
        }
        stream_set_blocking($pipes[1], false);
        return [$process, $pipes];
    }

    /** Waits up to $seconds for the child to exit; returns its output, or null if it is still running. */
    private function finish(mixed $handle, float $seconds): ?string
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
        $running = proc_get_status($process)['running'];
        if ($running) {
            return null;
        }
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);
        return $out;
    }

    private static function resultOf(string $out): string
    {
        Assert::true(str_contains($out, 'CHILD-END'), 'child finished: ' . substr($out, 0, 300));
        preg_match('/RESULT:(\S+)/', $out, $m);
        return $m[1] ?? 'no-result';
    }

    public function testReleaseWaitsForTheAccountLockAndRefusesAnOverdueDebitCommittedMeanwhile(): void
    {
        $user = Support::user();
        $account = Support::account($user, 100_000);
        Assert::same('hold-placed', AccountHolds::place($this->admin, $user, 'single', $account, 'Identity review', 'correct horse battery', ''));

        $pdo = Db::pdo();
        $pdo->beginTransaction();
        $pdo->query('SELECT id FROM accounts WHERE id = ' . (int) $account . ' FOR UPDATE')->fetchAll();
        // The debit that becomes overdue while the release waits, committed with the parent's transaction.
        $late = Support::pending($account, -2_000, 'pay_late_overdue');
        $pdo->exec("UPDATE transactions SET status = 'PROCESSING', scheduled_for = '2020-01-01 00:00:00' WHERE id = " . (int) $late);

        $child = $this->start(['op' => 'release', 'admin' => $this->admin, 'customer' => $user, 'account' => $account, 'text' => 'Identity confirmed', 'password' => 'correct horse battery', 'overdueSet' => '', 'overdueAck' => false]);
        Assert::null($this->finish($child, 1.5), 'the release is waiting on the account lock while the parent holds it');
        $pdo->commit();

        $out = $this->finish($child, 20.0);
        Assert::true($out !== null, 'the release finished after the commit');
        Assert::same('hold-overdue-ack', self::resultOf($out), 'the release sees the committed overdue debit and refuses');
        Assert::true(AccountHolds::activeHold($account) !== null, 'the hold stays active');
        Assert::same('PROCESSING', Support::status('pay_late_overdue'), 'the debit is untouched');
    }

    public function testPlacementWaitsForTheAdministratorRowAndSeesALockoutCommittedMeanwhile(): void
    {
        $user = Support::user();
        $account = Support::account($user, 100_000);

        $pdo = Db::pdo();
        $pdo->beginTransaction();
        $pdo->query('SELECT id FROM users WHERE id = ' . (int) $this->admin . ' FOR UPDATE')->fetchAll();
        // A temporary MFA lockout starts on the administrator while the placement waits.
        $pdo->exec('UPDATE users SET mfa_locked_until = DATE_ADD(NOW(), INTERVAL 10 MINUTE) WHERE id = ' . (int) $this->admin);

        $child = $this->start(['op' => 'place', 'admin' => $this->admin, 'customer' => $user, 'account' => $account, 'text' => 'Identity review', 'password' => 'correct horse battery']);
        Assert::null($this->finish($child, 1.5), 'the placement is waiting on the administrator row while the parent holds it');
        $pdo->commit();

        $out = $this->finish($child, 20.0);
        Assert::true($out !== null, 'the placement finished after the commit');
        Assert::same('hold-admin-locked', self::resultOf($out), 'the lockout committed while waiting is enforced');
        Assert::true(AccountHolds::activeHold($account) === null, 'no hold placed');
    }
}
