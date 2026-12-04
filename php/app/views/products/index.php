<?php
/**
 * Original: src/app/(app)/products/page.tsx and src/components/ProductsClient.tsx (ApplyProductForm).
 *
 * Applications are submitted with a normal POST; the result (error or submitted) appears inside the card of the product
 * applied for, as in the original. Only applications awaiting review are listed.
 *
 * @var array $products @var array $applications @var array $accounts @var ?array $notice @var ?string $noticeProduct @var string $csrf
 */
use Fmb\Icons;
use Fmb\Money;
use Fmb\Products;
use Fmb\Ui;

$categories = [
    ['id' => 'personal', 'title' => 'Personal banking', 'body' => 'Additional checking, savings, money market and CD accounts.'],
    ['id' => 'business', 'title' => 'Business banking', 'body' => 'Business checking and savings for operating funds.'],
    ['id' => 'cards', 'title' => 'Debit and credit cards', 'body' => 'Apply for a debit card on a checking account, or a credit card with its own balance. Cards appear below your accounts after approval.'],
];

/** productIcon in the original. */
$iconFor = static function (array $product): string {
    if ($product['kind'] !== 'ACCOUNT') {
        return 'CreditCard';
    }
    $type = (string) ($product['accountType'] ?? '');
    if ($type === 'BUSINESS_CHECKING') {
        return 'Briefcase';
    }
    if (in_array($type, ['SAVINGS', 'BUSINESS_SAVINGS', 'MONEY_MARKET'], true)) {
        return 'PiggyBank';
    }
    if ($type === 'CD') {
        return 'Landmark';
    }
    return 'Wallet';
};

/** productKindLabel in the original. */
$kindLabel = static fn (string $kind): string => match ($kind) {
    'DEBIT_CARD' => 'Debit card',
    'CREDIT_CARD' => 'Credit card',
    default => 'Account',
};

/** The inline alert for one product, when the last action was for that product. */
$alertFor = static function (string $code) use ($notice, $noticeProduct): string {
    if ($notice === null || $noticeProduct !== $code) {
        return '';
    }
    return $notice['error']
        ? '<div role="alert">' . Ui::alert('error', 'Application not submitted', e($notice['text'])) . '</div>'
        : '<div role="status">' . Ui::alert('success', 'Submitted', e($notice['text'])) . '</div>';
};

/** The Apply form (ApplyProductForm). Debit cards draw from a checking-like account of the customer. */
$applyForm = static function (array $product, array $accounts, string $csrf) use ($alertFor): string {
    $debitAccounts = array_values(array_filter($accounts, static fn (array $a): bool => in_array($a['type'], $product['debitAccountTypes'] ?? [], true)));
    $needsAccount = $product['kind'] === 'DEBIT_CARD';
    $blocked = $needsAccount && $debitAccounts === [];

    $fields = '';
    if ($needsAccount) {
        $options = $debitAccounts === []
            ? [['', 'Open a checking account first', false]]
            : array_map(static fn (array $a): array => [(string) $a['id'], (string) $a['name'], false], $debitAccounts);
        $fields = Ui::select('linkedAccountId', 'Draw from', $options, $debitAccounts === [] ? '' : (string) $debitAccounts[0]['id'], true, $blocked ? 'disabled' : '');
    } elseif ($product['kind'] === 'ACCOUNT') {
        $fields = Ui::input('nickname', 'Account nickname (optional)', [
            'placeholder' => $product['shortName'], 'maxlength' => 40, 'autocomplete' => 'off',
        ]);
    }

    return '<form method="POST" action="' . e(url('/products/apply')) . '" class="mt-3 space-y-2.5" data-apply-form>'
        . '<input type="hidden" name="_csrf" value="' . e($csrf) . '">'
        . '<input type="hidden" name="productCode" value="' . e($product['code']) . '">'
        . $fields
        . $alertFor($product['code'])
        . Ui::button($product['kind'] === 'ACCOUNT' ? 'Apply to open' : 'Apply for this card', 'navy', 'sm', '', 'submit', $blocked ? 'disabled' : '')
        . '</form>';
};

$pendingHtml = '';
$awaiting = array_values(array_filter($applications, static fn (array $a): bool => $a['status'] === 'PENDING_APPROVAL'));
if ($awaiting !== []) {
    $rows = '';
    foreach ($awaiting as $application) {
        $product = Products::byCode((string) $application['product_code']);
        $rows .= '<div class="flex flex-wrap items-center justify-between gap-2 px-4 py-3">'
            . '<div><p class="text-[13px] font-semibold text-gray-900">' . e($product['name'] ?? $application['product_code']) . '</p>'
            . '<p class="mt-0.5 text-[11px] text-gray-500">' . e($kindLabel((string) $application['kind']))
            . (!empty($application['nickname']) ? ' · ' . e($application['nickname']) : '') . '</p></div>'
            . Ui::badge('amber', 'Awaiting approval') . '</div>';
    }
    $pendingHtml = Ui::panel('Awaiting review · ' . count($awaiting), $rows, '', 'divide-y divide-gray-100 p-0', 'mb-5');
}

$cards = '';
foreach ($categories as $category) {
    $items = '';
    foreach ($products as $product) {
        if ($product['category'] !== $category['id']) {
            continue;
        }
        $icon = Icons::svg($iconFor($product), 'h-4 w-4');
        $description = '<h3 class="text-[14px] font-bold text-bank-navy">' . e($product['name']) . '</h3>'
            . '<p class="mt-1 text-[12px] leading-relaxed text-gray-600">' . e($product['description']) . '</p>'
            . (!empty($product['apy']) ? '<p class="mt-1 text-[11px] font-semibold text-bank-red">' . e(number_format((float) $product['apy'], 2, '.', '')) . '% APY</p>' : '')
            . (!empty($product['creditLimit']) ? '<p class="mt-1 text-[11px] text-gray-500">Credit line ' . e(Money::format((int) $product['creditLimit'])) . '</p>' : '');
        $items .= '<article data-product="' . e($product['code']) . '" class="grid gap-4 px-5 py-4 sm:grid-cols-[minmax(0,1.4fr)_minmax(220px,0.8fr)]">'
            . '<div class="flex gap-3"><span class="mt-0.5 flex h-9 w-9 shrink-0 items-center justify-center rounded border border-bank-sand bg-bank-sand text-bank-navy">' . $icon . '</span>'
            . '<div>' . $description . '</div></div>'
            . $applyForm($product, $accounts, (string) $csrf)
            . '</article>';
    }
    $body = '<p class="border-b border-gray-100 px-5 py-3 text-[12px] leading-relaxed text-gray-600">' . e($category['body']) . '</p>'
        . '<div class="divide-y divide-gray-100">' . $items . '</div>';
    $cards .= Ui::panel($category['title'], $body, '', 'p-0');
}

echo '<div>' . Ui::pageHeader('Open an account or apply for a card', 'Choose a product. New accounts and cards appear on Account Summary after an administrator approves the application.')
    . $pendingHtml . '<div class="space-y-6">' . $cards . '</div></div>';
