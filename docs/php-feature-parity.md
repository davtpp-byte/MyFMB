# PHP migration: feature-parity checklist

Status key: **Verified** = implemented and covered by a test that runs in CI (named below).
**Written, unverified** = implemented, but no test has run it yet. **Partial** = some of it exists.
**Not started**. Nothing here is "ready to host" until every required line is Verified.

Last updated for branch `arena/097dfb49-myfmb` (CI green at `06dfa4a`, run `46661718206`: unit/lint, and integration including browser flows). Test commands: `php php/tests/run.php` (unit), `php/tests/require-tests.sh` (CI wrapper that fails when required tests are missing or skipped). Browser flows: `php/tests/browser/flows.mjs` (CI only).

## 1. Automatic history (priority 1)

| Item | Original reference | Status | Verification |
|---|---|---|---|
| Deterministic 2023–2026 generator (1,784 events per fictional key) | `src/lib/history.ts` `generateUserHistory` | Verified (unit) | `HistoryGoldenTest::testFullHistoryAndSummaryMatchOriginal`: event-by-event against `history-golden.json` |
| Reconciliation summary (openings, credits, debits, ending balances) | `history.ts` `HistorySummary` | Verified (unit) | same test, summary fields |
| Continuation generator (after 2026-10-15, two windows) | `src/lib/history-continue.ts` `generateContinuingHistory` | Verified (unit) | `HistoryGoldenTest::testContinuationWindowsMatchOriginal` (window ends 2026-12-01 and 2027-02-15) |
| Product-history generator (10 catalog codes, 3 keys) | `src/lib/product-history.ts` `generateProductHistory` | Verified (unit) | `HistoryGoldenTest::testProductHistoryMatchesOriginal` (2,985 events) |
| Include standard history on enrollment approval (creates Everyday Checking and High-Yield Savings, card, bill payees) | `history.ts` `applyUserHistory` / `ensureUserHistory`, `review-service.ts` | Verified in CI at `41c3a01` | `HistoryServiceTest::testIncludeHistoryMatchesOriginalReconciliation`, `EnrollmentTest::testApproveWithIncludeAddsStandardHistory` |
| "None" choice creates no accounts | `review-service.ts` `reviewEnrollment` | Verified in CI at `41c3a01` | `EnrollmentTest::testApproveWithoutHistoryCreatesNoAccounts` |
| Choice required before approval; a decision is taken once | Verified in CI at `41c3a01` | `EnrollmentTest::testHistoryChoiceIsRequiredAndDecisionIsTakenOnce` |
| Reject marks pending activity rejected | `review-service.ts` | Verified in CI at `41c3a01` | `EnrollmentTest::testRejectMarksPendingActivityRejected` |
| Continuation on dashboard load, idempotent, row-locked | `history-continue.ts` `continueUserHistory` | Verified in CI at `41c3a01` | `HistoryServiceTest::testContinuationMatchesOriginalWindowsAndIsIdempotent` |
| Continuation skips discretionary debits below the $5,000 checking floor | `history-continue.ts` `insertEvents` | Written, unverified | no dedicated test yet |
| Continuation never touches customer rows (reference set) | `history-continue.ts` `lastGeneratedAt` | Verified in CI at `41c3a01` | `HistoryServiceTest::testCustomerRowsAreNeverTouched` |
| Pause/resume history per customer (admin only, actor and time recorded) | `admin-actions.ts` `setHistoryPausedAction` | Verified in CI at `41c3a01` | `HistoryServiceTest::testPausedHistoryIsNotContinued`; admin route `POST /admin/customers/history` |
| Extra product accounts continue from their own opening | `history-continue.ts` extra-account branch | Verified in CI at `41c3a01` | `HistoryServiceTest::testExtraProductAccountContinuesFromItsOwnOpening` |
| Enrollment approval UI (queue of pending enrollments, include/none radio) | `src/app/(app)/admin/page.tsx` | Verified in CI (browser) at `38cf564` | `flows.mjs`: refusal without a choice, include, none, reject |
| Admin history panel (paused/running badge, pause button) | `admin/page.tsx` | Verified in CI (browser) at `38cf564` | `flows.mjs`: pause and resume update the screen |
| Checking floor ($5,000) for generated debits | `history-continue.ts` `insertEvents` | Verified (unit) | `CheckingFloorTest` (7 cases, incl. original history triggers zero skips) |
| Fictional labelling in UI (site banner, Simulated badges on dashboard, transactions, account pages) | original shows demo notice | Verified in CI (browser) for dashboard and statements | `flows.mjs`: fictional banner, Simulated badge, statement labelled simulated |
| Backfill script for existing customers | `scripts/backfill-history.ts` | Not started | — |

## 2. Payments (priority 2)

| Item | Status | Notes |
|---|---|---|
The full integration job (including all payment tests) passed in CI run `46627952227` at commit `41c3a01`. The job runs every `*Test.php` in `Integration/` and exits non-zero on any failure, so each listed test passed there.

| Normal and Real-life approval modes; switching to Normal never posts approved schedules | Verified in CI at `41c3a01` | `PaymentsTest::testNormalModePostsImmediatelyOnApproval`, `testSwitchingToNormalNeverPostsAlreadyApprovedSchedules` |
| Real-life scheduling holds funds without moving the balance | Verified in CI at `41c3a01` | `PaymentsTest::testRealLifeModeSchedulesWithoutMovingBalanceAndHoldsFunds`, `testScheduledDebitsReduceAvailableForLaterApprovals` |
| Scheduled payment never posts early; due payment posts exactly once | Verified in CI at `41c3a01` | `PaymentsTest::testScheduledPaymentNeverPostsEarly`, `testDueScheduledPaymentPostsExactlyOnceAtPostingTime` |
| Concurrent posting exactly once | Verified in CI at `41c3a01` | `ConcurrencyTest` (CI sets `FMB_TEST_CONCURRENCY=1`) |
| Insufficient funds, duplicate approval, customer cannot approve | Verified in CI at `41c3a01` | `PaymentsTest::testInsufficientFundsRejectsWithoutPartialChange`, `testDuplicateApprovalIsRejectedAndChargesOnce`, `testCustomerCannotApprove` |
| Schedule rules: weekend and short-reason rejection, business-day calendar | Verified in CI at `41c3a01` (calendar also golden-tested) | `PaymentsTest::testScheduleRejectsWeekendAndShortReasonForLaterDate`, `BusinessCalendarGoldenTest` |
| Admin credit posts immediately in Real-life mode | Verified in CI at `41c3a01` | `PaymentsTest::testAdminCreditPostsImmediatelyInRealLifeMode` |
| Reject declines the whole group | Verified in CI at `41c3a01` | `PaymentsTest::testRejectDeclinesWholeGroup` |
| Admin credit form (single account or bulk to all approved customers) | Verified in CI at `bda3a8c` | `AdminCreditsTest` (9 cases: pending until approved, bulk targets only first checking, limits, refusals); browser: `flows.mjs` “admin credit goes to the approval queue…”. The original app has **no admin debit**; none was added. |
| Bulk approve and bulk decline of selected groups | Verified in CI at `bda3a8c` | Each group decided separately (`AdminCreditsTest::testBulkApprovalDecidesEachGroupIndependently`); browser: “bulk approval posts the selected credits together”, “bulk credit … declined”. |
| Admin queue search and grouped review | Verified in CI (browser) at `bda3a8c` for the queue, review and bulk forms | `flows.mjs` approvals steps |

## 3. Customer features (priority 3)

| Route group | Status |
|---|---|
| Dashboard, account detail, transactions | Verified in CI (browser) for the dashboard and customer transactions (approved credit shown, declined credit shown as Declined; transfer legs shown). Account detail not browser-tested. |
| Transfers between own accounts | Verified in CI at `06dfa4a` | `TransfersTest` (6 cases: both legs, immediate posting, insufficient, held funds, ownership, amounts); browser: transfer and overdraft refusal. Port of `transferAction`. |
| Bill pay: saved billers, payment awaiting approval, Normal and Real-life posting | Verified in CI at `06dfa4a` | `BillPayTest` (9 cases); browser: biller saved, two payments, Normal approval posts, Real-life approval schedules, schedule kept after switching to Normal. Port of `addBillPayeeAction` / `billPayAction`. Posting day comes from the admin approval, as in the queue; the customer-chosen date is stored only. |
| Cards: freeze and unfreeze, daily limit | Verified in CI at `d0b781c` | `ServicesTest` (cards: freeze and unfreeze, ownership, closed and unknown cards, limit validation); browser: freeze, unfreeze, zero limit refused, limit saved (`flows.mjs`). Port of the card actions in `actions.ts`. Card issuing is not implemented. |
| Settings: profile, Username / User ID, passcode change | Verified in CI at `d0b781c` | `ServicesTest` (profile blanks and phone, passcode needs current passcode and authenticator code, five wrong codes lock for 15 minutes, Username / User ID rules and one-time claim); browser: `@` refused, username claimed, wrong code refused, passcode changed. |
| Transaction receipts | Verified in CI at `d0b781c` | Receipt page reached from the transactions list (`transactions/receipt.php`); browser: receipt opens with amount and reference. Simulated history rows are labelled as simulated. |
| Linked accounts: add (last four only), simulated microdeposit verification, withdrawal to a verified destination | Implemented; integration tests written (`RemainingFeaturesTest`), **not yet run** | Port of `addExternalAccountAction` and the withdrawal path. Five attempts, seven-day expiry, either order. The two amounts are simulated and never logged. Browser flow not written. |
| Mobile check deposit (amount and check number only) | Implemented; integration test written, **not yet run** | Port of the mobile deposit form. Simulated: no check image is captured or read (gap, see below). $5,000 cap enforced on the server. Browser flow not written. |
| Customer product applications (accounts and debit or credit cards) | Implemented; integration test written, **not yet run** | `ProductApplications::apply` and `review`. Cards are created only when an administrator approves, as in `review-service.ts`. There is no separate card-issuance action in the original. Browser flow not written. |
| Customer-facing product applications | Not started |

## 4. Microdeposit workflow (priority 4)

Implemented in PHP (`LinkedAccounts`, `AdminController::external`). Integration test cases: either order verifies, five wrong attempts lock, expiry refuses and can be reissued. Not yet run in CI. Browser flow not written. Deliberate deviation: the original counts mismatches but never enforces a limit; the port enforces five. Plaid linking is not ported (gap).

## 5. Telegram outbox, webhook and approvals (priority 5)

Partly implemented, not yet verified: `Telegram\Config`, `Transport` (HTTP only in `TELEGRAM_MODE=live`), `Callbacks` (single-use, 24-hour), `Outbox` (collect and dispatch, mock writes `MOCK_SENT`), `Webhook` and `TelegramController`, the admin outbox page, and migration `0004_remaining_features.sql` (adds `SENDING`, `MOCK_SENT`, `OBSOLETE`). No integration or browser tests yet. Schema is in migration `0002_features.sql`. Required: private authenticated webhook actions, explicit approval modes, confirmations, opaque expiring callback IDs, replay protection, retries. Nothing will be configured against live Telegram or Stripe without approval.

## 6. Production deployment (priority 6)

Partial. The CI workflow proves the install path under Apache with a fresh MariaDB. Still missing: the cPanel install guide, PHP cron docs, fresh-database setup steps, secure first-admin creation documentation, backup, update, and rollback procedures.

## Dependencies

No Composer packages are used. The app is dependency-free: PDO, OpenSSL, and mbstring only. Documentation of that architecture is still to be written under priority 6.

## Known gaps (as of this checklist)

- Not yet done in this checklist: card issuing as a separate action (the original has none; cards come only from approved product applications, which is what is ported), browser flows for linked accounts, mobile deposit, product applications and the Telegram outbox, integration tests for the Telegram outbox, webhook and callbacks, and the history backfill tool's batching by 400 rows (the port writes one customer at a time).
- Backfill deliberately differs from the original: `php/bin/backfill-history.php` never replaces existing activity. A customer with any completed transaction is reported as `SKIP_HAS_ACTIVITY`. The dry run is the default; `--apply` and `--email=` are opt-in.
- Mobile deposit does not capture or store check images. The original form requires front and back images in the browser; the port records only the amount and check number and labels the flow as simulated.
- Plaid linking is not ported. The original enables it only when `PLAID_CLIENT_ID`, `PLAID_SECRET` and `PLAID_ENV=sandbox` are all set, and the PHP schema has no `linked_banks` table.
- Telegram gating: the original runs mock mode only when `LOCAL_WORKFLOW_TEST_MODE=true`, the sqlite provider, and no `NETLIFY`. The PHP port uses `TELEGRAM_MODE` (`off`, `mock`, `live`) alone. This is a deliberate gap to decide before any live use. Live delivery stays off until the administrator sets all of the live variables.
- Statement reconciliation is verified in the browser for September 2026 only. Statement views have no integration test of their own.
- The DB-backed and browser tests run only in CI; this sandbox has no MariaDB.
- Browser flows read text via `textContent` (badges are CSS-uppercased). Phone-width check: the Action header in customer tables was an absolutely positioned `sr-only` element escaping its scroll wrapper; wrappers are now `relative`. Redirects: `Http::safePath` now keeps one `#fragment` and rejects `//host` targets (both were bugs found by the new flows).
- Golden parity tests (`HistoryGoldenTest`, 3 cases) run in the CI unit job, and `php/tests/require-tests.sh` fails the job if any of them is missing or skipped. The integration list now also requires five `RemainingFeaturesTest` cases.
- Artifact download of browser output failed (EOF) on several runs; only step status is confirmed by CI.
- Not ready to host: see `docs/cpanel-deployment.md` (draft).
