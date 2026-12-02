# PHP migration: feature-parity checklist

Status key: **Verified** = implemented and covered by a test that runs and passes in CI (named below).
**Verified with exception** = verified, but a difference from the original is listed in section 7.
**Not ported** = deliberately absent in this release (listed in section 7). Nothing here is "ready to host"
until every required line is Verified or carries a listed exception.

Branch `arena/097dfb49-myfmb`. CI evidence, all on the GitHub Actions workflow `.github/workflows/php-migration.yml`:

| Commit | Run | Result |
|---|---|---|
| `17fc2a7` | `46677579652` | Unit/lint and integration (MariaDB 11.4) passed |
| `629e7bd` | `46694643275` | Unit/lint, integration (incl. Telegram, cron, backfill, `RemainingFeaturesTest`), and the clean-install rehearsal passed. Browser flows at this commit predate the new steps. |
| `9769a58` | `46695538971` | Browser flows failed at one new step (one debit card per account). Fixed in the next commit; not a verified pass. |
| `e0526ae` | `46696215126` | **All jobs passed**, including every browser flow (new and existing) |
| `70637a2` | `46697864982` | **All jobs passed**, including every browser flow (the earlier release candidate, before the simulator flows and release artifact were added). |
| `4ed1254` | `46705060602` | Failed at the new release-artifact step (no output, the step exited early). Fixed in the next commit. |
| `83e3a82` | `46705924607` | Failed at the release-artifact step (router and server document root). Fixed in the next commit. |
| `485ef00` | `46706628263` | Artifact login and webhook checks passed; the stylesheet returned 404 because the server document root was the repository root. Fixed in the next commit. |
| `eac9b8d` | `46707504612` | Artifact step passed; browser flows failed at the new simulator ledger step (CI seed flag not passed to the helper). Fixed in the next commit. |
| `22bf49f` | `46708129993` | **All jobs passed**, including every browser flow, the simulator steps (mode selection, confirmation, reject, repeat, customer refusal) with ledger checks, and the release-artifact step. This is the release candidate. |
| `bd86feb` | `46720760340` | Subfolder layout commit. Unit test failed: a folder in `APP_BASE_URL` was not reported while Telegram was off. Fixed next. |
| `44eee9b` | `46721126125` | Unit tests passed on PHP 8.3. Browser flows and subfolder checks failed (simulator not found; a test expected an old cookie name; the CI log folder could not be changed by the runner). Fixed next. |
| `db3e283`, `63412ec`, `5eca40d`, `9d7e254` | `46722162641`, `46723023435`, `46723698027`, `46725063726` | Four fixes in test tooling and diagnostics, one run each. The last run found the real defect: the simulator's view is removed from the release build, so the page returned a 500 under a test environment. |
| **`20771af`** | **`46726330332`** | **All four jobs passed**: unit and lint (PHP 8.3), full suite on PHP 8.2 (subfolder layout, built-in server, MariaDB 11.4), subfolder layout under Apache (PHP 8.3, MariaDB 11.4), and integration with Apache and CLI. **Verified commit for the subfolder layout.** |

| `63838b8`, `dccbf84` | `46735449290`, **`46736153937`** | `46735449290`: the Apache check failed on one storage-path expectation (403 vs 404; both block). Fixed in `dccbf84`. **`dccbf84`, run `46736153937`: all four jobs passed**, with the owner's exact root `.htaccess` (byte-identical copy) under Apache with PHP 8.2 CGI, the `ea-php82` handler mapped as the cPanel server does, and the browser flows on the subfolder. |

| **`94ed4f5`** | **`46745969653`** | **All five jobs passed.** The temporary preflight now takes its token in a POST form only (never in a URL). Its test checks the server log for the token, excluding one deliberate probe. Guide order: preflight before the application upload. |
| **`a593276`** | **`46741367358`** | **All five jobs passed.** New: a MySQL 8.0.46 job (PHP 8.2 CLI, migrations twice, the first-administrator refusals, integration suite, clean-install rehearsal, one-time setup runner, temporary preflight page). The MariaDB integration job also runs the setup runner check. |

**Verified commit for the no-Terminal preflight (token in a form, not a URL): `94ed4f5`, run `46745969653`.** Earlier: `a593276`, run `46741367358`, MySQL 8.0.46 job. The later commits change documentation only.

**Verified commit for the subfolder layout and the owner's root `.htaccess`: `dccbf84`, run `46736153937`.** The later commits change documentation only.

Release candidate verified: `22bf49f`, run `46708129993`. The record commit after it changes documentation only, and the workflow's path filter does not rerun CI for documentation-only commits.

Test commands: `php php/tests/run.php` (unit), `bash php/tests/require-tests.sh` (unit, fails if a required test is
missing or skipped), `bash php/tests/require-tests.sh --integration` (MariaDB), `bash php/tests/rehearsal/clean-install.sh`
(empty database, CI only), `node flows.mjs` in `php/tests/browser` (headless Chrome, CI only).

## 1. Automatic history (priority 1)

| Item | Original reference | Status | Verification |
|---|---|---|---|
| Deterministic 2023–2026 generator (1,784 events per fictional key) | `src/lib/history.ts` `generateUserHistory` | Verified | `HistoryGoldenTest::testFullHistoryAndSummaryMatchOriginal` (event by event) |
| Reconciliation summary | `history.ts` `HistorySummary` | Verified | same test |
| Continuation generator (two windows to 2026-12-01 and 2027-02-15) | `history-continue.ts` | Verified | `HistoryGoldenTest::testContinuationWindowsMatchOriginal` |
| Product-history generator (10 codes, 2,985 events) | `product-history.ts` | Verified | `HistoryGoldenTest::testProductHistoryMatchesOriginal` |
| Include standard history on enrollment approval | `history.ts` `applyUserHistory`, `review-service.ts` | Verified | `HistoryServiceTest::testIncludeHistoryMatchesOriginalReconciliation`, `EnrollmentTest::testApproveWithIncludeAddsStandardHistory`; browser: include approval |
| "None" choice creates no accounts | `review-service.ts` | Verified | `EnrollmentTest::testApproveWithoutHistoryCreatesNoAccounts`; browser |
| Choice required before approval; decision taken once | `review-service.ts` | Verified | `EnrollmentTest::testHistoryChoiceIsRequiredAndDecisionIsTakenOnce`; browser: refusal without a choice |
| Reject marks pending activity rejected | `review-service.ts` | Verified | `EnrollmentTest::testRejectMarksPendingActivityRejected`; browser |
| Continuation on dashboard load, idempotent, row-locked | `history-continue.ts` `continueUserHistory` | Verified | `HistoryServiceTest::testContinuationMatchesOriginalWindowsAndIsIdempotent` |
| Continuation skips discretionary debits below the $5,000 checking floor | `history-continue.ts` | Verified | `CheckingFloorTest` (7 cases) |
| Continuation never touches customer rows | `history-continue.ts` | Verified | `HistoryServiceTest::testCustomerRowsAreNeverTouched` |
| Pause and resume history per customer (admin; actor and time recorded) | `admin-actions.ts` | Verified | `HistoryServiceTest::testPausedHistoryIsNotContinued`; browser: pause and resume |
| Extra product accounts continue from their own opening | `history-continue.ts` | Verified | `HistoryServiceTest::testExtraProductAccountContinuesFromItsOwnOpening` |
| Fictional labelling (banner, Simulated badges, statement banner) | demo notice | Verified | browser: fictional banner, Simulated badge, statement |
| Volume: one customer's history fits PHP limits | n/a (new measurement) | Verified (measured) | 1,784 events generated in about 133 ms, peak about 4 MB PHP memory (a measurement script outside the repository; not a CI test) |
| Backfill for existing customers, non-destructive | `scripts/backfill-history.ts` | Verified with exception | `BackfillTest` (5 cases: idempotence, skip with activity, ledger invariant, rollback of partial work, nested savepoints); clean-install rehearsal dry run. See section 7. |

## 2. Payments (priority 2)

| Item | Status | Verification |
|---|---|---|
| Normal and Real-life approval modes; switching to Normal never posts approved schedules | Verified | `PaymentsTest::testNormalModePostsImmediatelyOnApproval`, `testSwitchingToNormalNeverPostsAlreadyApprovedSchedules` |
| Real-life scheduling holds funds without moving the balance | Verified | `PaymentsTest::testRealLifeModeSchedulesWithoutMovingBalanceAndHoldsFunds` |
| Scheduled payment never posts early; due payment posts exactly once | Verified | `PaymentsTest::testScheduledPaymentNeverPostsEarly`, `testDueScheduledPaymentPostsExactlyOnceAtPostingTime` |
| Scheduled posting runs from the cPanel cron command | Verified | `CronWorkerTest::testWorkerPostsOnlyDuePaymentsAndNeverEarly` runs `bin/worker.php` in a child process; CI step "Worker CLI runs safely" runs it twice and checks the overlapping-run lock |
| Concurrent posting exactly once | Verified | `ConcurrencyTest::testParallelWorkersPostEachPaymentExactlyOnce` (CI sets `FMB_TEST_CONCURRENCY=1`) |
| Insufficient funds, duplicate approval, customer cannot approve | Verified | `PaymentsTest::testInsufficientFundsRejectsWithoutPartialChange`, `testDuplicateApprovalIsRejectedAndChargesOnce`, `testCustomerCannotApprove` |
| Schedule rules (weekend, short reason, business-day calendar) | Verified | `PaymentsTest::testScheduleRejectsWeekendAndShortReasonForLaterDate`, `BusinessCalendarGoldenTest` |
| Admin credit (single or bulk), posts immediately in Real-life mode | Verified | `AdminCreditsTest` (9 cases); browser: credit queue, bulk approval, bulk decline |
| Reject declines the whole group | Verified | `PaymentsTest::testRejectDeclinesWholeGroup` |
| Admin debit | Not in original | No admin debit was added |

## 3. Customer features (priority 3)

| Route group | Status | Verification |
|---|---|---|
| Dashboard, account detail, transactions | Verified (dashboard, transactions); account detail not browser-tested | browser: dashboard, transactions, declined credit label |
| Transfers between own accounts | Verified | `TransfersTest` (6 cases); browser: transfer and overdraft refusal |
| Bill pay (saved billers, approval, Normal and Real-life posting) | Verified | `BillPayTest` (9 cases); browser: Normal, Real-life, schedule kept after switching modes |
| Cards: freeze and unfreeze, daily limit | Verified | `ServicesTest`; browser: freeze, unfreeze, limit |
| Debit card issuance (on approval of a product application, one per account) | Verified | `RemainingFeaturesTest::testDebitCardIssuedOnApprovalAndOneCardPerAccount`; browser: debit card applied on a new checking account, approved, card listed |
| Settings: profile, Username / User ID, passcode change | Verified | `ServicesTest`; browser: profile, username, wrong code refused, passcode changed |
| Transaction receipts | Verified | browser: receipt opens |
| Linked accounts: manual entry (last four digits only), simulated microdeposit verification, withdrawal to a verified destination | Verified with exception | `RemainingFeaturesTest::testVerificationAcceptsEitherOrderAndStoresOnlyLastFour`, `testFiveWrongAnswersLockTheChallenge`, `testWithdrawalWaitsForApprovalAndNeedsVerifiedDestination`; browser: add, admin starts verification and shows amounts, wrong amounts refused, correct amounts verify, withdrawal waits and posts after approval. See section 7 (no Plaid). |
| Mobile check deposit (amount and check number only) | Verified with exception | `RemainingFeaturesTest::testMobileDepositIsCappedAndPostsOnlyWhenApproved`; browser: $5,000 cap refused, submission waits for approval, approval posts. **Submitting the form does not deposit a check.** No check image is captured, uploaded or read (section 7). |
| Customer product applications (accounts and debit card) | Verified | `RemainingFeaturesTest`, `ProductApplications`; browser: savings and Business Checking applied, approved, debit card applied and approved |
| Plaid linking | Not ported | Plaid controls are hidden and the page contains no Plaid text (browser assertion). No Plaid parity is claimed. |

## 4. Microdeposit workflow (priority 4)

Verified: either order verifies, five wrong attempts lock the challenge, seven-day expiry refuses and can be reissued,
per-user limit, amounts never written to the audit log or to Telegram. The administrator sees the two amounts on the
queue while the challenge is in progress so they can share them with the customer (the original did the same on its
admin page). Deliberate deviation from the original: the original counts mismatches but never enforces a limit; the port enforces five.

## 5. Telegram outbox, webhook and approvals (priority 5)

| Item | Status | Verification |
|---|---|---|
| Delivery defaults to `off`; nothing is sent or recorded as sent | Verified | `TelegramConfigTest::testDefaultsAreOffAndProduction`, `TelegramOutboxTest::testOffDeliversNothing`, `CronWorkerTest::testWorkerSendsNoNotificationWhileTelegramIsOff` |
| Mock mode only in `FMB_ENVIRONMENT=development` or `test`; production rejects it | Verified | `TelegramConfigTest::testMockOnlyInDevelopmentOrTest`, `testMockWithIncompleteSettingsIsInvalidNeverMock`. Simulator routes (`/dev/telegram`, `/dev/telegram/press`) require mock mode and an administrator (`requireSimulator`); browser: a customer is refused the simulator, the webhook is closed in mock mode. The production 404 on the simulator itself is by code, not a browser test. |
| Live mode only with complete, validated server-side settings; otherwise `invalid`, never mock | Verified | `TelegramConfigTest::testLiveRequiresEverySettingAndNeverDowngrades`, `testMockWithIncompleteSettingsIsInvalidNeverMock`, `TelegramOutboxTest::testInvalidConfigurationSendsNothingAndNeverFallsBackToMock` |
| Problem codes shown to the administrator, never secret values | Verified | `TelegramConfigTest::testProblemsNameCodesOnly`; `/admin/telegram` shows codes |
| Webhook: secret header must match exactly (32+ characters), live mode only | Verified | `TelegramConfigTest::testWebhookSecretMustMatchExactly`, `TelegramOutboxTest::testWebhookIgnoresStrangersAndGroups`; browser: webhook returns 404 in mock mode |
| Strict private-admin identity (configured user ID, private chat, active admin) | Verified | `TelegramConfigTest::testOnlyTheConfiguredAdministratorIsTrusted`, `TelegramOutboxTest::testWebhookAnswersTheConfiguredAdministrator`, `testWebhookIgnoresStrangersAndGroups` |
| Outbox retries with backoff, stops at 12 attempts and marks `FAILED` | Verified | `TelegramOutboxTest::testLiveFailureBacksOffThenDelivers`, `testRetriesStopAfterTheMaximum` |
| Callbacks: 43-character random IDs, 24-hour expiry, single use | Verified | `TelegramOutboxTest::testExpiredCallbackDoesNothing`, `testReplayedCallbackDoesNothingTheSecondTime`, `testStaleCallbackDoesNothing`, `testInvalidCallbackFormatIsIgnored` |
| Duplicate updates do nothing twice | Verified | `TelegramOutboxTest::testDuplicateUpdatesDoNothingTwice` |
| Concurrent button presses act once | Verified | `TelegramOutboxTest::testConcurrentPressesActOnce` (CI sets `FMB_TEST_CONCURRENCY=1`) |
| Approval needs an explicit mode and a separate confirmation | Verified | `TelegramOutboxTest::testApprovalWithoutAnExplicitModeIsRefused`, `testModeChoiceNeedsSeparateConfirmation` |
| Notifications name no customer | Verified | `TelegramOutboxTest::testNotificationTextNamesNoCustomer` |
| Simulated notifications recorded as `MOCK_SENT`, produced by the cron command | Verified | `CronWorkerTest::testWorkerRecordsSimulatedNotificationsOnlyInMockMode`; CI step "Enable the Telegram simulator" checks at least one `MOCK_SENT` row after `bin/worker.php` |
| Simulator page and administrator outbox page | Verified (browser) | browser: outbox shows mode `mock` and `MOCK_SENT` rows; simulator banner and rows |
| Live delivery to the Telegram Bot API | **Not verified** | No live bot, token, or network route to `api.telegram.org` exists in CI. Live transport is unexercised and must be tested by the operator before enabling (section 7). |

Simulator button presses are covered in two places. Integration tests call the same `Webhook::handle` path. The browser flows
press the simulator's real buttons (`POST /dev/telegram/press`) for three mobile deposits, each approved, scheduled or
rejected through the server's mode selection and confirmation steps (`flows.mjs`, steps "simulator: ..."):

| Press sequence | Ledger assertion (read from the database by `tests/browser/ledger.php`) |
|---|---|
| Approve → Normal mode → Confirm | balance rises by exactly the deposit; leg `COMPLETED` and posted; a repeated Approve reports "already reviewed" and changes nothing |
| Approve → Real-life mode → chosen date → Confirm scheduled approval | balance unchanged; leg `PROCESSING` with a scheduled date |
| Reject → Confirm rejection | balance unchanged; leg `REJECTED` |
| A customer's press of the same route | refused (status other than 200) |

The notifications come from `bin/worker.php` (run by the flow), not from a fixture.

## 6. Production deployment (priority 6)

| Item | Status | Verification |
|---|---|---|
| Install path under Apache with a fresh MariaDB | Verified | CI "Create a fresh schema", "Configure Apache", "HTTP smoke tests" |
| Clean-install rehearsal on an empty database | Verified | `php/tests/rehearsal/clean-install.sh` in CI (`629e7bd`, run `46694643275`): status, migrate, re-migrate, tables, first admin, second admin refused, worker, backfill dry run, empty state. Refuses any database whose name does not end in `_ci`. |
| First-admin creation (refuses weak or mismatched passwords; one time) | Verified | CI "First-administrator setup refuses weak input" |
| Cron command for posting and notifications | Verified | `CronWorkerTest`; CI worker step |
| Install guide | Written, operator to follow | `docs/cpanel-deployment.md` (migrations 0001–0004, backfill, cron, Telegram settings) |
| Backup, update and rollback procedures | Written in the install guide | Not tested on a real host |
| Release folder built from a commit, with a verifier that rejects tests, tools, fixtures, development pages, databases, backups and secrets | `php/tools/build-release.sh`, `php/tools/verify-release.sh` | CI step "Release artifact builds from the commit…": builds from `HEAD`, verifies, serves the folder with the built-in PHP server, and checks that the simulator and the webhook are not served |
| Upload layout: document root is `fmb-app/public`; code, config and storage are outside it | `docs/cpanel-deployment.md` section 1 | Checked by the CI artifact step (the served folder is the release layout). Not checked on a real cPanel host: preflight in section 0 is required. |

## 6a. Visual parity by route (CI, desktop 1440×900 and mobile 390×844)

Each route is compared against the original Next.js app, signed in as the same seeded test customer or admin
(`php/tests/parity/`). A route passes only if its title, controls, seeded values, text and pixels match within
0.05% of pixels. Results below are from the last CI runs on the stated commit. Anything not listed was not checked.

| Route | Desktop | Mobile | Last checked | Open differences |
|---|---|---|---|---|
| `/login` | pass | pass | `5672748` and `aa8bd3a` | none |
| `/signup` | pass | pass | `5672748` and `aa8bd3a` | none |
| `/dashboard` | pass | pass | `5672748` and `aa8bd3a` | none |
| `/transactions` | pass | pass | `5672748` | none |
| `/transfer` | pass | fail | `5672748` and `aa8bd3a` | mobile bottom bar (shared shell) |
| `/transfer?tab=withdraw` | pass | fail | `5672748` and `aa8bd3a` | mobile bottom bar |
| `/transfer?tab=transfer` | pass | not reported | `5672748` and `aa8bd3a` | mobile not in report |
| `/transfer?tab=deposit` | not reported | fail | `aa8bd3a` | mobile bottom bar (0.074%) |
| `/transfer?tab=send`, `/transfer?tab=bogus` | not reported | not reported | — | not in the last reports; not claimed |
| `/receive` | fail | fail | `aa8bd3a` | 16 px vertical offset in the request form; not claimed as parity |
| `/bill-pay` | fail | not reported | `aa8bd3a` | payments and billers layout |
| `/cards` | fail | fail | `aa8bd3a` | card tiles and limit form layout |
| `/statements` | fail | fail | `5672748` and `aa8bd3a` | layout; PHP has a "Simulated" note (disclosure, section 7) |
| `/mobile-deposit` | fail | not reported | `aa8bd3a` | original check-image controls cannot be ported; section 7 |
| `/linked-accounts` | fail | fail | `5672748` and `aa8bd3a` | Plaid not ported; manual entry only (section 7) |
| `/products`, `/settings`, `/services`, `/help`, `/statements/{month}`, receipts, `/admin` | not verified | not verified | — | not in the current CI contract; not claimed |

"not reported" means the route was not listed as passing or failing in that CI report, because the report was truncated.
Such rows are not claimed as passing.

Notes:
- The mobile bottom bar difference appears on the signed-in transfer routes and is part of the shared shell. It is
  listed in the table rows above and is being reviewed in the shell stage.
- `/receive` renders with the correct title in `aa8bd3a`. Its pixel layout still differs, so it is not claimed as parity.
- The "Simulated" text is a separate disclosure question. It is not part of the layout work and does not block it.
- The CI report was truncated by GitHub's annotation limits in earlier runs. The report now uses 8 notices, which still
  leaves some routes out. Rows marked "not reported" need a run with a narrower `PARITY_ONLY` list to verify.

## 7. Exceptions and differences from the original

These are intentional, documented differences. None is hidden.

- **Backfill is non-destructive (intentional difference).** The original `scripts/backfill-history.ts --apply` ran
  `applyUserHistory(..., { force: true })` for every matched user, which **replaces** each user's transaction history.
  The PHP tool never replaces or deletes activity. It processes customers only (by default; `--email=` also limits to a customer).
  It adds the generated history only where a customer has no completed activity, and reports the rest as `SKIP_HAS_ACTIVITY`.
  Each customer is written in one transaction, so a failure rolls that customer back completely, and the command exits 1 if any customer failed.
  The dry run is the default. No `--apply` has been run on any live database.
- **Backfill batching.** The port does not batch by 400 rows. One customer is about 1,784 events, measured at about
  133 ms and about 4 MB of PHP memory, and is written in one transaction, which is well inside the expected limits.
- **Mobile deposit does not deposit a check.** The original form asks for front and back check images in the browser.
  The port records only the amount and check number, labels the form Simulated, and says so on the page. Balances change
  only after an administrator approves the deposit.
- **Linked accounts are manual entry only.** The original's Plaid linking is not ported. The PHP schema has no `linked_banks`
  table, and the Plaid controls are hidden. The original enables Plaid only when `PLAID_CLIENT_ID`, `PLAID_SECRET`
  and `PLAID_ENV=sandbox` are set. This is an accepted scope reduction for a fresh installation. No Plaid parity is claimed.
- **Telegram gating differs from the original.** The original runs mock mode only when `LOCAL_WORKFLOW_TEST_MODE=true`, the
  SQLite provider, and no `NETLIFY` variable. The PHP port does not copy those restrictions. It uses `TELEGRAM_MODE` (`off`,
  `mock`, `live`) with `FMB_ENVIRONMENT` (`production` by default). Mock needs `development` or `test`. Live needs every
  live setting, or the mode is `invalid` and nothing is sent. Live is never replaced by mock.
- **Live Telegram delivery is unverified.** CI has no bot token or route to `api.telegram.org`. The webhook must be
  registered by the operator with the secret token. Do not enable live delivery until that is done on the live host.
- **Microdeposit amounts are visible to the administrator while a challenge is in progress.** They are not written to the
  audit log or to Telegram. The original showed them the same way on its admin page.
- **Browser flows read text via `textContent`** (badges are CSS-uppercased).
- **Statements.** Statement reconciliation is verified in the browser for September 2026 only. Statement views have no integration test of their own.
- **Card issuing.** There is no separate card-issuing action. Cards come only from approved debit card applications, as in the original.
- **Debit card rule.** One debit card per checking account. An account that already has one must be refused, and that refusal is
  enforced on the server. The browser flow therefore issues the card on a new Business Checking account.
- **The DB-backed and browser tests run only in CI.** This sandbox has no MariaDB or Chrome.

## 8. Not done in this release

- Stripe.
- Plaid (see section 7).
- Live Telegram delivery against the real Bot API (see section 7).
- Deployment to a host, DNS change, live webhook registration, and any change to the original production database. These are operator steps and were not performed.
