<?php use ChatMind\I18n; ?>
<div class="lang-switch" role="group" aria-label="<?= e(t('common.language')) ?>">
  <?php foreach (I18n::LOCALES as $code => $label): ?>
    <a href="/lang/<?= e($code) ?>" class="<?= I18n::locale() === $code ? 'is-active' : '' ?>" hreflang="<?= e($code) ?>" title="<?= e($label) ?>"><?= e(strtoupper($code)) ?></a>
  <?php endforeach; ?>
</div>
