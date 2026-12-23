> **SUPERSEDED FOR UPDATES.** Do not use this procedure or any ZIP named in it to update the host.
> Use `handoff/INSTALL-INCREMENT.md`, which lists the three packages to install (`fmb-migration-0005.zip`, then `fmb-migration-0006.zip`, then `fmb-increment-code.zip`), their SHA-256 values and the install order.
> `fmb-acctfolder-release.zip` (f4e0384) is the baseline the host already runs. It is kept for reference and for a fresh install only; it is not an update package.
> The earlier single-purpose packages (`fmb-admin-management.zip`, `fmb-homepage-package.zip`, `fmb-presentation-patch.zip`) are withdrawn: their files are contained in the increment.

# FMB update procedure (existing install, NOT a reinstall)

Release commit: f4e0384e5149174cbb3e99f467cb2ce3a914b1e1 (branch arena/097dfb49-myfmb, PR #1, not merged)
Package: fmb-acctfolder-release.zip, built from f4e0384 with php/tools/build-zip.sh
  verify-release: ok (253 private + 7 public files), 261 entries.
  ZIP SHA-256 (this build): fe6e5122ddc8d1e451d4277c6d17c3f5f88f820e3136b7b4dddab5ba39193b2d
  The package's contents come from the commit (git archive); compare the hashes in step 2 for the migrations.

Do NOT: run bin/setup-once.php, delete or edit storage/setup/DONE, touch config/.env, change the database
except the read-only checks and the step-4 migration, change ~/public_html/.htaccess, or touch any other site.

## 0. Preconditions (read-only checks, see Appendix A and B)
- PHP 8.2 for the domain (ea-php82).
- Extensions: pdo, pdo_mysql, mbstring, openssl, ctype, json, hash, and **iconv**.
  The bundled BaconQrCode calls iconv on the byte-mode path (the otpauth URI). Without iconv, QR generation
  throws on /mfa/setup. The release does not yet document or check iconv: run the Appendix B check.
- Database server: **MariaDB 10.4+ or MySQL 8.0.19+**. Migration 0004 uses DROP CONSTRAINT. The install
  guide's stated minimum (MariaDB 10.2.1 / MySQL 8.0.16) is too low. Check the real version first.

## 1. Backup (before anything changes)
1. phpMyAdmin -> FMB database -> Export -> Quick, SQL. Save it outside public_html.
2. File Manager: compress ~/fmb-app and ~/public_html/fmb.com; download both. They contain config/.env
   (the encryption key). Store them privately: not in the repo, not in chat.

## 2. Migrations: compare contents, then decide (read-only)
The migrator records applied migrations by filename in `schema_migrations` (column `version`). It does not
check content, so names alone are not proof. Check both the rows and the files.

(a) Rows, in phpMyAdmin (SQL tab):

    SELECT version FROM schema_migrations ORDER BY version;

(b) Files on the host. Run Appendix A (writes ~/migration-check.txt). Each line is SHA-256, filename, bytes.
    The release files must match exactly:

    0001_initial_schema.sql       f4b2bb3ab67f2c4cc4a3614761314fbfb140aabd80a9459d3a6f29f9328066d7   7529 bytes
    0002_features.sql             6970ddbd9985b3abde73bb5a4dcfee756ce7348d8feac1cc31d07dc67ff90a82   8799 bytes
    0003_bill_payments.sql        70e9f9692b296a21a3d5e16b3b12612f12597c1b1040c1ddcd9aa086708586b3   1687 bytes
    0004_remaining_features.sql   f5d9883024fb4269662f1dc83b53e94a6d2fb41c4dfb91d85213c3e63a8272ff    724 bytes

Interpreting the two results:
- A file whose hash differs from the table above was NOT installed from f4e0384. Stop and send the
  migration-check.txt to the developer before running anything.
- Pending = the four files minus the rows in (a). If all four rows exist: nothing is pending. Skip step 4.
- Otherwise apply only the missing files, in filename order (step 4).
- Schema check (phpMyAdmin): `SHOW CREATE TABLE admin_notifications;` must include
  status CHECK including SENDING, MOCK_SENT and OBSOLETE (0004). `SHOW COLUMNS FROM users;` must include
  history_paused_at, history_paused_by_id, enrollment_reviewed_by_id (0002).

## 3. Replace the application code (not the config, not the data)
Upload from the ZIP (extract on your computer, then upload):
- ~/fmb-app/app/             replace the whole folder (code and vendored libraries)
- ~/fmb-app/bin/             replace
- ~/fmb-app/RELEASE.txt      replace
- ~/fmb-app/config/env.example, ~/fmb-app/config/.htaccess, ~/fmb-app/storage/.htaccess: replace
- ~/public_html/fmb.com/index.php, .htaccess, assets/: replace

Do NOT upload or overwrite: ~/fmb-app/config/.env; ~/fmb-app/storage/ contents; ~/fmb-app/storage/setup/
(DONE and result.txt stay); any other site; ~/public_html/.htaccess.

## 4. Apply migrations (only the missing ones, from step 2)
Terminal (if available):  /usr/local/bin/ea-php82 ~/fmb-app/bin/migrate.php --status   then without --status.
Without Terminal: in phpMyAdmin run each missing file's SQL in order, then record it:

    INSERT INTO schema_migrations (version) VALUES ('0004_remaining_features.sql');

## 5. Verify
- Sign in at https://acctfolder.click/fmb.com/login with an existing account; the dashboard loads.
- Admin page loads for the admin account. /mfa/setup shows a QR code (this needs iconv).
- Cron entries unchanged. Remove the Appendix A and B cron lines after reading their files.
- Keep the backup for a few days.

## 6. Rollback
Restore the code folders from the step-1 archives. Restore the database only if a migration failed midway.
Migrations 0001–0003 are additive; 0004 changes one CHECK constraint. Do not rerun setup.

---
## Appendix A: migration file check (read-only, Cron Jobs)
Cron Jobs -> add ONE line, run once at a time you choose, then delete the line:

    /usr/local/bin/ea-php82 -r '$d=getenv("HOME")."/fmb-app/app/migrations/"; $o=[]; foreach (glob($d."*.sql") as $f) $o[]=hash_file("sha256",$f)." ".basename($f)." ".filesize($f); file_put_contents(getenv("HOME")."/migration-check.txt", implode("\n",$o)."\n");' >/dev/null 2>&1

It writes only ~/migration-check.txt. Open it in File Manager. Delete that file afterwards.

## Appendix B: iconv check (read-only, Cron Jobs)
Cron Jobs -> add ONE line, run once, then delete the line:

    /usr/local/bin/ea-php82 -r '$o=["PHP ".PHP_VERSION." ".PHP_SAPI,"iconv: ".(function_exists("iconv")?"loaded":"NOT LOADED")]; $ok=function_exists("iconv") && @iconv("utf-8","UTF-8","otpauth://totp/FMB:test?secret=ABC&issuer=FMB")!==false; $o[]="Bacon call: ".($ok?"OK":"FAILED"); $o[]="RESULT: ".($ok?"PASS":"FAIL"); file_put_contents(getenv("HOME")."/iconv-check.txt", implode("\n",$o)."\n");' >/dev/null 2>&1

It writes only ~/iconv-check.txt. Expected: `RESULT: PASS`. If `NOT LOADED` or `FAIL`, do not install until
the host enables iconv for the domain's PHP 8.2 (MultiPHP INI Editor or the host's support).
Test status: the same logic was run under a PHP 8.5 WebAssembly CLI (PASS). It has NOT been run on the host's PHP 8.2.
