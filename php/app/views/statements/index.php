<?php
/** @var array $accounts @var array<int,list<string>> $months */
use Fmb\Money;
?>
<h1 class="mb-1 text-2xl font-bold text-bank-navy">Statements</h1>
<div role="note" data-simulated-statement class="mb-4 rounded border border-amber-400 bg-amber-100 px-3 py-2 text-sm font-semibold text-amber-950">
  Simulated statements. Every statement in this demo is built from fictional activity and is not a real bank statement.
</div>
<?php if ($accounts === []): ?>
  <p class="rounded bg-white p-4 text-sm shadow-panel">No accounts, so there are no statements yet.</p>
<?php else: ?>
  <?php foreach ($accounts as $a): $list = $months[(int) $a['id']] ?? []; ?>
    <section class="mb-6" aria-labelledby="acct-<?= (int) $a['id'] ?>">
      <h2 id="acct-<?= (int) $a['id'] ?>" class="mb-2 text-lg font-semibold text-bank-navy"><?= e($a['name']) ?> <span class="text-sm font-normal text-gray-600">•••• <?= e(substr((string) $a['account_number'], -4)) ?></span></h2>
      <?php if ($list === []): ?>
        <p class="rounded bg-white p-4 text-sm shadow-panel">No posted activity, so no statements.</p>
      <?php else: ?>
        <ul class="divide-y divide-bank-line rounded bg-white shadow-panel">
          <?php foreach ($list as $ym): ?>
            <li class="flex items-center justify-between px-3 py-2 text-sm">
              <a class="bank-link font-semibold" href="<?= e(url('/statements/' . ((int) $a['id']) . '/' . ($ym))) ?>">Statement for <?= e($ym) ?></a>
              <span class="text-xs text-gray-500">Simulated</span>
            </li>
          <?php endforeach; ?>
        </ul>
      <?php endif; ?>
    </section>
  <?php endforeach; ?>
<?php endif; ?>
