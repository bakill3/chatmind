<?php /** Sidebar conversation list. Also rendered by /api/conversations for live updates. @var array $conversations @var ?int $active */ ?>
<?php if (!$conversations): ?>
  <p class="conv-empty"><?= e(t('nav.no_conversations')) ?></p>
<?php endif; ?>
<?php foreach ($conversations as $conv): ?>
  <a href="/app/c/<?= $conv['id'] ?>" class="conv-item <?= ($active ?? null) === $conv['id'] ? 'is-active' : '' ?>"
     data-id="<?= $conv['id'] ?>" data-folder="<?= e($conv['folder']) ?>" data-title="<?= e(mb_strtolower($conv['title'])) ?>">
    <?= ChatMind\View::partial('avatar', ['name' => $conv['title'], 'size' => 'sm', 'url' => $conv['avatar_url'] ?? null]) ?>
    <span class="conv-meta">
      <span class="conv-title"><?= e($conv['title']) ?></span>
      <span class="conv-sub"><?= e(compact_number($conv['message_count'])) ?> <?= e(t('common.msgs')) ?> · <?= e(human_date($conv['last_at'])) ?></span>
    </span>
    <span class="source-dot source-<?= e($conv['source']) ?>" title="<?= e(t('source.' . $conv['source'])) ?>"></span>
  </a>
<?php endforeach; ?>
