<?php
use ChatMind\I18n;

/** @var array $user @var array $llm */
?>
<div class="page page-narrow">
  <header class="page-head">
    <div>
      <h1><?= e(t('settings.title')) ?></h1>
      <p class="muted"><?= e(t('settings.lead')) ?></p>
    </div>
  </header>

  <form method="post" action="/app/settings" class="card settings-card">
    <?= csrf_field() ?>
    <h2><?= icon('user') ?> <?= e(t('settings.profile')) ?></h2>
    <div class="grid-2">
      <label class="field">
        <span><?= e(t('auth.name')) ?></span>
        <input type="text" name="name" value="<?= e($user['name']) ?>" maxlength="120" required>
        <small><?= e(t('auth.name_hint')) ?></small>
      </label>
      <label class="field">
        <span><?= e(t('common.language')) ?></span>
        <select name="locale">
          <?php foreach (I18n::LOCALES as $code => $label): ?>
            <option value="<?= e($code) ?>" <?= $user['locale'] === $code ? 'selected' : '' ?>><?= e($label) ?></option>
          <?php endforeach; ?>
        </select>
      </label>
    </div>

    <h2><?= icon('cpu') ?> <?= e(t('settings.model')) ?></h2>
    <div class="llm-box">
      <div class="llm-row"><span class="muted"><?= e(t('settings.endpoint')) ?></span><code><?= e($llm['base_url']) ?></code></div>
      <div class="llm-row"><span class="muted"><?= e(t('settings.status')) ?></span><span class="llm-pill" data-llm-status><span class="dot"></span><span class="label"><?= e(t('llm.checking')) ?></span></span></div>
    </div>
    <label class="field">
      <span><?= e(t('settings.model_override')) ?></span>
      <input type="text" name="llm_model" value="<?= e($user['llm_model'] ?? '') ?>" placeholder="<?= e($llm['default_model']) ?>" list="model-list" data-model-input>
      <datalist id="model-list"></datalist>
      <small><?= e(t('settings.model_hint')) ?></small>
    </label>
    <p class="small muted"><?= icon('info') ?> <?= t('settings.endpoint_hint') ?></p>

    <div class="form-actions">
      <button type="submit" class="btn btn-primary"><?= icon('check') ?> <?= e(t('common.save')) ?></button>
    </div>
  </form>

  <?= ChatMind\View::partial('connect-whatsapp') ?>

  <?= ChatMind\View::partial('writing-profile', ['summary' => $profile]) ?>

  <section class="card settings-card">
    <h2><?= icon('shield') ?> <?= e(t('settings.data')) ?></h2>
    <p class="muted"><?= e(t('settings.data_lead')) ?></p>
    <div class="data-actions">
      <a class="btn btn-ghost" href="/app/settings/export"><?= icon('download') ?> <?= e(t('settings.export')) ?></a>
    </div>

    <details class="danger-zone">
      <summary><?= icon('alert') ?> <?= e(t('settings.delete_account')) ?></summary>
      <form method="post" action="/app/settings/delete-account" data-confirm="<?= e(t('settings.delete_confirm')) ?>">
        <?= csrf_field() ?>
        <p class="small"><?= e(t('settings.delete_body')) ?></p>
        <label class="field">
          <span><?= e(t('auth.password')) ?></span>
          <input type="password" name="password" required autocomplete="current-password">
        </label>
        <button type="submit" class="btn btn-danger"><?= icon('trash') ?> <?= e(t('settings.delete_forever')) ?></button>
      </form>
    </details>
  </section>

  <p class="muted small center">ChatMind v<?= e(CM_VERSION) ?> · PHP <?= e(PHP_VERSION) ?> · <?= e(ChatMind\Database::driver()) ?></p>
</div>
