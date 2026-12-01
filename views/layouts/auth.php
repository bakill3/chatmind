<!doctype html>
<html lang="<?= e(ChatMind\I18n::locale()) ?>">
<head>
<?= ChatMind\View::partial('head', ['title' => $title ?? '']) ?>
</head>
<body class="page-auth">
<div class="auth-shell">
  <aside class="auth-side">
    <div class="grid-bg" aria-hidden="true"></div>
    <a class="brand" href="/"><?= icon('logo', 'brand-mark') ?><span>ChatMind</span></a>
    <div class="auth-quote">
      <div class="auth-bubbles">
        <div class="bubble them">can you send the deck before 5?</div>
        <div class="bubble me">on it, sending in 10 👍</div>
      </div>
      <h2><?= e(t('auth.side_title')) ?></h2>
      <ul class="checklist">
        <li><?= icon('check') ?> <?= e(t('auth.side_1')) ?></li>
        <li><?= icon('check') ?> <?= e(t('auth.side_2')) ?></li>
        <li><?= icon('check') ?> <?= e(t('auth.side_3')) ?></li>
      </ul>
    </div>
    <p class="muted small">v<?= e(CM_VERSION) ?></p>
  </aside>
  <main class="auth-main">
    <div class="auth-top">
      <?= ChatMind\View::partial('lang-switch') ?>
      <button type="button" class="icon-btn" data-theme-toggle aria-label="<?= e(t('common.toggle_theme')) ?>"><?= icon('moon', 'theme-dark') ?><?= icon('sun', 'theme-light') ?></button>
    </div>
    <div class="auth-card">
      <?= $content ?>
    </div>
  </main>
</div>
</body>
</html>
