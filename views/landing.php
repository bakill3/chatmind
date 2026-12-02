<?php $cta = !empty($user) ? '/app' : '/register'; ?>
<main>
  <section class="hero lp-wrap">
    <div class="grid-bg" aria-hidden="true"></div>
    <a class="eyebrow reveal" href="#privacy"><b>v<?= e(CM_VERSION) ?></b> <?= e(t('landing.eyebrow')) ?></a>
    <h1 class="reveal"><?= t('landing.title') ?></h1>
    <p class="lead reveal"><?= e(t('landing.lead')) ?></p>
    <div class="hero-cta reveal">
      <a class="btn btn-primary btn-lg" href="<?= e($cta) ?>"><?= e(t('landing.cta_primary')) ?> <?= icon('arrow-right') ?></a>
      <a class="btn btn-ghost btn-lg" href="#how"><?= e(t('landing.cta_secondary')) ?></a>
    </div>
    <ul class="hero-proof reveal">
      <li><?= icon('cpu') ?> <?= e(t('landing.proof_local')) ?></li>
      <li><?= icon('eye-off') ?> <?= e(t('landing.proof_tracking')) ?></li>
      <li><?= icon('zap') ?> <?= e(t('landing.proof_setup')) ?></li>
    </ul>
  </section>

  <section class="lp-wrap preview reveal" aria-label="<?= e(t('landing.demo_label')) ?>">
    <div class="demo-window">
      <div class="demo-bar"><i></i><i></i><i></i><span><?= e(t('landing.demo_title')) ?></span></div>
      <div class="demo-body">
        <div class="demo-chat">
          <span class="demo-day">Sat, 25 Oct</span>
          <div class="bubble them" style="--d:.2s">Are we still on for Saturday? 🏔️</div>
          <div class="bubble me" style="--d:.7s">yesss obviously</div>
          <div class="bubble me" style="--d:1s">what time r u thinking</div>
          <div class="bubble them" style="--d:1.6s">7am? Want to beat the crowds at the trailhead!</div>
        </div>
        <div class="demo-studio">
          <div class="demo-label"><?= icon('sparkles') ?> <?= e(t('studio.title')) ?></div>
          <div class="demo-field">
            <small><?= e(t('studio.intent')) ?></small>
            <div class="demo-input">agree, joke that 7 is early, offer coffee</div>
          </div>
          <div class="demo-field">
            <small><?= e(t('landing.demo_chip_style')) ?></small>
            <div class="demo-chips">
              <span class="chip is-on"><?= icon('fingerprint') ?> lowercase 97%</span>
              <span class="chip">“haha”</span>
              <span class="chip">1.9 msgs/turn</span>
              <span class="chip">no periods</span>
            </div>
          </div>
          <div class="demo-reply">
            <small>qwen3:8b · <?= e(t('landing.demo_suggested')) ?></small>
            <p class="typing"><span>7 is brutal haha but ok</span><span>i'll bring coffee, u bring snacks?</span></p>
            <div class="demo-actions">
              <span class="btn btn-xs btn-primary"><?= icon('check') ?> <?= e(t('studio.approve')) ?></span>
              <span class="btn btn-xs btn-ghost"><?= icon('refresh') ?> <?= e(t('studio.again')) ?></span>
            </div>
          </div>
        </div>
      </div>
    </div>
  </section>

  <section class="lp-section" id="how">
    <div class="lp-wrap">
      <div class="section-head reveal">
        <span class="section-kicker"><?= e(t('landing.nav_how')) ?></span>
        <h2><?= e(t('landing.how_title')) ?></h2>
      </div>
      <div class="steps reveal">
        <?php foreach (['step1', 'step2', 'step3'] as $i => $k): ?>
          <article class="step">
            <span class="step-n">0<?= $i + 1 ?></span>
            <h3><?= e(t('landing.' . $k . '_title')) ?></h3>
            <p><?= e(t('landing.' . $k . '_body')) ?></p>
          </article>
        <?php endforeach; ?>
      </div>
    </div>
  </section>

  <section class="lp-section" id="features">
    <div class="lp-wrap">
      <div class="section-head reveal">
        <span class="section-kicker"><?= e(t('landing.nav_features')) ?></span>
        <h2><?= e(t('landing.features_title')) ?></h2>
        <p class="section-lead"><?= e(t('landing.features_lead')) ?></p>
      </div>
      <div class="bento">
        <article class="tile t-span-4 reveal">
          <h3><?= icon('fingerprint') ?> <?= e(t('landing.f_style_title')) ?></h3>
          <p><?= e(t('landing.f_style_body')) ?></p>
          <div class="tile-visual">
            <div class="fp-demo">
              <div><span>starts lowercase</span><span class="bar"><i style="width:97%"></i></span><b>97%</b></div>
              <div><span>avg words / message</span><span class="bar"><i style="width:39%"></i></span><b>3.9</b></div>
              <div><span>messages per turn</span><span class="bar"><i style="width:62%"></i></span><b>1.86</b></div>
              <div><span>laughs like</span><b>“haha”</b></div>
            </div>
          </div>
        </article>
        <article class="tile t-span-2 reveal">
          <h3><?= icon('zap') ?> <?= e(t('landing.f_stream_title')) ?></h3>
          <p><?= e(t('landing.f_stream_body')) ?></p>
          <div class="tile-visual"><div class="stream-demo"><span>yesss </span><span>7am </span><span>is </span><span>early </span><span>but ok</span></div></div>
        </article>
        <article class="tile t-span-2 reveal">
          <h3><?= icon('thumbs-up') ?> <?= e(t('landing.f_learn_title')) ?></h3>
          <p><?= e(t('landing.f_learn_body')) ?></p>
        </article>
        <article class="tile t-span-2 reveal">
          <h3><?= icon('wand') ?> <?= e(t('landing.f_intent_title')) ?></h3>
          <p><?= e(t('landing.f_intent_body')) ?></p>
        </article>
        <article class="tile t-span-2 reveal">
          <h3><?= icon('search') ?> <?= e(t('landing.f_search_title')) ?></h3>
          <p><?= e(t('landing.f_search_body')) ?></p>
          <div class="tile-visual kbd-row"><kbd>Ctrl</kbd><kbd>K</kbd></div>
        </article>
        <article class="tile t-span-3 reveal">
          <h3><?= icon('chart') ?> <?= e(t('landing.f_insights_title')) ?></h3>
          <p><?= e(t('landing.f_insights_body')) ?></p>
          <div class="tile-visual mini-heat" aria-hidden="true">
            <?php
            // Decorative mini heatmap: quiet nights, busy mornings and evenings.
            for ($r = 0; $r < 4; $r++) {
                for ($h = 0; $h < 24; $h++) {
                    $v = ($h < 7 ? 4 : ($h < 10 ? 45 : ($h < 18 ? 22 : 70))) + (($h * 7 + $r * 13) % 23);
                    echo '<i style="--v:' . min(100, $v) . '"></i>';
                }
            }
            ?>
          </div>
        </article>
        <article class="tile t-span-3 reveal">
          <h3><?= icon('book') ?> <?= e(t('landing.f_personas_title')) ?></h3>
          <p><?= e(t('landing.f_personas_body')) ?></p>
        </article>
        <article class="tile t-span-3 reveal">
          <h3><?= icon('zap') ?> <?= e(t('landing.f_sync_title')) ?></h3>
          <p><?= e(t('landing.f_sync_body')) ?></p>
          <div class="tile-visual models-list"><span>chats</span><span>photos</span><span>voice notes</span><span>profile pictures</span><span>live</span></div>
        </article>
        <article class="tile t-span-3 reveal">
          <h3><?= icon('cpu') ?> <?= e(t('landing.f_models_title')) ?></h3>
          <p><?= e(t('landing.f_models_body')) ?></p>
          <div class="tile-visual models-list"><span>gemma3:4b</span><span>qwen3:8b</span><span>llama3.1:8b</span><span>mistral</span><span>phi-3</span></div>
        </article>
      </div>
    </div>
  </section>

  <section class="lp-section" id="privacy">
    <div class="lp-wrap privacy-grid">
      <div class="section-head reveal">
        <span class="section-kicker"><?= e(t('landing.nav_privacy')) ?></span>
        <h2><?= e(t('landing.privacy_title')) ?></h2>
        <p class="section-lead"><?= e(t('landing.privacy_lead')) ?></p>
        <div class="works-with">
          <span><?= e(t('landing.works_with')) ?></span>
          <b>Ollama</b><b>llama.cpp</b><b>LM Studio</b><b>vLLM</b><b>LocalAI</b>
        </div>
      </div>
      <ul class="privacy-list reveal">
        <?php foreach (['p1', 'p2', 'p3', 'p4', 'p5'] as $k): ?>
          <li><?= icon('check') ?> <?= e(t('landing.privacy_' . $k)) ?></li>
        <?php endforeach; ?>
      </ul>
    </div>
  </section>

  <section class="lp-cta">
    <div class="grid-bg" aria-hidden="true"></div>
    <div class="lp-wrap reveal">
      <h2><?= e(t('landing.final_title')) ?></h2>
      <p><?= e(t('landing.final_lead')) ?></p>
      <a class="btn btn-primary btn-lg" href="<?= e($cta) ?>"><?= e(t('landing.cta_primary')) ?> <?= icon('arrow-right') ?></a>
    </div>
  </section>
</main>
