<?php
/** Ask your chats. @var string $q */
?>
<div class="page page-narrow">
  <header class="page-head">
    <div>
      <h1><?= e(t('memory.title')) ?></h1>
      <p class="muted"><?= e(t('memory.lead')) ?></p>
    </div>
  </header>

  <section class="card" data-memory>
    <form class="memory-form" data-memory-form>
      <input type="text" name="q" value="<?= e($q) ?>" maxlength="300" autocomplete="off" placeholder="<?= e(t('memory.placeholder')) ?>" aria-label="<?= e(t('memory.title')) ?>" required>
      <button type="submit" class="btn btn-primary"><?= icon('search') ?> <?= e(t('memory.ask')) ?></button>
    </form>
    <div class="memory-out" data-memory-out aria-live="polite"></div>
    <p class="small muted"><?= icon('shield') ?> <?= e(t('memory.privacy')) ?></p>
  </section>
</div>
