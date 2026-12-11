# Telegram commissioning (not yet activated)

Status: **planned, not active.** This release keeps `TELEGRAM_MODE=off`. Nothing in this document is performed by the
release package. Each step is for the owner to carry out on the host, after the tested update is installed.

Tools used: cPanel **File Manager**, **phpMyAdmin** (read-only queries first), **Cron Jobs**, and the app dashboard.
No Terminal and no provider help are required, except as noted in step 4, which is a genuine gap.

## What the code does (verified in `php/app/src/Fmb/Telegram/`)

| Setting (in `~/fmb-app/config/.env`, `chmod 600`) | Meaning |
|---|---|
| `TELEGRAM_MODE` | `off` (default, nothing sent), `mock` (simulated, development or test only), `live` (real delivery) |
| `FMB_ENVIRONMENT` | `production` unless set otherwise. `mock` is refused in production |
| `TELEGRAM_BOT_TOKEN` | Bot token. Private server configuration only. Never paste it into chat, tickets, or files in the web root |
| `TELEGRAM_ADMIN_USER_ID`, `TELEGRAM_ADMIN_CHAT_ID`, `TELEGRAM_ADMIN_DB_USER_ID` | The one private recipient: Telegram user, private chat, and the matching dashboard administrator |
| `TELEGRAM_WEBHOOK_SECRET` | At least 32 characters. Must match the `X-Telegram-Bot-Api-Secret-Token` header exactly |
| `APP_BASE_URL` | Site origin only, for example `https://acctfolder.click`. The folder belongs in `FMB_BASE_PATH`. A path here is reported as `base-url-has-path` |

`live` is accepted only when every setting above is present, the secret is long enough, the URL is HTTPS, and the
identities are numeric. Otherwise the effective mode becomes `invalid`, and nothing is sent. It never falls back to `mock`.
The dashboard page `/admin/telegram` shows these problem codes without showing the values.

Webhook URL (the app route is `POST /telegram/webhook`, with the base path added):
`https://acctfolder.click/fmb.com/telegram/webhook`.
Note: `docs/admin-workflow.md` previously gave `/api/telegram/webhook`. That path does not exist in the app. It is corrected there.

Notification queue: table `admin_notifications`, statuses `PENDING`, `SENT`, `FAILED`, `SKIPPED`.
Button tokens: table `telegram_actions`, single-use, expire after 24 hours.

## Step 1. Review the backlog before enabling anything (phpMyAdmin, read-only)

Run only `SELECT` statements:

```sql
SELECT status, COUNT(*) AS n, MIN(created_at) AS oldest FROM admin_notifications GROUP BY status;
SELECT kind, status, COUNT(*) AS n FROM admin_notifications GROUP BY kind, status;
SELECT status, COUNT(*) AS n, MIN(next_attempt_at) AS next_due FROM admin_notifications WHERE status = 'PENDING' GROUP BY status;
```

Also review in the dashboard: **Approvals** (pending enrollments and product applications), **Scheduled payments**, and
**Telegram & worker** (`/admin?view=...` and `/admin/telegram`).

Decide before activation:
- Any `PENDING` notifications older than a day will be sent when delivery turns on. The app has no control to skip
  them; if a stale item must not be sent, that needs a decision before activation.
- Any `FAILED` rows: note the `last_error` text and decide whether to retry.
- Scheduled payments: confirm each one is still wanted. Telegram does not change balances or approval rules.

Record the counts in the commissioning log before continuing.

## Step 2. Confirm one private recipient

1. In Telegram, open a private chat with the bot. Only messages from the configured administrator in that private chat
   are acted on.
2. Confirm the numeric user ID and private chat ID. In a private chat the chat ID equals the user ID. Do not share them
   in public.
3. Write both values into `.env` with File Manager. Keep `TELEGRAM_MODE=off` for now.

## Step 3. Configure, with delivery still off

1. Edit `~/fmb-app/config/.env` in File Manager. Add the token, the admin IDs, the webhook secret, and
   `FMB_ENVIRONMENT=production`. Keep `TELEGRAM_MODE=off`.
2. Open `/admin/telegram`. The problem list must be empty except for `mode-off`. If it shows any other code, fix that
   setting before continuing.

## Step 4. Register the webhook (one-time CLI helper, run by a temporary cron entry)

Registration uses `php/bin/telegram-register-webhook.php`. It is not run by installation, migration or setup, and it
refuses to run over HTTP.

What it does:
- Reads the bot token, webhook secret, origin and folder from `~/fmb-app/config/.env`. It accepts no values on the
  command line and none from the browser.
- Derives the endpoint: `APP_BASE_URL` + `FMB_BASE_PATH` + `/telegram/webhook`. For this installation that is
  `https://acctfolder.click/fmb.com/telegram/webhook`.
- Calls `setWebhook` over HTTPS with certificate and host verification. It requests `callback_query` updates only.
- Calls `getWebhookInfo` and reports `verified` only when Telegram reports that exact URL.
- Keeps queued updates by default. Queued updates are dropped only with `--drop-pending`, which you should not use
  unless you have decided to discard them.
- Prints a sanitized report: fixed words, counts and HTTP status codes. It never prints the token, the secret, a
  token-bearing URL, or a response body.

Exit status: `0` verified, `1` refused or failed, `2` bad arguments.

**One-time procedure (cPanel → Cron Jobs):**

1. Confirm `TELEGRAM_MODE=off` and the configuration problem list on `/admin/telegram` shows only `mode-off`.
2. Add one cron entry, scheduled for one specific minute (choose a minute a few minutes ahead, so you can remove it in
   time). Use the PHP 8.2 CLI path verified in `php/release/INSTALL-cPanel.txt`, section 8:

   `/usr/local/bin/ea-php82 $HOME/fmb-app/bin/telegram-register-webhook.php --confirm >$HOME/fmb-app/storage/telegram-registration-report.txt 2>&1`

   Do not add `--drop-pending` unless you have decided to discard queued updates.
3. When the scheduled minute has passed, open `~/fmb-app/storage/telegram-registration-report.txt` in File Manager.
   Check: `outcome=verified`, `endpoint=https://acctfolder.click/fmb.com/telegram/webhook`, `url_matches=yes`,
   `queued_updates=preserved`.
4. **Remove the cron entry immediately** after reading the report. A cron entry left running would repeat the
   registration every minute.
5. Delete `telegram-registration-report.txt`.

If the outcome is not `verified`, do not repeat the run until the cause is understood. Record the report lines.

## Webhook authentication (header check)

Telegram sends the header **`X-Telegram-Bot-Api-Secret-Token`** on every webhook request. Its value is the
`secret_token` given to `setWebhook`, which must equal `TELEGRAM_WEBHOOK_SECRET` (at least 32 characters).
The endpoint checks this header before it reads the request body:

- A request with the header missing, short, different, or with extra characters is refused with **403** and records
  nothing. No update is processed and no button is acted on.
- A request with the correct header passes the gate. Only then is the body read and processed.
- Telegram's bot API does not return the secret in `getWebhookInfo`, so `telegram-register-webhook.php` cannot confirm
  the secret it registered. The gate is tested in `TelegramWebhookGateTest` (missing, wrong, prefix and extended
  headers are refused without a record; the correct header passes).

## Step 5. Controlled end-to-end test (before recurring processing)

1. Set `TELEGRAM_MODE=live` in `.env`. Run `/admin/telegram` and confirm no problem codes remain.
2. Create one test notification by a harmless, approved action owned by you. Confirm one row in `admin_notifications`
   moves to `SENT` and that the message arrives in the private chat only.
3. Press a button in the test message. Confirm the action is applied once. Press it again. The second press must be refused.
4. Send a wrong secret token to the webhook URL (use a browser test with a bad header only if your method supports it).
   The request must be refused and nothing recorded.
5. Record each result, with request times, in the commissioning log.

If any step fails: set `TELEGRAM_MODE=off` in `.env`. Notifications then wait in the queue again, and nothing is sent.

## Step 6. Recurring processing

The posting worker already runs every minute from **Cron Jobs** (`php/release/INSTALL-cPanel.txt`, section 8). It also
collects administrator notifications. Nothing new is added to cron for Telegram. Do not start a second worker.

## Rollback

`TELEGRAM_MODE=off` in `.env` stops all sending. The queue is kept. Balances, ledgers, approvals, and scheduling are not
changed by Telegram in any mode.
