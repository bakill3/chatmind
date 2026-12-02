<?php /** Dashboard "recent conversations" cards. Also rendered by /api/conversations. @var array $conversations */ ?>
<?php foreach (array_slice($conversations, 0, 9) as $conv): ?>
  <a class="conv-card" href="/app/c/<?= $conv['id'] ?>">
    <div class="conv-card-top">
      <?= ChatMind\View::partial('avatar', ['name' => $conv['title'], 'url' => $conv['avatar_url'] ?? null]) ?>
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
