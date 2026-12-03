<?php
/** @var array $user @var array $conversations @var array $totals */
$first = explode(' ', trim($user['name']))[0] ?? $user['name'];
$maxMb = ChatMind\Config::int('UPLOAD_MAX_MB', 30);
?>
<div class="page">
  <header class="page-head">
    <div>
      <h1><?= e(t('dash.hello', ['name' => $first])) ?></h1>
      <p class="muted"><?= e(t('dash.lead')) ?></p>
    </div>
  </header>

  <div class="llm-callout" data-llm-callout hidden>
    <?= icon('cpu') ?>
    <div>
      <b><?= e(t('llm.offline_title')) ?></b>
      <p><?= t('llm.offline_body', ['url' => '<code>' . e((string) ChatMind\Config::get('LLM_BASE_URL')) . '</code>', 'model' => '<code data-llm-model>' . e($user['llm_model'] ?: (string) ChatMind\Config::get('LLM_MODEL')) . '</code>']) ?></p>
    </div>
  </div>

  <section class="stat-row">
    <div class="stat"><span class="stat-icon"><?= icon('messages') ?></span><b data-count="<?= $totals['conversations'] ?>" data-total="conversations"><?= number_format($totals['conversations']) ?></b><span><?= e(t('dash.stat_conversations')) ?></span></div>
    <div class="stat"><span class="stat-icon"><?= icon('chart') ?></span><b data-count="<?= $totals['messages'] ?>" data-total="messages"><?= number_format($totals['messages']) ?></b><span><?= e(t('dash.stat_messages')) ?></span></div>
    <div class="stat"><span class="stat-icon"><?= icon('thumbs-up') ?></span><b data-count="<?= $totals['approved'] ?>" data-total="approved"><?= number_format($totals['approved']) ?></b><span><?= e(t('dash.stat_approved')) ?></span></div>
  </section>

  <?= ChatMind\View::partial('connect-whatsapp') ?>

  <section class="card import-card" id="import">
    <form method="post" action="/app/import" enctype="multipart/form-data" class="dropzone" data-dropzone>
      <?= csrf_field() ?>
      <input type="file" name="chat" id="chat-file" accept=".txt,.zip,.json" required hidden>
      <div class="dz-icon"><?= icon('upload') ?></div>
      <h2><?= e(t('import.title')) ?></h2>
      <p class="muted"><?= e(t('import.lead', ['mb' => $maxMb])) ?></p>
      <div class="dz-actions">
        <label for="chat-file" class="btn btn-primary"><?= icon('upload') ?> <?= e(t('import.choose')) ?></label>
      </div>
      <div class="dz-progress" hidden><span></span></div>
      <p class="dz-status" aria-live="polite"></p>
      <noscript><button class="btn btn-primary" type="submit"><?= e(t('import.submit')) ?></button></noscript>
    </form>
    <div class="import-side">
      <form method="post" action="/app/demo" class="demo-form">
        <?= csrf_field() ?>
        <div>
          <b><?= icon('sparkles') ?> <?= e(t('import.demo_title')) ?></b>
          <p class="muted small"><?= e(t('import.demo_body')) ?></p>
        </div>
        <button type="submit" class="btn btn-ghost"><?= e(t('import.demo_button')) ?></button>
      </form>
      <details class="howto">
        <summary><?= icon('info') ?> <?= e(t('import.howto')) ?></summary>
        <div class="howto-body">
          <h4>WhatsApp · iPhone</h4>
          <p><?= e(t('import.howto_ios')) ?></p>
          <h4>WhatsApp · Android</h4>
          <p><?= e(t('import.howto_android')) ?></p>
          <h4>Instagram / Messenger</h4>
          <p><?= e(t('import.howto_instagram')) ?></p>
          <h4>Telegram Desktop</h4>
          <p><?= e(t('import.howto_telegram')) ?></p>
          <p class="small muted"><?= icon('lock') ?> <?= e(t('import.privacy_note')) ?></p>
        </div>
      </details>
    </div>
  </section>

  <?php if (!empty($waiting) || !empty($promises)): ?>
    <section class="copilot">
      <?php if (!empty($waiting)): ?>
        <div class="card copilot-card">
          <h2 class="section-title"><?= icon('message') ?> <?= e(t('copilot.waiting')) ?></h2>
          <?php foreach ($waiting as $w): ?>
            <a class="copilot-item" href="/app/c/<?= $w['conversation_id'] ?>?m=<?= $w['message_id'] ?>">
              <?= ChatMind\View::partial('avatar', ['name' => $w['title'], 'size' => 'sm', 'url' => ChatMind\Chat\Media::avatarUrl($w['conversation_id'], $w['avatar'])]) ?>
              <span class="copilot-main"><b><?= e($w['title']) ?></b><span class="muted"><?= e(mb_strimwidth(str_replace("\n", ' ', $w['body']), 0, 90, '…')) ?></span></span>
              <time class="muted small"><?= e(substr((string) $w['sent_at'], 5, 11)) ?></time>
            </a>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
      <?php if (!empty($promises)): ?>
        <div class="card copilot-card">
          <h2 class="section-title"><?= icon('check') ?> <?= e(t('copilot.promises')) ?></h2>
          <?php foreach ($promises as $p): ?>
            <a class="copilot-item" href="/app/c/<?= $p['conversation_id'] ?>?m=<?= $p['message_id'] ?>">
              <span class="copilot-main"><b><?= e($p['title']) ?></b><span class="muted">“<?= e(mb_strimwidth(str_replace("\n", ' ', $p['body']), 0, 90, '…')) ?>”</span></span>
              <time class="muted small"><?= e(substr((string) $p['sent_at'], 5, 11)) ?></time>
            </a>
          <?php endforeach; ?>
          <p class="small muted"><?= e(t('copilot.promises_note')) ?></p>
        </div>
      <?php endif; ?>
    </section>
  <?php endif; ?>

  <section data-recent <?= $conversations ? '' : 'hidden' ?>>
    <h2 class="section-title"><?= e(t('dash.recent')) ?></h2>
    <div class="conv-grid" data-conv-grid>
      <?= ChatMind\View::partial('conv-grid', ['conversations' => $conversations]) ?>
    </div>
  </section>
</div>
