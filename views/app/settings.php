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

    <h2><?= icon('moon') ?> <?= e(t('shadow.title')) ?></h2>
    <label class="switch">
      <input type="checkbox" name="shadow_mode" value="1" <?= (int) ($user['shadow_mode'] ?? 1) === 1 ? 'checked' : '' ?>>
      <span class="switch-track"></span> <?= e(t('shadow.toggle')) ?>
    </label>
    <p class="small muted"><?= e(t('shadow.hint')) ?></p>
    <?php if (($shadow['paired'] ?? 0) > 0): ?>
      <p class="small"><?= e(t('shadow.stats', [
          'paired' => $shadow['paired'],
          'rate' => round($shadow['rate']['mean'] * 100),
          'lo' => round($shadow['rate']['lo'] * 100),
          'hi' => round($shadow['rate']['hi'] * 100),
      ])) ?></p>
      <?php if (($shadow['intent_miss'] ?? 0) > 0 && ($shadow['same'] ?? 0) > 0): ?>
        <p class="small"><?= e(t('shadow.intent', [
            'miss' => $shadow['intent_miss'],
            'same' => $shadow['same'],
            'rate' => round($shadow['style_rate']['mean'] * 100),
            'lo' => round($shadow['style_rate']['lo'] * 100),
            'hi' => round($shadow['style_rate']['hi'] * 100),
        ])) ?></p>
      <?php endif; ?>
      <p class="small muted"><?= icon('info') ?> <?= e(t('shadow.stats_note')) ?></p>
    <?php elseif (($shadow['drafts'] ?? 0) > 0): ?>
      <p class="small muted"><?= e(t('shadow.waiting', ['n' => $shadow['drafts']])) ?></p>
    <?php endif; ?>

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
        <label class="field">
          <span><?= e(t('settings.delete_type_email', ['email' => $user['email']])) ?></span>
          <input type="text" name="confirm_email" required autocomplete="off" spellcheck="false">
        </label>
        <p class="small muted"><?= e(t('settings.delete_backup_note')) ?></p>
        <button type="submit" class="btn btn-danger"><?= icon('trash') ?> <?= e(t('settings.delete_forever')) ?></button>
      </form>
    </details>
  </section>

  <p class="muted small center">ChatMind v<?= e(CM_VERSION) ?> · PHP <?= e(PHP_VERSION) ?> · <?= e(ChatMind\Database::driver()) ?></p>
</div>
