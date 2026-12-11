# FMB increment: administrator MFA opt-out, administrator management, homepage, presentation, Telegram helper

This is the ONLY installation document for the update from the release commit `f4e0384`. Read it before touching the host.

- Base (what the host runs now): `f4e0384e5149174cbb3e99f467cb2ce3a914b1e1`
- Code tip these packages are built from: `86733315a7557a08f0d91bf6621909c5fdc1b973`
- Install with cPanel File Manager only. Packages are ZIPs of replacement files. No Terminal, no `git apply`.
- The packages are attached to this release as downloadable files: `handoff/fmb-migration-0005.zip`, `handoff/fmb-increment-code.zip`, and this document.

## 1. Packages and install order

| Order | Package | Contents | SHA-256 of the ZIP |
|---|---|---|---|
| 1 | `handoff/fmb-migration-0005.zip` | One additive schema file, `0005_admin_mfa_optout.sql`: new column `users.admin_mfa_optout` (`TINYINT(1) NOT NULL DEFAULT 0`). | `89ffb9d555b9f86b1e2fda928741b06219a6f473df8772fc2342e6aa55978148` |
| 2 | `handoff/fmb-increment-code.zip` | 25 deployable files at their cPanel destinations (app code, views, homepage, presentation, Telegram registration helper). | `97277682303d4d297885454b238428dd2091445ed81c3072371dd6ee47d29b48` |

Step 1 must complete before step 2. The new code reads `users.admin_mfa_optout`. Neither package runs a migration, a setup script, a worker or a webhook. Neither package deletes a file.

## 2. Superseded and withdrawn packages (do not use)

| Package | Status | Why |
|---|---|---|
| `fmb-increment-code.zip` (this document) | **Current** | Contains every change over `f4e0384` (see section 3). |
| `fmb-migration-0005.zip` (this document) | **Current** | The only schema change. |
| `fmb-acctfolder-release.zip` (f4e0384) | Baseline only | The release the host already runs. Not an update package. Do not install it over the host for this update. |
| `fmb-admin-management.zip` | **Withdrawn** (removed from `handoff/`) | Built from an older base (`0b4af7c`). Its 4 files are all superseded by newer versions in the increment. |
| `fmb-homepage-package.zip` | **Withdrawn** (removed from `handoff/`) | Built from an older base (`0b3cef8`). Its 7 deployable files are all in the increment (6 identical, `routes.php` superseded). |
| `fmb-presentation-patch.zip` | **Withdrawn** (local copy only, not in the repository) | Its 6 deployable files are byte-identical to the tip and are in the increment. |
| `handoff/UPDATE-PROCEDURE.md` | Superseded for updates | Kept for the baseline release history. It carries a banner pointing here. |

## 3. Coverage: what the increment contains over f4e0384

Confirmed by comparing every deployable file in the increment with the tip commit. The ZIP is built from `git archive` of the tip and every hash is checked by `php/tools/build-patch.sh` before it is accepted.

- **Presentation:** submission banners (dismiss after 5 seconds, remove only the `toast` parameter without a reload), removal of "Your balance updates when the deposit has been processed.", and "Declined" for `REJECTED` (`dashboard/index.php`, `DashboardController.php`, `Ledger.php`, `transactions/receipt.php`, `transfers/index.php`, `shell.js`, `app.css`).
- **Homepage:** `GET /` serves the landing page through the existing base-path setup (`HomeController.php`, `home/landing.php`, `hero-couple.jpg`, `promo-advisor.jpg`, `routes.php`, `Icons.php`).
- **Administrator management:** Administrators section (listing, promotion, revocation, last-usable protection, step-up, audit), `AdminAdministrators.php`, `AdminController.php`, `admin/queue.php`, `AdminOps.php`, `Guard.php`.
- **Customer authenticator reset restricted to `role = 'CUSTOMER'`:** in `AdminOps.php`.
- **Administrator MFA opt-out and re-enable:** `AdminAccountMfa.php` (new), `Auth.php`, `AuthController.php`, `Guard.php`, `admin/queue.php`, migration `0005` (separate package).
- **Telegram registration helper:** `bin/telegram-register-webhook.php` (to `~/fmb-app/bin/`), `Telegram/WebhookRegistration.php`, `Telegram/BotApi.php`, `Telegram/CurlBotApi.php`. The helper is not run by the install. The webhook header gate (`X-Telegram-Bot-Api-Secret-Token`) is already in the release; the increment does not change it.
- **Not included (by design):** tests, CI files, browser checks and documentation. Those are not deployed.

## 4. Maintenance window

1. Schedule a window of about 30 minutes, outside business hours. Tell administrators in advance that they will be signed out during the window.
2. Pause the worker cron entry (the one that runs `bin/worker.php`) for the window, so no posting or notification runs during the change. Re-enable it at the end of section 8.
3. Take the backup in section 5 before any file is replaced.
4. Do not run `bin/setup-once.php`. Do not edit `~/fmb-app/config/.env`, `~/fmb-app/storage/` (including `storage/setup/DONE`), the root `public_html/.htaccess`, or any other site.

## 5. Backup (before anything changes)

1. phpMyAdmin: export the FMB database (Quick, SQL). Save it outside `public_html`.
2. File Manager: compress `~/fmb-app` and `~/public_html/fmb.com` and download both. They contain `config/.env` (the encryption key). Keep them private: not in the repository, not in chat.

## 6. Preflight (read-only)

- PHP 8.2 for the domain.
- Extensions: `pdo`, `pdo_mysql`, `mbstring`, `openssl`, `ctype`, `json`, `hash`, `iconv`, and **`curl`**. The Telegram registration helper uses `curl`. The web app runs without it, but the helper cannot register the webhook without it.
- Database: MariaDB 10.4+ or MySQL 8.0.19+ (`SELECT version();`).
- Migration state (read-only): `SELECT version FROM schema_migrations ORDER BY version;` must list `0001`-`0004` and must not already list `0005_admin_mfa_optout.sql`.
- Column state (read-only): `SHOW COLUMNS FROM users LIKE 'admin_mfa_optout';` must return no rows before step 7.

## 7. Migration 0005 (tracking and check)

1. File Manager: extract `fmb-migration-0005.zip`. Replace or add `~/fmb-app/app/migrations/0005_admin_mfa_optout.sql`.
2. Run the existing migrator once, as the operator: `php bin/migrate.php --status` (lists `0005` as pending), then `php bin/migrate.php` (reports `Applied: 0005_admin_mfa_optout.sql`).
3. Track it: `SELECT version FROM schema_migrations WHERE version LIKE '0005%';` returns exactly one row.
4. Check the column: `SHOW COLUMNS FROM users LIKE 'admin_mfa_optout';` returns one row with default `0`, and `SELECT COUNT(*) FROM users WHERE admin_mfa_optout <> 0;` returns `0`.
5. Existing accounts keep their behaviour. The new column is `0` for every account, so no account gains the opt-out by this migration.

## 8. Code package

1. File Manager: extract `fmb-increment-code.zip`. Replace each file at its destination in section 9. Add `~/fmb-app/bin/telegram-register-webhook.php`. Nothing else is copied.
2. Hard-refresh the browser (Ctrl+F5) so `app.css` and `shell.js` are fetched again.
3. Re-enable the worker cron entry paused in section 4.
4. Smoke check (read-only, with an administrator account): sign in with the password and an authenticator code; open Administrators; the usable count is shown; a customer account still gets the normal sign-in.

## 9. Manifests (SHA-256 of each file, cPanel destination)

### fmb-migration-0005.zip
```
bf7a08ff2fc754d380e2ea4f8bf1f5c117432a949bdca564be4e85e999d0fabd  ~/fmb-app/app/migrations/0005_admin_mfa_optout.sql
```

### fmb-increment-code.zip
```
c155d8da31dda64c2b96a2e9b3a7c0ff1b45dc6995b342bf607e4202f15a69b8  ~/fmb-app/app/routes.php
50e1f616a581158c69326cbc0c4f5ce2d543da6e281e157b81b540719886e037  ~/fmb-app/app/src/Fmb/AdminAccountMfa.php
95df1bb51be972d73e86dd9e10f943b2bfe030c13e73321cbbabcc7022a02d2d  ~/fmb-app/app/src/Fmb/AdminAdministrators.php
dfa0d98291cbd641f798267b7049c1069fb0313db632742bf9a8470ab2b2f135  ~/fmb-app/app/src/Fmb/AdminOps.php
54065f0f3570ac9602355b583a85e63d74f2e929869043a4cbbf0b32567c8577  ~/fmb-app/app/src/Fmb/Auth.php
52d4eb060f74d44ddbbad8303d76572c3a4373cee497b403b689f59e0eacfde6  ~/fmb-app/app/src/Fmb/Controllers/AdminController.php
ef0677cbe9fe7cfe222c379f82c61fb863d022570a0363fafd9c5076242d4a43  ~/fmb-app/app/src/Fmb/Controllers/AuthController.php
bb6741996c336f500edaf383fbda389f22eb778b089bee2d9f5262231f643589  ~/fmb-app/app/src/Fmb/Controllers/DashboardController.php
2b24a0393db5c8f16e41f02cd887ecaf5fd5071495bfbc3a04b9f5768950d0ed  ~/fmb-app/app/src/Fmb/Controllers/HomeController.php
55b6a053f0c5f20261ed19f68bf7ea43f170bae4fb3c685b0f4d9300e709abd6  ~/fmb-app/app/src/Fmb/Guard.php
785fcb9770b8436a46bd8c603f05eabc67f4140b2fdd942792890930cd458284  ~/fmb-app/app/src/Fmb/Icons.php
d9e2140b6d26e1c3296c84730a8d714fa46c81c4f80e8d499d19ea955faccc16  ~/fmb-app/app/src/Fmb/Ledger.php
5eb4d51f034eff20c71dcbfb4561d0e81bba94346ba4025f994233060c0c2909  ~/fmb-app/app/src/Fmb/Telegram/BotApi.php
b70c2f198cb363225e6162dff42280060a5caeca30dd388b48be17c8182db364  ~/fmb-app/app/src/Fmb/Telegram/CurlBotApi.php
ef601fd0f82475bcffbb5e0cc791de803d9b4ce9d0a4e11cd9dc7c4c342464ef  ~/fmb-app/app/src/Fmb/Telegram/WebhookRegistration.php
8f5d2fcc30580280e08adedb6422f810bbd3abc5ddeed05c4dcc08fbcdda8cce  ~/fmb-app/app/views/admin/queue.php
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

- **Code:** replace the 25 files with the copies from the backup in section 5. Migration `0005` can stay in place: the column is `0` for every account and the old code does not read it.
- **Migration:** do not drop `admin_mfa_optout` once any administrator has used the opt-out, because dropping it removes that choice. If the schema itself must be reverted, restore the database from the phpMyAdmin export in section 5, not by hand.
- After a rollback, re-enable the worker cron entry and record the time in the operator log.

## 11. Verification evidence

Install simulation: run on a scratch copy built from `f4e0384` (not the host). Its output, quoted from the run:

- Migration package (`fmb-migration-0005.zip`): manifest entries checked 1, failures 0.
- Code package (`fmb-increment-code.zip`): manifest entries checked 25, failures 0.
- Installed deployable files differing from the tip `86733315a7557a08f0d91bf6621909c5fdc1b973`: 0.
- Existing files replaced: 15 (code package).
- New files added: 11 in total. The code package adds 10 (`AdminAccountMfa.php`, `AdminAdministrators.php`, `HomeController.php`, three `Telegram/` classes, `views/home/landing.php`, `bin/telegram-register-webhook.php`, `assets/hero-couple.jpg`, `assets/promo-advisor.jpg`). The migration package adds `0005_admin_mfa_optout.sql`.
- `config/.env` and `storage/setup/DONE`: unchanged (both checked).
- Syntax of 241 installed PHP files: 241 OK under a Node parser proxy. This is not a PHP runtime; CI `php -l` is the authority.

CI and browser checks: final code commit `bcbb66ad2f9804e6a35dca8d0ea1e83fb8abe349`. All 11 check runs on it succeeded: unit tests and lint (both runs), integration on MariaDB 11.4 (Apache and CLI) and MySQL 8.0.46, subfolder layout under Apache, the full suite on both layouts, the browser flows (inside those jobs), and the screenshot comparison. The deployable files (`php/app`, `php/public`, `php/bin`, `php/tools`) are byte-identical between the package tip `86733315` and that commit, so the packages above are current. Migration 0005 rehearsal (`tests/rehearsal/migration-0005.sh`) runs in CI against a disposable database only; nothing was run on the host.
