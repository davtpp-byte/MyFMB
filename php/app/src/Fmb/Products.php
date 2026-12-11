<?php
declare(strict_types=1);

namespace Fmb;

use Fmb\History\Rng;

/**
 * Port of src/lib/products.ts: the product catalog and account/card number helpers.
 * Amounts are integer cents; APY is a percentage, as in the original catalog.
 */
final class Products
{
    public const ROUTING_NUMBER = '021000021';

    /** @var list<array<string,mixed>> */
    public const CATALOG = [
        ['code' => 'EVERYDAY_CHECKING', 'kind' => 'ACCOUNT', 'name' => 'Everyday Checking', 'shortName' => 'Everyday Checking',
            'description' => 'No monthly fee checking with bill pay, mobile deposit and an optional debit card.', 'category' => 'personal', 'accountType' => 'CHECKING'],
        ['code' => 'HIGH_YIELD_SAVINGS', 'kind' => 'ACCOUNT', 'name' => 'High-Yield Savings', 'shortName' => 'High-Yield Savings',
            'description' => 'Earn 4.25% APY with no monthly maintenance fee and no minimum to open.', 'category' => 'personal', 'accountType' => 'SAVINGS', 'apy' => 4.25],
        ['code' => 'MONEY_MARKET', 'kind' => 'ACCOUNT', 'name' => 'Premier Money Market', 'shortName' => 'Premier Money Market',
            'description' => 'Check-writing money market earning 3.90% APY. $1,000 minimum to open.', 'category' => 'personal', 'accountType' => 'MONEY_MARKET', 'apy' => 3.9],
        ['code' => 'CD_12', 'kind' => 'ACCOUNT', 'name' => '12-Month Certificate of Deposit', 'shortName' => '12-Month CD',
            'description' => 'Lock in 4.00% APY for 12 months with a $1,000 minimum.', 'category' => 'personal', 'accountType' => 'CD', 'apy' => 4.0],
        ['code' => 'BUSINESS_CHECKING', 'kind' => 'ACCOUNT', 'name' => 'Business Checking', 'shortName' => 'Business Checking',
            'description' => 'Checking built for small business — unlimited transactions and cash management tools.', 'category' => 'business', 'accountType' => 'BUSINESS_CHECKING'],
        ['code' => 'BUSINESS_SAVINGS', 'kind' => 'ACCOUNT', 'name' => 'Business Savings', 'shortName' => 'Business Savings',
            'description' => 'Set aside operating reserves and earn 3.50% APY.', 'category' => 'business', 'accountType' => 'BUSINESS_SAVINGS', 'apy' => 3.5],
        ['code' => 'DEBIT_VISA', 'kind' => 'DEBIT_CARD', 'name' => 'FMB Visa Debit Card', 'shortName' => 'Visa Debit',
            'description' => 'Use a linked checking balance anywhere Visa is accepted. Issued after approval.', 'category' => 'cards',
            'debitAccountTypes' => ['CHECKING', 'BUSINESS_CHECKING'], 'dailyLimit' => 50_000],
        ['code' => 'CREDIT_CASH_REWARDS', 'kind' => 'CREDIT_CARD', 'name' => 'Business Cash Rewards', 'shortName' => 'Cash Rewards',
            'description' => 'Earn 3% cash back on office supplies and 2% on gas. $10,000 credit line.', 'category' => 'cards', 'accountType' => 'CREDIT',
            'creditLimit' => 1_000_000, 'dailyLimit' => 200_000],
        ['code' => 'CREDIT_TRAVEL', 'kind' => 'CREDIT_CARD', 'name' => 'FMB Travel Rewards Visa', 'shortName' => 'Travel Rewards',
            'description' => 'Earn 2x points on travel and dining. $15,000 credit line.', 'category' => 'cards', 'accountType' => 'CREDIT',
            'creditLimit' => 1_500_000, 'dailyLimit' => 250_000],
    ];

    public const DEPOSIT_ACCOUNT_TYPES = ['CHECKING', 'SAVINGS', 'BUSINESS_CHECKING', 'BUSINESS_SAVINGS', 'MONEY_MARKET', 'CD'];
    public const CHECKING_LIKE_TYPES = ['CHECKING', 'BUSINESS_CHECKING'];

    /** @return array<string,mixed>|null */
    public static function byCode(string $code): ?array
    {
        foreach (self::CATALOG as $product) {
            if ($product['code'] === $code) {
                return $product;
            }
        }
        return null;
    }

    public static function isDepositAccountType(string $type): bool
    {
        return in_array($type, self::DEPOSIT_ACCOUNT_TYPES, true);
    }

    public static function isCheckingLikeType(string $type): bool
    {
        return in_array($type, self::CHECKING_LIKE_TYPES, true);
    }

    public static function isCreditAccountType(string $type): bool
    {
        return $type === 'CREDIT';
    }

    /** Stable account number for (key, salt) with a leading "2"; the caller checks uniqueness. */
    public static function accountNumberCandidate(string $key, string $salt, int $attempt): string
    {
        $rng = new Rng(Rng::hashSeed("{$key}:{$salt}:{$attempt}"));
        $num = '2';
        for ($i = 0; $i < 11; $i++) {
            $num .= (string) (int) floor($rng->next() * 10);
        }
        return $num;
    }

    public static function cardLast4(string $key, string $salt): string
    {
        $rng = new Rng(Rng::hashSeed("card:{$key}:{$salt}"));
        $last4 = '';
        for ($i = 0; $i < 4; $i++) {
            $last4 .= (string) (int) floor($rng->next() * 10);
        }
        return $last4;
    }
}
