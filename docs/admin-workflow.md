# Local admin workflow preview

This is a fictional ledger: no real funds are moved. This work is local-only until explicitly reviewed and released. The live site has not been changed.

## Start and test

From `vela/`:

```sh
npm ci
npm run local:workflow:setup
npm run build:local
npm run start -- -p 3000
# In a second process:
npm run local:workflow:worker
```

`build:local` builds Next.js without downloading Prisma engines. SQLite uses the repository's local adapter. The regular hosted build continues to generate Prisma normally.

Setup creates **prisma/local-preview.db**, copying only the table schema (not user data) from the checked-in development database. It adds fictional test users and requests. It does not modify `prisma/dev.db`, connect to Supabase, or seed production. Secrets are generated into ignored `.env.local` with restricted file permissions; existing environment files are not overwritten. Do not reuse these local test identities or passcodes for deployment.

| Test role | Login | Local-only passcode |
|---|---|---|
| Administrator | `local.admin@example.test` | `LocalPreview!2026` |
| Customer | `alex.morgan@example.test` | `LocalPreview!2026` |
| Second customer | `jordan.lee@example.test` | `LocalPreview!2026` |

Normal sign-in and authenticator setup remain required. On first sign-in, scan the setup QR with an authenticator app and enter its current code. There is no preview admin authentication bypass.

Open `/admin`. The workspace has Overview, Approvals, Customers, Scheduled payments, Enroll customer, Bulk payments, and Telegram & worker. Mobile navigation uses a section dropdown. Customer selection supports name, username and email search; controls apply to the selected customer. Sensitive actions retain their dashboard confirmation requirements.

### Normal and Real-life modes

The admin workspace defaults to **Normal mode**, with a white page surface. A prominent personal switch changes to **Real-life mode**, with a teal page background/border and explicit text labels; color is not the only indication. The preference is an HTTP-only, session-scoped cookie keyed to the authenticated admin in this browser. It never changes another admin's preference, a worker setting, or a Telegram setting. A new browser session defaults to Normal.

- **Normal:** newly approved payments post immediately. No posting date is required.
- **Real-life:** customer payment approvals use the business-day/cutoff/date-selection policy below. Direct admin credits, internal/Quick Pay transfers, and non-payment approvals are still immediate.
- Both modes operate on the same ledger and receive the same notifications. This is a workflow switch, not separate financial data or a claim that actual funds move.
- Each payment records `approvalMode` at approval. Already-approved Processing payments keep their scheduled date, reason, holds, and mode when an admin switches back to Normal. Neither the Normal approval action nor a stale Telegram button can claim them again.
- Approval forms include the mode shown in the confirmation. A stale/missing mode or a mode changed in another tab is rejected with no balance change; review the refreshed form. Mode changes remount payment confirmation controls.
- Telegram payment approval first asks **Normal mode · Post now** or **Real-life mode · Review timing**, then shows the matching confirmation/date choices. This choice belongs to that approval, not to a dashboard preference. Legacy buttons without a mode fail closed. Rejection and non-payment approvals do not require a posting-mode choice.

### Manual checklist

1. Review the seeded $4.5m direct wire. First confirmation must not change the balance; final approval posts immediately. It must never ask for a posting date.
2. Switch to Real-life mode and review a customer ACH or wire request. Select an eligible date, review its exact Eastern date/time, and confirm. The request changes from Pending to Processing; posted balance stays unchanged.
3. Switch back to Normal mode: the existing schedule must not change or post early. New Normal-mode approvals post immediately. Sign in as the customer: recent activity and receipt show Processing and the expected date. Incoming processing credits are not spendable. Approved outgoing payments reserve funds: the **available** balance excludes the hold, while the **posted** balance is unchanged.
4. Weekend/holiday/too-early dates must be rejected server-side, including dates submitted outside the UI. Later dates require a reason; the maximum scheduling horizon is one year.
5. Use Telegram & worker to simulate Approve → choose Normal or Real-life → review timing → confirm, and Reject → confirm. Normal-mode customer payments and direct admin payments in either mode post immediately upon confirmation. No actual Telegram messages are sent in mock mode. External-account notifications have dashboard links only and never include verification amounts.
6. Try buttons twice or after reviewing the same item in the dashboard. It must not post twice. Expired buttons require the dashboard.
7. When due, the worker posts automatically. Account failures roll back the whole group, keep it Processing, record a safe error, queue an admin alert and retry. After recovery, overdue approved payments can post without another approval. No automatic failure is treated as Posted.
8. Test customer search and section navigation on mobile. Bulk payments are separate, show count/total, and require explicit bulk confirmation. Final approval displays recipient entries and total.

## Processing policy

In Real-life mode these are configurable **simulation defaults**, not real bank/network guarantees. Eastern Time is `America/New_York`, including daylight saving. Federal Reserve holidays are excluded: New Year, MLK, Washington's Birthday, Memorial Day, Juneteenth, Independence Day, Labor Day, Columbus Day, Veterans Day, Thanksgiving and Christmas. Sunday fixed-date holidays are observed Monday; a Saturday holiday does not close the preceding Friday under this policy.

| Supported method | Default cutoff ET | Posting time ET | Earliest / typical latest |
|---|---|---|---|
| Standard ACH | 14:00 | 17:00 | 1 / 3 business days |
| Domestic wire | 16:00 | 17:00 | Same / next business day |
| Bill payment | 14:00 | 17:00 | 1 / 3 business days |
| Mobile deposit | 14:00 | 17:00 | 1 / 3 business days |
| Internal / Quick Pay | Not applicable | Immediate on approval | No scheduled delay |

An approval at or after cutoff shifts the base business day forward. Nonbusiness-day approvals start from the next business day. In Real-life mode the admin chooses an eligible date; dates beyond the typical latest require a recorded reason. Revalidation at final approval prevents stale cutoff selections. Later dates/reasons can be entered in the dashboard; Telegram offers the typical eligible dates and a dashboard link for custom scheduling.

Override a method's defaults with, for example, `BANK_WIRE_CUTOFF_ET=15:30` and `BANK_WIRE_POSTING_ET=16:30`. Times must be valid 24-hour HH:mm and posting must be after cutoff. Same-day ACH and international wires are **not** newly exposed as payment methods in this change.

Normal-mode customer payments bypass scheduling entirely. Direct admin credits are identified by the existing server-generated `adminach_` / `adminwire_` references. They bypass scheduling and post on approval. Limits remain $100,000 ACH and $10,000,000 wire **per recipient**. Non-payment enrollment/product approvals are also immediate. Existing external-account microdeposit handling is unchanged; only its notifications are new.

The worker is a real separate process, not a browser timer. No open dashboard is needed. The local worker polls every 15 seconds; actual posting may lag the selected time by one polling interval. Posting and paired ledger updates are transactional and claimed conditionally. The SQLite adapter serializes its transactions and isolates unrelated adapter calls; PostgreSQL uses conditional claims and stable account lock order. The existing database uses signed 32-bit integer cents, so a resulting balance outside its supported range fails safely rather than overflowing.

## Telegram live configuration (not enabled in this preview)

Live Telegram delivery cannot be exercised from this sandbox because its outbound allowlist does not include `api.telegram.org`. The simulator tests the same callback state machine, authorization and domain actions without making external calls. Do not paste bot tokens in chat or commit them.

Set these securely in the runtime environment when live integration is authorized:

- `TELEGRAM_MODE=live`
- `TELEGRAM_BOT_TOKEN` — private bot credential
- `TELEGRAM_ADMIN_USER_ID` — exact Telegram user ID
- `TELEGRAM_ADMIN_CHAT_ID` — exact private chat ID (group chats are rejected)
- `TELEGRAM_ADMIN_DB_USER_ID` — existing active ADMIN app user; rechecked for every callback
- `TELEGRAM_WEBHOOK_SECRET` — randomly generated, at least 32 characters
- `APP_BASE_URL` — trusted HTTPS app origin, not a request-derived host
- `WORKFLOW_WORKER_SECRET` — separate random value, at least 32 characters

The admin first starts the private bot chat. Register a Telegram webhook through the official Bot API `setWebhook` method with URL `<APP_BASE_URL><FMB_BASE_PATH>/telegram/webhook (the route is POST /telegram/webhook; see docs/telegram-commissioning.md)`, `secret_token` matching the webhook secret and `allowed_updates=["callback_query"]`. Do not put credentials in URLs, logs or source files. The bot API itself necessarily uses its private token in its server-to-server endpoint path; application errors never log that URL.

Only the configured private sender/chat can invoke actions. Buttons use random opaque database IDs, expire after 24 hours and are single-use. Final operations recheck request state and app permissions. Telegram never receives full account numbers, TOTP codes, microdeposit amounts or passwords. Enrollment/product approval offers an explicit history choice. Authenticator resets and external-account verification stay dashboard-only.

Notifications use a durable reconciliation/outbox scan, capped delivery batches, a sending lease and exponential retry. Delivery is **at least once**: if Telegram accepts a message but the process fails before recording success, a duplicate notification is possible. Payment actions and ledger posting remain idempotent even in that case. Notifications already reviewed before delivery become obsolete. Worker failures queue one deduplicated failure alert per request.

## Before any future deployment

1. Apply `20261122000000_scheduled_posting_telegram` to PostgreSQL before deploying this code; generate the new Prisma client. New workflow tables/columns are required, not optional fallbacks.
2. Configure secure Telegram credentials and register the webhook if live integration is desired. Leave mock/test flags **off** on hosted environments.
3. Arrange a protected scheduled job to POST `/api/internal/workflow` with `Authorization: Bearer <WORKFLOW_WORKER_SECRET>` at least once a minute (or run the worker as a managed process). This change does not assume that a Netlify request starts a permanent background process. Without a scheduler, processing payments do not automatically post.
4. Verify live Telegram delivery, private-chat authorization, scheduler heartbeat, PostgreSQL concurrent approvals, deployment migrations and recovery in staging before release. The local automated suite covers SQLite domain concurrency and PostgreSQL migration replay; it is not a live multi-process PostgreSQL load test.

## Automated checks

```sh
npm test
npx tsc --noEmit --incremental false
npm run build:local
# Requires the local app + worker and an installed Playwright Chromium browser:
node e2e/workflow.mjs
```

The browser smoke test is restricted to the isolated local-preview database, uses signed sessions for the fake seeded identities, restores its test balances, and removes only its own records. It tests the new review/confirmation UI rather than replacing the existing authentication tests. An optional installed `@sparticuz/chromium` (or its module path via `CHROMIUM_MODULE`) can supply a browser in restricted environments; otherwise it uses standard Playwright Chromium. Screenshots go into ignored `.local-workflow/`.

## Administrators section and own-account MFA (PHP app)

`/admin?view=administrators` lists current administrators and eligible customers. Making a customer an administrator, or removing administrator access, requires the administrator's password and a fresh authenticator code. Changes are refused for the last usable administrator, for a stale or replayed code, and for a missing step-up. Each attempt is audited.

**Own-account MFA opt-out.** An administrator can turn off authenticator sign-in for their own account only. This is an explicit stored preference (`admin_mfa_optout`), not a side effect of `mfa_enabled = 0`.

- Turning MFA off needs the current password and a fresh, unused code. It ends all sessions and open sign-in challenges, so the administrator must sign in again. It is audited as `admin.mfa_disable`.
- While opted out, sign-in is password only, and only for that administrator. Other accounts and other administrators still need MFA.
- Starting or abandoning re-enablement does not change the preference. Re-enabling requires a verified code for the new enrollment; only then does MFA become required again (`admin.mfa_enable`). The verified enrollment is activated in one locked transaction. Re-enabling ends every session and sign-in challenge of the account, clears the browser session, and the administrator signs in again with a password and a code.
- Making someone an administrator does not grant the opt-out. Removing administrator access clears it and returns the account to normal customer MFA.
- Sensitive administrator actions need the password alone while opted out, and the password plus a fresh code otherwise.
- Lost-authenticator recovery is separate and is not a bypass of this opt-out.
