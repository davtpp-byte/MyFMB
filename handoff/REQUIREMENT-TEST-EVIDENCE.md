# Requirement-to-test evidence: hold review findings and the Task C packages

Code tip for the packages: `c5166568306e5467d25bfadb5807dce3cbeb6105`. Code package `fmb-increment-code.zip` SHA-256 `999e7acaa310ba9df5e29e695a45aeb94d988ed7f5ab1225e9fc2c499b35374c`. Migration package `fmb-migration-0006.zip` SHA-256 `8151687a714e6a6d4a8c8f6e763fb834097bbace255e99cf6cc5ac576e8c6b7e`.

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

The browser flows (`php/tests/browser/flows.mjs`) run on the subfolder layout under Apache and PHP 8.2 in CI. They cover the administrator and customer paths registered before this change, and the Telegram simulator steps (approval in the queue, no Approve or Reject buttons in notifications). **This change does not add browser steps for the new hold screens** (the overdue acknowledgment, the multi-reason banner and the account-set refusal). Those are covered by the integration tests above, not by a browser step. This is an open gap, not a passing check.

## D. Packages, install simulation, and CI

- Code package: 39 files, built from `f4e0384` to `c5166568306e5467d25bfadb5807dce3cbeb6105`. The build refuses deletions and migrations (`EXCLUDE_MIGRATIONS=1`).
- Migration package: `0006_account_outgoing_holds.sql`, additive, empty table, unchanged in this round.
- Install simulation (CI): CI run 51430717857 on c5166568306e5467d25bfadb5807dce3cbeb6105: all five PHP jobs success (Unit tests and lint, Full suite PHP 8.2, Integration Apache and CLI, Subfolder layout under Apache, Integration MySQL 8.0); visual parity run 51430717914 success.
- Maintenance gate, subfolder layout, browser flows, unit and integration suites: the workflow jobs listed in the CI run.

## E. Tests registered in this round

`AccountHoldsTest`: seven new tests (of its 17), `AccountHoldsConcurrencyTest`: two (new file), `AdminOperationsTest`: one new (of its 13). Each is registered in `php/tests/require-tests.sh`; the registered names were checked against the methods in the files.
