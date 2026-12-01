<?php /** @var array $r @var string $me */ ?>
<article class="reply-item" data-reply-id="<?= (int) $r['id'] ?>">
  <div class="reply-pair">
    <div class="bubble them"><?= nl2br(e($r['incoming'])) ?></div>
    <div class="bubble me"><?= nl2br(e($r['reply'])) ?></div>
  </div>
  <footer>
    <span class="muted small"><?= $r['tone'] ? e(t('tone.' . $r['tone'])) . ' · ' : '' ?><?= e(human_date($r['created_at'], true)) ?></span>
    <button type="button" class="icon-btn icon-btn-sm" data-reply-delete aria-label="<?= e(t('replies.delete')) ?>" title="<?= e(t('replies.delete')) ?>"><?= icon('trash') ?></button>
  </footer>
</article>
