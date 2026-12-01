<!doctype html>
<html lang="<?= e(ChatMind\I18n::locale()) ?>">
<head>
<?= ChatMind\View::partial('head', ['title' => '']) ?>
</head>
<body class="page-landing">
<header class="lp-nav">
  <a class="brand" href="/"><?= icon('logo', 'brand-mark') ?><span>ChatMind</span></a>
  <nav class="lp-links">
    <a href="#how"><?= e(t('landing.nav_how')) ?></a>
    <a href="#features"><?= e(t('landing.nav_features')) ?></a>
    <a href="#privacy"><?= e(t('landing.nav_privacy')) ?></a>
  </nav>
  <div class="lp-actions">
    <?= ChatMind\View::partial('lang-switch') ?>
    <button type="button" class="icon-btn" data-theme-toggle aria-label="<?= e(t('common.toggle_theme')) ?>"><?= icon('moon', 'theme-dark') ?><?= icon('sun', 'theme-light') ?></button>
    <?php if (!empty($user)): ?>
      <a class="btn btn-primary btn-sm" href="/app"><?= e(t('landing.open_app')) ?> <?= icon('arrow-right') ?></a>
    <?php else: ?>
      <a class="btn btn-ghost btn-sm" href="/login"><?= e(t('auth.sign_in')) ?></a>
      <a class="btn btn-primary btn-sm" href="/register"><?= e(t('landing.get_started')) ?></a>
    <?php endif; ?>
  </div>
</header>
<?= $content ?>
<footer class="lp-footer">
  <a class="brand" href="/"><?= icon('logo', 'brand-mark') ?><span>ChatMind</span></a>
  <p><?= e(t('landing.footer')) ?></p>
  <p class="muted">v<?= e(CM_VERSION) ?></p>
</footer>
</body>
</html>
