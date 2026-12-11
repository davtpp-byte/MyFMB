<?php
// CI cleanup (PHP app database): invalidates the disposable enrollments' pending authenticator secrets and every
// authenticator-setup challenge, so no enrollment started by the visual job can be completed afterwards.
// Prints counts only. Run with FMB_ENV_FILE pointing at the job's environment file.
declare(strict_types=1);

require __DIR__ . '/../../app/bootstrap.php';

use Fmb\Db;

$secrets = Db::run('UPDATE users SET mfa_pending_secret_encrypted = NULL, mfa_pending_expires_at = NULL WHERE mfa_pending_secret_encrypted IS NOT NULL OR mfa_pending_expires_at IS NOT NULL')->rowCount();
$challenges = Db::run("DELETE FROM auth_challenges WHERE stage = 'setup'")->rowCount();
$left = Db::one('SELECT COUNT(*) AS n FROM users WHERE mfa_pending_secret_encrypted IS NOT NULL')['n'] ?? 'unknown';
echo "php enrolment cleanup: pending secrets cleared={$secrets} setup challenges deleted={$challenges} pending secrets left={$left}\n";
