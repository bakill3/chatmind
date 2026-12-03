<?php
use ChatMind\Chat\Analyzer;
use ChatMind\Chat\Conversations;
use ChatMind\Chat\Personas;
use ChatMind\Chat\PromptBuilder;
use ChatMind\I18n;

/** @var array $c @var array $messages @var array $approved @var array $personas */
$stats = $c['stats'] ?? null;
$me = (string) ($c['me'] ?? '');
$others = array_values(array_filter($c['participants'], static fn ($p) => $p !== $me));
$fp = $stats ? Analyzer::fingerprint($stats, $me) : null;
$profile = $c['profile'] ?? null;
$range = $c['first_at'] ? local_date($c['first_at'], 'month') . ' – ' . local_date($c['last_at'], 'month') : '';
$loc = I18n::locale();
$canSwear = $fp['swears'] ?? false;
?>
<div class="conv-page" data-conversation="<?= $c['id'] ?>" data-me="<?= e($me) ?>"<?= !empty($live) ? ' data-live="1"' : '' ?>>
  <header class="conv-head">
    <?= ChatMind\View::partial('avatar', ['name' => $c['title'], 'size' => 'lg', 'url' => $c['avatar_url'] ?? null]) ?>
    <div class="conv-head-main">
      <div class="title-row">
        <h1 class="conv-name" data-rename><?= e($c['title']) ?></h1>
        <button type="button" class="icon-btn icon-btn-sm" data-rename-start aria-label="<?= e(t('conversation.rename')) ?>" title="<?= e(t('conversation.rename')) ?>"><?= icon('pencil') ?></button>
      </div>
      <p class="muted small">
        <span class="source-dot source-<?= e($c['source']) ?>"></span> <?= e(t('source.' . $c['source'])) ?>
        · <?= number_format($c['message_count']) ?> <?= e(t('common.msgs')) ?>
        <?php if ($range): ?>· <?= e($range) ?><?php endif; ?>
      </p>
    </div>
    <div class="conv-head-controls">
      <label class="select-inline" title="<?= e(t('conversation.you_are_hint')) ?>">
        <span><?= icon('user') ?> <?= e(t('conversation.you_are')) ?></span>
        <select data-update="me">
          <?php foreach ($c['participants'] as $p): ?>
            <option value="<?= e($p) ?>" <?= $p === $me ? 'selected' : '' ?>><?= e($p) ?></option>
          <?php endforeach; ?>
        </select>
      </label>
      <label class="select-inline">
        <span><?= icon('folder') ?></span>
        <select data-update="folder" aria-label="<?= e(t('nav.folders')) ?>">
          <?php foreach (Conversations::FOLDERS as $f): ?>
            <option value="<?= e($f) ?>" <?= $c['folder'] === $f ? 'selected' : '' ?>><?= e(t('folder.' . $f)) ?></option>
          <?php endforeach; ?>
        </select>
      </label>
      <label class="select-inline" title="<?= e(t('ai_policy.hint')) ?>">
        <span><?= icon('shield') ?></span>
        <select data-update="ai_policy" aria-label="<?= e(t('ai_policy.label')) ?>">
          <?php foreach (Conversations::AI_POLICIES as $p): ?>
            <option value="<?= e($p) ?>" <?= ($c['ai_policy'] ?? 'default') === $p ? 'selected' : '' ?>><?= e(t('ai_policy.' . $p)) ?></option>
          <?php endforeach; ?>
        </select>
      </label>
      <form method="post" action="/app/c/<?= $c['id'] ?>/delete" data-confirm="<?= e(t('conversation.delete_confirm')) ?>">
        <?= csrf_field() ?>
        <button type="submit" class="icon-btn icon-btn-danger" aria-label="<?= e(t('conversation.delete')) ?>" title="<?= e(t('conversation.delete')) ?>"><?= icon('trash') ?></button>
      </form>
    </div>
  </header>

  <nav class="tabs" role="tablist">
    <button type="button" role="tab" class="is-active" data-tab="chat" aria-selected="true"><?= icon('message') ?> <?= e(t('tabs.chat')) ?></button>
    <button type="button" role="tab" data-tab="insights" aria-selected="false"><?= icon('chart') ?> <?= e(t('tabs.insights')) ?></button>
    <button type="button" role="tab" data-tab="replies" aria-selected="false"><?= icon('thumbs-up') ?> <?= e(t('tabs.replies')) ?> <span class="count" data-approved-count><?= count($approved) ?></span></button>
  </nav>

  <!-- ============================== CHAT ============================== -->
  <section class="tab-panel chat-layout is-active" data-panel="chat">
    <div class="transcript-wrap">
      <div class="transcript-tools">
        <label class="find">
          <?= icon('search') ?>
          <input type="search" placeholder="<?= e(t('chat.find')) ?>" data-find>
          <span class="find-count" data-find-count></span>
        </label>
      </div>
      <div class="transcript" data-transcript data-jump="<?= (int) $jump ?>">
        <?php if ($hasOlder): ?>
          <button type="button" class="load-older" data-load-older data-before="<?= (int) ($messages[0]['id'] ?? 0) ?>"><?= icon('arrow-up') ?> <?= e(t('chat.load_older')) ?></button>
        <?php endif; ?>
        <div class="msgs" data-msgs>
          <?php
          $lastDay = null;
          $prevSender = null;
          foreach ($messages as $m):
              $day = $m['sent_at'] ? substr($m['sent_at'], 0, 10) : null;
              if ($day && $day !== $lastDay):
                  $lastDay = $day;
                  $prevSender = null; ?>
                <div class="day-sep"><span><?= e(local_date($day, 'day')) ?></span></div>
              <?php endif;
              $mine = $m['sender'] === $me;
              $cont = $prevSender === $m['sender'];
              $prevSender = $m['sender']; ?>
            <div class="msg <?= $mine ? 'me' : 'them' ?> <?= $cont ? 'cont' : '' ?> kind-<?= e($m['kind']) ?> <?= $jump === (int) $m['id'] ? 'is-target' : '' ?>" data-id="<?= (int) $m['id'] ?>" data-day="<?= e($day ?? '') ?>" data-sender="<?= e($m['sender']) ?>"<?= !empty($live) && $m['kind'] === 'media' && empty($m['has_media']) ? ' data-pending="1"' : '' ?>>
              <div class="bubble">
                <?php if (!$mine && !$cont && count($c['participants']) > 2): ?><span class="sender" style="--h: <?= name_hue($m['sender']) ?>"><?= e($m['sender']) ?></span><?php endif; ?>
                <?php if (!empty($m['has_media'])): ?><?= ChatMind\View::partial('msg-media', ['m' => $m]) ?><?php endif; ?>
                <?php if (empty($m['has_media']) || $m['kind'] !== 'media'): ?><span class="body"><?= nl2br(e($m['body'])) ?></span><?php endif; ?>
                <time><?= $m['sent_at'] ? e(substr($m['sent_at'], 11, 5)) : '' ?></time>
              </div>
            </div>
          <?php endforeach; ?>
        </div>
        <?php if ($hasNewer): ?>
          <a class="load-older" href="/app/c/<?= $c['id'] ?>"><?= icon('chevron-down') ?> <?= e(t('chat.jump_latest')) ?></a>
        <?php endif; ?>
      </div>
    </div>

    <aside class="studio" data-studio>
      <div class="studio-head">
        <h2><?= icon('sparkles') ?> <?= e(t('studio.title')) ?></h2>
        <span class="muted small" data-learning><?= e(t('studio.learning', ['n' => count($approved)])) ?></span>
      </div>

      <label class="field">
        <span><?= e(t('studio.incoming', ['name' => $others[0] ?? t('studio.them')])) ?></span>
        <textarea rows="2" data-incoming placeholder="<?= e(t('studio.incoming_ph')) ?>"></textarea>
      </label>

      <label class="field">
        <span><?= icon('wand') ?> <?= e(t('studio.intent')) ?> <em class="muted"><?= e(t('common.optional')) ?></em></span>
        <input type="text" data-intent maxlength="500" placeholder="<?= e(t('studio.intent_ph')) ?>">
      </label>

      <div class="field">
        <span><?= e(t('studio.tone')) ?></span>
        <div class="chips" role="radiogroup" data-tone>
          <?php foreach (PromptBuilder::TONES as $i => $tone): ?>
            <button type="button" role="radio" class="chip <?= $i === 0 ? 'is-on' : '' ?>" data-value="<?= e($tone) ?>" aria-checked="<?= $i === 0 ? 'true' : 'false' ?>"><?= e(t('tone.' . $tone)) ?></button>
          <?php endforeach; ?>
        </div>
      </div>

      <div class="studio-row">
        <div class="field">
          <span><?= e(t('studio.length')) ?></span>
          <div class="segmented" data-length>
            <?php foreach (PromptBuilder::LENGTHS as $len): ?>
              <button type="button" class="<?= $len === 'match' ? 'is-on' : '' ?>" data-value="<?= e($len) ?>"><?= e(t('length.' . $len)) ?></button>
            <?php endforeach; ?>
          </div>
        </div>
        <label class="field">
          <span><?= e(t('studio.creativity')) ?> <b data-creativity-label>55%</b></span>
          <input type="range" min="0" max="100" value="55" data-creativity>
        </label>
      </div>

      <div class="studio-row studio-toggles">
        <button type="button" class="btn btn-ghost btn-sm" data-personas-open>
          <?= icon('book') ?> <?= e(t('studio.personas')) ?> <span class="count" data-persona-count>0</span>
        </button>
        <label class="switch <?= $canSwear ? '' : 'is-disabled' ?>" title="<?= e($canSwear ? t('studio.swear_hint') : t('studio.swear_none')) ?>">
          <input type="checkbox" data-swear <?= $canSwear ? 'checked' : 'disabled' ?>>
          <span class="switch-track"></span> <?= e(t('studio.swear')) ?>
        </label>
      </div>
      <div class="persona-chips" data-persona-chips></div>

      <button type="button" class="btn btn-primary btn-block btn-lg btn-generate" data-generate>
        <span class="when-idle"><?= icon('sparkles') ?> <?= e(t('studio.generate')) ?> <kbd>Ctrl ⏎</kbd></span>
        <span class="when-busy"><?= icon('stop') ?> <?= e(t('studio.stop')) ?></span>
      </button>

      <div class="output" data-output hidden>
        <div class="output-head">
          <span class="muted small" data-output-meta></span>
        </div>
        <div class="output-text" data-output-text></div>
        <textarea class="output-edit" data-output-edit hidden rows="4"></textarea>
        <div class="output-actions">
          <button type="button" class="btn btn-primary btn-sm" data-approve><?= icon('check') ?> <?= e(t('studio.approve')) ?></button>
          <button type="button" class="btn btn-ghost btn-sm" data-copy><?= icon('copy') ?> <?= e(t('studio.copy')) ?></button>
          <?php if (!empty($canSend)): ?>
            <button type="button" class="btn btn-ghost btn-sm" data-send><?= icon('send') ?> <?= e(t('send.button')) ?></button>
          <?php endif; ?>
          <button type="button" class="btn btn-ghost btn-sm" data-edit><?= icon('pencil') ?> <?= e(t('studio.edit')) ?></button>
          <button type="button" class="btn btn-ghost btn-sm" data-again><?= icon('refresh') ?> <?= e(t('studio.again')) ?></button>
          <button type="button" class="icon-btn icon-btn-sm" data-reject title="<?= e(t('studio.reject')) ?>" aria-label="<?= e(t('studio.reject')) ?>"><?= icon('thumbs-down') ?></button>
        </div>
      </div>
      <div class="alert alert-error" data-studio-error hidden></div>
      <?php if (!empty($canSend)): ?>
        <dialog class="send-dialog" data-send-dialog aria-labelledby="send-title">
          <form method="dialog">
            <h3 id="send-title"><?= e(t('send.confirm_title', ['name' => $c['title']])) ?></h3>
            <p class="muted small"><?= e(t('send.confirm_lead')) ?></p>
            <blockquote class="send-preview" data-send-preview></blockquote>
            <div class="send-actions">
              <button value="cancel" class="btn btn-ghost" autofocus><?= e(t('common.cancel')) ?></button>
              <button value="send" class="btn btn-primary" data-send-confirm><?= icon('send') ?> <?= e(t('send.confirm_button')) ?></button>
            </div>
          </form>
        </dialog>
      <?php endif; ?>
    </aside>
  </section>

  <!-- ============================ INSIGHTS ============================ -->
  <section class="tab-panel insights" data-panel="insights" hidden>
    <?php if (!$stats || !$stats['total']): ?>
      <div class="empty"><?= icon('chart') ?><p><?= e(t('insights.empty')) ?></p></div>
    <?php else:
        $people = $stats['people'];
        $peopleNames = array_keys($people);
        $totalInit = max(1, array_sum(array_column($people, 'initiations')));
        $bd = $stats['busiest_day'];
    ?>
      <div class="kpis">
        <div class="kpi"><span><?= e(t('insights.messages')) ?></span><b><?= e(compact_number($stats['total'])) ?></b><small><?= e(compact_number($stats['words'])) ?> <?= e(t('insights.words')) ?></small></div>
        <div class="kpi"><span><?= e(t('insights.days_active')) ?></span><b><?= number_format($stats['days_active']) ?></b><small><?= e(t('insights.of_days', ['n' => number_format($stats['span_days'])])) ?></small></div>
        <div class="kpi"><span><?= e(t('insights.streak')) ?></span><b><?= (int) $stats['longest_streak'] ?><em>d</em></b><small><?= e(t('insights.streak_sub')) ?></small></div>
        <div class="kpi"><span><?= e(t('insights.busiest')) ?></span><b><?= $bd ? (int) $bd['count'] : 0 ?></b><small><?= $bd ? e(local_date($bd['date'])) : '—' ?></small></div>
        <div class="kpi"><span><?= e(t('insights.media')) ?></span><b><?= e(compact_number($stats['media'])) ?></b><small><?= e(t('insights.media_sub')) ?></small></div>
      </div>

      <div class="insight-grid">
        <article class="card chart-card span-2">
          <header><h3><?= e(t('insights.share_title')) ?></h3><p class="muted small"><?= e(t('insights.share_sub')) ?></p></header>
          <div class="viz" data-chart="share"></div>
        </article>

        <article class="card chart-card span-2">
          <header><h3><?= e(t('insights.compare_title')) ?></h3><p class="muted small"><?= e(t('insights.compare_sub')) ?></p></header>
          <div class="table-wrap">
            <table class="compare">
              <thead><tr>
                <th></th>
                <?php foreach (array_slice($peopleNames, 0, 4) as $name): ?>
                  <th><?= ChatMind\View::partial('avatar', ['name' => $name, 'size' => 'xs']) ?> <?= e($name) ?><?= $name === $me ? ' <span class="badge">' . e(t('common.you')) . '</span>' : '' ?></th>
                <?php endforeach; ?>
              </tr></thead>
              <tbody>
                <?php
                $rows = [
                    ['insights.row_messages', static fn ($p) => number_format($p['messages'])],
                    ['insights.row_words', static fn ($p) => $p['avg_words']],
                    ['insights.row_reply', static fn ($p) => human_duration($p['median_reply_s'])],
                    ['insights.row_initiates', static fn ($p) => round(100 * $p['initiations'] / $totalInit) . '%'],
                    ['insights.row_burst', static fn ($p) => $p['avg_burst']],
                    ['insights.row_emoji', static fn ($p) => $p['emoji_pct'] . '%'],
                    ['insights.row_questions', static fn ($p) => $p['question_pct'] . '%'],
                    ['insights.row_laugh', static fn ($p) => $p['laugh'] ? '“' . $p['laugh'] . '”' : '—'],
                    ['insights.row_longest', static fn ($p) => number_format($p['longest']) . ' ' . t('insights.chars')],
                ];
                foreach ($rows as [$label, $fn]): ?>
                  <tr><th scope="row"><?= e(t($label)) ?></th>
                    <?php foreach (array_slice($peopleNames, 0, 4) as $name): ?><td><?= e((string) $fn($people[$name])) ?></td><?php endforeach; ?>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        </article>

        <article class="card chart-card">
          <header><h3><?= e(t('insights.heatmap_title')) ?></h3><p class="muted small"><?= e(t('insights.heatmap_sub')) ?></p></header>
          <div class="viz" data-chart="heatmap"></div>
        </article>

        <article class="card chart-card">
          <header><h3><?= e(t('insights.timeline_title')) ?></h3><p class="muted small"><?= e(t('insights.timeline_sub')) ?></p></header>
          <div class="viz" data-chart="timeline"></div>
        </article>

        <?php if ($fp): ?>
        <article class="card fingerprint-card">
          <header><h3><?= icon('fingerprint') ?> <?= e(t('insights.fp_title')) ?></h3><p class="muted small"><?= e(t('insights.fp_sub', ['n' => number_format($fp['messages'])])) ?></p></header>
          <ul class="fp-list">
            <li><span><?= e(t('insights.fp_length')) ?></span><b><?= e(t('insights.fp_words', ['n' => $fp['avg_words']])) ?></b></li>
            <li><span><?= e(t('insights.fp_burst')) ?></span><b><?= e($fp['avg_burst']) ?>×</b></li>
            <li><span><?= e(t('insights.fp_lower')) ?></span><b><?= e($fp['lowercase_start_pct']) ?>%</b></li>
            <li><span><?= e(t('insights.fp_period')) ?></span><b><?= e($fp['ends_period_pct']) ?>%</b></li>
            <li><span><?= e(t('insights.fp_emoji')) ?></span><b><?= e($fp['emoji_pct']) ?>% <?= e(implode(' ', array_slice($fp['top_emojis'], 0, 3))) ?></b></li>
            <li><span><?= e(t('insights.fp_laugh')) ?></span><b><?= $fp['laugh'] ? '“' . e($fp['laugh']) . '”' : '—' ?></b></li>
          </ul>
          <?php if ($fp['phrases']): ?>
            <div class="phrases"><?php foreach (array_slice($fp['phrases'], 0, 6) as $ph): ?><span class="chip">“<?= e($ph) ?>…”</span><?php endforeach; ?></div>
          <?php endif; ?>
        </article>
        <?php endif; ?>

        <article class="card">
          <header><h3><?= e(t('insights.emoji_title')) ?></h3></header>
          <?php if ($stats['top_emojis']): ?>
            <ol class="emoji-rank">
              <?php $maxE = $stats['top_emojis'][0]['n']; foreach (array_slice($stats['top_emojis'], 0, 8) as $em): ?>
                <li><span class="emo"><?= e($em['k']) ?></span><span class="bar"><i style="width: <?= round(100 * $em['n'] / $maxE) ?>%"></i></span><b><?= number_format($em['n']) ?></b></li>
              <?php endforeach; ?>
            </ol>
          <?php else: ?><p class="muted"><?= e(t('insights.no_emoji')) ?></p><?php endif; ?>
        </article>

        <article class="card">
          <header><h3><?= e(t('insights.words_title')) ?></h3></header>
          <?php foreach (array_slice($peopleNames, 0, 2) as $name): ?>
            <div class="word-block">
              <h4><?= ChatMind\View::partial('avatar', ['name' => $name, 'size' => 'xs']) ?> <?= e($name) ?></h4>
              <div class="chips static"><?php foreach (array_slice($people[$name]['top_words'], 0, 10) as $w): ?><span class="chip"><?= e($w['k']) ?> <small><?= (int) $w['n'] ?></small></span><?php endforeach; ?></div>
            </div>
          <?php endforeach; ?>
        </article>

        <article class="card ai-card span-2" data-profile-card>
          <header>
            <h3><?= icon('sparkles') ?> <?= e(t('insights.ai_title')) ?></h3>
            <button type="button" class="btn btn-ghost btn-sm" data-profile-run><?= icon('refresh') ?> <span><?= e($profile ? t('insights.ai_rerun') : t('insights.ai_run')) ?></span></button>
          </header>
          <div data-profile-body>
            <?php if ($profile): ?>
              <?= ChatMind\View::partial('profile', ['profile' => $profile]) ?>
            <?php else: ?>
              <p class="muted"><?= e(t('insights.ai_empty')) ?></p>
            <?php endif; ?>
          </div>
        </article>
      </div>
      <script type="application/json" id="cm-stats"><?= json_encode([
          'heatmap' => $stats['heatmap'],
          'timeline' => $stats['timeline'],
          'people' => array_map(static fn ($n) => ['name' => $n, 'messages' => $people[$n]['messages']], $peopleNames),
          'me' => $me,
          'locale' => $loc,
      ], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?></script>
    <?php endif; ?>
  </section>

  <!-- ============================= REPLIES ============================ -->
  <section class="tab-panel" data-panel="replies" hidden>
    <div class="replies-intro">
      <p class="muted"><?= icon('info') ?> <?= e(t('replies.lead')) ?></p>
    </div>
    <div class="replies-list" data-replies>
      <?php foreach ($approved as $r): ?>
        <?= ChatMind\View::partial('reply-item', ['r' => $r, 'me' => $me]) ?>
      <?php endforeach; ?>
    </div>
    <div class="empty" data-replies-empty <?= $approved ? 'hidden' : '' ?>><?= icon('thumbs-up') ?><p><?= e(t('replies.empty')) ?></p></div>
  </section>
</div>

<dialog class="modal personas-modal" id="personas">
  <header class="modal-head">
    <div>
      <h2><?= icon('book') ?> <?= e(t('personas.title')) ?></h2>
      <p class="muted small"><?= e(t('personas.lead')) ?></p>
    </div>
    <button type="button" class="icon-btn" data-close aria-label="<?= e(t('common.close')) ?>"><?= icon('x') ?></button>
  </header>
  <div class="modal-body">
    <?php foreach (Personas::CATEGORIES as $cat => $labels): ?>
      <section class="persona-cat">
        <h3><?= e($labels[$loc] ?? $labels['en']) ?></h3>
        <div class="book-row">
          <?php foreach ($personas as $p): if ($p['cat'] !== $cat) continue; ?>
            <button type="button" class="book" data-persona="<?= e($p['id']) ?>" data-title="<?= e($p['title']) ?>" style="--h: <?= name_hue($p['id']) ?>" title="<?= e(implode(' · ', $p['principles'])) ?>">
              <?php if (is_file(CM_ROOT . '/public/assets/covers/' . $p['id'] . '.jpg')): ?>
                <span class="book-cover has-image"><img src="<?= e(asset('covers/' . $p['id'] . '.jpg')) ?>" alt="<?= e($p['title'] . ' by ' . $p['author']) ?>" loading="lazy" width="140" height="210"></span>
              <?php else: ?>
                <span class="book-cover"><span class="book-title"><?= e($p['title']) ?></span><span class="book-author"><?= e($p['author']) ?></span></span>
              <?php endif; ?>
              <span class="book-check"><?= icon('check') ?></span>
              <span class="book-principle"><?= e($p['principles'][0]) ?></span>
            </button>
          <?php endforeach; ?>
        </div>
      </section>
    <?php endforeach; ?>
  </div>
  <footer class="modal-foot">
    <span class="muted small"><?= e(t('personas.max')) ?></span>
    <button type="button" class="btn btn-primary" data-close><?= e(t('common.done')) ?></button>
  </footer>
</dialog>
