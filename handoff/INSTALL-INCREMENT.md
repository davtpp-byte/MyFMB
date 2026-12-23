# FMB update for the current live host: migration 0006 and the increment code

**This document replaces every earlier install document.** Earlier packages and their instructions are withdrawn (section 2). Read the whole document before you change the host.

## 0. What this update assumes about the live host

The host is in this state. Section 3 checks each item before any change, and the procedure stops if any item differs.

| Item | Expected live state |
|---|---|
| Application code | The release `f4e0384`, with the two notifications-only Telegram files (`TelegramController.php` 5742 bytes, `Outbox.php` 10197 bytes). Nothing else changed by hand. |
| Database migrations | `0001` to `0005` are recorded in `schema_migrations`. `0005` (`users.admin_mfa_optout`) is already applied. Do **not** apply `0005` again. |
| Telegram | Notifications-only, working. Messages carry no Approve or Reject buttons. Do not change `TELEGRAM_MODE`, the webhook, or the bot token. |
| Worker | Exactly one active cron line runs `~/fmb-app/bin/worker.php`. It posts due scheduled payments and sends the notification queue. |
| Holds | None. The table `account_outgoing_holds` does not exist yet. |

This update installs three things, in this order: migration `0006` (a new, empty table), the code package (39 files), and nothing else. It does not run a migration script, a setup script, a webhook registration, or a worker change. It does not delete any file.

## 1. Packages

| Order | Package | What it does | SHA-256 of the ZIP |
|---|---|---|---|
| 1 | `fmb-migration-0006.zip` | Adds the additive table `account_outgoing_holds`. Changes no existing row. | `8151687a714e6a6d4a8c8f6e763fb834097bbace255e99cf6cc5ac576e8c6b7e` |
| 2 | `fmb-increment-code.zip` | Replaces 39 deployable files (section 10). Built from `f4e0384` to code tip `c5166568306e5467d25bfadb5807dce3cbeb6105`. | `999e7acaa310ba9df5e29e695a45aeb94d988ed7f5ab1225e9fc2c499b35374c` |

Not part of this update: `fmb-migration-0005.zip` (already applied on the host; kept only as a record, do not install), and `fmb-acctfolder-release.zip` (the baseline release, not an update).

The code ZIP replaces every file that differs between `f4e0384` and the tip. Files outside that list are identical in `f4e0384` and in the live host, so the result is the tip on any host that has `f4e0384` plus the notifications-only pair. If preflight shows any other difference, stop.

**Verify each ZIP before you extract it.** Its SHA-256 must equal the value above. cPanel File Manager has no hash tool; compare sizes and keep the value in the operator log. Then open `SHA256SUMS.txt` inside the ZIP and check the file sizes you can see.

## 2. Superseded and withdrawn packages (do not use)

| Package | Status |
|---|---|
| `fmb-increment-code.zip` built from `407b24f` (SHA-256 `54fc95d4…c894a`) | Superseded. Do not install. Its files are replaced by this package. |
| `fmb-increment-code.zip` built from `50066fe` (SHA-256 `33114e8d…b0c0`) | Superseded. Do not install. |
| `fmb-increment-code.zip` built from `f4e0384` before the Task C changes (SHA-256 `97277682…9b48`) | Superseded. Do not install. |
| Task D packages built from `a2aac9f`, `f9d4c24`, `774a3c3` and `9d55582` (code and migration ZIPs) | Superseded by this package. Do not install. |
| `fmb-admin-management.zip`, `fmb-homepage-package.zip`, `fmb-presentation-patch.zip` | Withdrawn. Do not install. |
| `fmb-migration-0005.zip` (SHA-256 `89ffb9d5…78148`) | Already applied on the host. Do not install again. |

## 3. Preflight (read only, before the window)

### 3.1 phpMyAdmin (SQL tab, read only)

1. `SELECT version FROM schema_migrations ORDER BY version;` must return exactly these five rows: `0001_initial_schema.sql`, `0002_features.sql`, `0003_bill_payments.sql`, `0004_remaining_features.sql`, `0005_admin_mfa_optout.sql`. **Stop if there is any other row** (for example `0006…`).
2. `SHOW COLUMNS FROM users LIKE 'admin_mfa_optout';` returns one row.
3. `SHOW TABLES LIKE 'account_outgoing_holds';` returns no rows.
4. `SELECT COUNT(*) FROM users WHERE admin_mfa_optout <> 0;` returns the number of administrators who opted out. Write it in the operator log. This update does not change it.
5. Queue review (informational, required before the worker resumes):
   - `SELECT COUNT(*) FROM transactions WHERE status = 'PROCESSING' AND scheduled_for <= UTC_TIMESTAMP();` — due scheduled payments. Write the number down.
   - `SELECT status, COUNT(*) FROM admin_notifications GROUP BY status;` — notification backlog. Write it down.
   - The worker will post the due payments and send the backlog when it resumes. Review both in the administrator console before resuming (section 9).

### 3.2 File Manager (read only)

1. `~/fmb-app/app/src/Fmb/Controllers/TelegramController.php` shows size **5742 bytes**. `~/fmb-app/app/src/Fmb/Telegram/Outbox.php` shows size **10197 bytes**. Other sizes mean a different file: stop.
2. `~/fmb-app/bin/worker.php` exists.
3. `~/fmb-app/app/migrations/` lists `0001` to `0005` and no `0006`.

### 3.3 Cron Jobs (read only)

Exactly one line runs `~/fmb-app/bin/worker.php`, and it is active (no leading `#`). Copy its exact text into the operator log. If there are two, or none, **stop**: the procedure assumes exactly one worker.

### 3.4 Stop conditions

Stop and do not change anything if any check above differs, or if a file you do not recognise runs an FMB script. Record what you saw and ask for a new plan.

## 4. Maintenance window

Choose about 45 minutes outside business hours. Tell administrators they will be signed out.

1. **Pause the worker.** In Cron Jobs, add `#` at the start of the worker line from section 3.3 and save. Do not change any other line. The worker is paused for the whole window, and it stays paused until section 9.
2. **Create the gate file.** In File Manager, in `~/fmb-maintenance/` (create the folder if needed), create `gate.htaccess` with exactly this text. Its SHA-256 is `7135349717ee5e92…` (text below):

```apache
# FMB MAINTENANCE GATE (copy into ~/public_html/fmb.com/ as the file named .htaccess ONLY during the window).
# It answers every request in the FMB folder with 503 and touches nothing else.
# It does not apply to the domain root, the root .htaccess, or any sibling folder: they have their own files.
Header always set Retry-After "3600"
ErrorDocument 503 "<!doctype html><meta charset=utf-8><title>Maintenance</title><p>FMB is briefly unavailable for maintenance. Please try again later.</p>"
<IfModule mod_rewrite.c>
  RewriteEngine On
  RewriteRule ^ - [R=503,L]
</IfModule>
```

3. **Gate on.** Open `~/public_html/fmb.com/`, tick **Show Hidden Files**. Select `.htaccess`, choose **Copy**, and copy it to `~/fmb-maintenance/normal.htaccess`. Check that the copy exists and that its size equals the size shown for `.htaccess`. Write that size in the operator log. **Do not continue until it matches.**
4. In `~/fmb-maintenance/`, select `gate.htaccess`, **Copy**, and copy it to `~/public_html/fmb.com/`. Rename the copy to exactly `.htaccess` and confirm the overwrite.
5. From a private browser window, check that `https://acctfolder.click/fmb.com/` and `https://acctfolder.click/fmb.com/login` show the maintenance notice, and that `https://acctfolder.click/` and a sibling site still show their normal pages. Record the results.

## 5. Backups (keep them until the window is closed and the checks pass)

1. In File Manager, select `fmb-app` and choose **Compress** to `~/fmb-private-archives/fmb-YYYYMMDD/fmb-app-before.zip`.
2. Select `public_html/fmb.com` and compress it to `~/fmb-private-archives/fmb-YYYYMMDD/fmb-fmb.com-before.zip`.
3. In phpMyAdmin, select the FMB database, **Export**, method **Quick**, and save the SQL file in the same folder.
4. Check that each archive is above zero bytes. Download a copy of each to a private location.

These archives are the rollback (section 11). Do not delete them until the window is closed.

## 6. Migration 0006 (phpMyAdmin only)

1. File Manager: extract `fmb-migration-0006.zip` to a staging folder, for example `~/fmb-staging-0006/`. Copy `fmb-app/app/migrations/0006_account_outgoing_holds.sql` to `~/fmb-app/app/migrations/`. Nothing runs this file automatically.
2. phpMyAdmin, FMB database, SQL tab. Run **only** this statement (the file's `CREATE TABLE`, without its comment lines):

```sql
CREATE TABLE account_outgoing_holds (
  id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  account_id      BIGINT UNSIGNED NOT NULL,
  reason          VARCHAR(1000)   NOT NULL,            -- customer-visible reason, 1-1000 characters
  placed_by       BIGINT UNSIGNED NOT NULL,            -- administrator who placed the hold
  placed_at       DATETIME(6)     NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  released_by     BIGINT UNSIGNED NULL,
  released_at     DATETIME(6)     NULL,
  release_remark  VARCHAR(1000)   NULL,                -- required when released
  PRIMARY KEY (id),
  KEY account_holds_active_idx (account_id, released_at),
  CONSTRAINT account_holds_account_fk FOREIGN KEY (account_id) REFERENCES accounts (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

3. Check after step 2 (read only): `SHOW TABLES LIKE 'account_outgoing_holds';` returns one row, and `SELECT COUNT(*) FROM account_outgoing_holds;` returns `0`.
4. Only if step 3 shows the table, run once, in the same tab: `INSERT INTO schema_migrations (version) VALUES ('0006_account_outgoing_holds.sql');`
5. Final check (read only): `SELECT version FROM schema_migrations ORDER BY version;` returns six rows, the five from section 3.1 and `0006_account_outgoing_holds.sql`.

**If something fails.** A "Table already exists" error means the table is there: do not run the `CREATE` again. Check whether the tracking row exists (`SELECT version FROM schema_migrations WHERE version LIKE '0006%';`), and run only the `INSERT` if it does not. Any other error means nothing changed: record the message and stop. Never run the `CREATE` and the `INSERT` together, and never repeat a statement without checking first.

## 7. Code package

1. File Manager: extract `fmb-increment-code.zip` to a staging folder, for example `~/fmb-staging-code/`. Do not extract it into `fmb-app` or `public_html`.
2. Copy each of the 39 files listed in section 10 from the staging folder to its destination. The destination is the path after the two spaces, with `~/` as your home folder. Replace the existing file and add the new ones. Do not copy `README.txt`, `SHA256SUMS.txt`, or `package.patch`. Do not delete any file.
3. Check the sizes of the two Telegram files: they are still 5742 and 10197 bytes (the same bytes as before; the package does not change them).
4. Check that `~/fmb-app/bin/telegram-register-webhook.php` exists. **Do not run it.** It is a manual, CLI-only helper and this update does not use it.

## 8. Checks before the gate opens

With the gate still on, and the worker still paused:

1. Sign in as an administrator with the password and an authenticator code. Open **Administrators** and the approval queue. Both load.
2. Open a customer's page in the administrator console. The **Outgoing-funds hold** section is shown. Do not place or release a hold on a real customer to test it.
3. Sign in as a customer account and open the dashboard. It loads, and no hold notice is shown (the table is empty).
4. Read-only queries: `SELECT COUNT(*) FROM account_outgoing_holds WHERE released_at IS NULL;` returns `0`. `SELECT balance FROM accounts WHERE id = <one of your test accounts>;` is unchanged from before the window.
5. Record every result in the operator log. Any failure: go to section 11.

## 9. Resume the worker, then open the gate

1. Review the queue from section 3.1, step 5, in the administrator console. Confirm that the due payments and the notification backlog are what you expect. If not, stop and record it; keep the worker paused.
2. Cron Jobs: remove the `#` from the worker line. Do not change any other line.
3. Gate off: in File Manager, `~/fmb-maintenance/normal.htaccess` **Copy** to `~/public_html/fmb.com/`, rename it to exactly `.htaccess`, and confirm the overwrite. Check that `https://acctfolder.click/fmb.com/login` shows the sign-in page, and that its size equals the size you recorded in section 4, step 3.
4. Hard-refresh the browser (Ctrl+F5) so `app.css` and `shell.js` are fetched again.
5. Record the time the window closed. Keep the archives from section 5.

## 10. Manifest (SHA-256 of each file in fmb-increment-code.zip, with its cPanel destination)

Each line is a SHA-256 followed by the destination. `~/` is your home folder.

```
02beb306be97c341e351d53bef74c7f335461cb2c5c443f729877ff22fcd8bb4  ~/fmb-app/app/routes.php
94bd5e829ff62a453b269ff2907e62e7e0cac5df2bcb77338711ff33205ca658  ~/fmb-app/app/src/Fmb/AccountHolds.php
79f44cbbf0fcf69202c5616f3ebdd1eda7ec54bef6b41da1131fc6b82a9b0e3d  ~/fmb-app/app/src/Fmb/AdminAccountMfa.php
95df1bb51be972d73e86dd9e10f943b2bfe030c13e73321cbbabcc7022a02d2d  ~/fmb-app/app/src/Fmb/AdminAdministrators.php
95c2fc3e496f81c940990f60303db0b05f43997e5beda989901f4dee05e94257  ~/fmb-app/app/src/Fmb/AdminOps.php
54065f0f3570ac9602355b583a85e63d74f2e929869043a4cbbf0b32567c8577  ~/fmb-app/app/src/Fmb/Auth.php
9d064cc343608a0ac6fd1b208edd3b82e8f3c3d702e21aecd1eb3fd3c7b0e9b2  ~/fmb-app/app/src/Fmb/BillPay.php
1cad0e870a45b43ec58b187a6d9f62786b82f5a04353f8c9c699092d8858d000  ~/fmb-app/app/src/Fmb/Controllers/AdminController.php
edf69b97aa31c15621657ab8ce301dacebb296483613a40942a7eef92361e5bf  ~/fmb-app/app/src/Fmb/Controllers/AuthController.php
bb6741996c336f500edaf383fbda389f22eb778b089bee2d9f5262231f643589  ~/fmb-app/app/src/Fmb/Controllers/DashboardController.php
2b24a0393db5c8f16e41f02cd887ecaf5fd5071495bfbc3a04b9f5768950d0ed  ~/fmb-app/app/src/Fmb/Controllers/HomeController.php
5f23e23ba785c9ac6593e713588beab6db36dd07a109121e057c7df4193f8abe  ~/fmb-app/app/src/Fmb/Controllers/TelegramController.php
55b6a053f0c5f20261ed19f68bf7ea43f170bae4fb3c685b0f4d9300e709abd6  ~/fmb-app/app/src/Fmb/Guard.php
785fcb9770b8436a46bd8c603f05eabc67f4140b2fdd942792890930cd458284  ~/fmb-app/app/src/Fmb/Icons.php
d9e2140b6d26e1c3296c84730a8d714fa46c81c4f80e8d499d19ea955faccc16  ~/fmb-app/app/src/Fmb/Ledger.php
f4e4ce2ee8243db08660752b6fcc657bb107c0d4ca4c37b32fde543587be5d0c  ~/fmb-app/app/src/Fmb/LinkedAccounts.php
be61729a52dedb27daba06fe0e0cbc4a2d3dd80da95dc7bf55e82354f1d27926  ~/fmb-app/app/src/Fmb/MoneyRequests.php
289ce2c7d332f6b94eb3f4245708ec4499b8bc0a13bb80d22d889e4e871ff503  ~/fmb-app/app/src/Fmb/Notices.php
143679a5a18e366ca786500dd0ad04bfa17a4e61d3d22be0c5b4fb5160e3c01f  ~/fmb-app/app/src/Fmb/PaymentException.php
989818a84fca339f34433680a3f0aa466387a988334cad50731259812f816f8c  ~/fmb-app/app/src/Fmb/Payments.php
5eb4d51f034eff20c71dcbfb4561d0e81bba94346ba4025f994233060c0c2909  ~/fmb-app/app/src/Fmb/Telegram/BotApi.php
b70c2f198cb363225e6162dff42280060a5caeca30dd388b48be17c8182db364  ~/fmb-app/app/src/Fmb/Telegram/CurlBotApi.php
e453910608d2bc7404fa690617f96fadcf69ce0b26adb1efe1a3276d8aca415e  ~/fmb-app/app/src/Fmb/Telegram/HttpTransport.php
00050ed2f8afb0110eb0387dd02a9dd1da1487d6d7ad3a50327e8d6754b2b968  ~/fmb-app/app/src/Fmb/Telegram/Outbox.php
072678f34ceddbf1dc7941dd27a2f896bb313a0838c544c43206192eecdd7643  ~/fmb-app/app/src/Fmb/Telegram/Transport.php
ef601fd0f82475bcffbb5e0cc791de803d9b4ce9d0a4e11cd9dc7c4c342464ef  ~/fmb-app/app/src/Fmb/Telegram/WebhookRegistration.php
53edf091463bcfb6579cb188116b2ed918a80dcc21d9e672e3ef19bf3c73a96d  ~/fmb-app/app/src/Fmb/Transfers.php
95886915667c4a28ce2dbc0162be29d80931d26408ed4a79aa16ac58a956b6ac  ~/fmb-app/app/views/admin/queue.php
4c172462064178b60d293e86f6f7152fcad450c91f469d868040aaf23795f854  ~/fmb-app/app/views/auth/login.php
204631a1c2df4e4b3c00de051d7da9dbcd43dba588b572ae678f0cc24af082f2  ~/fmb-app/app/views/dashboard/index.php
6277c2eb546cae158131d58171018302202637a059d2e88bebbde9492b26ff6f  ~/fmb-app/app/views/home/landing.php
3c8c40b9b02eb5075307da6e37228ce894c584641ec66214f4e97d2026f7a784  ~/fmb-app/app/views/layout.php
30c9bbff0f1f27316287b8a8bf9c3e1d9cc7cb4b382b89837df6049d188b88f4  ~/fmb-app/app/views/transactions/receipt.php
eab310bcabedcb176baa9315d5d586de51c75dd3905da8fc97c53d066d9fdd90  ~/fmb-app/app/views/transfers/index.php
eb8b641eeeb09ffcf1f9ca15264bd43897d4d904dc8eedca7058d7d733b4ca7c  ~/fmb-app/bin/telegram-register-webhook.php
65a107a438f2b8aa330ace9bebd4011c1a4d814fbbb1822d46b06959b1850537  ~/public_html/fmb.com/assets/app.css
a34392ea525135469a27dac8fd11e1001e1ef4b9011ed1cbf57fa3f12e829b18  ~/public_html/fmb.com/assets/hero-couple.jpg
b0cde967b3e415cfe14cf840b870f4c81e44d8f1b0ffe6171da4616f279a02dc  ~/public_html/fmb.com/assets/promo-advisor.jpg
29d051541c0bf73eb805777919b08e7230604dd8d3a95765588ba1c6f6b05569  ~/public_html/fmb.com/assets/shell.js
```

Migration `0006` (`fmb-migration-0006.zip`):

```
071122e6f26c02099e96cf183481e2757a022e480958eb90a75683960efda6b4  fmb-app/app/migrations/0006_account_outgoing_holds.sql  ~/fmb-app/app/migrations/0006_account_outgoing_holds.sql
```

## 11. Rollback (the gate stays on throughout)

Rollback never runs with the gate off. The new code uses the holds table; the previous code does not. So the rule is: **the previous code must never run while an active hold exists.**

1. Keep the gate on. Keep the worker paused.
2. phpMyAdmin, read only: `SELECT COUNT(*) FROM account_outgoing_holds WHERE released_at IS NULL;`
   - **If the count is above zero:** do not restore the previous code. Release each active hold in the administrator console, with a remark, while the new code is still in place. Check that the count is `0`, then go to step 3.
3. Restore the previous versions of the replaced files from `fmb-app-before.zip` and `fmb-fmb.com-before.zip` (section 5): copy back exactly the 39 destinations in section 10, and the two Telegram files from the archive. Added files (for example `AccountHolds.php`, `telegram-register-webhook.php`) may stay: the previous code does not load them. Do not delete them during the window.
4. Leave `account_outgoing_holds` in place. It is additive and empty. Do not drop it during the window, and do not place a hold while the previous code is live.
5. Check the sign-in page, the customer dashboard and the administrator queue as in section 8. The previous code's behaviour is as before this update.
6. Resume the worker (section 9, step 2), then open the gate (section 9, step 3).
7. Record the rollback reason and times in the operator log. A later attempt at this update starts again at section 3.

## 12. Verification evidence

Install simulation of the current live baseline: CI run 51430717857 on commit c5166568306e5467d25bfadb5807dce3cbeb6105, job "Integration, Apache and CLI (MariaDB 11.4)", step "Install simulation of the current live baseline (scratch folder, disposable databases, installed copy tested)": the job concluded success, which requires that step to exit 0. The same job runs the migration 0005 and 0006 rehearsals, the HTTP smoke tests, the worker checks and the browser flows; those steps are listed in REQUIREMENT-TEST-EVIDENCE.md.

The requirement-to-test evidence is in `handoff/REQUIREMENT-TEST-EVIDENCE.md`. Every test name listed there is registered in `php/tests/require-tests.sh`, and CI fails if any registered test does not exist.
