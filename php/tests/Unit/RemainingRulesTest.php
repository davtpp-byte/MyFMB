<?php
declare(strict_types=1);

namespace FmbTest;

require_once __DIR__ . '/../Assert.php';

use Fmb\LinkedAccounts;
use Fmb\MobileDeposit;
use Fmb\Notices;
use Fmb\Products;
use Fmb\Telegram\Outbox;

/** Pure rules for the remaining features (no database). */
final class RemainingRulesTest
{
    public function testMicrodepositAmountsMatchEitherOrderOnly(): void
    {
        Assert::true(LinkedAccounts::amountsMatch(7, 32, 7, 32), 'same order');
        Assert::true(LinkedAccounts::amountsMatch(32, 7, 7, 32), 'reversed order');
        Assert::false(LinkedAccounts::amountsMatch(7, 7, 7, 32), 'duplicate entry');
        Assert::false(LinkedAccounts::amountsMatch(7, 33, 7, 32), 'one wrong amount');
    }

    public function testMicrodepositRange(): void
    {
        Assert::true(LinkedAccounts::inRange(LinkedAccounts::AMOUNT_MIN), 'lower bound');
        Assert::true(LinkedAccounts::inRange(LinkedAccounts::AMOUNT_MAX), 'upper bound');
        Assert::false(LinkedAccounts::inRange(0), 'zero');
        Assert::false(LinkedAccounts::inRange(100), 'one dollar is out of range');
    }

    public function testMicrodepositLimitsAreTheDocumentedRules(): void
    {
        Assert::same(5, LinkedAccounts::MAX_ATTEMPTS, 'attempt cap');
        Assert::same(7, LinkedAccounts::CHALLENGE_DAYS, 'expiry days');
        Assert::same(5, LinkedAccounts::MAX_PER_USER, 'per-user limit');
    }

    public function testMobileDepositLimitIsFiveThousandDollars(): void
    {
        Assert::same(500_000, MobileDeposit::MAX_CENTS);
    }

    public function testNoticeTextMatchesErrorFlag(): void
    {
        $ok = Notices::get('external-added', false);
        Assert::true($ok !== null && $ok['error'] === false, 'success notice');
        Assert::null(Notices::get('external-added', true), 'success code is not an error');
        $err = Notices::get('microdeposit-mismatch', true);
        Assert::true($err !== null && $err['error'] === true, 'error notice');
        Assert::null(Notices::get('no-such-code', false), 'unknown code is not shown');
    }

    public function testCatalogueHasEveryKindAndUniqueCodes(): void
    {
        $codes = array_column(Products::CATALOG, 'code');
        Assert::same(count($codes), count(array_unique($codes)), 'codes are unique');
        $kinds = array_unique(array_column(Products::CATALOG, 'kind'));
        sort($kinds);
        Assert::same(['ACCOUNT', 'CREDIT_CARD', 'DEBIT_CARD'], $kinds, 'kinds');
        Assert::true(Products::byCode('DEBIT_VISA') !== null, 'debit product exists');
        Assert::null(Products::byCode('NOT_A_PRODUCT'), 'unknown product');
    }

    public function testOnlyCheckingLikeTypesCanBackADebitCard(): void
    {
        Assert::true(Products::isCheckingLikeType('CHECKING'), 'checking');
        Assert::true(Products::isCheckingLikeType('BUSINESS_CHECKING'), 'business checking');
        Assert::false(Products::isCheckingLikeType('SAVINGS'), 'savings');
        Assert::false(Products::isCheckingLikeType('CREDIT'), 'credit');
    }

    public function testOutboxIdIsStableAndForty(): void
    {
        $a = Outbox::id('approval', 'payment:1');
        Assert::same(40, strlen($a), 'length');
        Assert::same($a, Outbox::id('approval', 'payment:1'), 'deterministic');
        Assert::true($a !== Outbox::id('approval', 'payment:2'), 'distinct targets');
    }
}
