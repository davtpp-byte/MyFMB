# PHP migration: feature-parity checklist

Status key: **Verified** = implemented and covered by a test that runs in CI (named below).
**Written, unverified** = implemented, but no test has run it yet. **Partial** = some of it exists.
**Not started**. Nothing here is "ready to host" until every required line is Verified.

Last updated for branch `arena/097dfb49-myfmb`. Commands for the unit suite and the migration tests are in `php/tests/run.php`.

## 1. Automatic history (priority 1)

| Item | Original reference | Status | Verification |
|---|---|---|---|
| Deterministic 2023–2026 generator (1,784 events per fictional key) | `src/lib/history.ts` `generateUserHistory` | Verified (unit) | `HistoryGoldenTest::testFullHistoryAndSummaryMatchOriginal`: event-by-event against `history-golden.json` |
| Reconciliation summary (openings, credits, debits, ending balances) | `history.ts` `HistorySummary` | Verified (unit) | same test, summary fields |
| Continuation generator (after 2026-10-15, two windows) | `src/lib/history-continue.ts` `generateContinuingHistory` | Verified (unit) | `HistoryGoldenTest::testContinuationWindowsMatchOriginal` (window ends 2026-12-01 and 2027-02-15) |
| Product-history generator (10 catalog codes, 3 keys) | `src/lib/product-history.ts` `generateProductHistory` | Verified (unit) | `HistoryGoldenTest::testProductHistoryMatchesOriginal` (2,985 events) |
| Include standard history on enrollment approval (creates Everyday Checking and High-Yield Savings, card, bill payees) | `history.ts` `applyUserHistory` / `ensureUserHistory`, `review-service.ts` | Written, unverified (DB) | `HistoryServiceTest::testIncludeHistoryMatchesOriginalReconciliation`, `EnrollmentTest::testApproveWithIncludeAddsStandardHistory` |
| "None" choice creates no accounts | `review-service.ts` `reviewEnrollment` | Written, unverified (DB) | `EnrollmentTest::testApproveWithoutHistoryCreatesNoAccounts` |
| Choice required before approval; a decision is taken once | `review-service.ts` | Written, unverified (DB) | `EnrollmentTest::testHistoryChoiceIsRequiredAndDecisionIsTakenOnce` |
| Reject marks pending activity rejected | `review-service.ts` | Written, unverified (DB) | `EnrollmentTest::testRejectMarksPendingActivityRejected` |
| Continuation on dashboard load, idempotent, row-locked | `history-continue.ts` `continueUserHistory` | Written, unverified (DB) | `HistoryServiceTest::testContinuationMatchesOriginalWindowsAndIsIdempotent` |
| Continuation skips discretionary debits below the $5,000 checking floor | `history-continue.ts` `insertEvents` | Written, unverified (DB) | not yet a dedicated test |
| Continuation never touches customer rows (reference set) | `history-continue.ts` `lastGeneratedAt` | Written, unverified (DB) | `HistoryServiceTest::testCustomerRowsAreNeverTouched` |
| Pause/resume history per customer (admin only, actor and time recorded) | `admin-actions.ts` `setHistoryPausedAction` | Written, unverified (DB) | `HistoryServiceTest::testPausedHistoryIsNotContinued`; admin route `POST /admin/customers/history` |
| Extra product accounts continue from their own opening | `history-continue.ts` extra-account branch | Written, unverified (DB) | `HistoryServiceTest::testExtraProductAccountContinuesFromItsOwnOpening` |
| Enrollment approval UI (queue of pending enrollments, include/none radio) | `src/app/(app)/admin/page.tsx` | Not started | route `POST /admin/enrollment` exists; no view yet |
| Admin history panel (paused/running badge, pause button) | `admin/page.tsx` | Not started | route exists; no view yet |
| Backfill script for existing customers | `scripts/backfill-history.ts` | Not started | — |

## 2. Payments (priority 2)

| Item | Status | Notes |
|---|---|---|
Existing payment tests passed in CI run 46580036207 (commit `5b2672f`). They have not been re-run since migration `0002` was added. Re-run is required.

| Normal and Real-life approval modes; switching to Normal never posts approved schedules | Verified in CI at `5b2672f` | `PaymentsTest::testNormalModePostsImmediatelyOnApproval`, `testSwitchingToNormalNeverPostsAlreadyApprovedSchedules` |
| Real-life scheduling holds funds without moving the balance | Verified in CI at `5b2672f` | `PaymentsTest::testRealLifeModeSchedulesWithoutMovingBalanceAndHoldsFunds`, `testScheduledDebitsReduceAvailableForLaterApprovals` |
| Scheduled payment never posts early; due payment posts exactly once | Verified in CI at `5b2672f` | `PaymentsTest::testScheduledPaymentNeverPostsEarly`, `testDueScheduledPaymentPostsExactlyOnceAtPostingTime` |
| Concurrent posting exactly once | Verified in CI at `5b2672f` | `ConcurrencyTest` (CI sets `FMB_TEST_CONCURRENCY=1`) |
| Insufficient funds, duplicate approval, customer cannot approve | Verified in CI at `5b2672f` | `PaymentsTest::testInsufficientFundsRejectsWithoutPartialChange`, `testDuplicateApprovalIsRejectedAndChargesOnce`, `testCustomerCannotApprove` |
| Schedule rules: weekend and short-reason rejection, business-day calendar | Verified in CI at `5b2672f` (calendar also golden-tested) | `PaymentsTest::testScheduleRejectsWeekendAndShortReasonForLaterDate`, `BusinessCalendarGoldenTest` |
| Admin credit posts immediately in Real-life mode | Verified in CI at `5b2672f` | `PaymentsTest::testAdminCreditPostsImmediatelyInRealLifeMode` |
| Reject declines the whole group | Verified in CI at `5b2672f` | `PaymentsTest::testRejectDeclinesWholeGroup` |
| Admin credit and debit *UI* | Not started | the posting logic exists; no form |
| Bulk approvals (approve several groups at once) | Not started | — |
| Admin queue search and grouped review | Written, not browser-tested | `admin/queue.php` view and `AdminController::queue` |

## 3. Customer features (priority 3)

| Route group | Status |
|---|---|
| Dashboard, account detail, transactions | Written (views exist); not browser-tested |
| Transfers, bill pay, mobile deposit, cards, settings, statements, receipts, linked accounts, products, services, receive, help | Not started |
| Customer-facing product applications | Not started |

## 4. Microdeposit workflow (priority 4)

Not started. Schema (`external_accounts`) is in migration `0002_features.sql`. Original semantics to preserve: two amounts, expiry, attempt limit, verified only on exact match, and no amounts in logs or Telegram.

## 5. Telegram outbox, webhook and approvals (priority 5)

Not started. Schema (`admin_notifications`, `telegram_actions`, `processor_events`) is in migration `0002_features.sql`. Required: private authenticated webhook actions, explicit approval modes, confirmations, opaque expiring callback IDs, replay protection, retries. Nothing will be configured against live Telegram or Stripe without approval.

## 6. Production deployment (priority 6)

Partial. The CI workflow proves the install path under Apache with a fresh MariaDB. Still missing: the cPanel install guide, PHP cron docs, fresh-database setup steps, secure first-admin creation documentation, backup, update, and rollback procedures.

## Dependencies

No Composer packages are used. The app is dependency-free: PDO, OpenSSL, and mbstring only. Documentation of that architecture is still to be written under priority 6.

## Known gaps (as of this checklist)

- The enrollment and history admin views are not written yet. The routes work but cannot be reached from the UI.
- The DB-backed tests (`HistoryServiceTest`, `EnrollmentTest`) have not run locally. They need MariaDB and run in CI only.
- No browser (end-to-end) tests exist yet.
