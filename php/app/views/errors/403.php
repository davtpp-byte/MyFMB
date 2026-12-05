<?php /** @var string $message */ ?>
<section class="mx-auto mt-10 max-w-md rounded bg-white p-6 text-center shadow-panel">
  <h1 class="mb-2 text-xl font-bold text-bank-navy">Access denied</h1>
  <p class="text-sm text-gray-700"><?= e($message !== '' ? $message : 'You do not have permission to view this page.') ?></p>
  <p class="mt-4 text-sm"><a class="bank-link" href="<?= e(url('/dashboard')) ?>">Return to your accounts</a></p>
</section>
