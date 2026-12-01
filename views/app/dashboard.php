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
    <div class="stat"><span class="stat-icon"><?= icon('messages') ?></span><b data-count="<?= $totals['conversations'] ?>"><?= number_format($totals['conversations']) ?></b><span><?= e(t('dash.stat_conversations')) ?></span></div>
    <div class="stat"><span class="stat-icon"><?= icon('chart') ?></span><b data-count="<?= $totals['messages'] ?>"><?= number_format($totals['messages']) ?></b><span><?= e(t('dash.stat_messages')) ?></span></div>
    <div class="stat"><span class="stat-icon"><?= icon('thumbs-up') ?></span><b data-count="<?= $totals['approved'] ?>"><?= number_format($totals['approved']) ?></b><span><?= e(t('dash.stat_approved')) ?></span></div>
  </section>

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
          <h4>Telegram Desktop</h4>
          <p><?= e(t('import.howto_telegram')) ?></p>
          <p class="small muted"><?= icon('lock') ?> <?= e(t('import.privacy_note')) ?></p>
        </div>
      </details>
    </div>
  </section>

  <?php if ($conversations): ?>
    <section>
      <h2 class="section-title"><?= e(t('dash.recent')) ?></h2>
      <div class="conv-grid">
        <?php foreach (array_slice($conversations, 0, 9) as $conv): ?>
          <a class="conv-card" href="/app/c/<?= $conv['id'] ?>">
            <div class="conv-card-top">
              <?= ChatMind\View::partial('avatar', ['name' => $conv['title']]) ?>
              <span class="badge"><?= e(t('folder.' . $conv['folder'])) ?></span>
            </div>
            <h3><?= e($conv['title']) ?></h3>
            <p class="muted small"><?= e(t('source.' . $conv['source'])) ?> · <?= e(t('dash.participants', ['n' => count($conv['participants'])])) ?></p>
            <div class="conv-card-foot">
              <span><?= icon('messages') ?> <?= e(compact_number($conv['message_count'])) ?></span>
              <span><?= icon('clock') ?> <?= e(human_date($conv['last_at'])) ?></span>
            </div>
          </a>
        <?php endforeach; ?>
      </div>
    </section>
  <?php endif; ?>
</div>
