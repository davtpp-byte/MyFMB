# FMB PHP application: cPanel deployment in a folder of an existing domain

**Status: release candidate, not approved for a live host.** The layout in this guide is tested in CI under Apache (PHP 8.3) and under PHP 8.2, with the release folders, the subfolder paths and browser flows. The owner's real root `.htaccess` has not been reviewed yet, so the steps in section 0 must be completed first. Do not upload until the owner has approved the release.

Everything here is a demonstration bank. Balances, transactions and statements are fictional, and the pages say so. Do not enter real account numbers, real identities or real payment credentials.

This guide targets the layout of this account:

| Item | Value |
|---|---|
| Public URL | `https://acctfolder.click/fmb.com/` (`fmb.com` is a folder name, not a domain) |
| Domain document root | `~/public_html` (unchanged; other sites live in subfolders there) |
| Web folder for this app | `~/public_html/fmb.com/` (only `index.php`, `.htaccess` and `assets/` go here) |
| Private application | `~/fmb-app/` (outside the web root; never served) |
| PHP version | the domain's current **PHP 8.2** (not changed for other sites) |
| Database | a new, empty MySQL/MariaDB database for this app only |

**Not changed by this guide:** the domain's document root, existing sites, the root `.htaccess`, the domain-wide PHP version, DNS.

## Installing without Terminal access (current route)

If the account has no SSH or cPanel Terminal, follow **`php/release/INSTALL-cPanel.txt`** (also inside the release ZIP). It uses only File Manager, phpMyAdmin and Cron Jobs:

- a temporary, token-protected preflight page (`fmb-preflight-TEMPORARY.zip`), which reports only the PHP version, the required extensions, a few settings, and the database server version, and deletes itself on request;
- a one-time setup runner, `bin/setup-once.php`, started by one cron line. It applies the migrations, generates `APP_ENCRYPTION_KEY` into `config/.env` (never overwriting an existing key), creates the first administrator from a `setup.json` file that it deletes as soon as it reads it, and then writes a permanent `storage/setup/DONE` lock;
- the CLI path is confirmed with the host first, or with a one-minute discovery cron line.

The sections below describe the same steps as command lines for an account with Terminal access. The reasons are the same.

## 0. Preflight (complete before any upload, and send the results)

1. **Existing root `.htaccess`: received and reviewed.** The owner's `~/public_html/.htaccess` is kept byte-for-byte and never edited. Its content is a cPanel-generated `AddHandler application/x-httpd-ea-php82 .php .php8 .phtml` block and `Options -Indexes`. It has no rewrite, redirect, or deny rules, so it cannot stop `/fmb.com/` from reaching its own `.htaccess`. The folder's `.htaccess` carries the dotfile and SQL denials.
   - The copy used in CI is `php/tests/fixtures/owner-public_html.htaccess` (SHA-256 `3b209704e7613fbae689fbcdc7e650a38f5debb733cf62d233ceb1be3624aae3`). Compare the host's file with `sha256sum ~/public_html/.htaccess`. If it differs, stop and send the owner the file (secrets removed).
   - The parent's `AddHandler` line must stay. It is how `.php` runs under PHP 8.2 on this domain. CI reproduces it with PHP-CGI 8.2 behind the handler name (`Action`), so the test runs the exact parent file.
   - Any future change to the parent file must be agreed with the owner first, because it also affects the existing sites.
2. **PHP 8.2 for the domain** (cPanel → **MultiPHP Manager**). Do not change it. Over SSH, check the web and command-line versions separately:
   - `/usr/local/bin/ea-php82 -v` must print `PHP 8.2.x`.
   - `/usr/local/bin/ea-php82 -m` must list `PDO`, `pdo_mysql`, `mbstring`, `openssl` and `ctype`.
   - If the path differs, find it with `ls /opt/cpanel/ea-php82/root/usr/bin/php` and use that path in cron (section 8).
3. **Cron PHP version** is checked separately (section 8). Cron does not always use the same `PATH` as your SSH session.
4. **The folder names are free.** `ls -la ~/public_html/fmb.com ~/fmb-app` must report "No such file or directory". If either exists, stop and ask.
5. **Other sites are untouched.** Note the current contents of `~/public_html` (`ls -la ~/public_html`). After the upload, the same list plus `fmb.com/` must be the only difference.
6. **MySQL or MariaDB version.** The tested server is MariaDB 11.4. The minimum is MySQL 8.0.16 or MariaDB 10.2.1 (CHECK constraints). Record the exact version.
7. **Apache rules for subfolders.** Check that `AllowOverride` allows `.htaccess` in `public_html/fmb.com` (the folder's own rules need `FileInfo`). If `.htaccess` files are ignored, the front controller will not receive deep links such as `/fmb.com/accounts/12`. Tell the owner, and do not proceed.
8. **HTTPS.** In cPanel → **SSL/TLS Status**, `acctfolder.click` must show a valid certificate. Keep `FMB_COOKIE_SECURE=true`.

## 1. What gets uploaded, and where

**Recommended: one ZIP.** `bash php/tools/build-zip.sh <commit>` writes `dist/fmb-acctfolder-release.zip`. It contains `fmb-app/` (private), `fmb.com/` (public, with its hidden `.htaccess`), and `INSTALL-cPanel.txt`, the step-by-step install. The ZIP is extracted to a scratch folder and checked with `verify-release.sh` before it is reported. The owner's root `.htaccess` is never in the ZIP. Extract the ZIP in your home folder, never in `public_html`, then move `fmb.com` into `public_html`.

The folder-by-folder method below is the same content without the ZIP.

Build the upload folders on any machine with git, from a commit (committed files only):

```
git fetch origin
bash php/tools/build-release.sh <commit>
```

The script runs the verifier and prints `verify-release: ok` only if the output is clean. It produces two folders and two archives:

```
dist/fmb-app/       -> upload its CONTENTS to  ~/fmb-app/
dist/fmb.com/       -> upload its CONTENTS to  ~/public_html/fmb.com/
dist/fmb-app.tar.gz     (the same as dist/fmb-app/, one file)
dist/fmb.com.tar.gz     (the same as dist/fmb.com/, one file; extracts to a fmb.com folder)
```

**`~/fmb-app/` (private) contains:** `app/`, `bin/`, `config/env.example`, `config/.htaccess`, `storage/.htaccess`, `RELEASE.txt`. Nothing here is web-reachable, because it is not under `public_html`.

**`~/public_html/fmb.com/` (public) contains:** `index.php`, `.htaccess`, `assets/` (stylesheet, logos, favicon). Nothing else. The verifier rejects any other file here.

Upload with cPanel **File Manager** (upload the `.tar.gz`, then **Extract** it inside `~/` for the private folder and inside `~/public_html/` for the public one) or with SFTP. Create the folders first if you upload the contents. The result must look like this:

```
~/fmb-app/
    app/  bin/  config/env.example  config/.htaccess  storage/.htaccess  RELEASE.txt
    config/.env          <- created on the host in section 4. Never uploaded from a computer.
    storage/logs/, storage/locks/   <- created at run time
~/public_html/
    fmb.com/
        index.php  .htaccess  assets/
    (every existing site, unchanged)
```

**Never upload** `.git`, `php/tests/`, `php/tools/`, `dist/` itself, any `.env` file, any database file or dump, any backup, or the repository.

## 2. PHP and database requirements

- **PHP 8.2** (the domain's current version). The release was tested with PHP 8.2 and PHP 8.3. This domain uses 8.2.
- Extensions: `pdo`, `pdo_mysql`, `mbstring`, `openssl`, `ctype`. `json` and `hash` ship with PHP.
- `allow_url_fopen = On` and `openssl` are needed only for live Telegram delivery, which is off in this release.
- **Database:** MariaDB 11.4 is the tested server. The minimum is MySQL 8.0.16 or MariaDB 10.2.1.
- **Apache** 2.4 with `mod_rewrite`, `mod_headers` and `mod_expires`. `AllowOverride` must allow `.htaccess` in `public_html/fmb.com`.
- **HTTPS** with a valid certificate.

## 3. Create a fresh database (never reuse an original or production database)

In cPanel → **MySQL Databases**:

1. Create a new database, for example `CPANELUSER_fmb`.
2. Create a new database user, for example `CPANELUSER_fmbapp`, with a long generated password.
3. Add the user to the database with **ALL PRIVILEGES** on that database only.

## 4. Configure the application

Over SSH, on the host:

```
cp ~/fmb-app/config/env.example ~/fmb-app/config/.env
chmod 600 ~/fmb-app/config/.env
openssl rand -base64 32      # paste as APP_ENCRYPTION_KEY
```

Edit `~/fmb-app/config/.env` and set these values. Leave the others as in the template.

```
DB_HOST=localhost
DB_NAME=CPANELUSER_fmb
DB_USER=CPANELUSER_fmbapp
DB_PASSWORD=<the database user's password>
APP_ENCRYPTION_KEY=<the value from openssl rand -base64 32>
FMB_COOKIE_SECURE=true
FMB_ENVIRONMENT=production
TELEGRAM_MODE=off
FMB_BASE_PATH=/fmb.com
APP_BASE_URL=https://acctfolder.click
```

- `FMB_BASE_PATH=/fmb.com` is the folder the app lives in. It has no trailing slash. If the value is invalid, the site shows a plain "misconfigured" message and nothing else.
- `APP_BASE_URL` is the **site origin only**. Do not add `/fmb.com`. The app reports `base-url-has-path` on the Telegram page if you do.
- Keep `FMB_ENVIRONMENT=production` and `TELEGRAM_MODE=off` for this release.

**Back up `APP_ENCRYPTION_KEY` separately, offline.** It encrypts authenticator secrets. A database backup without this key cannot restore enrolled authenticators.

## 5. Create the schema

Use the **PHP 8.2 command-line** binary (`ea-php82`) for every command in this guide:

```
cd ~/fmb-app
/usr/local/bin/ea-php82 bin/migrate.php --status   # lists pending migrations, changes nothing
/usr/local/bin/ea-php82 bin/migrate.php           # applies each migration once, in filename order
/usr/local/bin/ea-php82 bin/migrate.php           # safe to run again: prints nothing new
```

Migrations are additive and forward-only. `0001_initial_schema.sql` is the base schema. `0002` to `0004` add statements, cards, payees, product applications, external accounts, money requests, the Telegram outbox, bill payments and remaining features. Each is applied once.

## 5a. Backfill standard history for existing customers (optional, over SSH)

Only for a database that already has customers and needs the fictional standard history. Not needed for a fresh install.

```
cd ~/fmb-app
/usr/local/bin/ea-php82 bin/backfill-history.php            # dry run (the default): prints the plan, changes nothing
/usr/local/bin/ea-php82 bin/backfill-history.php --email=customer@example.test   # dry run for one customer
```

**This is an intentional difference from the original TypeScript script.** The original `scripts/backfill-history.ts --apply` replaced each matched user's transaction history. The PHP tool never deletes or replaces anything. Customers who already have activity are reported as `SKIP_HAS_ACTIVITY`.

- Each customer is written in a single database transaction. If any step fails, that customer's partial work is rolled back completely, the other customers continue, and the command exits with status 1.
- One customer is about 1,784 generated events. This was measured at about 133 ms and about 4 MB of PHP memory.
- Read the dry run first. Do not run `--apply` on a database with real or original data without a fresh backup and an agreed maintenance window. This release was verified only on an empty CI database.

## 6. Create the first administrator (once, over SSH)

```
cd ~/fmb-app
/usr/local/bin/ea-php82 bin/create-admin.php --email=ops@your-domain.example --first=Ada --last=Lovelace
```

The command asks for a password twice. It refuses a short or mismatched password, and it refuses to run a second time once an administrator exists.

## 7. Open the site and check the folder

Visit `https://acctfolder.click/fmb.com/`. It should redirect to `https://acctfolder.click/fmb.com/login` and show the sign-in page with the demo banner.

Check each of these, and report any that fail:

1. **Direct visit and refresh.** Reload `/fmb.com/login`, and open `/fmb.com/dashboard` directly while signed out. You should be sent to the sign-in page, and the sign-in page should load with its stylesheet.
2. **Sign-in and authenticator.** Sign in as the administrator, enrol the authenticator, then open **Approvals**. Sign out from the menu. The folder should ask for sign-in again.
3. **Cookies.** In the browser developer tools, the session cookie is named `fmb_bank_session` and its path is `/fmb.com/`. It is not sent to other sites in `public_html`.
4. **Existing sites are unchanged.** Open your other sites as before. Nothing about them should have changed.
5. **Private files are not served.** `https://acctfolder.click/fmb-app/app/bootstrap.php` and `https://acctfolder.click/fmb.com/.htaccess` must not show their contents.

## 8. Cron: the posting worker

In cPanel → **Cron Jobs**, run every minute, using the PHP 8.2 command-line binary with an absolute path:

```
* * * * * /usr/local/bin/ea-php82 $HOME/fmb-app/bin/worker.php >/dev/null 2>&1
```

**Verify the cron PHP version separately.** Add this one-time line, wait one minute, then remove it:

```
* * * * * /usr/local/bin/ea-php82 -r 'file_put_contents(getenv("HOME")."/fmb-app/storage/cron-php-version.txt", PHP_VERSION." ".PHP_SAPI." ".(extension_loaded("pdo_mysql")?"pdo_mysql":"NO-pdo_mysql")."\n");' >/dev/null 2>&1
```

Open `~/fmb-app/storage/cron-php-version.txt`. It must read `8.2.x cli pdo_mysql`. Then delete the line from Cron Jobs and delete the file.

The worker posts scheduled payments only when their posting time arrives. It uses a file lock, so an overlapping run exits immediately. Check `~/fmb-app/storage/logs/` if payments do not post.

The same run also collects administrator notifications and passes them to the Telegram outbox. While Telegram is off (the default), nothing is sent. A notification failure never undoes a posting.

## 8a. Telegram notifications (off for this release)

Settings are in `~/fmb-app/config/.env`. Keep the file at `chmod 600`. For this release, leave `TELEGRAM_MODE=off`.

- `TELEGRAM_MODE=off` (default): nothing is sent, and notifications wait in the outbox.
- `TELEGRAM_MODE=mock`: **simulated** only. Notifications are recorded as `MOCK_SENT` and nothing leaves the server. Allowed only when `FMB_ENVIRONMENT` is `development` or `test`. Production rejects it.
- `TELEGRAM_MODE=live`: real delivery. It needs `TELEGRAM_BOT_TOKEN`, `TELEGRAM_ADMIN_USER_ID`, `TELEGRAM_ADMIN_CHAT_ID`, `TELEGRAM_ADMIN_DB_USER_ID`, a 32+ character `TELEGRAM_WEBHOOK_SECRET`, and `APP_BASE_URL` as an `https://` origin. If anything is missing or invalid, the mode becomes `invalid`: nothing is sent and nothing falls back to mock.

With the folder layout, the links and the webhook address are:

- Dashboard links in messages: `https://acctfolder.click/fmb.com/admin?view=approvals` (built from `APP_BASE_URL` plus `FMB_BASE_PATH`).
- Webhook address for a future live registration: `https://acctfolder.click/fmb.com/telegram/webhook`. It answers 404 unless the mode is `live`.

Live webhook registration is a manual step that the owner performs later on the live host, after approval. Do not configure it now, and do not register the webhook from a test environment. Live delivery has not been tested against the real Telegram Bot API.

## 9. Backups

Keep three things, in separate places:

1. **Database dump** (daily, kept at least 14 days). In cPanel → **phpMyAdmin**, or `mysqldump` over SSH, for the database in section 3 only.
2. **`~/fmb-app/config/.env`**, copied offline. It holds `APP_ENCRYPTION_KEY`.
3. **The release you deployed**: the `fmb-app` and `fmb.com` archives, or the commit hash in `~/fmb-app/RELEASE.txt`.

## 10. Update to a new release

Updates replace two folders. The site is briefly unavailable between steps 4 and 5, so do it at a quiet time.

1. Upload the new `fmb-app` contents to `~/fmb-app-new/`, and the new `fmb.com` contents to `~/public_html/fmb.com-new/`. Keep the current folders unchanged.
2. Take a database dump (section 9).
3. Copy the existing `~/fmb-app/config/.env` into `~/fmb-app-new/config/.env`. Then, from `~/fmb-app-new/`, run `ea-php82 bin/migrate.php --status` and `ea-php82 bin/migrate.php`.
4. Swap the folders: `mv ~/fmb-app ~/fmb-app-old && mv ~/fmb-app-new ~/fmb-app`, and `mv ~/public_html/fmb.com ~/public_html/fmb.com-old && mv ~/public_html/fmb.com-new ~/public_html/fmb.com`.
5. Check the sign-in page and an admin page (section 7). Keep the `-old` folders until the new release has run for a day, then remove them. Do not leave them inside `public_html` for long: they are web-reachable in the meantime, so rename them somewhere else if you keep them.

## 11. Rollback

Because migrations are additive, the previous release can run against the newer schema. Its code ignores extra tables and columns. To roll back the code:

1. Swap the folders back: `mv ~/fmb-app ~/fmb-app-broken && mv ~/fmb-app-old ~/fmb-app`, and the same for `~/public_html/fmb.com`.
2. Confirm the sign-in page and dashboard.
3. Only restore a database dump if data was damaged. Restoring a dump discards every change made since the dump was taken, including payments. Get owner approval first.

## 12. Fictional history and what the release shows

The demo generates fictional history from the original model. Each screen that shows simulated data is labelled. A statement says it is simulated, and the mobile deposit page says that no check is captured and that submitting the form does not deposit a check. The administrator approves a deposit before any money moves.

## 13. Not in this release (see docs/php-feature-parity.md, sections 7 and 8)

- Plaid. Only manual linked accounts are included, and the Plaid controls are hidden. No Plaid parity is claimed.
- Check-image capture for mobile deposit. Submitting the form does not deposit a check.
- Live Telegram delivery. Telegram is off. Mock mode and the simulator are for development and CI only, and production refuses them.
- Destructive backfill replacement. The backfill is a dry run by default and never replaces history.
