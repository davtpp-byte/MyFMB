<?php
/** @var string $mode @var string $requested @var string $environment @var list<string> $problems @var array $rows */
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
<?php $problemText = ['mode-unknown' => 'TELEGRAM_MODE is not a recognised value.', 'mock-requires-development-environment' => 'Mock mode needs FMB_ENVIRONMENT set to development or test.', 'admin-user-missing' => 'TELEGRAM_ADMIN_USER_ID is missing.', 'admin-chat-missing' => 'TELEGRAM_ADMIN_CHAT_ID is missing.', 'admin-db-user-missing' => 'TELEGRAM_ADMIN_DB_USER_ID is missing.', 'webhook-secret-too-short' => 'TELEGRAM_WEBHOOK_SECRET must be at least 32 characters.', 'bot-token-missing' => 'TELEGRAM_BOT_TOKEN is missing.', 'base-url-not-https' => 'APP_BASE_URL must be an https address for live delivery.', 'base-url-has-path' => 'APP_BASE_URL must be the site address only. Put the folder in FMB_BASE_PATH.', 'admin-identity-not-numeric' => 'Telegram identifiers must be numbers.']; ?>
<div class="mb-4 rounded border px-3 py-2 text-sm <?= $mode === 'live' ? 'border-teal-600 bg-teal-50 text-teal-900' : 'border-amber-400 bg-amber-100 text-amber-950' ?>" data-telegram-mode="<?= e($mode) ?>">
  <p class="font-semibold">
    <?php if ($mode === 'off'): ?>Delivery is off. Notifications wait in the outbox and nothing is sent.
    <?php elseif ($mode === 'mock'): ?>SIMULATED delivery. Rows are marked "Simulated (not sent)". Nothing reaches Telegram.
    <?php elseif ($mode === 'live'): ?>Live delivery to the administrator's private Telegram chat.
    <?php else: ?>Delivery is BLOCKED because the configuration is invalid. Nothing is sent and nothing is marked sent.
    <?php endif; ?>
  </p>
  <p class="mt-1 text-xs">Requested mode: <?= e($requested) ?> · environment: <?= e($environment) ?></p>
  <?php if ($problems !== []): ?>
    <ul class="mt-2 list-disc pl-5 text-xs" data-telegram-problems>
      <?php foreach ($problems as $code): ?><li><?= e($problemText[$code] ?? 'Configuration problem.') ?></li><?php endforeach; ?>
    </ul>
  <?php endif; ?>
</div>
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
            <td class="px-3 py-2"><?= e($statusLabel((string) $r['status'])) ?><?php if (!empty($r['last_error'])): ?><span class="block text-xs text-gray-600"><?= e($r['last_error']) ?></span><?php endif; ?></td>
            <td class="px-3 py-2"><?= (int) $r['attempts'] ?></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
<?php endif; ?>
