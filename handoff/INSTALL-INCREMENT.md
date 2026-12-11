# FMB increment: administrator MFA opt-out, administrator management, Telegram helper

Read this before installing. It is an update to an existing install, not a reinstall.

- Base (what the host runs now): `f4e0384e5149174cbb3e99f467cb2ce3a914b1e1`
- Code tip these packages are built from: `6f6f5d00e7b943d038f3ac65229fe37369df013b`
- Packages are ZIPs of replacement files only. Install with cPanel File Manager. No Terminal, no `git apply`.

## Packages and install order

| Order | Package | Contents | SHA-256 of the ZIP |
|---|---|---|---|
| 1 | `handoff/fmb-migration-0005.zip` | One additive schema file: `0005_admin_mfa_optout.sql` (new column `users.admin_mfa_optout`, default 0) | `89ffb9d555b9f86b1e2fda928741b06219a6f473df8772fc2342e6aa55978148` |
| 2 | `handoff/fmb-increment-code.zip` | 25 deployable files: changed app code and views, homepage, and the Telegram registration helper | `b5e867e6d09c932e0e52bc34c873a98bf3626cb86b41f449c207a17945d75c29` |

Install step 1 before step 2. The code reads `users.admin_mfa_optout`, so the code fails until the column exists.
Neither package runs a migration, a setup script or a worker. Neither package deletes a file.

## Full manifests (SHA-256 of each file, cPanel destination)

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
8510f4e53e65b221b83882ac28656aebb108511c29749e9c2aa062ffc734ade0  ~/fmb-app/app/views/admin/queue.php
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

## Procedure

1. Backup first (phpMyAdmin export, and the private folders downloaded and kept outside `public_html`), as in `handoff/UPDATE-PROCEDURE.md` section 1.
2. Preflight (read-only). In phpMyAdmin: `SELECT version();` (MariaDB 10.4+ or MySQL 8.0.19+). In a PHP info page or the host's PHP selector, confirm these extensions are on: `pdo`, `pdo_mysql`, `mbstring`, `openssl`, `ctype`, `json`, `hash`, `iconv`, and **`curl`**. `curl` is required by the Telegram registration helper (`bin/telegram-register-webhook.php`), which is run only manually and only when Telegram is commissioned. Without `curl` the web app still runs, but the helper cannot register the webhook.
3. Install `fmb-migration-0005.zip`: extract it, then in File Manager replace or add `~/fmb-app/app/migrations/0005_admin_mfa_optout.sql`. Run the existing migrator (`bin/migrate.php`) as the operator, once. Then check: `SHOW COLUMNS FROM users LIKE 'admin_mfa_optout';` returns one row, default `0`.
4. Install `fmb-increment-code.zip`: extract it, then replace each file at its destination in the manifest above. Nothing else is copied. Add the new Telegram helper at `~/fmb-app/bin/telegram-register-webhook.php`.
5. Hard-refresh the browser (Ctrl+F5) so `app.css` and `shell.js` are fetched again.
6. Do not run `bin/setup-once.php`. Do not edit or delete `~/fmb-app/config/.env`, `~/fmb-app/storage/` (including `storage/setup/DONE`), the root `public_html/.htaccess`, or any other site.

## What the install simulation showed

Run over the release commit `f4e0384`, using a scratch copy (not the host):
- Manifest check: migration package 1 entry, 0 failures; code package 25 entries, 0 failures.
- Every installed deployable file matches `6f6f5d00e7b943d038f3ac65229fe37369df013b` byte-for-byte: 0 differences.
- Existing files replaced: 15 (the 15 modified files in the diff). New files added: 11.
- `config/.env` and `storage/setup/DONE` hashes unchanged.
- Syntax of 241 installed PHP files checked with a Node parser proxy: 241 OK. This is not a PHP runtime. The CI job `php -l` is the authority.
- Not run in this simulation: PHP execution, the migration itself, and any browser flow. These are covered in CI and need the operator's host check in step 3.

## Rollback

- Code package: replace the 25 files with the copies from the pre-install backup. The `0005` column can stay; it is inert while no account has the opt-out.
- Migration: do not drop `admin_mfa_optout` once an administrator has used the opt-out. Restore from the backup instead.

## Not included

- No Telegram activation, webhook registration, worker start or DNS change. Those are in `docs/telegram-commissioning.md` and need a separate, approved step.
