# Requirement-to-test evidence: hold review findings and the Task C packages

Code tip for the packages: `390d9126f2d996b934bc7e5162e625a50bc4b89e`. Code package `fmb-increment-code.zip` SHA-256 `c4bca768f8b0fe4ef77fe8b0f83c341c462451ee94cbfc51638881a6a3ae4cef`. Migration package `fmb-migration-0006.zip` SHA-256 `b4ca8be53b45e18afcd82ed6210aa1f11546bdaaf5b69b568267514386bed80d`.

Test names below are the exact method names. Each one is listed in `php/tests/require-tests.sh`, which fails CI if a listed test is missing or does not report `ok`. The CI result column is filled from the workflow run for the code tip.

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

- Code package: 19 deployable files, built from `407b24f` (the installed increment) to `390d9126f2d996b934bc7e5162e625a50bc4b89e`, with `EXCLUDE_MIGRATIONS=1`. The build refuses deletions and migrations. The four live Telegram files are in it; `HttpTransport.php` changes one comment line only.
- Migration package: `0006_account_outgoing_holds.sql`, additive, empty table, unchanged in this round.
- Install simulation (CI): PHP migration checks run 51442389433 at 390d912: unit and lint (8.3) success; full suite 8.2 success (incl. browser flows); integration Apache/CLI success (incl. install simulation and browser flows); integration MySQL 8.0 success; subfolder Apache failed at the maintenance-gate step only (install document; fixed in the document commit). Visual parity runs 51442382300 and 51442389425 success..
- Maintenance gate, subfolder layout, browser flows, unit and integration suites: the workflow jobs listed in the CI run.
- Visual parity (original vs PHP, desktop 1440x900 and mobile 390x844) is a separate workflow; see the CI run text.

## E. Tests registered in this round

`AccountHoldsTest`: seven new tests (of its 17), `AccountHoldsConcurrencyTest`: two (new file), `AdminOperationsTest`: one new (of its 13). `HoldNoticesTest` (unit, new file): three tests; every hold code returned by `AccountHolds.php` and the admin controller has notice text. Each is registered in `php/tests/require-tests.sh` (unit list for `HoldNoticesTest`, integration list for the others); the registered names were checked against the methods in the files.
