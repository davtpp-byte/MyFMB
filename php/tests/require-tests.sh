#!/bin/bash
# Runs the unit suite and fails unless every required test reports "ok".
# The total "N passed" count alone cannot prove the differential golden tests ran; this does.
#   Usage: bash php/tests/require-tests.sh [--integration]
set -u
cd "$(dirname "$0")/../.." || exit 1
mode=${1:-}
out=$(mktemp)
php php/tests/run.php $mode > "$out" 2>&1
rc=$?
cat "$out"
if [ "$rc" -ne 0 ]; then
  echo "require-tests: the suite failed (exit $rc)" >&2
  exit 1
fi

if [ -z "$mode" ]; then
  required=(
    'FmbTest\HistoryGoldenTest::testFullHistoryAndSummaryMatchOriginal'
    'FmbTest\HistoryGoldenTest::testContinuationWindowsMatchOriginal'
    'FmbTest\HistoryGoldenTest::testProductHistoryMatchesOriginal'
    'FmbTest\CheckingFloorTest::testDebitBelowFloorIsSkippedAndDoesNotMoveBalance'
    'FmbTest\CheckingFloorTest::testOriginalHistoryTriggersNoFloorSkips'
  )
else
  required=(
    'FmbTest\AdminCreditsTest::testSingleCreditIsPendingUntilApprovedThenPostsOnce'
    'FmbTest\AdminCreditsTest::testBulkCreditTargetsEachApprovedCustomersFirstCheckingOnly'
    'FmbTest\PaymentsTest::testNormalModePostsImmediatelyOnApproval'
    'FmbTest\TransfersTest::testTransferMovesMoneyAndWritesBothCompletedLegs'
    'FmbTest\TransfersTest::testInsufficientFundsChangesNothing'
    'FmbTest\BillPayTest::testRealLifeApprovalSchedulesAndHoldsFunds'
    'FmbTest\ServicesTest::testFreezeAndUnfreezeOwnCard'
    'FmbTest\ServicesTest::testPasscodeChangeNeedsCurrentPasscodeAndAuthenticatorCode'
    'FmbTest\ServicesTest::testFiveWrongCodesLockPasscodeChanges'
    'FmbTest\ServicesTest::testUsernameIsClaimedOnceAndFollowsTheRules'
    'FmbTest\RemainingFeaturesTest::testVerificationAcceptsEitherOrderAndStoresOnlyLastFour'
    'FmbTest\RemainingFeaturesTest::testFiveWrongAnswersLockTheChallenge'
    'FmbTest\RemainingFeaturesTest::testWithdrawalWaitsForApprovalAndNeedsVerifiedDestination'
    'FmbTest\RemainingFeaturesTest::testMobileDepositIsCappedAndPostsOnlyWhenApproved'
    'FmbTest\RemainingFeaturesTest::testDebitCardIssuedOnApprovalAndOneCardPerAccount'
  )
fi

missing=0
for name in "${required[@]}"; do
  if ! grep -qF "  ok   ${name}" "$out"; then
    echo "require-tests: required test did not pass: ${name}" >&2
    missing=1
  fi
done
# A skipped required test is a failure too, so skips cannot hide a missing check.
if grep -qE '^  skip ' "$out"; then
  echo "require-tests: a test was skipped; skips are not allowed in CI" >&2
  missing=1
fi
rm -f "$out"
exit $missing
