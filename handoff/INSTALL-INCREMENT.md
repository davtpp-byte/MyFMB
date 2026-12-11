# FMB increment: administrator MFA opt-out and re-enable, administrator management, homepage, presentation, Telegram helper

This is the ONLY installation document for the update from the release commit `f4e0384`. Read all of it before changing the host.

- Base (what the host runs now): `f4e0384e5149174cbb3e99f467cb2ce3a914b1e1`
- Code tip these packages are built from: `407b24f4c21f7677c930290c818bbc9e383f2a2c`
- Access needed: cPanel **File Manager**, **phpMyAdmin**, and **Cron Jobs**. Nothing else. No Terminal, no SSH, no `git apply`.
- Packages are ZIPs of replacement files, on branch `arena/097dfb49-myfmb` of `davtpp-byte/MyFMB`, in the `handoff/` folder:
  `fmb-migration-0005.zip`, `fmb-increment-code.zip`, and this document (`INSTALL-INCREMENT.md`).

Scope of this update, in one line: the presentation and homepage changes, administrator management, the administrator's own MFA opt-out and its re-enable (which now ends every session and refuses while a temporary lockout is active), the Telegram registration helper (not run by this install), and one additive database column. Also in this document: the FMB-only maintenance gate (section 4) and private archive destinations (section 5).

## 1. Packages and install order

| Order | Package | Contents | SHA-256 of the ZIP |
|---|---|---|---|
| 1 | `fmb-migration-0005.zip` | One additive schema file, `0005_admin_mfa_optout.sql`: adds `users.admin_mfa_optout` (`TINYINT(1) NOT NULL DEFAULT 0`). | `89ffb9d555b9f86b1e2fda928741b06219a6f473df8772fc2342e6aa55978148` |
| 2 | `fmb-increment-code.zip` | 26 deployable files at their cPanel destinations (section 9). Plus a README, a SHA256SUMS list and a package.patch, which are reference files and are not copied to the host. | `54fc95d4300d544c1e47d2aab0d21a8985d6aee95bc84c36f04d6ca5c49c894a` |

Step 1 must complete before step 2. The new code reads `users.admin_mfa_optout`. Neither package runs a migration, a setup script, a worker, or a webhook. Neither package deletes a file.

## 2. Superseded and withdrawn packages (do not use)

| Package | Status | Why |
|---|---|---|
| `fmb-increment-code.zip` with SHA-256 `97277682303d4d297885454b238428dd2091445ed81c3072371dd6ee47d29b48` | **Superseded. Do not install.** | Built before the re-enable hardening. Its `AdminAccountMfa.php`, `AdminController.php`, `AuthController.php` and `login.php` are older than the current files. If you downloaded it, delete it from your computer. |
| `fmb-increment-code.zip` with SHA-256 `33114e8de1119ba081c862a4e546392b6b6d98e86e66bb31e579f88d3663b0c0` (tip `50066fe`) | **Superseded. Do not install.** | The earlier build of this same file name. It lacks the lockout enforcement on MFA changes (`AdminAccountMfa.php`, `AdminController.php`). Replaced by the package in section 1. Delete the old download from your computer. |
| `fmb-acctfolder-release.zip` (`f4e0384`) | Baseline only | The release the host already runs. Not an update package. Do not install it over the host for this update. |
| `fmb-admin-management.zip` | **Withdrawn** | Built from an older base (`0b4af7c`). Its files are superseded by the increment. |
| `fmb-homepage-package.zip` | **Withdrawn** | Built from an older base (`0b3cef8`). Its files are all in the increment. |
| `fmb-presentation-patch.zip` | **Withdrawn** | Its files are byte-identical to the increment's. |
| `UPDATE-PROCEDURE.md` | Superseded for updates | Kept for the baseline release history. It points here. |

## 3. Coverage: what the increment contains over f4e0384

The increment was built with `php/tools/build-patch.sh` from `git archive` of the tip. Every file's hash is checked before the ZIP is accepted.

- **Presentation:** submission banners dismiss after 5 seconds and remove only the `toast` parameter, without a reload. The sentence "Your balance updates when the deposit has been processed." is removed. `REJECTED` shows as "Declined" (`dashboard/index.php`, `DashboardController.php`, `Ledger.php`, `transactions/receipt.php`, `transfers/index.php`, `shell.js`, `app.css`).
- **Homepage:** `GET /` serves the landing page through the existing base-path setup (`HomeController.php`, `home/landing.php`, `hero-couple.jpg`, `promo-advisor.jpg`, `routes.php`, `Icons.php`). Nothing outside `fmb.com` changes.
- **Administrator management:** the Administrators section (listing, promotion, revocation, last-usable protection, step-up verification, audit) in `AdminAdministrators.php`, `AdminController.php`, `admin/queue.php`, `AdminOps.php`, `Guard.php`.
- **Customer authenticator reset** is restricted to `role = 'CUSTOMER'` (`AdminOps.php`).
- **Administrator MFA opt-out and re-enable:** `AdminAccountMfa.php` (new), `Auth.php`, `AuthController.php`, `Guard.php`, `auth/login.php`, `admin/queue.php`, and migration `0005` (its own package).
  - Turning MFA off needs the current password and a fresh code. It ends every session and sign-in challenge of that administrator and is audited as `admin.mfa_disable`.
  - Starting or abandoning re-enablement changes nothing about the opt-out.
  - Re-enabling is a single transaction. It locks the account row, re-reads the pending enrollment and its expiry, verifies the code against exactly that secret, and activates only that enrollment. On success every session and sign-in challenge of the account ends, the browser's own session is cleared, and the person is sent to sign-in with a notice. Signing in again needs the password and an authenticator code.
- **Temporary MFA lockouts on MFA changes:** while an administrator's `mfa_locked_until` is in the future, turning MFA off and starting or completing a re-enable are refused (`mfa-locked`). The check runs before the password or code is read and changes nothing: no session ends, no secret moves, and the lockout time and failed-attempt count are kept. These actions never clear the lockout or the count. The sign-in rate limits are unchanged.
- **Telegram registration helper:** `bin/telegram-register-webhook.php` (to `~/fmb-app/bin/`), `Telegram/WebhookRegistration.php`, `Telegram/BotApi.php`, `Telegram/CurlBotApi.php`. The install does not run the helper and no cron line is added for it. The webhook header check (`X-Telegram-Bot-Api-Secret-Token`) is already in the release and is not changed here.
- **Completeness of this package:** it is built by `git diff` from `f4e0384` to the tip, so every deployable file that differs from the base is in it. Nothing is missing from the presentation, homepage, administrator-management, MFA and Telegram-helper changes. The files that are not in the package are tests, CI files and documents, which are not installed on the host.
- **Not included (by design):** tests, CI files, browser checks, and documentation.

## 4. Maintenance window and the FMB maintenance gate (FMB only)

This procedure touches only FMB: its folders under `~/fmb-app` and `~/public_html/fmb.com`, its database, its Cron Jobs lines, and a private folder `~/fmb-maintenance`. Do not change any other site, the domain root, or the root `.htaccess`.

**What the gate does.** It is one file, `.htaccess`, inside `~/public_html/fmb.com/`. While the gate is on, every request to the FMB folder gets HTTP 503, a short notice, and `Retry-After: 3600`. The gate file contains no other rules. It does not apply to the domain root, the root `.htaccess`, or any sibling folder, because Apache reads a `.htaccess` only for the folder it is in and below it. The gate is reversed by copying the saved original back (step 5).

**Telegram during the window.** The webhook answers 503 and processes nothing. Telegram keeps undelivered updates and retries them for a limited time. Telegram is off in this install (`TELEGRAM_MODE` = off), and this install does not register a webhook.

**Steps**

1. Choose a window of about 30 minutes, outside business hours. Tell FMB administrators in advance that they will be signed out.
2. **Cron Jobs.** Look for a line that runs `~/fmb-app/bin/worker.php`.
   - **If there is one:** record its exact text in the operator log. To pause it, add `#` at the start of the line and save. Re-enable it at the end (section 8, step 4) by removing the `#`.
   - **If there is none:** record "no worker cron line present". Do not add one. This increment does not create a worker, and nothing in this procedure activates one.
   - Do not remove or change any other line. If you find a line you do not recognise that runs an FMB script, stop and record it; do not edit it during this window.
3. **Prepare the gate (can be done before the window).** In File Manager, in your home folder (not inside `public_html`), create the folder `~/fmb-maintenance/`. Create the file `~/fmb-maintenance/gate.htaccess` with exactly the text in 4.1. Its SHA-256 is `7135349717ee5e9255c0541c29d26d668a42986b4412d5b4842eb9b70a5c1bf0`, for your records.
4. **Gate ON** (File Manager):
   a. Open `~/public_html/fmb.com/`. In File Manager Settings, tick "Show Hidden Files (dotfiles)".
   b. Select `.htaccess`, choose **Copy**, and copy it to `~/fmb-maintenance/`. In `~/fmb-maintenance/`, rename the copy to `normal.htaccess`. Check that `~/fmb-maintenance/normal.htaccess` exists and that its size equals the size shown for `.htaccess` in `fmb.com`. Write that size in the operator log. **Do not continue until this copy is confirmed.**
   c. In `~/fmb-maintenance/`, select `gate.htaccess`, choose **Copy**, and copy it to `~/public_html/fmb.com/`. In `fmb.com`, rename the copy `gate.htaccess` to exactly `.htaccess` and confirm the overwrite. The original was already saved in step b.
   d. Check from a private browser window: `https://acctfolder.click/fmb.com/` and `https://acctfolder.click/fmb.com/login` both show the maintenance notice. `https://acctfolder.click/` (the domain root) and a sibling site must still show their normal pages. Record the results.
5. **Session and challenge invalidation:** not part of the gate. Read section 4A. Do it only if you decide to, and only while the gate is on.
6. Continue with section 5 (archives), section 6 (preflight, read only), section 7 (migration) and section 8 (code). The gate stays on until section 8, step 5.

### 4.1 Gate file (exact text)

Name it `gate.htaccess` in `~/fmb-maintenance/`. It becomes `.htaccess` in `~/public_html/fmb.com/` only during the window.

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

## 4A. Sessions and sign-in challenges (optional, explicit)

The increment does not change how an existing session is checked. The only change in `Auth.php` is one more column in an existing `SELECT`. So installing the increment does not sign anyone out by itself, and no step in this document requires it.

Do this only if you decide that everyone must sign in again, for example after a suspected exposure of a session. It signs out **every** customer and administrator, not only administrators. It is not reversible by a rollback. Do it only while the gate is on and after the backup in section 5. In phpMyAdmin, SQL tab, run these two statements, one at a time, in this order:

1. `DELETE FROM user_sessions;`
2. `DELETE FROM auth_challenges;`

Then check (read only): `SELECT COUNT(*) FROM user_sessions;` and `SELECT COUNT(*) FROM auth_challenges;` each return `0`. Record both statements and their times in the operator log. Pending sign-in challenges are lost; people sign in again with the password, and with an authenticator code if MFA is on.

## 5. Backup and private archive destinations (before anything changes)

Archives go only to a private folder outside `public_html`. Never compress or export into `~/public_html`, into `~/public_html/fmb.com/`, into the staging folder, or into `~/fmb-app/storage/`. Do this with the gate on (section 4).

**Destinations** (created in File Manager, in your home folder, before any compression):

- `~/fmb-private-archives/`: the private parent folder. It sits beside `public_html` and `fmb-app`, not inside either.
- `~/fmb-private-archives/fmb-YYYYMMDD-window/`: one folder per window. Open it before compressing. `YYYYMMDD` is the window date.

**Steps**

1. Create the two folders above. If File Manager offers **Change Permissions**, set `~/fmb-private-archives/` to `700`. The location is what matters; the permission is an extra step.
2. **Database:** phpMyAdmin, select the FMB database, **Export**, method Quick, format SQL. The file downloads to your computer. Save it as `fmb-db-YYYYMMDD.sql` in a private place on your computer. Do not upload it to the server's web folders, the repository, chat or email.
3. **Application folder:** select `fmb-app` in your home folder and choose **Compress**. Set the archive path to `~/fmb-private-archives/fmb-YYYYMMDD-window/fmb-app-YYYYMMDD.zip`. If the dialog has no path field, compress it and then **move** the archive into that folder.
4. **Web folder:** select `public_html/fmb.com` and compress it the same way, to `~/fmb-private-archives/fmb-YYYYMMDD-window/fmb-fmb.com-YYYYMMDD.zip`.
5. **Verify.** The File Manager path bar shows `.../fmb-private-archives/fmb-YYYYMMDD-window/`, and both `.zip` files are there with a size above zero. Download a copy of each to your computer and keep it private. In a browser, `https://acctfolder.click/fmb-private-archives/fmb-YYYYMMDD-window/fmb-app-YYYYMMDD.zip` must show **Not Found**. If it downloads, the archive is inside the public folder: stop, move the archive out of `public_html`, and record it.
6. Keep the archives until section 8 has passed and the window is closed. Do not delete them during the window. After that, keep them under your retention rule. Never put them in the repository, `handoff/`, chat or email.

Keep `config/.env` in the `fmb-app` archive private: it holds the encryption key.

## 6. Preflight (read only)

- **PHP:** cPanel **Select PHP Version** shows PHP 8.2 for the domain. Extensions present: `pdo`, `pdo_mysql`, `mbstring`, `openssl`, `ctype`, `json`, `hash`, `iconv`. Also `curl`: the Telegram helper needs it, the web app does not.
- **Database server:** phpMyAdmin's home page shows the server version. MariaDB 10.4 or newer, or MySQL 8.0.19 or newer.
- **Migrations applied so far** (phpMyAdmin, SQL tab, read only):
  `SELECT version FROM schema_migrations ORDER BY version;`
  It must list `0001`, `0002`, `0003` and `0004` files, and must not list `0005_admin_mfa_optout.sql`.
- **Column not yet present:** `SHOW COLUMNS FROM users LIKE 'admin_mfa_optout';` returns no rows. If it returns a row, stop and read section 7, step 4.

Write the results in the operator log. If any check differs, stop and do not continue.

## 7. Migration 0005 (phpMyAdmin only)

The migrator that ships with the app runs from a command line. This host procedure does not use it. Instead, the same change is made by hand in phpMyAdmin, and tracked the same way the migrator would track it: a row in `schema_migrations` named after the file.

1. **File Manager:** extract `fmb-migration-0005.zip`. Copy `fmb-app/app/migrations/0005_admin_mfa_optout.sql` to `~/fmb-app/app/migrations/`. Nothing executes this file automatically. The web app never runs migrations.
2. **phpMyAdmin:** select the FMB database, open the **SQL** tab, and run ONLY this statement. Its text is the `ALTER` line of the file in step 1:

   `ALTER TABLE users ADD COLUMN admin_mfa_optout TINYINT(1) NOT NULL DEFAULT 0 AFTER mfa_enabled;`

3. **Check after step 2** (phpMyAdmin, SQL tab):
   - `SHOW COLUMNS FROM users LIKE 'admin_mfa_optout';` returns one row, default `0`.
   - Only if that row is present, run this second statement, once, in the same tab:

     `INSERT INTO schema_migrations (version) VALUES ('0005_admin_mfa_optout.sql');`

4. **If something fails:**
   - The `ALTER` fails with "Duplicate column name": the column already exists. Do NOT run the `ALTER` again. Check whether the tracking row exists (`SELECT version FROM schema_migrations WHERE version LIKE '0005%';`). If it does not, run only the `INSERT` in step 3.
   - The `INSERT` fails after a successful `ALTER`: the column exists and the row does not. Do not run the `ALTER` again. Run only the `INSERT`.
   - The `ALTER` fails for any other reason: nothing changed. Record the message and stop.
   - Do not run the `ALTER` and the `INSERT` together in one go, and never repeat a statement without checking first. Database changes of this kind cannot be undone by a rollback in phpMyAdmin.
5. **Final checks** (read only):
   - `SHOW COLUMNS FROM users LIKE 'admin_mfa_optout';` returns one row with default `0`.
   - `SELECT version FROM schema_migrations WHERE version LIKE '0005%';` returns exactly one row.
   - `SELECT COUNT(*) FROM users WHERE admin_mfa_optout <> 0;` returns `0`. Existing accounts keep their behaviour. No account gains the opt-out by this step.

## 8. Code package

1. **File Manager:** extract `fmb-increment-code.zip` into a staging folder in your home directory, for example `~/fmb-increment-staging`. Do not extract it into `~/fmb-app` or `public_html`.
2. Copy each of the 26 files from the staging folder to its destination in section 9 (the path after the two spaces). Replace the existing files and add the new ones. Do not copy the README, SHA256SUMS or package.patch files. Do not delete any file. Do not touch `.env`, `storage/`, or `storage/setup/DONE`.
   - cPanel File Manager has no standard SHA-256 tool. The hashes in section 9 are for your records and for any checksum tool you have. If you compare any file and it differs, stop and use the backup.
3. Hard-refresh the browser (Ctrl+F5) so `app.css` and `shell.js` are fetched again.
4. **Worker:** only if section 4, step 2 recorded a worker line, remove the `#` from that line in Cron Jobs. If none was recorded, do nothing.
5. **Gate OFF** (File Manager, in this order, never deleting `.htaccess` first):
   a. In `~/fmb-maintenance/`, select `normal.htaccess`, choose **Copy**, and copy it to `~/public_html/fmb.com/`. In `fmb.com`, rename the copy to exactly `.htaccess` and confirm the overwrite.
   b. Check that `fmb.com/.htaccess` is the size recorded in section 4, step 4b, and that it contains the line `Options -Indexes -MultiViews` (open it in File Manager, read only). Do not edit it.
   c. Check from a private browser window that `https://acctfolder.click/fmb.com/login` shows the sign-in page, not the maintenance notice.
6. **Smoke check** (with an administrator account, in a normal browser window):
   - Sign in with the password and an authenticator code. Open **Administrators**. The usable-administrator count is shown.
   - A customer account signs in as before and reaches its dashboard.
   - Turn MFA off and on again only on a test administrator account, if one exists. Re-enabling must send you to sign-in, and the next sign-in must ask for a code.
   - Open `/` on the public address: the homepage is served.
   - Administrator MFA lockout: this is checked by the automated tests (integration `AdminMfaLockoutTest`); do not try to create a lockout on the host.
7. Record the time the window closed in the operator log. The archives in section 5 stay until then.

## 9. Manifests (SHA-256 of each file, cPanel destination)

Each line is a SHA-256 hash followed by the destination. The `~/fmb-app/` and `~/public_html/fmb.com/` prefixes are your home folder paths.

### fmb-migration-0005.zip
```
bf7a08ff2fc754d380e2ea4f8bf1f5c117432a949bdca564be4e85e999d0fabd  ~/fmb-app/app/migrations/0005_admin_mfa_optout.sql
```

### fmb-increment-code.zip
```
c155d8da31dda64c2b96a2e9b3a7c0ff1b45dc6995b342bf607e4202f15a69b8  ~/fmb-app/app/routes.php
79f44cbbf0fcf69202c5616f3ebdd1eda7ec54bef6b41da1131fc6b82a9b0e3d  ~/fmb-app/app/src/Fmb/AdminAccountMfa.php
95df1bb51be972d73e86dd9e10f943b2bfe030c13e73321cbbabcc7022a02d2d  ~/fmb-app/app/src/Fmb/AdminAdministrators.php
dfa0d98291cbd641f798267b7049c1069fb0313db632742bf9a8470ab2b2f135  ~/fmb-app/app/src/Fmb/AdminOps.php
54065f0f3570ac9602355b583a85e63d74f2e929869043a4cbbf0b32567c8577  ~/fmb-app/app/src/Fmb/Auth.php
92eeb4c565872deb3bce055337cbf24ff8adb5d4313d3751a1f97a8e25a9ff18  ~/fmb-app/app/src/Fmb/Controllers/AdminController.php
edf69b97aa31c15621657ab8ce301dacebb296483613a40942a7eef92361e5bf  ~/fmb-app/app/src/Fmb/Controllers/AuthController.php
bb6741996c336f500edaf383fbda389f22eb778b089bee2d9f5262231f643589  ~/fmb-app/app/src/Fmb/Controllers/DashboardController.php
2b24a0393db5c8f16e41f02cd887ecaf5fd5071495bfbc3a04b9f5768950d0ed  ~/fmb-app/app/src/Fmb/Controllers/HomeController.php
55b6a053f0c5f20261ed19f68bf7ea43f170bae4fb3c685b0f4d9300e709abd6  ~/fmb-app/app/src/Fmb/Guard.php
785fcb9770b8436a46bd8c603f05eabc67f4140b2fdd942792890930cd458284  ~/fmb-app/app/src/Fmb/Icons.php
d9e2140b6d26e1c3296c84730a8d714fa46c81c4f80e8d499d19ea955faccc16  ~/fmb-app/app/src/Fmb/Ledger.php
5eb4d51f034eff20c71dcbfb4561d0e81bba94346ba4025f994233060c0c2909  ~/fmb-app/app/src/Fmb/Telegram/BotApi.php
b70c2f198cb363225e6162dff42280060a5caeca30dd388b48be17c8182db364  ~/fmb-app/app/src/Fmb/Telegram/CurlBotApi.php
ef601fd0f82475bcffbb5e0cc791de803d9b4ce9d0a4e11cd9dc7c4c342464ef  ~/fmb-app/app/src/Fmb/Telegram/WebhookRegistration.php
8f5d2fcc30580280e08adedb6422f810bbd3abc5ddeed05c4dcc08fbcdda8cce  ~/fmb-app/app/views/admin/queue.php
4c172462064178b60d293e86f6f7152fcad450c91f469d868040aaf23795f854  ~/fmb-app/app/views/auth/login.php
204631a1c2df4e4b3c00de051d7da9dbcd43dba588b572ae678f0cc24af082f2  ~/fmb-app/app/views/dashboard/index.php
6277c2eb546cae158131d58171018302202637a059d2e88bebbde9492b26ff6f  ~/fmb-app/app/views/home/landing.php
30c9bbff0f1f27316287b8a8bf9c3e1d9cc7cb4b382b89837df6049d188b88f4  ~/fmb-app/app/views/transactions/receipt.php
eab310bcabedcb176baa9315d5d586de51c75dd3905da8fc97c53d066d9fdd90  ~/fmb-app/app/views/transfers/index.php
eb8b641eeeb09ffcf1f9ca15264bd43897d4d904dc8eedca7058d7d733b4ca7c  ~/fmb-app/bin/telegram-register-webhook.php
4249f74ad14b1c54b370e72a474fbf2d7023b583910db92e55d0e317ad1ddeb4  ~/public_html/fmb.com/assets/app.css
a34392ea525135469a27dac8fd11e1001e1ef4b9011ed1cbf57fa3f12e829b18  ~/public_html/fmb.com/assets/hero-couple.jpg
b0cde967b3e415cfe14cf840b870f4c81e44d8f1b0ffe6171da4616f279a02dc  ~/public_html/fmb.com/assets/promo-advisor.jpg
8b3da3467f143d9450f7b6b024f692f1598ff12826496faf45337e6c5301c968  ~/public_html/fmb.com/assets/shell.js
```

## 10. Rollback handling

Rollback is for the case where the smoke check cannot pass in the window. It is not a database restore.

**Before any rollback, list the affected administrators.** Run this in phpMyAdmin (read only):
`SELECT id, email FROM users WHERE admin_mfa_optout = 1;`
These are the administrators who have turned their authenticator protection off. Tell them what will happen (below).

**Code rollback:**
0. If the gate is still on, put the original back first: copy `~/fmb-maintenance/normal.htaccess` into `~/public_html/fmb.com/` and rename it to `.htaccess` (section 8, step 5). Check the FMB sign-in page loads.
1. Replace the 16 files that existed in `f4e0384` with their copies from the backup in section 5 (File Manager, full folder download).
2. Leave the 10 files that the increment added in place. The restored code does not load them, and the app loads classes by file name, so they are inert. Do not delete them in this rollback.
3. Do NOT restore the database. Do NOT drop `admin_mfa_optout`. The column is `0` for every customer and is ignored by the restored code. Dropping it would remove the record of which administrators opted out.
4. Re-enable the worker line if section 4 paused it (remove the `#`). Record the time in the operator log.

**What this means for sign-in after a code rollback:**
- **Customers:** nothing changes. Their sign-in is the same as before the update.
- **Administrators who had not opted out:** nothing changes. They keep the authenticator they already use.
- **Administrators who had opted out:** the restored code requires an authenticator for every session. When such an administrator signs in with the password, the restored code sends them to authenticator **setup**, and their existing sessions stop working at once. They cannot reach the administrator area until they complete setup. Their password is still required. The restored code has no password-only sign-in, so this does not weaken anything. Completing setup replaces the stored authenticator.
- **Sessions:** a code rollback does not end sessions. Section 4A is the only step that does, and it is not part of rollback unless you decide it.
- **Stale flag after setup:** once a restored-code setup finishes, the account has MFA on and still has `admin_mfa_optout = 1`. The current code ignores that flag while MFA is on, so sign-in is not weakened. Clear the stale flag only after the current code is back in place, with this statement, which changes only accounts whose MFA is on:
  `UPDATE users SET admin_mfa_optout = 0 WHERE mfa_enabled = 1 AND admin_mfa_optout = 1;`
  This is a data change. Run it only after the current code is back, and only once, after checking the list above.
- **Administrator management in the restored code:** the Administrators section does not exist. Any promotion, revocation or MFA change made in the new code stays in the database and in the audit log. The restored code cannot make those changes.

**Migration rollback:** none. The column stays. See the code rollback, step 3.

## 11. Verification evidence

**Install simulation** (scratch folder built from `f4e0384`, never the host), run on the code tip `407b24f4c21f7677c930290c818bbc9e383f2a2c` with `handoff/fmb-increment-code.zip` (SHA-256 `54fc95d4300d544c1e47d2aab0d21a8985d6aee95bc84c36f04d6ca5c49c894a`):

- Manifest entries checked: 27 (26 code files and `0005_admin_mfa_optout.sql`), failures 0.
- Existing files replaced: 16. New files added: 11.
- Installed files in the trees the packages cover that differ from the tip: 0.
- `config/.env` and `storage/setup/DONE`: unchanged.

**Code tests and checks.** The new tests are `AdminMfaLockoutTest` (4 integration tests: a future lockout refuses turning MFA off and re-enabling, with the session, lockout, counters and secrets left unchanged; an expired lockout no longer blocks and counters are still not cleared; a future lockout wins over a wrong password). They are listed in `php/tests/require-tests.sh`. The maintenance gate is checked under Apache by `php/tests/layout/maintenance-gate-check.sh` in the subfolder job, which also confirms the root and sibling folder are unaffected.

**CI results for the final code commit `aacca87b2cb773d7489f27420f7b36fce7e927e4`** (GitHub Actions, check runs read through the API). Each job name is reported by two workflows (PHP migration checks, and visual parity), so there are 12 check runs. All 12 succeeded:

- Unit tests and lint (PHP 8.3), including `php -l` on every PHP file and `require-tests.sh`: success.
- Integration, Apache and CLI (MariaDB 11.4), including the four `AdminMfaLockoutTest` tests, the browser flows and the migration rehearsals: success.
- Integration on MySQL 8.0.46 (PHP 8.2 CLI, the host's versions): success.
- Subfolder layout under Apache (PHP 8.2 CGI, MariaDB 11.4), including the maintenance gate check (gate on: 503 for FMB, root and sibling 200; gate off: FMB 200 again) and the subfolder browser flows: success.
- Full suite on PHP 8.2 (subfolder layout, built-in server, MariaDB 11.4): success.
- Original vs PHP screenshots (desktop 1440x900, mobile 390x844): success.

Earlier runs on `29b0eb8` and `43e79ce` failed in the maintenance gate step. The cause was the CI host's root-owned copy of `.htaccess` (the host was built under sudo), which the check could not overwrite. `aacca87` takes ownership of that one file in CI. No deployable file changed between `407b24f` and `aacca87`, so the ZIP built from `407b24f` is the package for `aacca87`.

Migration 0005 rehearsal (`tests/rehearsal/migration-0005.sh`) runs in CI against a disposable database only, through the migrator. The phpMyAdmin procedure in section 7 applies the same statement and the same tracking row by hand, and no CI job runs that manual path. Nothing was run on the host.
