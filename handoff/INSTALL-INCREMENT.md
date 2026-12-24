# FMB update for the current live host: migration 0006, then the code package

**This document replaces every earlier install document.** Earlier packages are withdrawn (section 2). Read the whole document before you change the host. Nothing in this update runs on the host by itself: every step is done by the operator in cPanel, phpMyAdmin or File Manager.

## 0. What the live host must already contain (the baseline)

The procedure stops at section 3 if any item differs.

| Item | Expected live state |
|---|---|
| Release | `f4e0384`, the deployed release. |
| Cumulative increment, installed before this update | The code package built from `f4e0384` to `407b24f`: 27 deployable changes (11 files added, 16 replaced). The operator log must show that this package was installed, with the SHA-256 recorded at that time. Section 3.2 checks its files by size. |
| Live Telegram files (installed by hand) | The four files of the supplied host layout: `php/app/src/Fmb/Controllers/TelegramController.php` (5742 bytes), `Telegram/Outbox.php` (10197 bytes), `Telegram/Transport.php` (1535 bytes: the `Transport` interface and the cURL sender class `HttpTransport`) and `Telegram/HttpTransport.php` (97 bytes: a loader that requires `Transport.php`). New messages carry only the dashboard link (no Approve or Reject buttons). The sender uses cURL through `CurlBotApi.php` (which the increment already carries) and no URL wrappers. The release keeps these bytes in `php/tests/fixtures/live-telegram/` with a `SHA256SUMS` file. Section 3.2 checks the sizes. |
| Migrations | `0001` to `0005` recorded in `schema_migrations`. `0005` (`users.admin_mfa_optout`) is already applied. **Do not apply `0005` again.** |
| Outgoing-funds holds | The table `account_outgoing_holds` does not exist yet. |
| Worker | Exactly one active cron line runs `~/fmb-app/bin/worker.php`. It posts due scheduled payments and sends the notification queue. |

This update adds migration `0006` (a new, empty table) and the code package. The code package replaces the 19 files listed in section 10: the increment's files that changed after `407b24f`, the four Telegram files above (they are byte-identical to the live files, so installing them changes nothing), and the files added or changed since. It deletes nothing.

## 1. Packages

| Order | Package | What it does | SHA-256 of the ZIP |
|---|---|---|---|
| 1 | `fmb-migration-0006.zip` | Adds the additive table `account_outgoing_holds`. Changes no existing row. | `b4ca8be53b45e18afcd82ed6210aa1f11546bdaaf5b69b568267514386bed80d` |
| 2 | `fmb-increment-code.zip` | Replaces 19 deployable files (section 10). Built from `407b24f` (the installed increment) to code tip `4ac1b3537d0910f388d2527f2b58259b9c7bc5dc`. | `c6cdecc8da1a609c9747d64105c571d2a39792d1ec48da3fe5d728f2b6f1754f` |

The file `handoff/SHA256SUMS.txt` lists the SHA-256 of both ZIPs and of both documents, for `sha256sum -c` where it is available.

Not part of this update: `fmb-migration-0005.zip` (already applied on the host; keep it only as a record), and `fmb-acctfolder-release.zip` (the baseline release for a fresh install, not an update).

**Verify each ZIP before you extract it.** Compare its SHA-256 with the value above. cPanel File Manager has no hash tool; if you cannot compute it, do not install the package and ask for help. Keep the value in the operator log.

## 2. Superseded and withdrawn packages (do not use)

| Package | Status |
|---|---|
| The cumulative increment `fmb-increment-code.zip` built from `407b24f` | Already installed on the host before this update. Do not install it again. This update's package replaces its files where they changed. |
| Code and migration packages built from `a2aac9f`, `f9d4c24`, `774a3c3`, `9d55582`, `c516656` (the working copies under the operator workspace) | Superseded. Do not install. |
| The code package built from `407b24f` to `390d912` (SHA-256 `c4bca768f8b0fe4ef77fe8b0f83c341c462451ee94cbfc51638881a6a3ae4cef`) | Superseded by the package above. It carried the Telegram files at their earlier versions. Do not install. |
| `handoff/UPDATE-PROCEDURE.md` (earlier procedure) | Withdrawn. This document is the only install procedure. |
| `handoff/fmb-migration-0005.zip` | Already applied on the host. Do not install again. |
| `handoff/fmb-acctfolder-release.zip` | Baseline release for a fresh install only. Not used for this update. |
| Any earlier code package not named in this document | Withdrawn. Do not install. |

## 3. Preflight (read only, before the window)

### 3.1 phpMyAdmin (SQL tab, read only)

1. `SELECT version FROM schema_migrations ORDER BY version;` must return exactly five rows: `0001_initial_schema.sql`, `0002_features.sql`, `0003_bill_payments.sql`, `0004_remaining_features.sql`, `0005_admin_mfa_optout.sql`. **Stop if there is any other row** (for example `0006…`).
2. `SHOW COLUMNS FROM users LIKE 'admin_mfa_optout';` returns one row.
3. `SHOW TABLES LIKE 'account_outgoing_holds';` returns no rows.
4. `SELECT COUNT(*) FROM users WHERE admin_mfa_optout <> 0;` returns the number of administrators who opted out. Write it in the operator log. This update does not change it.
5. Queue review (informational; the worker stays paused until section 8 and section 9 are done):
   - `SELECT COUNT(*) FROM transactions WHERE status = 'PROCESSING' AND scheduled_for <= UTC_TIMESTAMP();` gives the due scheduled payments. Write the number down.
   - `SELECT status, COUNT(*) FROM admin_notifications GROUP BY status;` gives the notification backlog. Write it down.

### 3.2 File Manager (read only): sizes of the files the package replaces

Open each path and read its size. Every size must equal the value in the table, or the file must be absent where the table says so. A different size means a different file: **stop** and record it. The sizes are the baseline described in section 0.

| Destination (`~` is your home folder) | Size before this update, in bytes |
|---|---|
| `fmb-app/app/routes.php` | 6508 |
| `fmb-app/app/src/Fmb/AccountHolds.php` | absent (new file: must not exist) |
| `fmb-app/app/src/Fmb/AdminOps.php` | 8592 |
| `fmb-app/app/src/Fmb/BillPay.php` | 4770 |
| `fmb-app/app/src/Fmb/Controllers/AdminController.php` | 40257 |
| `fmb-app/app/src/Fmb/Controllers/TelegramController.php` | 5742 |
| `fmb-app/app/src/Fmb/LinkedAccounts.php` | 11353 |
| `fmb-app/app/src/Fmb/MoneyRequests.php` | 7572 |
| `fmb-app/app/src/Fmb/Notices.php` | 5880 |
| `fmb-app/app/src/Fmb/PaymentException.php` | 680 |
| `fmb-app/app/src/Fmb/Payments.php` | 14246 |
| `fmb-app/app/src/Fmb/Telegram/HttpTransport.php` | 97 |
| `fmb-app/app/src/Fmb/Telegram/Outbox.php` | 10197 |
| `fmb-app/app/src/Fmb/Telegram/Transport.php` | 1535 |
| `fmb-app/app/src/Fmb/Transfers.php` | 8812 |
| `fmb-app/app/views/admin/queue.php` | 55842 |
| `fmb-app/app/views/layout.php` | 17779 |
| `public_html/fmb.com/assets/app.css` | 33734 |
| `public_html/fmb.com/assets/shell.js` | 17651 |

Also check: `~/fmb-app/bin/worker.php` exists, and `~/fmb-app/app/migrations/` lists `0001` to `0005` and no `0006`.

### 3.3 Cron Jobs (read only)

Exactly one line runs `~/fmb-app/bin/worker.php`, and it is active (no leading `#`). Copy its exact text into the operator log. If there are two, or none, **stop**: the procedure assumes exactly one worker.

### 3.4 Stop conditions

Stop and change nothing if any check above differs, if the operator log does not show the cumulative increment as installed, or if a file you do not recognise runs an FMB script. Record what you saw and ask for a new plan.

## 4. Maintenance window: gate on, your address allowed

The gate answers every request in the FMB folder with 503, **except** requests from one address that you enter. That address gets the normal site, so you can run the checks in section 8. Every other visitor, including Telegram's webhook calls, gets the maintenance notice. The domain root, the root `.htaccess` and the sibling sites are not touched.

1. **Pause the worker.** In Cron Jobs, add `#` at the start of the worker line from section 3.3 and save. Do not change any other line. It stays paused until section 9.
2. **Find your public address**: the address this server sees for your browser. Write it in the operator log with each dot escaped (for example `203\.0\.113\.7`).
3. **Keep the normal file.** In File Manager, open `~/public_html/fmb.com/`, tick **Show Hidden Files**, select `.htaccess`, **Copy** it to `~/fmb-maintenance/normal.htaccess`. Check that the copy exists and that its size equals the size of `.htaccess`. Write the size in the operator log. **Do not continue until it matches.**
4. **Build the gate file.** In `~/fmb-maintenance/`, copy `normal.htaccess` to `gate.htaccess`. Open `gate.htaccess` and paste the block below **at the top**, above the existing text. Replace `OPERATOR_IP_ADDRESS` with your escaped address from step 2 (both places, if the placeholder appears twice). Save. The text that follows the block must be the normal file, unchanged.
5. **Gate on.** Copy `gate.htaccess` to `~/public_html/fmb.com/`, rename the copy to exactly `.htaccess`, and confirm the overwrite.
6. **Check the gate** (private browser window, read only):
   - From your own address, `https://acctfolder.click/fmb.com/login` shows the normal sign-in page.
   - From another network (for example a phone on mobile data), the same address shows the maintenance notice.
   - `https://acctfolder.click/` and a sibling site still show their normal pages.
   - If your own address shows the maintenance notice, the address in the block is wrong: go back to step 4 and correct it. Do not continue until it works.
   Record the results.

The gate block (this is the exact text that the CI check compares with the fixture; the placeholder is replaced in your copy only):

```apache
# FMB MAINTENANCE GATE: the block below goes ABOVE the normal .htaccess text of the FMB folder (see the install document).
# Replace OPERATOR_IP_ADDRESS with your own public IP address, with each dot written as \. (for example 203\.0\.113\.7).
# While OPERATOR_IP_ADDRESS is still there, no address matches: every request in the FMB folder gets 503 (fails closed).
# Only the one address you enter gets the normal site, so you can run the checks. Everyone else gets 503.
# It does not apply to the domain root, the root .htaccess, or any sibling folder: they have their own files.
Header always set Retry-After "3600"
ErrorDocument 503 "<!doctype html><meta charset=utf-8><title>Maintenance</title><p>FMB is briefly unavailable for maintenance. Please try again later.</p>"
<IfModule mod_rewrite.c>
  RewriteEngine On
  RewriteCond %{REMOTE_ADDR} !^OPERATOR_IP_ADDRESS$
  RewriteRule ^ - [R=503,L]
</IfModule>
```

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
5. Final check (read only): `SELECT version FROM schema_migrations ORDER BY version;` returns six rows: the five from section 3.1 and `0006_account_outgoing_holds.sql`.

**If something fails.** A "Table already exists" error means the table is there: do not run the `CREATE` again. Check whether the tracking row exists (`SELECT version FROM schema_migrations WHERE version LIKE '0006%';`), and run only the `INSERT` if it does not. Any other error means nothing changed: record the message and stop. Never run the `CREATE` and the `INSERT` together, and never repeat a statement without checking first.

## 7. Code package

1. File Manager: extract `fmb-increment-code.zip` to a staging folder, for example `~/fmb-staging-code/`. Do not extract it into `fmb-app` or `public_html`.
2. Copy each of the 19 files listed in section 10 from the staging folder to its destination. The destination is the path after the two spaces, with `~` as your home folder. Replace the existing file and add the new ones. Do not copy `README.txt`, `SHA256SUMS.txt` or `package.patch`. Do not delete any file.
3. Check the four live Telegram files after copying. Their sizes are `TelegramController.php` 5742, `Outbox.php` 10197, `Transport.php` 1535 and `HttpTransport.php` 97 bytes, as in section 3.2. The package carries the same bytes, so these files do not change. If a size differs, stop and record it.
4. Check that `~/fmb-app/bin/telegram-register-webhook.php` exists. **Do not run it.** It is a manual, CLI-only helper and this update does not use it.

## 8. Validation (gate on, your address allowed, worker still paused)

Browser checks cannot run behind an unconditional 503 gate, so they run from your allowed address, as follows. No money moves during these checks.

1. **Administrator pages (read only).** From your address, sign in as the administrator with the password and an authenticator code. Open the approval queue and a customer page. The **Outgoing-funds hold** section is shown on the customer page. Record the result.
2. **Hold check on a designated test customer only.** Before the window, the owner creates or chooses one test customer with a test account, and writes its name in the operator log. Never use a real customer for this check.
   - Place a single-account hold on the test customer's account, with the reason `Maintenance check`. Confirm the password and the code. The page shows `Hold placed` and the account labelled as held.
   - Sign in as the test customer from your address (or from a private window). The dashboard shows `Outgoing payments are on hold on …` with the reason, and `Deposits and credits are still accepted`.
   - Release the hold as the administrator, with the remark `Maintenance check complete`. The page shows `Hold released`, and the customer's banner disappears.
   - Check (read only): `SELECT COUNT(*) FROM account_outgoing_holds WHERE released_at IS NULL;` returns `0`. The released row stays in the table as history; that is expected.
3. **Queue review.** Repeat the queries in section 3.1, step 5, and the administrator queue. Confirm that the due payments and the notification backlog are what you expect. Write both in the operator log.
4. **Decision.** If steps 1 to 3 pass, go to section 9. If any step fails, do not open the gate: go to section 11 and keep the gate and the worker paused.

Bulk activity deletion is not run on the live host. It is covered by the CI browser checks (desktop and phone) and by the integration tests, which the evidence file lists.

## 9. Resume the worker, then open the gate (only after section 8 passes)

1. Cron Jobs: remove the `#` from the worker line. Do not change any other line. The worker now runs the new code, which enforces the holds.
2. Gate off: in File Manager, copy `~/fmb-maintenance/normal.htaccess` to `~/public_html/fmb.com/`, rename it to exactly `.htaccess`, and confirm the overwrite. Check that its size equals the size recorded in section 4, step 3.
3. Check `https://acctfolder.click/fmb.com/login` from a private window: the sign-in page shows for everyone.
4. Hard-refresh the browser (Ctrl+F5) so `app.css` and `shell.js` are fetched again.
5. Record the time the window closed. Keep the archives from section 5.

## 10. Manifest (SHA-256 of each file in fmb-increment-code.zip, with its cPanel destination)

Each line is a SHA-256 followed by the destination. `~` is your home folder.

```
02beb306be97c341e351d53bef74c7f335461cb2c5c443f729877ff22fcd8bb4  ~/fmb-app/app/routes.php
94bd5e829ff62a453b269ff2907e62e7e0cac5df2bcb77338711ff33205ca658  ~/fmb-app/app/src/Fmb/AccountHolds.php
95c2fc3e496f81c940990f60303db0b05f43997e5beda989901f4dee05e94257  ~/fmb-app/app/src/Fmb/AdminOps.php
9d064cc343608a0ac6fd1b208edd3b82e8f3c3d702e21aecd1eb3fd3c7b0e9b2  ~/fmb-app/app/src/Fmb/BillPay.php
9743797b28093b701009edbbd59f47b41bdd7853cd4f554a9189a7732f2e8eed  ~/fmb-app/app/src/Fmb/Controllers/AdminController.php
5f23e23ba785c9ac6593e713588beab6db36dd07a109121e057c7df4193f8abe  ~/fmb-app/app/src/Fmb/Controllers/TelegramController.php
f4e4ce2ee8243db08660752b6fcc657bb107c0d4ca4c37b32fde543587be5d0c  ~/fmb-app/app/src/Fmb/LinkedAccounts.php
be61729a52dedb27daba06fe0e0cbc4a2d3dd80da95dc7bf55e82354f1d27926  ~/fmb-app/app/src/Fmb/MoneyRequests.php
289ce2c7d332f6b94eb3f4245708ec4499b8bc0a13bb80d22d889e4e871ff503  ~/fmb-app/app/src/Fmb/Notices.php
143679a5a18e366ca786500dd0ad04bfa17a4e61d3d22be0c5b4fb5160e3c01f  ~/fmb-app/app/src/Fmb/PaymentException.php
989818a84fca339f34433680a3f0aa466387a988334cad50731259812f816f8c  ~/fmb-app/app/src/Fmb/Payments.php
862fa84496798abf31d80683a51f76b8dc1c2d7045989397ec186798d76893b9  ~/fmb-app/app/src/Fmb/Telegram/HttpTransport.php
00050ed2f8afb0110eb0387dd02a9dd1da1487d6d7ad3a50327e8d6754b2b968  ~/fmb-app/app/src/Fmb/Telegram/Outbox.php
eb7f5ef33f0f264d1b023a8ca8660fcdde6b21429c5d01053fb6e8a87d1c81f4  ~/fmb-app/app/src/Fmb/Telegram/Transport.php
53edf091463bcfb6579cb188116b2ed918a80dcc21d9e672e3ef19bf3c73a96d  ~/fmb-app/app/src/Fmb/Transfers.php
95886915667c4a28ce2dbc0162be29d80931d26408ed4a79aa16ac58a956b6ac  ~/fmb-app/app/views/admin/queue.php
3c8c40b9b02eb5075307da6e37228ce894c584641ec66214f4e97d2026f7a784  ~/fmb-app/app/views/layout.php
65a107a438f2b8aa330ace9bebd4011c1a4d814fbbb1822d46b06959b1850537  ~/public_html/fmb.com/assets/app.css
29d051541c0bf73eb805777919b08e7230604dd8d3a95765588ba1c6f6b05569  ~/public_html/fmb.com/assets/shell.js
```

Migration `0006` (`fmb-migration-0006.zip`):

```
071122e6f26c02099e96cf183481e2757a022e480958eb90a75683960efda6b4  fmb-app/app/migrations/0006_account_outgoing_holds.sql
```

## 11. Rollback (the gate stays on and the worker stays paused throughout)

Rollback never opens the gate. Two counts decide what can be done. Use the first one for rollback, not the second:

- **Active holds**: `SELECT COUNT(*) FROM account_outgoing_holds WHERE released_at IS NULL;` (holds in force now).
- **History rows**: `SELECT COUNT(*) FROM account_outgoing_holds;` (all holds ever placed, including released ones). An empty history (`0`) and no active holds are not the same thing: a table can hold released history and still have no active holds.

1. Keep the gate on and the worker paused.
2. Read the **active holds** count.
3. **If the active count is above 0: do not restore the previous code.** The previous code has no hold check, so it cannot keep an active hold in force. Do not release holds just to make rollback possible. Keep the gate on and the worker paused, keep the new code in place, and recover: review each active hold in the administrator console from your allowed address and decide with the owner. Record the count, the decision and the time in the operator log. Start this section again only when the active count is 0.
4. **If the active count is 0:** restore the previous files from `fmb-app-before.zip` and `fmb-fmb.com-before.zip` (section 5). Copy back the 19 destinations in section 10, including the four Telegram files, from the archives. Added files may stay: the previous code does not load them. Do not delete any file during the window.
5. Read the **active holds** count again. It must still be 0. If it is not, stop and go back to step 3.
6. Leave `account_outgoing_holds` in place (it is additive and empty or history-only). Do not drop it during the window.
7. Check the sign-in page and the customer dashboard as in section 4, step 6, from your address. Then section 9, steps 1 and 2 (worker, gate) apply.
8. Record the rollback reason, the counts and the times in the operator log.

## 12. Verification evidence

CI on the code tip `4ac1b3537d0910f388d2527f2b58259b9c7bc5dc`, all jobs success:

- Workflow "PHP migration checks", run `51467034198` (push) and `51467041167` (pull request):
  - Unit tests and lint (PHP 8.3): success.
  - Full suite on PHP 8.2 (subfolder layout, built-in server, MariaDB 11.4): success. This includes the unit tests, the integration tests, the clean-install rehearsal, the migration 0006 rehearsal on a five-migration copy, and the browser flows (desktop and phone steps).
  - Integration on MySQL 8.0.46 (PHP 8.2 CLI, the host's versions): success, including the migration 0006 rehearsal and the two-process race tests.
  - Integration, Apache and CLI (MariaDB 11.4): success. This includes the integration tests, the install simulation of the current live baseline (scratch folder, disposable databases, installed copy tested), and the browser flows against Apache.
  - Subfolder layout under Apache (PHP 8.2 CGI, MariaDB 11.4): success. This includes the maintenance-gate check, which reads the gate block of section 4 from this document.
- Workflow "Visual parity (original vs PHP)", runs `51467034209` (push) and `51467041170` (pull request): success (desktop 1440x900 and mobile 390x844).

The earlier subfolder-job failure on `390d912` (the gate text was missing from this document) is fixed: the gate block here matches the fixture.

New race tests in this release, separate processes against one database (each test is registered in `php/tests/require-tests.sh`):

- `PostingRaceTest` (4 tests, both orders): hold placement vs. payment approval; linked-pair bulk deletion vs. partner-account posting. Each checks the exact balances and that each outcome is atomic.
- `AccountHoldsConcurrencyTest` (2 tests): release waits for the account lock and refuses an overdue debit committed meanwhile; placement waits for the administrator row and sees a lockout committed meanwhile.

The install simulation (CI only, against disposable databases and a scratch copy) builds the live baseline from commits as in section 0: `407b24f`, the four supplied Telegram files from `php/tests/fixtures/live-telegram` (checked against their `SHA256SUMS` first), and migration `0005`. It runs the preflight of section 3.1 on that state, applies `0006` as section 6 describes, installs the code package file by file with a SHA-256 check of each file, checks the set of changed files against the manifest, lints the installed PHP, checks that the migrator reports no pending migrations, and runs the unit and integration suites on the installed copy. The maintenance gate of section 4 is checked separately by the Apache job (gate with the placeholder: fail-closed; gate with an allowed address: the FMB folder works and the domain root and sibling are unchanged; gate with another address: refused).

The requirement-to-test evidence (every test name is registered in `php/tests/require-tests.sh`, and CI fails if one of them does not exist, does not report `ok`, or is not run) is in `handoff/REQUIREMENT-TEST-EVIDENCE.md`.
