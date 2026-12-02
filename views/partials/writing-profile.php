<?php
/** Cross-conversation profile: measured habits + optional AI personality read. @var array $summary */
$p = $summary['profile'] ?? [];
$fp = $p['fingerprint'] ?? null;
$persona = $summary['persona'] ?? null;
?>
<section class="card settings-card" data-persona-card>
  <h2><?= icon('fingerprint') ?> <?= e(t('profile.title')) ?></h2>
  <p class="muted"><?= e(t('profile.lead', ['messages' => number_format((int) ($p['messages'] ?? 0)), 'chats' => number_format((int) ($p['conversations'] ?? 0))])) ?></p>

  <?php if ($fp): ?>
    <ul class="fp-list">
      <li><span><?= e(t('insights.fp_length')) ?></span><b><?= e(t('insights.fp_words', ['n' => $fp['avg_words']])) ?></b></li>
      <li><span><?= e(t('insights.fp_burst')) ?></span><b><?= e($fp['avg_burst']) ?>×</b></li>
      <li><span><?= e(t('insights.fp_lower')) ?></span><b><?= e($fp['lowercase_start_pct']) ?>%</b></li>
      <li><span><?= e(t('insights.fp_emoji')) ?></span><b><?= e($fp['emoji_pct']) ?>% <?= e(implode(' ', array_slice($fp['top_emojis'], 0, 3))) ?></b></li>
      <li><span><?= e(t('insights.fp_laugh')) ?></span><b><?= $fp['laugh'] ? '“' . e($fp['laugh']) . '”' : '—' ?></b></li>
    </ul>
  <?php else: ?>
    <p class="muted small"><?= e(t('profile.empty')) ?></p>
  <?php endif; ?>

  <div class="persona-head">
    <h3><?= icon('sparkles') ?> <?= e(t('profile.persona_title')) ?></h3>
    <button type="button" class="btn btn-ghost btn-sm" data-persona-run><?= icon('refresh') ?> <span><?= e($persona ? t('insights.ai_rerun') : t('profile.persona_run')) ?></span></button>
  </div>
  <div data-persona-body>
    <?php if ($persona): ?>
      <p class="profile-summary"><?= e($persona['summary']) ?></p>
      <div class="profile-cols">
        <?php if (!empty($persona['interests'])): ?><div><h4><?= e(t('profile.interests')) ?></h4><ul><?php foreach ($persona['interests'] as $x): ?><li><?= e($x) ?></li><?php endforeach; ?></ul></div><?php endif; ?>
        <?php if (!empty($persona['humor'])): ?><div><h4><?= e(t('profile.humor')) ?></h4><p><?= e($persona['humor']) ?></p></div><?php endif; ?>
        <?php if (!empty($persona['quirks'])): ?><div><h4><?= e(t('profile.quirks')) ?></h4><ul><?php foreach ($persona['quirks'] as $x): ?><li><?= e($x) ?></li><?php endforeach; ?></ul></div><?php endif; ?>
      </div>
      <p class="muted small"><?= e(t('insights.ai_by', ['model' => $persona['model'] ?? ''])) ?></p>
    <?php else: ?>
      <p class="muted small"><?= e(t('profile.persona_empty')) ?></p>
    <?php endif; ?>
  </div>
</section>
