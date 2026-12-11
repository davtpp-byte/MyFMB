<?php
declare(strict_types=1);

namespace FmbTest;

use Fmb\AdminAdministrators;
use Fmb\Crypto;
use Fmb\Db;
use Fmb\Totp;

require_once __DIR__ . '/Support.php';

/**
 * Concurrent revocation of administrators. The last-usable-administrator rule must hold when two requests race, not
 * only when they run one after the other. The revocations run in child processes with their own database
 * connections, so InnoDB row locks are real.
 *
 * Test 1 and 2 are deterministic. A second connection holds the row lock of one administrator (standing in for a
 * revocation that has not committed yet). The revocation under test must wait for that lock. Its outcome then depends
 * on the other change: refused when it committed, allowed when it rolled back.
 * Test 3 starts two revocations together, each removing the other administrator, and repeats three times.
 */
final class AdminConcurrentRevocationTest
{
    private const PASSWORD = 'correct horse battery';

    private static function enrol(int $userId): string
    {
        $secret = Totp::generateSecret();
        Db::run('UPDATE users SET totp_secret_encrypted = ?, mfa_enabled = 1 WHERE id = ?', [Crypto::encrypt($secret, Crypto::key()), $userId]);
        return $secret;
    }

    /** A code for the current step; the last used step is cleared so the code is accepted. */
    private static function code(int $userId, string $secret): string
    {
        Db::run('UPDATE users SET totp_last_used_step = NULL WHERE id = ?', [$userId]);
        return Totp::codeAt($secret, Totp::currentStep());
    }

    private static function role(int $userId): string
    {
        return (string) Db::one('SELECT role FROM users WHERE id = ?', [$userId])['role'];
    }

    private static function revokeAuditRows(int $targetId): int
    {
        return (int) Db::one("SELECT COUNT(*) AS n FROM admin_audit_events WHERE action = 'admin.revoke' AND target = ?", ['user:' . $targetId])['n'];
    }

    /** @param array<string,mixed> $spec @return array{proc: resource, out: string} */
    private static function launch(array $spec): array
    {
        $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/admin-revoke-child.php') . ' '
            . escapeshellarg(json_encode($spec, JSON_THROW_ON_ERROR));
        $out = tempnam(sys_get_temp_dir(), 'revoke-');
        $proc = proc_open($cmd, [0 => ['file', '/dev/null', 'r'], 1 => ['file', $out, 'w'], 2 => ['file', $out, 'a']], $pipes);
        if (!is_resource($proc)) {
            throw new \RuntimeException('could not start the revocation child');
        }
        return ['proc' => $proc, 'out' => $out];
    }

    private static function finish(array $run): string
    {
        proc_close($run['proc']);
        $text = (string) file_get_contents($run['out']);
        unlink($run['out']);
        if (!str_contains($text, 'CHILD-END')) {
            throw new \RuntimeException('revocation child did not finish: ' . substr($text, 0, 400));
        }
        if (preg_match('/Fatal error|Uncaught|PHP Parse error/', $text) === 1) {
            throw new \RuntimeException('revocation child failed: ' . substr($text, 0, 400));
        }
        if (preg_match('/RESULT:(\S+)/', $text, $m) !== 1) {
            throw new \RuntimeException('revocation child printed no result: ' . substr($text, 0, 400));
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
        throw new \RuntimeException('the revocation never reached its locking query');
    }

    /**
     * Another connection holds an administrator's row lock, the revocation of B waits for it, then the other change
     * commits or rolls back. Returns the revocation's notice and the fixtures.
     *
     * @return array{0: string, 1: array{a:int,b:int}}
     */
    private static function revokeWhileOtherChangeIsOpen(bool $otherCommits): array
    {
        Support::reset();
        $a = Support::user('ADMIN', 'APPROVED', true);
        $aSecret = self::enrol($a);
        $b = Support::user('ADMIN', 'APPROVED', true);
        $bSecret = self::enrol($b);

        $holder = Db::open((string) getenv('FMB_TEST_DSN'), (string) getenv('FMB_TEST_USER'), (string) getenv('FMB_TEST_PASSWORD'));
        $holder->beginTransaction();
        $holder->prepare("UPDATE users SET role = 'CUSTOMER' WHERE id = ?")->execute([$a]);
        try {
            $run = self::launch(['actor' => $b, 'target' => $b, 'password' => self::PASSWORD, 'code' => self::code($b, $bSecret), 'barrier' => '']);
            self::waitUntilChildIsWaiting();
            if ($otherCommits) {
                $holder->commit();
            } else {
                $holder->rollBack();
            }
        } catch (\Throwable $e) {
            if ($holder->inTransaction()) {
                $holder->rollBack();
            }
            throw $e;
        }
        return [self::finish($run), ['a' => $a, 'b' => $b]];
    }

    public function testRevocationWaitsForAnUncommittedRevocationAndThenRefusesTheLastUsableAdministrator(): void
    {
        [$result, $f] = self::revokeWhileOtherChangeIsOpen(true);
        Assert::same('admin-last-usable', $result, 'after the other revocation committed, B is the last usable administrator');
        Assert::same('CUSTOMER', self::role($f['a']), 'the other revocation committed');
        Assert::same('ADMIN', self::role($f['b']), 'B keeps administrator access');
        Assert::same(1, AdminAdministrators::listing()['usable'], 'exactly one usable administrator remains');
        Assert::same(0, self::revokeAuditRows($f['b']), 'the refused revocation wrote no change audit row');
    }

    public function testRevocationProceedsWhenTheOtherChangeRollsBack(): void
    {
        [$result, $f] = self::revokeWhileOtherChangeIsOpen(false);
        Assert::same('admin-revoked', $result, 'with the other change rolled back, A is still usable, so B may be revoked');
        Assert::same('ADMIN', self::role($f['a']), 'A keeps administrator access');
        Assert::same('CUSTOMER', self::role($f['b']), 'B is revoked');
        Assert::same(1, AdminAdministrators::listing()['usable'], 'exactly one usable administrator remains');
        Assert::same(1, self::revokeAuditRows($f['b']), 'the successful revocation wrote one audit row');
    }

    public function testSimultaneousRevocationsCannotRemoveBothAdministrators(): void
    {
        for ($round = 1; $round <= 3; $round++) {
            Support::reset();
            $a = Support::user('ADMIN', 'APPROVED', true);
            $aSecret = self::enrol($a);
            $b = Support::user('ADMIN', 'APPROVED', true);
            $bSecret = self::enrol($b);

            $barrier = sys_get_temp_dir() . '/fmb-revoke-go-' . bin2hex(random_bytes(6));
            // Each request removes the other administrator, using its own authenticator code.
            $runs = [
                self::launch(['actor' => $b, 'target' => $a, 'password' => self::PASSWORD, 'code' => self::code($b, $bSecret), 'barrier' => $barrier]),
                self::launch(['actor' => $a, 'target' => $b, 'password' => self::PASSWORD, 'code' => self::code($a, $aSecret), 'barrier' => $barrier]),
            ];
            usleep(1_500_000);
            touch($barrier);
            $results = [self::finish($runs[0]), self::finish($runs[1])];
            @unlink($barrier);

            sort($results);
            Assert::same(['admin-last-usable', 'admin-revoked'], $results, "round {$round}: exactly one revocation succeeds");
            Assert::same(1, AdminAdministrators::listing()['usable'], "round {$round}: one usable administrator remains");
            $removed = (self::role($a) === 'CUSTOMER' ? 1 : 0) + (self::role($b) === 'CUSTOMER' ? 1 : 0);
            Assert::same(1, $removed, "round {$round}: exactly one administrator was removed");
            Assert::same(1, (int) Db::one("SELECT COUNT(*) AS n FROM admin_audit_events WHERE action = 'admin.revoke'")['n'], "round {$round}: one revocation audit row");
        }
    }
}
