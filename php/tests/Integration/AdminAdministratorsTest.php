<?php
declare(strict_types=1);

namespace FmbTest;

use Fmb\AdminAdministrators;
use Fmb\Crypto;
use Fmb\Db;
use Fmb\Totp;

require_once __DIR__ . '/Support.php';

/**
 * Administrator management: the listing, promotion, revocation, the last-usable-administrator rule, password and
 * authenticator step-up (including replay and rate limits), session and challenge invalidation, and auditing.
 * Two tests run the controller in a child process, so the guards, the CSRF check and the refusal audit rows are real.
 * Every fixture lives inside the disposable fmb_test_ database that Support::reset() creates.
 */
final class AdminAdministratorsTest
{
    private const PASSWORD = 'correct horse battery';

    /** Gives a user an enrolled authenticator and returns the secret. */
    private static function enrol(int $userId): string
    {
        $secret = Totp::generateSecret();
        Db::run('UPDATE users SET totp_secret_encrypted = ?, mfa_enabled = 1 WHERE id = ?', [Crypto::encrypt($secret, Crypto::key()), $userId]);
        return $secret;
    }

    /**
     * A code for the current step. The last used step is cleared first, so several step-ups in one test can each use a
     * fresh code. Only the replay test keeps the claimed step, because it is the one that checks replays.
     */
    private static function freshCode(int $adminId, string $secret): string
    {
        Db::run('UPDATE users SET totp_last_used_step = NULL WHERE id = ?', [$adminId]);
        return Totp::codeAt($secret, Totp::currentStep());
    }

    /** @return array{0:int,1:string} an approved administrator with an enrolled authenticator, and its secret */
    private static function admin(): array
    {
        $id = Support::user('ADMIN', 'APPROVED', true);
        return [$id, self::enrol($id)];
    }

    private static function role(int $userId): string
    {
        return (string) Db::one('SELECT role FROM users WHERE id = ?', [$userId])['role'];
    }

    private static function sessionCount(int $userId): int
    {
        return (int) Db::one('SELECT COUNT(*) AS n FROM user_sessions WHERE user_id = ?', [$userId])['n'];
    }

    private static function challengeCount(int $userId): int
    {
        return (int) Db::one('SELECT COUNT(*) AS n FROM auth_challenges WHERE user_id = ?', [$userId])['n'];
    }

    /** A live session and a live sign-in challenge for the user, as a signed-in or half-signed-in person would have. */
    private static function addSessionAndChallenge(int $userId): void
    {
        Db::run(
            "INSERT INTO user_sessions (token_hash, user_id, admin_mode, csrf_token, absolute_expires_at)
             VALUES (?, ?, 'NORMAL', ?, DATE_ADD(UTC_TIMESTAMP(6), INTERVAL 3600 SECOND))",
            [bin2hex(random_bytes(32)), $userId, bin2hex(random_bytes(32))]
        );
        Db::run(
            "INSERT INTO auth_challenges (token_hash, user_id, stage, expires_at)
             VALUES (?, ?, 'verify', DATE_ADD(UTC_TIMESTAMP(6), INTERVAL 300 SECOND))",
            [bin2hex(random_bytes(32)), $userId]
        );
    }

    /** Runs one controller action as a real signed-in administrator in its own process (guards end requests with exit). */
    private static function child(array $spec): string
    {
        $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/admin-guard-child.php') . ' ' . escapeshellarg(json_encode($spec, JSON_THROW_ON_ERROR));
        $out = (string) shell_exec($cmd . ' 2>&1');
        if (!str_contains($out, 'CHILD-END')) {
            throw new \RuntimeException('admin child did not finish: ' . substr($out, 0, 400));
        }
        if (preg_match('/Fatal error|Uncaught|PHP Parse error/', $out) === 1) {
            throw new \RuntimeException('admin child failed before the request could be judged: ' . substr($out, 0, 400));
        }
        return $out;
    }

    public function testListingShowsTheAdministratorAndWhoCanBePromoted(): void
    {
        Support::reset();
        [$admin] = self::admin();
        $eligible = Support::user('CUSTOMER', 'APPROVED', true);
        $noAuthenticator = Support::user('CUSTOMER', 'APPROVED', false);
        $locked = Support::user('CUSTOMER', 'APPROVED', true);
        Db::run('UPDATE users SET access_locked = 1 WHERE id = ?', [$locked]);

        $listing = AdminAdministrators::listing();
        Assert::same(1, $listing['usable'], 'one usable administrator is counted');
        Assert::same([$admin], array_map(static fn (array $a): int => (int) $a['id'], $listing['admins']), 'the administrator is listed');
        $byId = [];
        foreach ($listing['customers'] as $c) {
            $byId[(int) $c['id']] = $c;
        }
        Assert::true(AdminAdministrators::promotable($byId[$eligible]), 'an enrolled, unlocked customer can be promoted');
        Assert::false(AdminAdministrators::promotable($byId[$noAuthenticator]), 'a customer without an authenticator cannot be promoted');
        Assert::false(AdminAdministrators::promotable($byId[$locked]), 'a locked customer cannot be promoted');
    }

    public function testPromotionNeedsTheCorrectPasswordAndACurrentCode(): void
    {
        Support::reset();
        [$admin, $secret] = self::admin();
        $target = Support::user('CUSTOMER', 'APPROVED', true);
        self::enrol($target);

        Assert::same('stepup-password', AdminAdministrators::grant($admin, $target, 'not the password', self::freshCode($admin, $secret)), 'a wrong password is refused');
        // A code for a step well outside the accepted window (current step plus or minus one) is wrong.
        Assert::same('stepup-code', AdminAdministrators::grant($admin, $target, self::PASSWORD, Totp::codeAt($secret, Totp::currentStep() + 10)), 'a wrong code is refused');
        Assert::same('CUSTOMER', self::role($target), 'nothing changed after the refusals');

        Assert::same('admin-granted', AdminAdministrators::grant($admin, $target, self::PASSWORD, self::freshCode($admin, $secret)), 'the right password and code promote the customer');
        Assert::same('ADMIN', self::role($target));
    }

    public function testPromotionEndsTheTargetsSessionsAndSignInChallenges(): void
    {
        Support::reset();
        [$admin, $secret] = self::admin();
        $target = Support::user('CUSTOMER', 'APPROVED', true);
        self::enrol($target);
        self::addSessionAndChallenge($target);
        Assert::same(1, self::sessionCount($target), 'the target has a session before the change');
        Assert::same(1, self::challengeCount($target), 'the target has a challenge before the change');

        Assert::same('admin-granted', AdminAdministrators::grant($admin, $target, self::PASSWORD, self::freshCode($admin, $secret)));
        Assert::same(0, self::sessionCount($target), 'the promotion ends the target\'s sessions');
        Assert::same(0, self::challengeCount($target), 'the promotion ends the target\'s sign-in challenges');
    }

    public function testPromotionRefusesIneligibleTargetsAndChangesNothing(): void
    {
        Support::reset();
        [$admin, $secret] = self::admin();
        $pending = Support::user('CUSTOMER', 'PENDING_APPROVAL', true);
        $noAuthenticator = Support::user('CUSTOMER', 'APPROVED', false);
        $locked = Support::user('CUSTOMER', 'APPROVED', true);
        Db::run('UPDATE users SET access_locked = 1 WHERE id = ?', [$locked]);
        $alreadyAdmin = Support::user('ADMIN', 'APPROVED', true);

        $usableBefore = AdminAdministrators::listing()['usable'];
        foreach ([$pending, $noAuthenticator, $locked, $alreadyAdmin] as $target) {
            Assert::same('admin-target-unavailable', AdminAdministrators::grant($admin, $target, self::PASSWORD, self::freshCode($admin, $secret)), "target {$target} is refused");
        }
        Assert::same('CUSTOMER', self::role($pending));
        Assert::same('CUSTOMER', self::role($noAuthenticator));
        Assert::same('CUSTOMER', self::role($locked));
        Assert::same($usableBefore, AdminAdministrators::listing()['usable'], 'the usable count is unchanged');
    }

    public function testTheLastUsableAdministratorCannotBeRevoked(): void
    {
        Support::reset();
        [$admin, $secret] = self::admin();
        $lockedAdmin = Support::user('ADMIN', 'APPROVED', true);
        Db::run('UPDATE users SET access_locked = 1 WHERE id = ?', [$lockedAdmin]);

        Assert::same('admin-last-usable', AdminAdministrators::revoke($admin, $admin, self::PASSWORD, self::freshCode($admin, $secret)), 'removing your own access as the only usable administrator is refused');
        Assert::same('ADMIN', self::role($admin), 'the administrator keeps access');
        // A locked administrator does not count as usable, so removing them keeps the one usable administrator in place.
        Assert::same('admin-revoked', AdminAdministrators::revoke($admin, $lockedAdmin, self::PASSWORD, self::freshCode($admin, $secret)), 'a locked administrator can be removed');
        Assert::same('CUSTOMER', self::role($lockedAdmin));
        Assert::same(1, AdminAdministrators::listing()['usable']);
    }

    public function testRevocationIsAllowedWhileAnotherUsableAdministratorRemains(): void
    {
        Support::reset();
        [$admin, $secret] = self::admin();
        [$second] = self::admin();
        self::addSessionAndChallenge($second);

        Assert::same('admin-revoked', AdminAdministrators::revoke($admin, $second, self::PASSWORD, self::freshCode($admin, $secret)));
        Assert::same('CUSTOMER', self::role($second), 'the second administrator is now a customer');
        Assert::same(0, self::sessionCount($second), 'the revocation ends their sessions');
        Assert::same(0, self::challengeCount($second), 'the revocation ends their sign-in challenges');
        Assert::same('admin-last-usable', AdminAdministrators::revoke($admin, $admin, self::PASSWORD, self::freshCode($admin, $secret)), 'once they are gone, the last usable administrator is protected');
    }

    public function testRevocationOfACustomerIsRefused(): void
    {
        Support::reset();
        [$admin, $secret] = self::admin();
        [$second] = self::admin();
        $customer = Support::user('CUSTOMER', 'APPROVED', true);
        Assert::same('admin-target-unavailable', AdminAdministrators::revoke($admin, $customer, self::PASSWORD, self::freshCode($admin, $secret)));
        Assert::same('CUSTOMER', self::role($customer));
        Assert::same('ADMIN', self::role($second), 'the other administrator is unaffected');
    }

    public function testAnAdministratorWhoIsNoLongerUsableCannotChangeAnything(): void
    {
        Support::reset();
        [$admin, $secret] = self::admin();
        $target = Support::user('CUSTOMER', 'APPROVED', true);
        self::enrol($target);
        Db::run('UPDATE users SET access_locked = 1 WHERE id = ?', [$admin]);

        Assert::same('admin-actor-unavailable', AdminAdministrators::grant($admin, $target, self::PASSWORD, self::freshCode($admin, $secret)));
        Assert::same('CUSTOMER', self::role($target));
    }

    public function testAUsedAuthenticatorCodeCannotBeReplayed(): void
    {
        Support::reset();
        [$admin, $secret] = self::admin();
        $code = Totp::codeAt($secret, Totp::currentStep());
        Assert::null(AdminAdministrators::stepUp($admin, self::PASSWORD, $code), 'the first use of the code passes');
        Assert::same('stepup-code', AdminAdministrators::stepUp($admin, self::PASSWORD, $code), 'the same code is refused the second time');
    }

    public function testStepUpAttemptsAreRateLimited(): void
    {
        Support::reset();
        [$admin, $secret] = self::admin();
        for ($i = 0; $i < AdminAdministrators::STEPUP_LIMIT; $i++) {
            Assert::same('stepup-password', AdminAdministrators::stepUp($admin, 'wrong password', ''), 'attempt ' . ($i + 1) . ' is checked');
        }
        Assert::same('stepup-limited', AdminAdministrators::stepUp($admin, self::PASSWORD, Totp::codeAt($secret, Totp::currentStep())), 'the correct password is refused once the attempts are used up');
    }

    public function testEveryChangeIsAuditedInTheSameTransactionWithoutSecrets(): void
    {
        Support::reset();
        [$admin, $secret] = self::admin();
        $target = Support::user('CUSTOMER', 'APPROVED', true);
        self::enrol($target);

        Assert::same('admin-granted', AdminAdministrators::grant($admin, $target, self::PASSWORD, self::freshCode($admin, $secret)));
        Assert::same('admin-revoked', AdminAdministrators::revoke($admin, $target, self::PASSWORD, self::freshCode($admin, $secret)));

        $rows = Db::all('SELECT actor_id, action, target, detail FROM admin_audit_events ORDER BY id');
        Assert::same(
            ["admin.grant|user:{$target}|admin-granted", "admin.revoke|user:{$target}|admin-revoked"],
            array_map(static fn (array $r): string => $r['action'] . '|' . $r['target'] . '|' . $r['detail'], $rows),
            'each change has one audit row naming the target and the outcome'
        );
        Assert::same($admin, (int) $rows[0]['actor_id'], 'the audit row names the acting administrator');
        foreach (Db::all('SELECT action, target, detail FROM admin_audit_events') as $row) {
            Assert::false(str_contains(json_encode($row), self::PASSWORD), 'the password never reaches the audit log');
        }
    }

    public function testControllerRefusesAWrongPasswordAndAuditsItWithoutTheSecret(): void
    {
        Support::reset();
        [$admin, $secret] = self::admin();
        $target = Support::user('CUSTOMER', 'APPROVED', true);
        self::enrol($target);
        self::child(['actorId' => $admin, 'action' => 'grantAdministrator', 'csrf' => 'use-session', 'post' => [
            'userId' => $target, 'password' => 'not-the-password', 'totpCode' => Totp::codeAt($secret, Totp::currentStep()), 'confirm' => 'yes',
        ]]);
        Assert::same('CUSTOMER', self::role($target), 'the wrong password changes nothing');
        $row = Db::one('SELECT action, target, detail FROM admin_audit_events WHERE actor_id = ? ORDER BY id DESC LIMIT 1', [$admin]);
        Assert::same('admin.grant_refused', $row['action'] ?? '', 'the refusal is audited');
        Assert::same('stepup-password', $row['detail'] ?? '', 'the audit names the refusal, not the password');
        Assert::false(str_contains(json_encode(Db::all('SELECT * FROM admin_audit_events')), 'not-the-password'), 'the submitted password is not stored anywhere in the audit log');
    }

    public function testControllerWithoutConfirmationChangesNothing(): void
    {
        Support::reset();
        [$admin, $secret] = self::admin();
        [$second] = self::admin();
        $target = Support::user('CUSTOMER', 'APPROVED', true);
        self::enrol($target);
        self::child(['actorId' => $admin, 'action' => 'grantAdministrator', 'csrf' => 'use-session', 'post' => [
            'userId' => $target, 'password' => self::PASSWORD, 'totpCode' => Totp::codeAt($secret, Totp::currentStep()),
        ]]);
        Assert::same('CUSTOMER', self::role($target), 'an unconfirmed promotion changes nothing');
        Assert::same(0, (int) Db::one("SELECT COUNT(*) AS n FROM admin_audit_events WHERE action LIKE 'admin.%'")['n'], 'and writes no administrator audit row');
    }

    public function testRemovingYourOwnAccessEndsYourSessionInTheController(): void
    {
        Support::reset();
        [$admin, $secret] = self::admin();
        [$second] = self::admin();
        self::child(['actorId' => $admin, 'action' => 'revokeAdministrator', 'csrf' => 'use-session', 'post' => [
            'userId' => $admin, 'password' => self::PASSWORD, 'totpCode' => Totp::codeAt($secret, Totp::currentStep()), 'confirm' => 'yes',
        ]]);
        Assert::same('CUSTOMER', self::role($admin), 'the administrator is removed');
        Assert::same(0, self::sessionCount($admin), 'their session is ended with the change');
        Assert::same('ADMIN', self::role($second), 'the other administrator keeps access');
    }
}
