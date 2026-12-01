<main class="error-page">
  <div class="error-code"><?= (int) $code ?></div>
  <h1><?= e($message) ?></h1>
  <a class="btn btn-primary" href="/"><?= icon('arrow-right') ?> <?= e(t('error.home')) ?></a>
</main>
