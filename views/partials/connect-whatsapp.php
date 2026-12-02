<?php /** Live WhatsApp connection card. State is rendered by app.js from /api/connections. */ ?>
<section class="card connect-card" data-connect="whatsapp">
  <div class="connect-main">
    <div class="connect-icon"><?= icon('zap') ?></div>
    <div class="connect-copy">
      <h2><?= e(t('connect.title')) ?> <span class="badge" data-connect-badge hidden></span></h2>
      <p class="muted" data-connect-text><?= e(t('connect.lead')) ?></p>
      <div class="connect-stats" data-connect-stats hidden></div>
    </div>
    <div class="connect-actions">
      <button type="button" class="btn btn-primary" data-connect-start><?= icon('zap') ?> <?= e(t('connect.button')) ?></button>
      <button type="button" class="btn btn-ghost btn-sm" data-connect-stop hidden><?= e(t('connect.disconnect')) ?></button>
    </div>
  </div>
  <div class="connect-qr" data-connect-qr hidden>
    <div class="qr-box"><img alt="<?= e(t('connect.qr_alt')) ?>" data-connect-qr-img></div>
    <ol class="qr-steps">
      <li><?= e(t('connect.step1')) ?></li>
      <li><?= e(t('connect.step2')) ?></li>
      <li><?= e(t('connect.step3')) ?></li>
      <li><?= e(t('connect.step4')) ?></li>
    </ol>
  </div>
  <p class="connect-note muted small" data-connect-note hidden></p>
</section>
