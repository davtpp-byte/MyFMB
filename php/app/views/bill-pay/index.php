<?php
/**
 * Original: src/app/(app)/bill-pay/page.tsx and src/components/BillPayClient.tsx. The review step is a server round
 * trip: "Review payment" posts the form to /bill-pay/review, "Edit" posts back to /bill-pay/edit, and "Submit
 * payment" posts to /bill-pay. Nothing is written until the submit.
 *
 * @var array $payees @var array $accounts @var array $payments @var ?array $confirmed @var string $today
 * @var array $form @var ?array $review @var ?string $paymentError @var bool $showAdd @var ?string $payeeNotice
 * @var ?string $payeeError @var string $csrf @var array $user
 */
use Fmb\Icons;
use Fmb\Money;
use Fmb\Ui;

$statusLabel = static function (string $s): string {
    return match ($s) {
        'PENDING_APPROVAL' => 'Pending',
        'PROCESSING', 'PROCESSING_APPROVAL' => 'Processing',
        'COMPLETED' => 'Posted',
        'SCHEDULED' => 'Scheduled',
        'CANCELED', 'CANCELLED' => 'Canceled',
        'FAILED' => 'Failed',
        default => strtolower(str_replace('_', ' ', $s)),
    };
};
$fmtDate = static fn (string $d): string => (new DateTimeImmutable($d, new DateTimeZone('UTC')))->format('M j, Y');
$payeeById = [];
foreach ($payees as $p) {
    $payeeById[(string) $p['id']] = $p;
}
$accountById = [];
foreach ($accounts as $a) {
    $accountById[(string) $a['id']] = $a;
}
$categories = ['UTILITIES' => 'Utilities', 'HOUSING' => 'Housing', 'HEALTH' => 'Health', 'OTHER' => 'Other'];

echo Ui::pageHeader('Bill Pay', 'Manage saved companies, schedule a payment and review every detail before submitting.');

if ($confirmed !== null) {
    // Original: src/app/(app)/bill-pay/page.tsx, Alert tone="success" title="Payment submitted".
    $memo = !empty($confirmed['memo']) ? ' Memo: ' . $confirmed['memo'] . '.' : '';
    echo '<div role="status" class="mb-5">' . Ui::alert('success', 'Payment submitted',
        e(Money::format((int) $confirmed['amount']) . ' for ' . $confirmed['payee_name'] . ' is set for ' . $fmtDate((string) $confirmed['scheduled_for']) . '.' . $memo
            . ' Confirmation ' . $confirmed['confirmation_number'] . '. Your balance updates when processing is complete.')) . '</div>';
}

// ---- Pay a bill ---------------------------------------------------------------------------------------------
$payForm = '';
if ($payees === []) {
    $payForm = Ui::alert('info', 'Add a biller to get started', e('Save a company and its biller reference below before scheduling a payment.'));
} elseif ($review === null) {
    $payOptions = [];
    foreach ($payees as $p) {
        $payOptions[] = [(string) $p['id'], $p['name'] . (!empty($p['account_mask']) ? ' · ' . $p['account_mask'] : '')];
    }
    $accountOptions = [];
    foreach ($accounts as $a) {
        $accountOptions[] = [(string) $a['id'], $a['name'] . ' — ' . Money::format((int) $a['balance'])];
    }
    $frequencyOptions = [['ONCE', 'One time'], ['MONTHLY', 'Monthly instruction']];
    $payForm = '<form method="post" action="' . e(url('/bill-pay/review')) . '" class="space-y-4">'
        . '<input type="hidden" name="_csrf" value="' . e($csrf) . '">'
        . Ui::select('payeeId', 'Company', $payOptions, (string) $form['payeeId'], true)
        . Ui::select('accountId', 'Pay from', $accountOptions, (string) $form['accountId'], true)
        . '<div class="grid gap-4 sm:grid-cols-2">'
        . Ui::input('amount', 'Amount', ['value' => $form['amount'], 'placeholder' => '$0.00', 'inputmode' => 'decimal', 'required' => true])
        . Ui::input('scheduledFor', 'Payment date', ['type' => 'date', 'min' => $today, 'value' => $form['scheduledFor'], 'required' => true])
        . '</div>'
        . Ui::select('frequency', 'Repeat', $frequencyOptions, (string) $form['frequency'])
        . Ui::input('memo', 'Memo (optional)', ['value' => $form['memo'], 'placeholder' => 'e.g. October electric bill', 'maxlength' => 120])
        . Ui::button('Review payment', 'navy', 'lg', 'w-full')
        . '</form>';
} else {
    $payee = $payeeById[(string) $review['payeeId']] ?? null;
    $account = $accountById[(string) $review['accountId']] ?? null;
    $amountCents = Money::parse((string) $review['amount']) ?? 0;
    $item = static fn (string $label, string $value, bool $emphasis = false): string => '<div class="flex items-start justify-between gap-4 text-[12px]">'
        . '<span class="text-gray-500">' . e($label) . '</span>'
        . '<span class="max-w-[68%] text-right ' . ($emphasis ? 'text-[15px] font-bold tabular-nums text-bank-navy' : 'font-semibold text-gray-900') . '">' . $value . '</span></div>';
    $payeeText = ($payee['name'] ?? 'Company') . (!empty($payee['account_mask']) ? ' · ' . $payee['account_mask'] : '');
    $fromText = ($account['name'] ?? 'Account') . ' · Available ' . Money::format((int) ($account['balance'] ?? 0));
    $box = '<div class="border border-gray-300 bg-white">'
        . '<div class="flex items-center gap-2 border-b border-gray-200 bg-gray-50 px-4 py-3 text-[13px] font-bold text-bank-navy">'
        . Icons::svg('CheckCircle2', 'h-4 w-4 text-bank-red') . ' Review your bill payment</div>'
        . '<div class="space-y-3 px-4 py-4">'
        . $item('Payee', e($payeeText))
        . $item('Pay from', e($fromText))
        . $item('Amount', e(Money::format($amountCents)), true)
        . $item('Payment date', e($fmtDate((string) $review['scheduledFor'])))
        . $item('Repeat', e($review['frequency'] === 'MONTHLY' ? 'Monthly instruction' : 'One time'))
        . (!empty($review['memo']) ? $item('Memo', e($review['memo'])) : '')
        . '<div class="mt-2 border-t border-gray-200 pt-3 text-[10.5px] leading-relaxed text-gray-600">The payment will appear in account activity as it is processed. Your balance updates when processing is complete.</div>'
        . '</div></div>';
    $hidden = '<input type="hidden" name="_csrf" value="' . e($csrf) . '">';
    foreach (['payeeId', 'accountId', 'amount', 'scheduledFor', 'frequency', 'memo'] as $field) {
        $hidden .= '<input type="hidden" name="' . $field . '" value="' . e((string) $review[$field]) . '">';
    }
    $payForm = '<form method="post" action="' . e(url('/bill-pay')) . '" class="space-y-4">' . $box . $hidden
        . '<div class="grid grid-cols-2 gap-3">'
        . Ui::button('Edit', 'outline', 'md', '', 'submit', 'formaction="' . e(url('/bill-pay/edit')) . '"', Icons::svg('ArrowLeft', 'h-4 w-4'))
        . Ui::button('Submit payment', 'navy', 'md', '', 'submit', '', Icons::svg('Send', 'h-4 w-4'))
        . '</div></form>';
}

$errorAlert = $paymentError !== null ? '<div role="alert" class="mb-4">' . Ui::alert('error', 'Payment not scheduled', e($paymentError)) . '</div>' : '';
?>
<section class="grid gap-6 lg:grid-cols-[1.2fr_0.8fr]">
  <div class="border border-gray-300 bg-white shadow-panel">
    <div class="border-b border-gray-200 bg-gray-50 px-5 py-3">
      <h2 class="text-[15px] font-bold text-bank-navy">Pay a bill</h2>
      <p class="mt-0.5 text-[11px] text-gray-500">Choose a saved company, payment account and date.</p>
    </div>
    <div class="p-5">
      <?= $errorAlert . $payForm ?>
    </div>
  </div>

  <aside class="space-y-4">
    <div class="border-l-4 border-bank-red bg-gray-50 p-4">
      <h3 class="flex items-center gap-2 text-[12.5px] font-bold text-bank-navy"><?= Icons::svg('CalendarDays', 'h-4 w-4 text-bank-red') ?> Scheduled payments</h3>
      <p class="mt-1.5 text-[11px] leading-relaxed text-gray-600">Select a payment date and review the details before submitting. Payments appear in account activity as they are processed.</p>
    </div>
  </aside>
</section>

<?php
// ---- Saved companies ----------------------------------------------------------------------------------------
// The toggle is the original's outline sm Button; it is a link here (no client state), with the same classes.
$toggleHref = $showAdd && $payees !== [] ? url('/bill-pay') : url('/bill-pay?add=1');
$toggleLabel = $showAdd && $payees !== [] ? 'Close' : 'Add company';
?>
<section class="mt-6 border border-gray-300 bg-white shadow-panel">
  <div class="flex items-center justify-between border-b border-gray-200 bg-gray-50 px-5 py-3">
    <div>
      <h2 class="text-[15px] font-bold text-bank-navy">Saved companies</h2>
      <p class="mt-0.5 text-[11px] text-gray-500">Biller references are stored encrypted at rest.</p>
    </div>
    <?= str_replace(['<button type="button"', '</button>'], ['<a href="' . e($toggleHref) . '"', '</a>'], Ui::button($toggleLabel, 'outline', 'sm', '', 'button', '', Icons::svg('FilePlus2', 'h-3.5 w-3.5'))) ?>
  </div>
  <?php if ($payees !== []): ?>
    <div class="divide-y divide-gray-100">
      <?php foreach ($payees as $p): ?>
        <div class="flex items-center justify-between gap-4 px-5 py-3">
          <div>
            <p class="text-[12.5px] font-bold text-gray-900"><?= e($p['name']) ?></p>
            <p class="text-[10.5px] text-gray-500"><?= e(strtolower((string) $p['category'])) ?> · <?= e(!empty($p['account_mask']) ? $p['account_mask'] : 'Biller reference saved') ?></p>
          </div>
          <span class="text-[11px] font-semibold text-bank-link">Ready to pay</span>
        </div>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>
  <?php if ($showAdd): ?>
    <div class="border-t border-gray-200 p-5">
      <?php if ($payeeError !== null): ?>
        <div role="alert" class="mb-4"><?= Ui::alert('error', 'Company not saved', e($payeeError)) ?></div>
      <?php endif; ?>
      <?php if ($payeeNotice !== null): ?>
        <div role="status" class="mb-4"><?= Ui::alert('success', null, e($payeeNotice)) ?></div>
      <?php endif; ?>
      <form method="post" action="<?= e(url('/bill-pay/payees')) ?>" class="grid gap-4 sm:grid-cols-2">
        <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
        <?= Ui::input('name', 'Company name', ['placeholder' => 'e.g. City Electric', 'required' => true, 'maxlength' => 80]) ?>
        <?php
        $catOptions = [];
        foreach ($categories as $value => $label) {
            $catOptions[] = [$value, $label];
        }
        echo Ui::select('category', 'Category', $catOptions, 'UTILITIES', true);
        ?>
        <?= Ui::input('accountNumber', 'Biller reference / account number', ['placeholder' => 'Enter biller reference', 'required' => true, 'maxlength' => 80, 'hint' => 'Encrypted before it is stored; only the last four digits are displayed.']) ?>
        <div class="flex items-end">
          <?= Ui::button('Save company', 'navy', 'md', 'w-full', 'submit', '', Icons::svg('FilePlus2', 'h-4 w-4')) ?>
        </div>
      </form>
    </div>
  <?php endif; ?>
</section>

<?php
// ---- Payment activity ---------------------------------------------------------------------------------------
?>
<section class="mt-6 border border-gray-300 bg-white shadow-panel">
  <div class="border-b border-gray-200 bg-gray-50 px-5 py-3">
    <h2 class="text-[15px] font-bold text-bank-navy">Payment activity</h2>
  </div>
  <?php if ($payments === []): ?>
    <p class="px-5 py-8 text-center text-[12px] text-gray-500">Your scheduled bill payments will appear here.</p>
  <?php else: ?>
    <div class="divide-y divide-gray-100">
      <?php foreach ($payments as $b): ?>
        <div class="flex flex-wrap items-center gap-3 px-5 py-3.5">
          <span class="flex h-9 w-9 items-center justify-center border border-gray-200 bg-gray-50 text-bank-navy"><?= Icons::svg('Repeat2', 'h-4 w-4') ?></span>
          <div class="min-w-0 flex-1">
            <p class="truncate text-[12.5px] font-semibold text-gray-900"><?= e($b['payee_name']) ?></p>
            <p class="text-[10.5px] text-gray-500"><?= e($fmtDate((string) $b['scheduled_for'])) ?> · <?= e($b['account_name']) ?> · <?= e($b['frequency'] === 'MONTHLY' ? 'Monthly instruction' : 'One time') ?></p>
            <?php if (!empty($b['memo'])): ?>
              <p class="truncate text-[10px] text-gray-500">Memo: <?= e($b['memo']) ?></p>
            <?php endif; ?>
            <p class="text-[10px] text-gray-500">Confirmation <?= e($b['confirmation_number']) ?></p>
          </div>
          <div class="text-right">
            <p class="text-[13px] font-bold tabular-nums text-gray-900">-<?= e(Money::format((int) $b['amount'])) ?></p>
            <span class="text-[10px] font-bold uppercase text-amber-700"><?= e($statusLabel((string) $b['status'])) ?></span>
          </div>
        </div>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>
</section>
