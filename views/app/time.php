<?php
/** Time Machine. @var string $date @var string $month @var array $chats @var array $days @var array $earlier */
$first = strtotime($month . '-01');
$prevMonth = date('Y-m-d', strtotime('-1 month', $first));
$nextMonth = date('Y-m-d', strtotime('+1 month', $first));
$max = max([1] + array_values($days));
?>
<div class="page page-narrow">
  <header class="page-head">
    <div>
      <h1><?= e(t('time.title')) ?></h1>
      <p class="muted"><?= e(t('time.lead')) ?></p>
    </div>
  </header>

  <section class="card time-cal">
    <div class="time-cal-head">
      <a class="icon-btn" href="/app/time?d=<?= e($prevMonth) ?>" aria-label="<?= e(t('time.prev')) ?>"><?= icon('chevron-left') ?></a>
      <b><?= e(date('Y-m', $first)) ?></b>
      <a class="icon-btn" href="/app/time?d=<?= e($nextMonth) ?>" aria-label="<?= e(t('time.next')) ?>"><?= icon('chevron-right') ?></a>
      <form method="get" action="/app/time" class="time-jump"><input type="date" name="d" value="<?= e($date) ?>" aria-label="<?= e(t('time.pick')) ?>" data-time-jump></form>
    </div>
    <div class="time-grid">
      <?php for ($i = 0, $pad = ((int) date('N', $first)) - 1; $i < $pad; $i++): ?><span></span><?php endfor; ?>
      <?php for ($d = 1, $n = (int) date('t', $first); $d <= $n; $d++): $day = sprintf('%s-%02d', $month, $d); $c = $days[$day] ?? 0; ?>
        <a class="time-day<?= $day === $date ? ' is-on' : '' ?><?= $c ? '' : ' is-empty' ?>" href="/app/time?d=<?= $day ?>" style="--heat: <?= round($c / $max, 2) ?>" title="<?= e(t('time.count', ['n' => $c])) ?>"><?= $d ?></a>
      <?php endfor; ?>
    </div>
  </section>

  <?php if ($earlier): ?>
    <p class="small muted time-earlier"><?= icon('clock') ?> <?= e(t('time.on_this_day')) ?>
      <?php foreach ($earlier as $x): ?><a class="chip" href="/app/time?d=<?= e($x['date']) ?>"><?= e(substr($x['date'], 0, 4)) ?> <small><?= (int) $x['messages'] ?></small></a><?php endforeach; ?>
    </p>
  <?php endif; ?>

  <section class="card" data-time data-date="<?= e($date) ?>">
    <header class="time-day-head">
      <h2 class="section-title"><?= icon('calendar') ?> <?= e($date) ?></h2>
      <?php if ($chats): ?><button type="button" class="btn btn-ghost btn-sm" data-time-summary><?= icon('sparkles') ?> <?= e(t('time.summarize')) ?></button><?php endif; ?>
    </header>
    <div class="memory-out" data-time-out aria-live="polite"></div>
    <?php if (!$chats): ?>
      <p class="muted"><?= e(t('time.empty')) ?></p>
    <?php endif; ?>
    <?php foreach ($chats as $c): ?>
      <details class="time-chat">
        <summary><b><?= e($c['title']) ?></b> <span class="muted small"><?= e(t('time.count', ['n' => $c['count']])) ?></span></summary>
        <div class="msgs">
          <?php foreach ($c['messages'] as $m): ?>
            <div class="msg <?= $m['mine'] ? 'me' : 'them' ?>"><div class="bubble"><?php if (!$m['mine']): ?><b class="small"><?= e($m['sender']) ?></b><br><?php endif; ?><?= nl2br(e($m['body'])) ?> <time class="muted small"><?= e(substr($m['sent_at'], 11, 5)) ?></time></div></div>
          <?php endforeach; ?>
        </div>
        <a class="small" href="/app/c/<?= (int) $c['conversation_id'] ?>?m=<?= (int) $c['messages'][0]['id'] ?>"><?= e(t('time.open')) ?></a>
      </details>
    <?php endforeach; ?>
    <p class="small muted"><?= icon('shield') ?> <?= e(t('time.privacy')) ?></p>
  </section>
</div>
