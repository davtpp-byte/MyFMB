<?php
declare(strict_types=1);

namespace FmbTest;

use Fmb\AdminAccountMfa;
use Fmb\Auth;
use Fmb\Crypto;
use Fmb\Db;
use Fmb\Totp;

require_once __DIR__ . '/Support.php';

/**
 * Re-enabling MFA for an administrator's own account must activate exactly the enrollment that was verified.
 * Enrollment start and verification both take the account row lock. The tests use real child processes with their
 * own connections, so the locks are real.
 *
 * Test 1 is deterministic: a second connection holds the row lock and replaces the pending secret (standing in for a
 * restarted enrollment that has not committed). The verification with the OLD secret must wait, then find the new one
 * and refuse. Test 2 is deterministic in the other order: verification commits first, and a later start is refused.
 * Test 3 races a verification and a start together, three times, and checks the final state is one of the two
 * consistent outcomes.
 */
final class AdminEnrollmentConcurrencyTest
{
    private const PASSWORD = 'correct horse battery';

    private static function enrol(int $userId): string
    {
        $secret = Totp::generateSecret();
        Db::run('UPDATE users SET totp_secret_encrypted = ?, mfa_enabled = 1 WHERE id = ?', [Crypto::encrypt($secret, Crypto::key()), $userId]);
        return $secret;
    }

    private static function code(int $userId, string $secret): string
    {
        Db::run('UPDATE users SET totp_last_used_step = NULL WHERE id = ?', [$userId]);
        return Totp::codeAt($secret, Totp::currentStep());
    }

    /** An administrator with MFA turned off for their own account (the opt-out is set). */
    private static function optedOutAdmin(): int
    {
        $id = Support::user('ADMIN', 'APPROVED', true);
        $secret = self::enrol($id);
        Assert::same('mfa-disabled', AdminAccountMfa::disable($id, self::PASSWORD, self::code($id, $secret)), 'setup: disable');
        return $id;
    }

    /** @return array<string,mixed> */
    private static function row(int $userId): array
    {
        return Db::one('SELECT mfa_enabled, admin_mfa_optout, mfa_pending_secret_encrypted, mfa_pending_expires_at FROM users WHERE id = ?', [$userId]);
    }

    private static function pendingSecretOf(int $userId): ?string
    {
        $cipher = self::row($userId)['mfa_pending_secret_encrypted'];
        return $cipher === null ? null : Crypto::decrypt((string) $cipher, Crypto::key());
    }

    /** @param array<string,mixed> $spec @return array{proc: resource, out: string} */
    private static function launch(array $spec): array
    {
        $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/admin-enroll-child.php') . ' '
            . escapeshellarg(json_encode($spec, JSON_THROW_ON_ERROR));
        $out = tempnam(sys_get_temp_dir(), 'enroll-');
        $proc = proc_open($cmd, [0 => ['file', '/dev/null', 'r'], 1 => ['file', $out, 'w'], 2 => ['file', $out, 'a']], $pipes);
        if (!is_resource($proc)) {
            throw new \RuntimeException('could not start the enrollment child');
        }
        return ['proc' => $proc, 'out' => $out];
    }

    private static function finish(array $run): string
    {
        proc_close($run['proc']);
        $text = (string) file_get_contents($run['out']);
        unlink($run['out']);
        if (!str_contains($text, 'CHILD-END')) {
            throw new \RuntimeException('enrollment child did not finish: ' . substr($text, 0, 400));
        }
        if (preg_match('/Fatal error|Uncaught|PHP Parse error/', $text) === 1) {
            throw new \RuntimeException('enrollment child failed: ' . substr($text, 0, 400));
        }
        if (preg_match('/RESULT:(\S+)/', $text, $m) !== 1) {
            throw new \RuntimeException('enrollment child printed no result: ' . substr($text, 0, 400));
        }
        return $m[1];
    }

    /** Waits until a child's locking query is visible in the server's process list. */
    private static function waitUntilChildIsWaiting(): void
    {
        $deadline = microtime(true) + 15;
        while (microtime(true) < $deadline) {
            $n = (int) Db::one("SELECT COUNT(*) AS n FROM information_schema.PROCESSLIST WHERE INFO LIKE '%FOR UPDATE%' AND ID <> CONNECTION_ID()")['n'];
            if ($n >= 1) {
                return;
            }
            usleep(50000);
        }
        throw new \RuntimeException('the enrollment child never reached its locking query');
    }

    public function testVerificationWaitsForALockedReplacementAndActivatesOnlyTheNewSecret(): void
    {
        Support::reset();
        $admin = self::optedOutAdmin();
        Assert::same('mfa-enrollment-started', AdminAccountMfa::enableStart($admin, self::PASSWORD), 'setup: enrollment started');
        $oldSecret = (string) self::pendingSecretOf($admin);

        // The holder replaces the pending secret and keeps the lock until it commits.
        $holder = Db::open((string) getenv('FMB_TEST_DSN'), (string) getenv('FMB_TEST_USER'), (string) getenv('FMB_TEST_PASSWORD'));
        $newSecret = Totp::generateSecret();
        $holder->beginTransaction();
        $holder->prepare('SELECT id FROM users WHERE id = ? FOR UPDATE')->execute([$admin]);
        $holder->prepare('UPDATE users SET mfa_pending_secret_encrypted = ?, mfa_pending_expires_at = ? WHERE id = ?')
            ->execute([Crypto::encrypt($newSecret, Crypto::key()), gmdate('Y-m-d H:i:s', time() + 900), $admin]);
        try {
            $run = self::launch(['action' => 'verify', 'admin' => $admin, 'password' => '', 'code' => Totp::codeAt($oldSecret, Totp::currentStep()), 'barrier' => '']);
            self::waitUntilChildIsWaiting();
            $holder->commit();
        } catch (\Throwable $e) {
            $holder->rollBack();
            throw $e;
        }
        Assert::same('stepup-code', self::finish($run), 'the verification with the replaced secret is refused');
        $row = self::row($admin);
        Assert::same(0, (int) $row['mfa_enabled'], 'nothing was activated');
        Assert::same(1, (int) $row['admin_mfa_optout'], 'the opt-out is kept');
        Assert::same($newSecret, self::pendingSecretOf($admin), 'the replacement is still the pending enrollment');

        Assert::same('mfa-enabled', AdminAccountMfa::enableVerify($admin, Totp::codeAt($newSecret, Totp::currentStep())), 'the replacement verifies');
        Assert::same(1, (int) self::row($admin)['mfa_enabled'], 'MFA is required again');
    }

    public function testAStartAfterActivationCannotReopenEnrollment(): void
    {
        Support::reset();
        $admin = self::optedOutAdmin();
        Assert::same('mfa-enrollment-started', AdminAccountMfa::enableStart($admin, self::PASSWORD), 'setup: enrollment started');
        $secret = (string) self::pendingSecretOf($admin);
        Db::run("INSERT INTO user_sessions (token_hash, user_id, admin_mode, csrf_token, absolute_expires_at)
                 VALUES (?, ?, 'NORMAL', ?, DATE_ADD(UTC_TIMESTAMP(6), INTERVAL 3600 SECOND))",
            [bin2hex(random_bytes(32)), $admin, bin2hex(random_bytes(32))]);
        Db::run("INSERT INTO auth_challenges (token_hash, user_id, stage, expires_at)
                 VALUES (?, ?, 'verify', DATE_ADD(UTC_TIMESTAMP(6), INTERVAL 300 SECOND))", [bin2hex(random_bytes(32)), $admin]);

        Assert::same('mfa-enabled', AdminAccountMfa::enableVerify($admin, Totp::codeAt($secret, Totp::currentStep())), 'verified');
        $row = self::row($admin);
        Assert::same(1, (int) $row['mfa_enabled'], 'MFA on');
        Assert::same(0, (int) $row['admin_mfa_optout'], 'opt-out cleared');
        Assert::true($row['mfa_pending_secret_encrypted'] === null, 'pending enrollment cleared');
        Assert::same(0, (int) Db::one('SELECT COUNT(*) AS n FROM user_sessions WHERE user_id = ?', [$admin])['n'], 'every session ended');
        Assert::same(0, (int) Db::one('SELECT COUNT(*) AS n FROM auth_challenges WHERE user_id = ?', [$admin])['n'], 'every sign-in challenge ended');
        Assert::same('mfa-account-unavailable', AdminAccountMfa::enableStart($admin, self::PASSWORD), 'a start after activation is refused');
        Assert::true(self::pendingSecretOf($admin) === null, 'no new pending secret was written');
    }

    public function testConcurrentVerificationAndStartLeaveAConsistentState(): void
    {
        for ($round = 1; $round <= 3; $round++) {
            Support::reset();
            $admin = self::optedOutAdmin();
            Assert::same('mfa-enrollment-started', AdminAccountMfa::enableStart($admin, self::PASSWORD), "round $round: setup");
            $oldSecret = (string) self::pendingSecretOf($admin);

            $barrier = sys_get_temp_dir() . '/enroll-barrier-' . bin2hex(random_bytes(6));
            $verify = self::launch(['action' => 'verify', 'admin' => $admin, 'password' => '', 'code' => Totp::codeAt($oldSecret, Totp::currentStep()), 'barrier' => $barrier]);
            $start = self::launch(['action' => 'start', 'admin' => $admin, 'password' => self::PASSWORD, 'code' => '', 'barrier' => $barrier]);
            usleep(300000);
            touch($barrier);
            $verifyResult = self::finish($verify);
            $startResult = self::finish($start);
            @unlink($barrier);

            $pair = $verifyResult . '/' . $startResult;
            $row = self::row($admin);
            if ($verifyResult === 'mfa-enabled') {
                Assert::same('mfa-account-unavailable', $startResult, "round $round: the start after activation is refused ($pair)");
                Assert::same(1, (int) $row['mfa_enabled'], "round $round: MFA on ($pair)");
                Assert::same(0, (int) $row['admin_mfa_optout'], "round $round: opt-out cleared ($pair)");
                Assert::true($row['mfa_pending_secret_encrypted'] === null, "round $round: no pending secret left ($pair)");
            } else {
                Assert::same('stepup-code', $verifyResult, "round $round: the only other outcome is a refused verification ($pair)");
                Assert::same('mfa-enrollment-started', $startResult, "round $round: the start committed ($pair)");
                Assert::same(0, (int) $row['mfa_enabled'], "round $round: nothing activated ($pair)");
                Assert::same(1, (int) $row['admin_mfa_optout'], "round $round: opt-out kept ($pair)");
                $current = self::pendingSecretOf($admin);
                Assert::true($current !== null && $current !== $oldSecret, "round $round: the pending secret is the new one ($pair)");
            }
        }
    }
}
