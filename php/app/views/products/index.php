<?php
/** @var array $products @var array $applications @var array $accounts @var array|null $notice @var string $csrf */
use Fmb\Products;

$kindNote = static fn (string $kind): string => match ($kind) {
    'DEBIT_CARD' => 'A debit card is issued after approval, on the checking account you choose.',
    'CREDIT_CARD' => 'A credit account and card are opened after approval.',
    default => 'The account opens after approval.',
};
$statusText = static fn (string $s): string => match ($s) {
    'PENDING_APPROVAL' => 'Waiting for review',
    'APPROVED' => 'Approved',
    'REJECTED' => 'Rejected',
    default => $s,
};
$checking = array_values(array_filter($accounts, static fn (array $a): bool => Products::isCheckingLikeType((string) $a['type'])));
?>
<h1 class="text-2xl font-bold text-bank-navy">Products</h1>
<p class="mb-5 text-sm text-gray-700">Apply for an account or card. Nothing is opened or issued until an administrator approves your application.</p>

<?php if (!empty($notice)): ?>
  <div role="<?= $notice['error'] ? 'alert' : 'status' ?>" class="mb-4 rounded border px-4 py-3 text-sm <?= $notice['error'] ? 'border-bank-red bg-red-50 text-bank-redDark' : 'border-teal-600 bg-teal-50 text-teal-900' ?>"><?= e($notice['text']) ?></div>
<?php endif; ?>

<section aria-labelledby="catalog-heading" class="mb-8">
  <h2 id="catalog-heading" class="mb-3 text-xl font-bold text-bank-navy">Available products</h2>
  <div class="grid gap-4 md:grid-cols-2">
    <?php foreach ($products as $p): ?>
      <article class="rounded bg-white p-4 shadow-panel" data-product="<?= e($p['code']) ?>">
        <h3 class="font-semibold"><?= e($p['name']) ?></h3>
        <p class="mt-1 text-sm text-gray-700"><?= e($p['description']) ?></p>
        <p class="mt-1 text-xs text-gray-600"><?= e($kindNote($p['kind'])) ?></p>
        <form method="post" action="<?= e(url('/products/apply')) ?>" class="mt-3 grid gap-2" data-apply-form>
          <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
          <input type="hidden" name="productCode" value="<?= e($p['code']) ?>">
          <?php if ($p['kind'] === 'DEBIT_CARD'): ?>
            <?php if ($checking === []): ?>
              <p class="text-sm text-gray-700">Open a checking account first to apply for a debit card.</p>
            <?php else: ?>
              <label class="text-sm font-semibold">Draw from
                <select name="linkedAccountId" required class="mt-1 w-full rounded border border-bank-line px-3 py-2">
                  <?php foreach ($checking as $a): ?><option value="<?= (int) $a['id'] ?>"><?= e($a['name']) ?></option><?php endforeach; ?>
                </select>
              </label>
            <?php endif; ?>
          <?php endif; ?>
          <label class="text-sm font-semibold">Nickname (optional)
            <input name="nickname" maxlength="40" autocomplete="off" placeholder="<?= e($p['shortName']) ?>" class="mt-1 w-full rounded border border-bank-line px-3 py-2">
          </label>
          <?php if ($p['kind'] !== 'DEBIT_CARD' || $checking !== []): ?>
            <div><button class="rounded bg-bank-blue px-4 py-2 text-sm font-semibold text-white hover:bg-bank-blueDark">Apply</button></div>
          <?php endif; ?>
        </form>
      </article>
    <?php endforeach; ?>
  </div>
</section>

<section aria-labelledby="applications-heading" class="mb-8">
  <h2 id="applications-heading" class="mb-2 text-xl font-bold text-bank-navy">Your applications</h2>
  <?php if ($applications === []): ?>
    <p class="rounded bg-white p-4 text-sm shadow-panel">No applications yet.</p>
  <?php endif; ?>
  <?php foreach ($applications as $app): $product = Products::byCode((string) $app['product_code']); ?>
    <article class="mb-3 rounded bg-white p-4 shadow-panel" data-application="<?= (int) $app['id'] ?>" data-application-status="<?= e($app['status']) ?>">
      <h3 class="font-semibold"><?= e($product['name'] ?? $app['product_code']) ?><?php if (!empty($app['nickname'])): ?> <span class="text-sm font-normal text-gray-600">· <?= e($app['nickname']) ?></span><?php endif; ?></h3>
      <p class="mt-1 text-xs font-bold uppercase text-gray-700"><?= e($statusText((string) $app['status'])) ?></p>
    </article>
  <?php endforeach; ?>
</section>
