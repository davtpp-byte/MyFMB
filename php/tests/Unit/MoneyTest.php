<?php
declare(strict_types=1);

namespace FmbTest;

use Fmb\Money;

final class MoneyTest
{
    public function testParsesCurrencyTextToIntegerCents(): void
    {
        Assert::same(123450, Money::parse('1,234.5'));
        Assert::same(4200, Money::parse('$42'));
        Assert::same(10, Money::parse('0.10'));
        Assert::same(-5, Money::parse('-0.05'));
        Assert::same(99, Money::parse('0.99'));
        Assert::same(1_000_000_000, Money::parse('10000000.00'), 'the $10M wire cap is exact');
    }

    public function testRejectsInvalidAmounts(): void
    {
        foreach (['', 'abc', '1.234', '1.2.3', '--5', '1e5', '.50', '1,2,3.4x', '99999999999999.99'] as $bad) {
            Assert::null(Money::parse($bad), "should reject {$bad}");
        }
        Assert::null(Money::parse(null));
    }

    public function testExactDecimalsDoNotDrift(): void
    {
        // Classic float trap: 0.1 + 0.2 must be exactly 30 cents.
        Assert::same(10 + 20, Money::parse('0.10') + Money::parse('0.20'));
        Assert::same(3_000_000, Money::parse('29999.99') + Money::parse('0.01'));
    }

    public function testFormatsSignedCurrency(): void
    {
        Assert::same('$0.00', Money::format(0));
        Assert::same('-$0.05', Money::format(-5));
        Assert::same('$1,234,567.89', Money::format(123456789));
        Assert::same('+$2.50', Money::format(250, true));
        Assert::same('$2.50', Money::format(250));
    }

    public function testBalanceBounds(): void
    {
        Assert::true(Money::fitsBalance(Money::BALANCE_MAX));
        Assert::false(Money::fitsBalance(Money::BALANCE_MAX + 1));
        Assert::false(Money::fitsBalance(Money::BALANCE_MIN - 1));
    }
}
