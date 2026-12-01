<?php
use ChatMind\Chat\Conversations;

/** @var array $user @var array $conversations @var int|null $active */
$folders = Conversations::FOLDERS;
?>
<!doctype html>
<html lang="<?= e(ChatMind\I18n::locale()) ?>">
<head>
<?= ChatMind\View::partial('head', ['title' => $title ?? '']) ?>
</head>
<body class="page-app">
<div class="app-shell">
  <aside class="sidebar" id="sidebar">
    <div class="sidebar-head">
      <a class="brand" href="/app"><?= icon('logo', 'brand-mark') ?><span>ChatMind</span></a>
      <button type="button" class="icon-btn sidebar-close" data-sidebar-close aria-label="<?= e(t('common.close')) ?>"><?= icon('x') ?></button>
    </div>

    <a class="btn btn-primary btn-block" href="/app#import"><?= icon('plus') ?> <?= e(t('nav.new_import')) ?></a>

    <button type="button" class="search-trigger" data-palette-open>
      <?= icon('search') ?><span><?= e(t('nav.search')) ?></span><kbd>Ctrl K</kbd>
    </button>

    <div class="folder-filter" role="tablist" aria-label="<?= e(t('nav.folders')) ?>">
      <button type="button" class="is-active" data-folder="all"><?= e(t('folder.all')) ?></button>
      <?php foreach ($folders as $f): ?>
        <button type="button" data-folder="<?= e($f) ?>"><?= e(t('folder.' . $f)) ?></button>
      <?php endforeach; ?>
    </div>

    <nav class="conv-list" aria-label="<?= e(t('nav.conversations')) ?>">
      <?php if (!$conversations): ?>
        <p class="conv-empty"><?= e(t('nav.no_conversations')) ?></p>
      <?php endif; ?>
      <?php foreach ($conversations as $conv): ?>
        <a href="/app/c/<?= $conv['id'] ?>" class="conv-item <?= $active === $conv['id'] ? 'is-active' : '' ?>"
           data-folder="<?= e($conv['folder']) ?>" data-title="<?= e(mb_strtolower($conv['title'])) ?>">
          <?= ChatMind\View::partial('avatar', ['name' => $conv['title'], 'size' => 'sm']) ?>
          <span class="conv-meta">
            <span class="conv-title"><?= e($conv['title']) ?></span>
            <span class="conv-sub"><?= e(compact_number($conv['message_count'])) ?> <?= e(t('common.msgs')) ?> · <?= e(human_date($conv['last_at'])) ?></span>
          </span>
          <span class="source-dot source-<?= e($conv['source']) ?>" title="<?= e(t('source.' . $conv['source'])) ?>"></span>
        </a>
      <?php endforeach; ?>
    </nav>

    <div class="sidebar-foot">
      <div class="llm-pill" data-llm-status title="<?= e(t('llm.status_title')) ?>">
        <span class="dot"></span><span class="label"><?= e(t('llm.checking')) ?></span>
      </div>
      <div class="sidebar-actions">
        <a class="icon-btn" href="/app/settings" aria-label="<?= e(t('nav.settings')) ?>" title="<?= e(t('nav.settings')) ?>"><?= icon('settings') ?></a>
        <button type="button" class="icon-btn" data-theme-toggle aria-label="<?= e(t('common.toggle_theme')) ?>" title="<?= e(t('common.toggle_theme')) ?>"><?= icon('moon', 'theme-dark') ?><?= icon('sun', 'theme-light') ?></button>
        <form method="post" action="/logout">
          <?= csrf_field() ?>
          <button type="submit" class="icon-btn" aria-label="<?= e(t('nav.logout')) ?>" title="<?= e(t('nav.logout')) ?>"><?= icon('logout') ?></button>
        </form>
      </div>
      <div class="me-card">
        <?= ChatMind\View::partial('avatar', ['name' => $user['name'], 'size' => 'sm']) ?>
        <span><b><?= e($user['name']) ?></b><small><?= e($user['email']) ?></small></span>
      </div>
    </div>
  </aside>
  <div class="sidebar-backdrop" data-sidebar-close></div>

  <div class="main">
    <header class="mobile-bar">
      <button type="button" class="icon-btn" data-sidebar-open aria-label="<?= e(t('nav.menu')) ?>"><?= icon('menu') ?></button>
      <a class="brand" href="/app"><?= icon('logo', 'brand-mark') ?><span>ChatMind</span></a>
      <button type="button" class="icon-btn" data-palette-open aria-label="<?= e(t('nav.search')) ?>"><?= icon('search') ?></button>
    </header>
    <?php if (!empty($flash)): ?>
      <div class="flash flash-<?= e($flash['type']) ?>" role="status"><?= icon($flash['type'] === 'error' ? 'alert' : 'check') ?> <?= e($flash['message']) ?></div>
    <?php endif; ?>
    <?= $content ?>
  </div>
</div>

<dialog class="palette" id="palette" aria-label="<?= e(t('nav.search')) ?>">
  <div class="palette-input">
    <?= icon('search') ?>
    <input type="search" placeholder="<?= e(t('palette.placeholder')) ?>" autocomplete="off" spellcheck="false">
    <kbd>Esc</kbd>
  </div>
  <div class="palette-results" role="listbox"></div>
  <div class="palette-foot"><span><kbd>↑</kbd><kbd>↓</kbd> <?= e(t('palette.navigate')) ?></span><span><kbd>Enter</kbd> <?= e(t('palette.open')) ?></span></div>
</dialog>
<script type="application/json" id="cm-conversations"><?= json_encode(array_map(static fn ($c) => ['id' => $c['id'], 'title' => $c['title'], 'count' => $c['message_count']], $conversations), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?></script>
<div class="toasts" aria-live="polite"></div>
</body>
</html>
