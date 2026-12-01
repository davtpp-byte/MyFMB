# FMB PHP application: cPanel deployment, cron, backups, updates and rollback

**Status: draft. Do not deploy to a live host until the owner has approved a release.** The steps below
are verified in CI (Apache + MariaDB 11.4, browser flows) for the features listed in
`docs/php-feature-parity.md`. Features marked "Not started" there are not in the release, so this
guide does not make the application ready to host.

Everything here is a demonstration bank. Balances, transactions and statements are fictional, and the
pages say so. Do not enter real account numbers, real identities or real payment credentials.

## 1. What gets uploaded

The repository's `php/` folder is the release. Use the layout below. Nothing outside `public_html` is
web-accessible.

```
~/public_html/        <- document root: the contents of php/public/ (index.php, .htaccess, assets/)
~/fmb-app/
   app/               <- php/app/     (bootstrap, src/, views/, migrations/)
   bin/               <- php/bin/     (migrate.php, create-admin.php, worker.php, backfill-history.php)
   config/            <- you create it: .env (never uploaded from git)
   storage/           <- created by the app: logs/, locks/ (never web-accessible)
```

`public_html/index.php` looks for `../fmb-app/app/bootstrap.php` on cPanel, so this layout is required.
Do **not** upload `php/tests/`, `php/tools/` or `php/tests/browser/` (CI-only fixtures and checks).

Build the release from a commit, not from a working copy:

```
git archive --format=tar --prefix=fmb-release/ <commit> php/app php/bin php/public php/config/env.example | gzip > fmb-release.tgz
```

Unpack it so that the `php/` contents sit as shown above (`app/`, `bin/` and `public/` are the release's
folders; move `public/` into `~/public_html/` and the rest into `~/fmb-app/`).

```
```

## 2. PHP and database requirements

- PHP 8.3 (cPanel MultiPHP, for example `ea-php83`) with the `pdo_mysql`, `mbstring` and `openssl` extensions.
- MySQL 8.0.16+ or MariaDB 10.4+ (the schema uses enforced CHECK constraints).
- Apache 2.4 with `mod_rewrite`, `mod_headers` and `mod_expires`, and `AllowOverride All` for `public_html`.
- HTTPS. Set `FMB_COOKIE_SECURE=true` (the default in `env.example`).

## 3. Create a fresh database (never reuse the original production database)

In cPanel → **MySQL Databases**:

1. Create a new database, for example `CPANELUSER_fmb`.
2. Create a new database user, for example `CPANELUSER_fmbapp`, with a long generated password.
3. Add the user to the database with **ALL PRIVILEGES** on that database only.

Do not point this release at any database that holds real or original customer data.

## 4. Configure the application

Over SSH, on the host:

```
mkdir -p ~/fmb-app/config
cp <release>/php/config/env.example ~/fmb-app/config/.env   # the template ships in the release
chmod 600 ~/fmb-app/config/.env
openssl rand -base64 32      # paste as APP_ENCRYPTION_KEY
```

Fill in `DB_NAME`, `DB_USER`, `DB_PASSWORD`, `APP_ENCRYPTION_KEY`, and keep `FMB_COOKIE_SECURE=true`.

**Back up `APP_ENCRYPTION_KEY` separately, offline.** It encrypts authenticator secrets. A database
backup without this key cannot restore enrolled authenticators.

## 5. Create the schema

```
cd ~/fmb-app
/usr/local/bin/ea-php83 bin/migrate.php --status   # lists pending migrations, changes nothing
/usr/local/bin/ea-php83 bin/migrate.php           # applies each migration once, in filename order
/usr/local/bin/ea-php83 bin/migrate.php           # safe to run again: prints nothing new
```

Migrations are additive and forward-only. `0001_initial_schema.sql` is the base schema.
`0002_features.sql` adds the tables and columns for statements, cards, payees, product applications,
external accounts, money requests, processor events, the Telegram outbox, and history pause and
review tracking.
`0003_bill_payments.sql` adds bill payments. `0004_remaining_features.sql` adds the Telegram
outbox statuses `SENDING`, `MOCK_SENT` and `OBSOLETE`. Both are additive.

## 5a. Backfill standard history for existing customers (optional, over SSH)

```
cd ~/fmb-app
/usr/local/bin/ea-php83 bin/backfill-history.php                          # dry run: prints the plan, writes nothing
/usr/local/bin/ea-php83 bin/backfill-history.php --email=ops@your-domain.example   # dry run, one customer
/usr/local/bin/ea-php83 bin/backfill-history.php --apply                  # writes the plan
```

The tool adds the generated standard history only to customers with no completed activity. It never
replaces activity that already exists, so it is safe to run again. Generated history is simulated and
is labelled as such.

**This is an intentional difference from the original TypeScript script.** The original
`scripts/backfill-history.ts --apply` replaced each matched user's transaction history. The PHP tool never
deletes or replaces anything. Customers who already have activity are reported as `SKIP_HAS_ACTIVITY`.

- Each customer is written in a single database transaction. If any step fails, that customer's partial work
  is rolled back completely, the other customers continue, and the command exits with status 1.
- One customer is about 1,784 generated events. This was measured at about 133 ms and about 4 MB of PHP memory.
- Run the dry run first and read the plan. Do not run `--apply` on the live database without a fresh backup
  and an agreed maintenance window. This release was verified only on an empty CI database.

## 6. Create the first administrator (once, over SSH)

```
cd ~/fmb-app
/usr/local/bin/ea-php83 bin/create-admin.php --email=ops@your-domain.example --first=Ada --last=Lovelace
```

The password is read from the terminal with echo off, twice. It must be at least 12 characters. The
command refuses to run a second time once an administrator exists. The first sign-in asks the
administrator to enrol an authenticator app.

## 7. Point the domain and check

1. Copy `php/public/*` into `~/public_html/` (or point the domain's document root at a `public` folder).
2. Visit `https://your-domain.example/login`. You should see the sign-in page and the demo banner.
3. Sign in as the administrator, enrol the authenticator, then open **Approvals**.

## 8. Cron: the posting worker

In cPanel → **Cron Jobs**, run every minute:

```
* * * * * /usr/local/bin/ea-php83 $HOME/fmb-app/bin/worker.php >/dev/null 2>&1
```

The worker posts scheduled payments only when their posting time arrives. It uses a file lock, so an
overlapping run exits immediately. Check `~/fmb-app/storage/logs/` if payments do not post.

The same run also collects administrator notifications and passes them to the Telegram outbox. While
Telegram is off (the default), nothing is sent. A notification failure never undoes a posting.

## 8a. Telegram notifications (off by default)

Settings are in `config/.env` (see `config/env.example`). Keep the file at `chmod 600`.

- `TELEGRAM_MODE=off` (default): nothing is sent, and notifications wait in the outbox.
- `TELEGRAM_MODE=mock`: **simulated** only. Notifications are recorded as `MOCK_SENT` and nothing leaves the server.
  Allowed only when `FMB_ENVIRONMENT` is `development` or `test`. Production rejects it.
- `TELEGRAM_MODE=live`: real delivery. It needs `TELEGRAM_BOT_TOKEN`, `TELEGRAM_ADMIN_USER_ID`,
  `TELEGRAM_ADMIN_CHAT_ID`, `TELEGRAM_ADMIN_DB_USER_ID`, a 32+ character `TELEGRAM_WEBHOOK_SECRET`, and an
  `https://` `APP_BASE_URL`. If anything is missing or invalid, the mode becomes `invalid`: nothing is sent and
  nothing falls back to mock. `/admin/telegram` shows the problem codes (never the values).

Live webhook registration is a manual step that the operator performs on the live host. Do not configure it
from a test environment. Live delivery has not been tested against the real Telegram Bot API.

## 9. Backups

Keep three things, in separate places:

1. **Database dump** (daily, kept at least 14 days):
   ```
   mysqldump --single-transaction -u CPANELUSER_fmbapp -p CPANELUSER_fmb | gzip > ~/backups/fmb-$(date -u +%F).sql.gz
   ```
2. **`~/fmb-app/config/.env`** (copy when it changes). Store the copy offline, not in the same backup.
3. **`~/fmb-app/storage/`** logs are optional. Keep them for incident review.

Test a restore into a scratch database (never the live one) at least once before you need it.

## 10. Update to a new release

1. Upload the new release to `~/fmb-app-new/` and keep the current `~/fmb-app/` unchanged.
2. Take a database dump (step 9).
3. Copy the existing `~/fmb-app/config/.env` into `~/fmb-app-new/config/.env` (same database, same key), then run
   `bin/migrate.php --status` and `bin/migrate.php` from `~/fmb-app-new/`.
4. Swap the folders: `mv ~/fmb-app ~/fmb-app-old && mv ~/fmb-app-new ~/fmb-app`, and copy the new
   `public/` contents over `~/public_html/`.
5. Check the login page and an admin page. Keep `~/fmb-app-old/` until the new release has run for a day.

## 11. Rollback

Because migrations are additive, the previous release can run against the newer schema. Its code
ignores extra tables and columns. To roll back the code:

1. `mv ~/fmb-app ~/fmb-app-broken && mv ~/fmb-app-old ~/fmb-app`, and restore the previous `public/` files.
2. Confirm the login page and dashboard.
3. Only restore a database dump if data was damaged. Restoring a dump discards every change made since
   the dump was taken, including payments. Get owner approval first.

## 12. Fictional history and what the release shows

- Generated 2023–2026 activity exists only if an administrator chooses **Include standard history** when
  approving an enrollment. It is never created automatically for new customers.
- Every generated row is labelled **Simulated** on the dashboard, transactions, account and statement
  pages, and the statement pages carry a "SIMULATED STATEMENT — FICTIONAL DATA" banner.
- Administrators can pause and resume history per customer. Pausing keeps existing rows.

## 13. Not in this release (see docs/php-feature-parity.md, section 7 and 8)

- **Plaid linking is not ported.** Linked accounts are entered manually and verified with simulated microdeposits.
  Plaid controls are hidden. Do not describe the release as having Plaid.
- **Mobile deposit does not capture or deposit a check.** Submitting the form only records the amount and check number for approval.
- **Live Telegram delivery is unverified against the Bot API.** Keep `TELEGRAM_MODE` at `off` until the operator has tested it.
- **Stripe** is not ported.
