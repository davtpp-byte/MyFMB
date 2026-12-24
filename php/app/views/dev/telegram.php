<?php
/** @var array $rows @var ?array $message @var ?array $reply @var string $csrf */
?>
<div class="mb-4 rounded border border-amber-400 bg-amber-100 px-3 py-2 text-sm font-semibold text-amber-950" data-simulator-banner>
  SIMULATOR. Development and test only. Nothing is sent to Telegram. Button presses go through the same server
  checks as a real webhook, from the configured administrator's identity.
</div>
<h1 class="text-2xl font-bold text-bank-navy">Telegram simulator</h1>

<section aria-labelledby="sim-rows" class="mb-6">
  <h2 id="sim-rows" class="mb-2 text-lg font-bold text-bank-navy">Recent notifications</h2>
  <?php if ($rows === []): ?>
    <p class="rounded bg-white p-4 text-sm shadow-panel">No notifications yet. Run the worker, or create a request to review.</p>
  <?php endif; ?>
  <ul class="space-y-2 text-sm">
    <?php foreach ($rows as $r): ?>
      <li class="rounded bg-white p-3 shadow-panel" data-sim-row="<?= e($r['id']) ?>" data-sim-status="<?= e($r['status']) ?>">
        <?= e(ucfirst(strtolower(str_replace('_', ' ', (string) $r['kind'])))) ?> · <?= e($r['status']) ?>
        <?php if (in_array($r['kind'], ['payment', 'enrollment', 'product'], true)): ?>
          · <a class="font-semibold text-bank-blue hover:underline" href="<?= e(url('/dev/telegram?item=' . ($r['id']))) ?>">Open in simulator</a>
        <?php endif; ?>
      </li>
    <?php endforeach; ?>
  </ul>
</section>

<?php if ($message !== null): ?>
  <section aria-labelledby="sim-message" class="mb-6" data-sim-message>
    <h2 id="sim-message" class="mb-2 text-lg font-bold text-bank-navy">Simulated message</h2>
    <div class="rounded bg-white p-4 shadow-panel">
      <p class="text-sm"><?= e($message['text']) ?></p>
      <div class="mt-3 flex flex-col gap-2">
        <?php foreach ($message['buttons'] as $row): ?>
          <div class="flex flex-wrap gap-2">
            <?php foreach ($row as $button): ?>
              <?php if (isset($button['callback_data'])): ?>
                <form method="post" action="<?= e(url('/dev/telegram/press')) ?>">
                  <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
                  <input type="hidden" name="callback" value="<?= e($button['callback_data']) ?>">
                  <button class="rounded border border-bank-blue px-3 py-1 text-sm font-semibold text-bank-blue hover:bg-blue-50" data-sim-button><?= e($button['text']) ?> (simulated)</button>
                </form>
              <?php else: ?>
                <span class="rounded border border-bank-line px-3 py-1 text-sm text-gray-700">Link: <?= e($button['text']) ?> (not followed)</span>
              <?php endif; ?>
            <?php endforeach; ?>
          </div>
        <?php endforeach; ?>
      </div>
    </div>
  </section>
<?php endif; ?>

<?php if ($reply !== null): ?>
  <section aria-labelledby="sim-reply" class="mb-6" data-sim-reply>
    <h2 id="sim-reply" class="mb-2 text-lg font-bold text-bank-navy">Reply from the bot (simulated)</h2>
    <div class="rounded bg-white p-4 shadow-panel">
      <p class="text-sm" role="status"><?= e($reply['text']) ?></p>
      <div class="mt-3 flex flex-col gap-2">
        <?php foreach (($reply['reply_markup']['inline_keyboard'] ?? []) as $row): ?>
          <div class="flex flex-wrap gap-2">
            <?php foreach ($row as $button): ?>
              <?php if (isset($button['callback_data'])): ?>
                <form method="post" action="<?= e(url('/dev/telegram/press')) ?>">
                  <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
                  <input type="hidden" name="callback" value="<?= e($button['callback_data']) ?>">
                  <button class="rounded border border-bank-blue px-3 py-1 text-sm font-semibold text-bank-blue hover:bg-blue-50"><?= e($button['text']) ?> (simulated)</button>
                </form>
              <?php else: ?>
                <span class="rounded border border-bank-line px-3 py-1 text-sm text-gray-700"><?= e($button['text']) ?> (not followed)</span>
              <?php endif; ?>
            <?php endforeach; ?>
          </div>
        <?php endforeach; ?>
      </div>
    </div>
  </section>
<?php endif; ?>
