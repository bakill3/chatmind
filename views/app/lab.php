<?php
/** Blind "spot the real one" test over benchmark runs. @var array $runs */
?>
<div class="page page-narrow">
  <header class="page-head">
    <div>
      <h1><?= e(t('lab.title')) ?></h1>
      <p class="muted"><?= e(t('lab.lead')) ?></p>
    </div>
  </header>

  <?php if (!$runs): ?>
    <section class="card">
      <p><?= e(t('lab.empty')) ?></p>
      <pre class="lab-cmd">php bin/chatmind eval full</pre>
    </section>
  <?php else: ?>
    <section class="card lab-game" data-lab>
      <div class="lab-bar">
        <label class="field lab-pick">
          <span><?= e(t('lab.run')) ?></span>
          <select data-lab-run>
            <?php foreach ($runs as $r): ?>
              <option value="<?= (int) $r['id'] ?>">#<?= (int) $r['id'] ?> · <?= e($r['variant']) ?> · <?= e($r['model']) ?></option>
            <?php endforeach; ?>
          </select>
        </label>
        <div class="seg" role="group">
          <button type="button" class="chip is-on" data-lab-track="open"><?= e(t('lab.track_open')) ?></button>
          <button type="button" class="chip" data-lab-track="intent"><?= e(t('lab.track_intent')) ?></button>
        </div>
      </div>

      <div class="lab-score muted small" data-lab-score></div>
      <div class="msgs lab-context" data-lab-context></div>
      <p class="lab-q"><?= e(t('lab.question')) ?></p>
      <div class="lab-options">
        <button type="button" class="lab-option" data-lab-pick="a"><span class="lab-letter">A</span><span data-lab-a></span></button>
        <button type="button" class="lab-option" data-lab-pick="b"><span class="lab-letter">B</span><span data-lab-b></span></button>
      </div>
      <div class="lab-actions">
        <button type="button" class="btn btn-ghost btn-sm" data-lab-pick="unsure"><?= e(t('lab.unsure')) ?></button>
        <button type="button" class="btn btn-primary btn-sm" data-lab-next hidden><?= e(t('lab.next')) ?></button>
      </div>
      <p class="muted small"><?= e(t('lab.hint')) ?></p>
    </section>

    <section class="card">
      <header><h3><?= e(t('lab.runs')) ?></h3></header>
      <table class="lab-table">
        <thead><tr><th>#</th><th><?= e(t('lab.variant')) ?></th><th><?= e(t('lab.model')) ?></th><th title="<?= e(t('lab.auc_hint')) ?>">AUC</th><th><?= e(t('lab.human')) ?></th></tr></thead>
        <tbody>
          <?php foreach ($runs as $r): $s = $r['summary']['open'] ?? null; $h = $r['human']; ?>
            <tr>
              <td><?= (int) $r['id'] ?></td>
              <td><?= e($r['variant']) ?></td>
              <td><?= e($r['model']) ?></td>
              <td><?= $s ? sprintf('%.2f <small class="muted">[%.2f–%.2f]</small>', $s['auc']['mean'], $s['auc']['lo'], $s['auc']['hi']) : '–' ?></td>
              <td><?= $h['judged'] ? sprintf('%d%% <small class="muted">(n=%d)</small>', round(100 * $h['accuracy']['mean']), $h['judged']) : '–' ?></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
      <p class="muted small"><?= e(t('lab.table_hint')) ?></p>
    </section>
  <?php endif; ?>
</div>
