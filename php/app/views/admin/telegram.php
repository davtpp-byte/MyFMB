<?php
/** @var string $mode @var bool $ready @var array $rows @var string $csrf */
$statusLabel = static fn (string $s): string => match ($s) {
    'PENDING' => 'Waiting to send',
    'SENDING' => 'Sending',
    'SENT' => 'Sent to Telegram',
    'MOCK_SENT' => 'Simulated (not sent)',
    'FAILED' => 'Failed, will retry',
    'SKIPPED' => 'Skipped (already reviewed)',
    'OBSOLETE' => 'Obsolete (already reviewed)',
    default => $s,
};
?>
<h1 class="text-2xl font-bold text-bank-navy">Telegram outbox</h1>
<p class="mb-4 text-sm text-gray-700">Approval notices for the administrator. Rows are kept so a failed send can be retried.</p>
<p class="mb-4 rounded border px-3 py-2 text-sm <?= $mode === 'live' && $ready ? 'border-teal-600 bg-teal-50 text-teal-900' : 'border-amber-400 bg-amber-100 font-semibold text-amber-950' ?>" data-telegram-mode="<?= e($mode) ?>">
  <?php if ($mode === 'off'): ?>Telegram is off. Nothing is queued for delivery.
  <?php elseif ($mode === 'mock'): ?>Simulated: rows are recorded as MOCK_SENT and never contacted Telegram.
  <?php elseif ($ready): ?>Live delivery is configured.
  <?php else: ?>Live delivery is selected but not configured. Nothing is sent.
  <?php endif; ?>
</p>
<?php if ($rows === []): ?>
  <p class="rounded bg-white p-4 text-sm shadow-panel">The outbox is empty.</p>
<?php else: ?>
  <div class="overflow-x-auto rounded bg-white shadow-panel">
    <table class="min-w-full text-left text-sm">
      <caption class="sr-only">Recent Telegram notifications</caption>
      <thead class="bg-gray-100"><tr><th scope="col" class="px-3 py-2">Created (UTC)</th><th scope="col" class="px-3 py-2">Kind</th><th scope="col" class="px-3 py-2">Status</th><th scope="col" class="px-3 py-2">Attempts</th></tr></thead>
      <tbody>
        <?php foreach ($rows as $r): ?>
          <tr class="border-t border-bank-line" data-outbox-status="<?= e($r['status']) ?>">
            <td class="px-3 py-2"><?= e(substr((string) $r['created_at'], 0, 16)) ?></td>
            <td class="px-3 py-2"><?= e(ucfirst(strtolower(str_replace('_', ' ', (string) $r['kind'])))) ?></td>
            <td class="px-3 py-2"><?= e($statusLabel((string) $r['status'])) ?></td>
            <td class="px-3 py-2"><?= (int) $r['attempts'] ?></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
<?php endif; ?>
