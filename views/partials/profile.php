<?php /** @var array $profile */ ?>
<div class="profile">
  <div class="profile-tags">
    <?php if (!empty($profile['relationship'])): ?><span class="chip is-on"><?= icon('heart') ?> <?= e($profile['relationship']) ?></span><?php endif; ?>
    <?php foreach ((array) ($profile['tone'] ?? []) as $tag): ?><span class="chip"><?= e($tag) ?></span><?php endforeach; ?>
  </div>
  <?php if (!empty($profile['summary'])): ?><p class="profile-summary"><?= e($profile['summary']) ?></p><?php endif; ?>
  <div class="profile-cols">
    <?php if (!empty($profile['topics'])): ?>
      <div><h4><?= e(t('insights.ai_topics')) ?></h4><ul><?php foreach ($profile['topics'] as $tp): ?><li><?= e($tp) ?></li><?php endforeach; ?></ul></div>
    <?php endif; ?>
    <?php if (!empty($profile['dynamic'])): ?>
      <div><h4><?= e(t('insights.ai_dynamic')) ?></h4><p><?= e($profile['dynamic']) ?></p></div>
    <?php endif; ?>
    <?php if (!empty($profile['tip'])): ?>
      <div class="profile-tip"><h4><?= icon('wand') ?> <?= e(t('insights.ai_tip')) ?></h4><p><?= e($profile['tip']) ?></p></div>
    <?php endif; ?>
  </div>
  <?php if (!empty($profile['model'])): ?><p class="muted small"><?= e(t('insights.ai_by', ['model' => $profile['model']])) ?></p><?php endif; ?>
</div>
