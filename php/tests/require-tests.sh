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
    'FmbTest\TelegramNotificationsOnlyTest::testTheLiveWebhookNeverCallsTheActionHandler'
    'FmbTest\TelegramNotificationsOnlyTest::testOutgoingMessagesHaveNoCallbackButtons'
    'FmbTest\TelegramNotificationsOnlyTest::testTheRealSenderUsesCurlAndNoUrlWrappers'
    'FmbTest\TelegramNotificationsOnlyTest::testTheSenderClassLoadsFromItsOwnFileWithUrlWrappersOff'
    'FmbTest\TelegramConfigTest::testLiveRequiresEverySettingAndNeverDowngrades'
    'FmbTest\TelegramConfigTest::testMockOnlyInDevelopmentOrTest'
    'FmbTest\TelegramConfigTest::testWebhookSecretMustMatchExactly'
    'FmbTest\TelegramConfigTest::testDefaultsAreOffAndProduction'
    'FmbTest\TelegramConfigTest::testUnknownEnvironmentIsTreatedAsProduction'
    'FmbTest\TelegramConfigTest::testUnknownModeIsInvalidNotOff'
    'FmbTest\TelegramConfigTest::testMockWithIncompleteSettingsIsInvalidNeverMock'
    'FmbTest\TelegramConfigTest::testProblemsNameCodesOnly'
    'FmbTest\TelegramRegistrationTest::testEndpointIsDerivedFromTheInstalledConfiguration'
    'FmbTest\TelegramRegistrationTest::testEndpointRefusesFolderInOriginInsecureOriginAndBadFolder'
    'FmbTest\TelegramRegistrationTest::testPreflightNamesCodesAndNeverValues'
    'FmbTest\TelegramRegistrationTest::testQueuedUpdatesArePreservedUnlessDroppedExplicitly'
    'FmbTest\TelegramRegistrationTest::testVerifiedRegistrationReportsStatusWithoutTokenOrSecret'
    'FmbTest\TelegramRegistrationTest::testAnotherUrlIsNotVerified'
    'FmbTest\TelegramRegistrationTest::testRejectedRegistrationStopsBeforeVerification'
    'FmbTest\TelegramRegistrationTest::testTransportErrorsCannotLeakTokenOrBody'
    'FmbTest\TelegramRegistrationTest::testDroppingQueuedUpdatesIsReportedAndOnlyWhenRequested'
    'FmbTest\TelegramRegistrationTest::testTheCliRefusesWithoutNetworkAccess'
    'FmbTest\TelegramRegistrationTest::testRegistrationIsNeverWiredIntoInstallOrMigration'
    'FmbTest\TelegramConfigTest::testOnlyTheConfiguredAdministratorIsTrusted'
    'FmbTest\SubpathTest::testRootInstallationHasNoPrefixAndRootCookiePath'
    'FmbTest\SubpathTest::testSubfolderPrefixesEveryUrlAndScopesCookies'
    'FmbTest\SubpathTest::testNestedFolderIsAccepted'
    'FmbTest\SubpathTest::testInvalidBasePathFailsClosed'
    'FmbTest\SubpathTest::testUrlRequiresAnApplicationPath'
    'FmbTest\SubpathTest::testSessionCookieNamesAreApplicationSpecific'
    'FmbTest\SubpathTest::testTelegramDashboardLinkUsesOriginPlusFolder'
    'FmbTest\SubpathTest::testTelegramDashboardLinkAtRoot'
    'FmbTest\SubpathTest::testAppBaseUrlWithAFolderIsReported'
    'FmbTest\SubpathTest::testNoViewHasALiteralRootRelativeLink'
    'FmbTest\ReceiptReferenceTest::testAReferenceIsShownAsItIs'
    'FmbTest\ReceiptReferenceTest::testWithoutAReferenceTheRecordIdIsShown'
    'FmbTest\ReceiptReferenceTest::testTheRecordIdIsAlwaysAString'
    'FmbTest\StatementOrderTest::testOlderRowsComeFirst'
    'FmbTest\StatementOrderTest::testTransferLegsWithOneTimestampKeepTheOriginalOrder'
  )
else
  required=(
    'FmbTest\AdminAdministratorsTest::testListingShowsTheAdministratorAndWhoCanBePromoted'
    'FmbTest\AdminAdministratorsTest::testPromotionNeedsTheCorrectPasswordAndACurrentCode'
    'FmbTest\AdminAdministratorsTest::testPromotionEndsTheTargetsSessionsAndSignInChallenges'
    'FmbTest\AdminAdministratorsTest::testPromotionRefusesIneligibleTargetsAndChangesNothing'
    'FmbTest\AdminAdministratorsTest::testTheLastUsableAdministratorCannotBeRevoked'
    'FmbTest\AdminAdministratorsTest::testRevocationIsAllowedWhileAnotherUsableAdministratorRemains'
    'FmbTest\AdminAdministratorsTest::testRevocationOfACustomerIsRefused'
    'FmbTest\AdminAdministratorsTest::testAnAdministratorWhoIsNoLongerUsableCannotChangeAnything'
    'FmbTest\AdminAdministratorsTest::testAUsedAuthenticatorCodeCannotBeReplayed'
    'FmbTest\AdminAdministratorsTest::testStepUpAttemptsAreRateLimited'
    'FmbTest\AdminAdministratorsTest::testEveryChangeIsAuditedInTheSameTransactionWithoutSecrets'
    'FmbTest\AdminAdministratorsTest::testControllerRefusesAWrongPasswordAndAuditsItWithoutTheSecret'
    'FmbTest\AdminAdministratorsTest::testControllerWithoutConfirmationChangesNothing'
    'FmbTest\AdminAdministratorsTest::testRemovingYourOwnAccessEndsYourSessionInTheController'
    'FmbTest\AdminOwnMfaTest::testOnlyAnAdministratorWithMfaCanTurnItOff'
    'FmbTest\AdminOwnMfaTest::testTurningMfaOffNeedsThePasswordAndAFreshCodeAndEndsSessions'
    'FmbTest\AdminOwnMfaTest::testAReplayedCodeIsRefusedForTheOwnAccount'
    'FmbTest\AdminOwnMfaTest::testPasswordOnlySignInIsGrantedOnlyToTheOptedOutAdministrator'
    'FmbTest\AdminOwnMfaTest::testStartingAndAbandoningReEnrollmentKeepsThePreference'
    'FmbTest\AdminOwnMfaTest::testReEnablingNeedsAVerifiedCodeBeforeMfaIsRequiredAgain'
    'FmbTest\AdminOwnMfaTest::testDemotionClearsTheOptOutAndCustomerMfaIsMandatory'
    'FmbTest\AdminOwnMfaTest::testPromotionNeverGrantsTheOptOut'
    'FmbTest\AdminOwnMfaTest::testAnOptedOutAdministratorCountsAsUsableButIncompleteEnrollmentDoesNot'
    'FmbTest\AdminOwnMfaTest::testAnEnrolledAdministratorStillConfirmsWithACode'
    'FmbTest\AdminOwnMfaTest::testAnOptedOutAdministratorCannotChangeAnotherAdministratorsMfa'
    'FmbTest\AdminOwnMfaTest::testCustomerMfaRemainsMandatory'
    'FmbTest\AdminMfaLockoutTest::testALockedAdministratorCannotTurnMfaOffAndNothingChanges'
    'FmbTest\AdminMfaLockoutTest::testALockedAdministratorCannotStartOrCompleteAReEnableAndNothingChanges'
    'FmbTest\AdminMfaLockoutTest::testAnExpiredLockoutNoLongerBlocksAndCountersAreStillNotCleared'
    'FmbTest\AdminMfaLockoutTest::testAFutureLockoutAppliesEvenWhenTheCodeWouldBeRightAndThePasswordWrong'
    'FmbTest\AdminEnrollmentConcurrencyTest::testVerificationWaitsForALockedReplacementAndActivatesOnlyTheNewSecret'
    'FmbTest\AdminEnrollmentConcurrencyTest::testAStartAfterActivationCannotReopenEnrollment'
    'FmbTest\AdminEnrollmentConcurrencyTest::testConcurrentVerificationAndStartLeaveAConsistentState'
    'FmbTest\AdminCreditsTest::testSingleCreditIsPendingUntilApprovedThenPostsOnce'
    'FmbTest\AdminCreditsTest::testBulkCreditTargetsEachApprovedCustomersFirstCheckingOnly'
    'FmbTest\PaymentsTest::testNormalModePostsImmediatelyOnApproval'
    'FmbTest\TransfersTest::testTransferWritesTwoPendingLegsAndChangesNoBalance'
    'FmbTest\TransfersTest::testApprovalPostsBothLegsInNormalMode'
    'FmbTest\TransfersTest::testApprovalPostsAtOnceInRealLifeMode'
    'FmbTest\TransfersTest::testRejectingTheGroupChangesNoBalance'
    'FmbTest\TransfersTest::testSecondApprovalChangesNothing'
    'FmbTest\TransfersTest::testHeldScheduledDebitsReduceWhatCanBeRequested'
    'FmbTest\TransfersTest::testCannotTransferFromSomeoneElsesAccount'
    'FmbTest\TransfersTest::testSameAccountAndNonPositiveAmountsAreRefused'
    'FmbTest\AuthTest::testIdleSessionExpiresAfterTenMinutes'
    'FmbTest\AuthTest::testAbsoluteExpiryIsNotReportedAsIdle'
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
    'FmbTest\TelegramOutboxTest::testInvalidConfigurationSendsNothingAndNeverFallsBackToMock'
    'FmbTest\TelegramOutboxTest::testLiveFailureBacksOffThenDelivers'
    'FmbTest\TelegramOutboxTest::testRetriesStopAfterTheMaximum'
    'FmbTest\TelegramOutboxTest::testWebhookIgnoresStrangersAndGroups'
    'FmbTest\TelegramOutboxTest::testExpiredCallbackDoesNothing'
    'FmbTest\TelegramOutboxTest::testReplayedCallbackDoesNothingTheSecondTime'
    'FmbTest\TelegramOutboxTest::testStaleCallbackDoesNothing'
    'FmbTest\TelegramOutboxTest::testModeChoiceNeedsSeparateConfirmation'
    'FmbTest\TelegramOutboxTest::testDuplicateUpdatesDoNothingTwice'
    'FmbTest\TelegramOutboxTest::testConcurrentPressesActOnce'
    'FmbTest\CronWorkerTest::testWorkerPostsOnlyDuePaymentsAndNeverEarly'
    'FmbTest\CronWorkerTest::testWorkerRecordsSimulatedNotificationsOnlyInMockMode'
    'FmbTest\TelegramOutboxTest::testOffDeliversNothing'
    'FmbTest\TelegramOutboxTest::testMockRecordsSimulatedDeliveryOnly'
    'FmbTest\TelegramOutboxTest::testInvalidCallbackFormatIsIgnored'
    'FmbTest\TelegramOutboxTest::testWebhookAnswersTheConfiguredAdministrator'
    'FmbTest\TelegramOutboxTest::testNotificationTextNamesNoCustomer'
    'FmbTest\TelegramOutboxTest::testApprovalWithoutAnExplicitModeIsRefused'
    'FmbTest\CronWorkerTest::testWorkerSendsNoNotificationWhileTelegramIsOff'
    'FmbTest\BackfillTest::testApplyAddsHistoryOnceAndThenSkips'
    'FmbTest\BackfillTest::testLedgerIsCompleteAfterApply'
    'FmbTest\BackfillTest::testCustomerWithActivityIsNeverReplaced'
    'FmbTest\BackfillTest::testOpeningHistoryRollsBackWithAFailedStep'
    'FmbTest\BackfillTest::testNestedStepFailureRollsBackOnlyItsOwnWork'
    'FmbTest\AdminOperationsTest::testDirectEnrollmentCreatesAnApprovedCustomerWithTwoAccounts'
    'FmbTest\AdminOperationsTest::testDirectEnrollmentWithHistoryProvisionsAnAccountSet'
    'FmbTest\AdminOperationsTest::testDirectEnrollmentRejectsDuplicatesAndInvalidInputWithoutWriting'
    'FmbTest\AdminOperationsTest::testResetClearsTheAuthenticatorOfAnEnrolledCustomerOnly'
    'FmbTest\AdminOperationsTest::testDeletingAnEntryRebuildsTheRunningBalance'
    'FmbTest\AdminOperationsTest::testDeletingAPairRemovesBothSidesAndCancelsTheLinkedRequest'
    'FmbTest\AdminOperationsTest::testDeletingAnUnknownEntryChangesNothing'
    'FmbTest\AdminGuardsTest::testCustomerCannotResetAnAuthenticator'
    'FmbTest\AdminGuardsTest::testResetWithoutCsrfChangesNothing'
    'FmbTest\AdminGuardsTest::testResetNeedsTheExplicitConfirmation'
    'FmbTest\AdminGuardsTest::testAdminResetWithCsrfAndConfirmationClearsTheTarget'
    'FmbTest\AdminGuardsTest::testCustomerCannotEnrollACustomer'
    'FmbTest\AdminGuardsTest::testEnrollmentWithoutCsrfCreatesNothing'
    'FmbTest\AdminGuardsTest::testAdminEnrollmentWithCsrfCreatesTheCustomer'
    'FmbTest\AdminGuardsTest::testCustomerCannotDeleteAnotherCustomersActivity'
    'FmbTest\AdminGuardsTest::testActivityDeletionNeedsCsrfAndConfirmation'
    'FmbTest\AdminGuardsTest::testAdminActivityDeletionWithCsrfAndConfirmationRemovesTheEntry'
    'FmbTest\SessionEndpointsTest::testSignedInCustomerWithItsTokenIsKeptAlive'
    'FmbTest\SessionEndpointsTest::testWrongTokenIsRefused'
    'FmbTest\SessionEndpointsTest::testNoSessionIsRefused'
    'FmbTest\AdminSecurityTest::testSearchMatchesApprovedCustomersByNameEmailAndUsernameIgnoringCase'
    'FmbTest\AdminSecurityTest::testSearchOmitsPendingCustomersAndAdministratorsFromTheCustomerList'
    'FmbTest\AdminSecurityTest::testSearchTreatsWildcardCharactersAsLiterals'
    'FmbTest\AdminSecurityTest::testSearchShowsAtMostThirtyCustomersWithANotice'
    'FmbTest\AdminSecurityTest::testCustomerCannotSearchTheAdminCustomerList'
    'FmbTest\AdminSecurityTest::testLockedAdministratorIsRefusedOnEveryAdminAction'
    'FmbTest\AdminSecurityTest::testResetRefusesInvalidAndIneligibleTargetsWithoutChangingOthers'
    'FmbTest\AdminWriteRefusalTest::testEveryAdminWriteIsRefusedForCustomersVisitorsAndBadCsrf'
    'FmbTest\AdminWriteRefusalTest::testAllowedLockRequestWithValidTokenChangesState'
    'FmbTest\AdminWriteRefusalTest::testActivityDeleteWithAnotherAccountIdTouchesOnlyTheEntrysOwnAccount'
    'FmbTest\AdminWriteRefusalTest::testLedgerStaysConsistentAfterDeletingAnEntry'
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
