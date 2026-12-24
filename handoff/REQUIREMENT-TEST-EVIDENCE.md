# Requirement-to-test evidence: hold review findings and the Task C packages

Code tip for the packages: `4ac1b3537d0910f388d2527f2b58259b9c7bc5dc`. Code package `fmb-increment-code.zip` SHA-256 `c6cdecc8da1a609c9747d64105c571d2a39792d1ec48da3fe5d728f2b6f1754f`. The hashes of both ZIPs and both documents are in `handoff/SHA256SUMS.txt`. Migration package `fmb-migration-0006.zip` SHA-256 `b4ca8be53b45e18afcd82ed6210aa1f11546bdaaf5b69b568267514386bed80d`.

Test names below are the exact method names. Each one is listed in `php/tests/require-tests.sh`, which fails CI if a listed test is missing or does not report `ok`. CI results are in section D and refer to the code tip `4ac1b35`.

## A. Direct package review findings

| # | Requirement | Implementation | Tests | Layer |
|---|---|---|---|---|
| 1 | Overdue scheduled-debit warning and acknowledgment before hold release | `AccountHolds::release` refuses with `hold-overdue-ack` unless the acknowledgment is ticked and the displayed id set equals the overdue set, checked under the account lock. The release form shows each overdue debit (id, amount, due date). | `AccountHoldsTest::testReleaseRefusesWithoutAcknowledgmentWhenScheduledDebitsAreOverdue`; `AccountHoldsTest::testOverdueAcknowledgmentIsBoundToTheDisplayedSet`; `AccountHoldsConcurrencyTest::testReleaseWaitsForTheAccountLockAndRefusesAnOverdueDebitCommittedMeanwhile` | Integration; two-process |
| 2 | Active temporary MFA lockouts enforced for hold placement and release; administrator eligibility revalidated during the change | `AccountHolds::administratorGate` locks the administrator row, re-checks role, approval, lock, MFA state and `mfa_locked_until`, then runs step-up, all in the change's transaction. | `AccountHoldsTest::testTemporaryMfaLockoutStopsPlacingAndReleasingHolds`; `AccountHoldsTest::testAdministratorWhoIsNoLongerEligibleCannotChangeHolds`; `AccountHoldsConcurrencyTest::testPlacementWaitsForTheAdministratorRowAndSeesALockoutCommittedMeanwhile` | Integration; two-process |
| 3 | All-accounts confirmation bound to the displayed account set; refuse and reconfirm if it changes | The preview sends `accountSet`. `AccountHolds::place` refuses `hold-accounts-changed` when the current set differs, and places nothing. A missing set is refused. | `AccountHoldsTest::testAllScopeRefusesWhenTheAccountSetChangedAfterThePreview`; `AccountHoldsTest::testAllScopeWithoutAnAccountSetIsRefused`; `AccountHoldsTest::testAllAccountsScopeAppliesOnlyToExistingAccounts` | Integration |
| 4 | Held-account identification and each applicable customer-visible reason | `AccountHolds::customerNotices` returns every held account (name, last four digits, its own reason). The banner shows one notice per account; the admin list shows each held account's reason. | `AccountHoldsTest::testCustomerSeesEveryHeldAccountWithItsOwnReason` | Integration |
| 5 | Customer and account relationship validated server-side in bulk deletion | `AdminOps::deleteActivities` takes the page's customer id and checks, under the account lock, that the account belongs to that customer. The controller passes the posted customer id. | `AdminOperationsTest::testActivityDeleteRefusesAnAccountThatBelongsToAnotherCustomer`; `AdminOperationsTest` batch tests (existing) | Integration |
| 6 | Install document for the current live baseline; only the new migration applied after preflight; maintenance kept on during rollback; no exposure of holds to code that ignores them | `INSTALL-INCREMENT.md` (replaced). The simulation builds the live baseline from commits, runs the preflight, applies `0006` as the document says, installs the package file by file, and tests the installed copy. | `php/tests/rehearsal/install-current-baseline.sh` (CI step "Install simulation of the current live baseline"); `php/tests/rehearsal/migration-0006.sh` | CI simulation |

## B. Concurrency coverage

Two-process tests: the parent holds a row lock on its own database connection, starts a child process (`php/tests/Integration/hold-child.php`) that needs the same row, confirms the child is waiting, changes the state and commits, and then reads the child's result.

- `AccountHoldsConcurrencyTest::testReleaseWaitsForTheAccountLockAndRefusesAnOverdueDebitCommittedMeanwhile`
- `AccountHoldsConcurrencyTest::testPlacementWaitsForTheAdministratorRowAndSeesALockoutCommittedMeanwhile`

Single-process tests cover the same decisions on committed state, for example the stale-set tests in section A.

Existing concurrency and ordering coverage from earlier work (still registered): the Feature 2 hold tests on every debit path and the scheduled-debit test in `AccountHoldsTest`, and the Feature 1 batch refusal tests in `AdminOperationsTest` and `AdminWriteRefusalTest`.

Race tests added in this release (both are two-process, against one database; `PostingRaceTest` also uses the exact-balance and atomicity checks):

- `PostingRaceTest::testPostingFirstThenHoldLeavesThePostedDebitAndAnActiveHold`, `PostingRaceTest::testHoldFirstThenPostingRefusesTheDebitAtomically`: hold placement vs. payment approval, both orders.
- `PostingRaceTest::testDeletingALinkedPairFirstThenPostingLeavesTheExpectedBalances`, `PostingRaceTest::testPostingThenDeletingALinkedPairLeavesTheSameBalances`: linked-pair bulk deletion vs. posting on the partner account, both orders.

The process helper is `php/tests/Integration/ChildProcess.php`. It waits for a `LOCK WAIT` in `information_schema.innodb_trx` before the parent changes state.

## C. Browser coverage

The browser flows (`php/tests/browser/flows.mjs`) run in CI on the subfolder layout under Apache (PHP 8.2 CGI and CLI servers). The hold and bulk-delete steps added in this change are:

- administrator places a single-account hold (desktop); the held state and reason show;
- the customer sees the hold, its reason, and that credits are still accepted (desktop);
- phone width: the customer banner and the administrator hold section fit without sideways scrolling;
- phone width: the administrator releases the hold with a remark; the banner clears for the customer;
- bulk delete (desktop): submit disabled with nothing selected, the count follows the boxes, the two chosen entries are removed (checked by their transaction IDs);
- bulk delete (desktop): a selection with an entry no longer on the account is refused as a whole;
- bulk delete (phone): the list fits, two entries are selected and removed (checked by ID);
- customer refusal of the administrators section; the administrators list; promotion with a wrong password is refused.

The browser steps do **not** cover the overdue-acknowledgment refusal, the all-accounts set-change refusal, or the lockout refusal of holds. Those are covered only by the integration tests in section A (and the concurrency tests in section B). They are not browser-tested.

## D. Packages, install simulation, and CI
- Code package: 19 deployable files, built from `407b24f` (the installed increment) to `4ac1b3537d0910f388d2527f2b58259b9c7bc5dc`, with `EXCLUDE_MIGRATIONS=1`. The build refuses deletions and migrations. Only two entries differ from the `390d912` package: `HttpTransport.php` (now the loader) and `Transport.php` (now the interface and the cURL sender), which are the supplied host layout.
- Migration package: `0006_account_outgoing_holds.sql`, additive, empty table. Unchanged in this release; `fmb-migration-0006.zip` SHA-256 `b4ca8be53b45e18afcd82ed6210aa1f11546bdaaf5b69b568267514386bed80d`.
- Telegram layout: the four live files are the host's supplied bytes (`php/tests/fixtures/live-telegram`, `SHA256SUMS`). `TelegramNotificationsOnlyTest::testTheReleaseCarriesTheSuppliedHotfixBytes` fails if the release copies differ. `install-current-baseline.sh` builds the baseline from the same fixtures.
- CI on `4ac1b35` (all success): "PHP migration checks" runs `51467034198` (push) and `51467041167` (pull request), covering unit and lint (8.3), full suite (8.2, subfolder layout, built-in server), integration on MySQL 8.0.46, integration Apache and CLI (with the install simulation and browser flows), and subfolder layout under Apache (with the maintenance-gate check). "Visual parity (original vs PHP)" runs `51467034209` (push) and `51467041170` (pull request), success.
- Earlier, the subfolder job on `390d912` failed only because the install document did not yet carry the gate block. The gate block is now present and checked.

## E. Tests registered in this round

`AccountHoldsTest`: seven new tests (of its 17), `AccountHoldsConcurrencyTest`: two (new file), `AdminOperationsTest`: one new (of its 13). `PostingRaceTest` (integration, new file): four tests. `TelegramNotificationsOnlyTest` (unit): two new tests (loader layout, supplied bytes). `HoldNoticesTest` (unit, new file): three tests; every hold code returned by `AccountHolds.php` and the admin controller has notice text. Each is registered in `php/tests/require-tests.sh` (unit list for `HoldNoticesTest`, integration list for the others); the registered names were checked against the methods in the files.
