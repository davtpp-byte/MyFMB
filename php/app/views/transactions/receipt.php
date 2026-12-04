<?php
/**
 * Original: src/app/(app)/transactions/[id]/page.tsx (Transaction receipt). Same title rules, detail rows, status
 * chip and footnote. The data-receipt-* attributes are invisible hooks for the browser flows.
 *
 * @var array $txn @var ?array $bill @var array $statusLabels @var array $user
 */
use Fmb\BusinessCalendar;
use Fmb\Icons;
use Fmb\Ledger;
use Fmb\Money;
use Fmb\Payments;
use Fmb\Ui;

$status = (string) $txn['status'];
$type = (string) $txn['type'];
$method = (string) ($txn['payment_method'] ?? '');
// Original: transaction.reference ?? transaction.id (the record id is shown when there is no reference).
$reference = $txn['reference'] !== null && $txn['reference'] !== '' ? (string) $txn['reference'] : (string) $txn['id'];

$typeLabels = [
    'DEPOSIT' => 'Deposit', 'WITHDRAWAL' => 'External transfer', 'TRANSFER_IN' => 'Transfer received',
    'TRANSFER_OUT' => 'Transfer sent', 'CARD_PURCHASE' => 'Card purchase', 'PAYMENT' => 'Bill payment',
    'FEE' => 'Fee', 'INTEREST' => 'Interest',
];
$isExternal = $type === 'WITHDRAWAL' && ($method === 'ACH' || $method === 'WIRE'
    || preg_match('/external transfer/i', (string) $txn['description']) === 1);
$methodLabel = Ledger::methodLabel($method !== '' ? $method : null) ?? ($typeLabels[$type] ?? 'Account activity');
$displayStatus = match ($status) {
    'PENDING_APPROVAL', 'PENDING' => 'Pending',
    'PROCESSING', 'PROCESSING_APPROVAL' => 'Processing',
    'REJECTED' => 'Not completed',
    'FAILED' => 'Failed',
    default => 'Posted to account',
};
$description = Ledger::description($txn['description']);
$counterparty = Payments::isAdminCreditReference($txn['reference'] ?? null) ? null : Ledger::counterparty($txn['counterparty'] ?? null);
$title = $isExternal ? 'External transfer receipt' : 'Transaction receipt';

$chip = match (true) {
    $status === 'FAILED' || $status === 'REJECTED' => 'border-red-300 bg-red-50 text-red-800',
    in_array($status, ['PROCESSING', 'PENDING', 'PENDING_APPROVAL', 'PROCESSING_APPROVAL'], true) => 'border-amber-300 bg-amber-50 text-amber-900',
    default => 'border-gray-300 bg-gray-50 text-gray-700',
};
$masked = '•••• ' . substr((string) $txn['account_number'], -4);
$fmtDate = static fn (string $d): string => (new DateTimeImmutable($d, new DateTimeZone('UTC')))->format('M j, Y');
$fmtEastern = static fn (string $utc): string => BusinessCalendar::formatEastern(new DateTimeImmutable($utc, new DateTimeZone('UTC')));
$detail = static fn (string $label, string $value): string => '<div class="flex items-start justify-between gap-6 border-b border-gray-100 py-3 last:border-0">'
    . '<dt class="text-[12px] text-gray-500">' . e($label) . '</dt>'
    . '<dd class="max-w-[65%] break-words text-right text-[12px] font-semibold text-gray-900">' . $value . '</dd></div>';

$rows = '';
$rows .= $detail('Transaction type', e($typeLabels[$type] ?? str_replace('_', ' ', $type)));
$rows .= $detail('Method', e($methodLabel));
$rows .= $detail('Date and time', e(Ledger::dateTime((string) $txn['created_at'])));
$rows .= $detail('From account', e($txn['account_name'] . ' · ' . $masked));
if ($counterparty !== null) {
    $rows .= $detail($isExternal ? 'To external account' : 'Counterparty', e($counterparty));
}
if ($bill !== null) {
    $rows .= $detail('Scheduled for', e($fmtDate((string) $bill['scheduled_for'])));
    $rows .= $detail('Frequency', e($bill['frequency'] === 'MONTHLY' ? 'Monthly' : 'One time'));
    if (!empty($bill['memo'])) {
        $rows .= $detail('Memo', e($bill['memo']));
    }
}
if ($status === 'PROCESSING' && !empty($txn['scheduled_for'])) {
    $delayed = !empty($txn['posting_error']);
    $rows .= $detail($delayed ? 'Posting delayed' : 'Expected to post',
        e($delayed ? 'Processing; automatic retry pending.' : $fmtEastern((string) $txn['scheduled_for'])));
}
if ($status === 'COMPLETED' && !empty($txn['posted_at'])) {
    $rows .= $detail('Posted on', e($fmtEastern((string) $txn['posted_at'])));
}
$rows .= $detail('Status', e($displayStatus));
$rows .= $detail('Reference', '<span data-receipt-reference>' . e($reference) . '</span>');

if ($isExternal) {
    $note = '<strong class="text-gray-800">External transfer record.</strong> Review the status and details of this transfer above.';
} elseif ($method === 'BILL_PAY') {
    $note = in_array($status, ['PENDING_APPROVAL', 'PROCESSING_APPROVAL'], true)
        ? '<strong class="text-gray-800">Payment processing.</strong> The balance has not changed and the biller has not been paid.'
        : '<strong class="text-gray-800">Bill payment record.</strong> Review the status and details of this payment above.';
} else {
    $note = '<strong class="text-gray-800">FMB account record.</strong> Review the status and details of this transaction above.';
}
?>
<div class="mx-auto max-w-3xl">
  <?= Ui::pageHeader(
      $title,
      'Transaction details and status',
      '<a href="' . e(url('/transactions')) . '" class="no-print inline-flex h-9 items-center gap-2 border border-gray-400 bg-white px-3 text-[11.5px] font-bold text-bank-navy hover:bg-gray-50">'
          . Icons::svg('ArrowLeft', 'h-3.5 w-3.5') . ' Account activity</a>'
          . '<button type="button" data-print class="no-print inline-flex h-9 items-center gap-2 rounded border border-gray-400 bg-white px-4 text-[12px] font-bold text-bank-navy hover:bg-gray-50">'
          . Icons::svg('Printer', 'h-3.5 w-3.5') . ' Print / Save PDF</button>'
  ) ?>

  <section class="print-area border border-gray-300 bg-white shadow-panel" data-receipt-page>
    <header class="flex items-center justify-between border-b border-gray-200 bg-gray-50 px-5 py-3">
      <h2 class="text-[15px] font-bold text-bank-navy">FMB · Transaction record</h2>
    </header>
    <div class="p-5 sm:p-7">
      <div class="border-b border-gray-200 pb-5 text-center">
        <p class="text-[11px] font-bold uppercase tracking-[0.14em] text-gray-500"><?= e($description) ?></p>
        <p class="mt-2 text-[32px] font-bold tabular-nums text-bank-navy" data-receipt-amount><?= e(Money::format((int) $txn['amount'], true)) ?></p>
        <span class="mt-3 inline-flex border px-2.5 py-1 text-[10px] font-bold uppercase tracking-wide <?= $chip ?>"><?= e($displayStatus) ?></span>
      </div>
      <dl class="mt-2"><?= $rows ?></dl>
    </div>
  </section>

  <div class="mt-4 border-l-4 border-bank-red bg-gray-50 px-4 py-3 text-[11px] leading-relaxed text-gray-600"><?= $note ?></div>

  <div class="no-print mt-5 flex flex-wrap gap-3">
    <a href="<?= e(url('/transactions')) ?>" class="inline-flex h-10 items-center border border-gray-400 bg-white px-4 text-[12px] font-bold text-bank-navy hover:bg-gray-50">Back to account activity</a>
    <a href="<?= e(url('/dashboard')) ?>" class="inline-flex h-10 items-center bg-bank-navy px-4 text-[12px] font-bold text-white hover:bg-bank-navy/90">Accounts overview</a>
  </div>
</div>
