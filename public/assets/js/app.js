/* ChatMind front-end. Vanilla JS, no build step, no dependencies. */
(() => {
  'use strict';

  // ---------------------------------------------------------------- utils
  const $ = (sel, root = document) => root.querySelector(sel);
  const $$ = (sel, root = document) => Array.from(root.querySelectorAll(sel));
  const readJSON = (id) => { const el = document.getElementById(id); try { return el ? JSON.parse(el.textContent) : null; } catch { return null; } };
  const I18N = readJSON('cm-i18n') || {};
  const t = (key, rep = {}) => Object.entries(rep).reduce((s, [k, v]) => s.split(':' + k).join(v), I18N[key] || key);
  const csrf = () => $('meta[name="csrf-token"]')?.content || '';
  const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const store = {
    get(k, d) { try { const v = localStorage.getItem(k); return v === null ? d : JSON.parse(v); } catch { return d; } },
    set(k, v) { try { localStorage.setItem(k, JSON.stringify(v)); } catch {} },
  };
  const debounce = (fn, ms) => { let id; return (...a) => { clearTimeout(id); id = setTimeout(() => fn(...a), ms); }; };

  async function api(url, { method = 'GET', body = null, json = true } = {}) {
    const opts = { method, headers: { Accept: 'application/json', 'X-CSRF-Token': csrf() }, credentials: 'same-origin' };
    if (body instanceof FormData) opts.body = body;
    else if (body) { opts.body = JSON.stringify(body); opts.headers['Content-Type'] = 'application/json'; }
    const res = await fetch(url, opts);
    const data = json ? await res.json().catch(() => ({ ok: false, error: 'bad_json' })) : res;
    if (json && (!res.ok || data.ok === false)) throw new Error(data.error || 'HTTP ' + res.status);
    return data;
  }
  const form = (obj) => { const f = new FormData(); Object.entries(obj).forEach(([k, v]) => f.append(k, v)); f.append('_csrf', csrf()); return f; };

  function toast(msg, type = 'ok') {
    const box = $('.toasts') || document.body.appendChild(Object.assign(document.createElement('div'), { className: 'toasts' }));
    const el = document.createElement('div');
    el.className = 'toast' + (type === 'error' ? ' is-error' : '');
    el.textContent = msg;
    box.appendChild(el);
    setTimeout(() => { el.classList.add('is-leaving'); setTimeout(() => el.remove(), 260); }, type === 'error' ? 5000 : 2600);
  }

  // ---------------------------------------------------------------- theme
  $$('[data-theme-toggle]').forEach((btn) => btn.addEventListener('click', () => {
    const root = document.documentElement;
    const next = root.getAttribute('data-theme') === 'dark' ? 'light' : 'dark';
    root.setAttribute('data-theme', next);
    try { localStorage.setItem('cm-theme', next); } catch {}
  }));

  // ---------------------------------------------------------------- reveal on scroll
  const reveals = $$('.reveal');
  if (reveals.length) {
    const io = new IntersectionObserver((entries) => entries.forEach((e) => {
      if (e.isIntersecting) { e.target.classList.add('is-visible'); io.unobserve(e.target); }
    }), { threshold: 0.12 });
    reveals.forEach((el, i) => { el.style.transitionDelay = (i % 4) * 70 + 'ms'; io.observe(el); });
  }

  // ---------------------------------------------------------------- confirm forms
  document.addEventListener('submit', (e) => {
    const msg = e.target.getAttribute?.('data-confirm');
    if (msg && !window.confirm(msg)) e.preventDefault();
  });

  // ---------------------------------------------------------------- sidebar
  const sidebar = $('#sidebar');
  $$('[data-sidebar-open]').forEach((b) => b.addEventListener('click', () => sidebar?.classList.add('is-open')));
  $$('[data-sidebar-close]').forEach((b) => b.addEventListener('click', () => sidebar?.classList.remove('is-open')));
  $$('.folder-filter button').forEach((btn) => btn.addEventListener('click', () => {
    $$('.folder-filter button').forEach((b) => b.classList.toggle('is-active', b === btn));
    const f = btn.dataset.folder;
    $$('.conv-item').forEach((it) => { it.hidden = f !== 'all' && it.dataset.folder !== f; });
    store.set('cm-folder', f);
  }));
  const savedFolder = store.get('cm-folder', 'all');
  if (savedFolder !== 'all') $(`.folder-filter button[data-folder="${savedFolder}"]`)?.click();

  // ---------------------------------------------------------------- command palette
  const palette = $('#palette');
  if (palette) {
    const input = $('input', palette);
    const results = $('.palette-results', palette);
    // Shared with the live feed, which refreshes it in place.
    const convs = (window.cmConvs = readJSON('cm-conversations') || []);
    let items = [];
    let active = 0;
    let seq = 0;

    const render = (convHits, msgHits, loading) => {
      let html = '';
      items = [];
      if (convHits.length) {
        html += `<div class="palette-group">${esc(t('conversations'))}</div>`;
        convHits.forEach((c) => {
          items.push('/app/c/' + c.id);
          html += `<a class="palette-item" href="/app/c/${c.id}"><span class="pi-main"><span class="pi-title">${esc(c.title)}</span><span class="pi-sub">${Number(c.count).toLocaleString()} ${esc(t('msgs'))}</span></span></a>`;
        });
      }
      if (msgHits.length) {
        html += `<div class="palette-group">${esc(t('messages'))}</div>`;
        const q = input.value.trim();
        msgHits.forEach((m) => {
          const url = `/app/c/${m.conversation_id}?m=${m.message_id}`;
          items.push(url);
          html += `<a class="palette-item" href="${url}"><span class="pi-main"><span class="pi-title">${highlight(m.snippet, q)}</span><span class="pi-sub">${esc(m.sender)} · ${esc(m.title)}${m.sent_at ? ' · ' + esc(m.sent_at.slice(0, 10)) : ''}</span></span></a>`;
        });
      }
      if (!html) html = `<div class="palette-empty">${esc(loading ? t('searching') : t('no_results'))}</div>`;
      results.innerHTML = html;
      active = 0;
      paint();
    };
    const paint = () => $$('.palette-item', results).forEach((el, i) => el.classList.toggle('is-active', i === active));
    const search = debounce(async (q) => {
      const my = ++seq;
      const convHits = convs.filter((c) => c.title.toLowerCase().includes(q.toLowerCase())).slice(0, 6);
      if (q.length < 2) { render(convs.slice(0, 8), [], false); return; }
      render(convHits, [], true);
      try {
        const data = await api('/api/search?q=' + encodeURIComponent(q));
        if (my === seq) render(convHits, data.results || [], false);
      } catch { if (my === seq) render(convHits, [], false); }
    }, 180);

    const open = () => { if (!palette.open) { palette.showModal(); input.value = ''; render(convs.slice(0, 8), [], false); input.focus(); } };
    $$('[data-palette-open]').forEach((b) => b.addEventListener('click', open));
    document.addEventListener('keydown', (e) => {
      if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'k') { e.preventDefault(); open(); }
      else if (e.key === '/' && !/INPUT|TEXTAREA|SELECT/.test(document.activeElement?.tagName) && !document.activeElement?.isContentEditable) { e.preventDefault(); open(); }
    });
    input.addEventListener('input', () => search(input.value.trim()));
    input.addEventListener('keydown', (e) => {
      if (e.key === 'ArrowDown') { e.preventDefault(); active = Math.min(items.length - 1, active + 1); paint(); $$('.palette-item', results)[active]?.scrollIntoView({ block: 'nearest' }); }
      if (e.key === 'ArrowUp') { e.preventDefault(); active = Math.max(0, active - 1); paint(); $$('.palette-item', results)[active]?.scrollIntoView({ block: 'nearest' }); }
      if (e.key === 'Enter' && items[active]) { e.preventDefault(); location.href = items[active]; }
    });
    palette.addEventListener('click', (e) => { if (e.target === palette) palette.close(); });
  }

  function highlight(text, q) {
    if (!q) return esc(text);
    // Split the raw text first and escape each piece, so HTML entities can never match.
    const re = new RegExp('(' + q.replace(/[.*+?^${}()|[\]\\]/g, '\\$&') + ')', 'ig');
    return String(text).split(re).map((part, i) => (i % 2 ? '<mark>' + esc(part) + '</mark>' : esc(part))).join('');
  }

  // ---------------------------------------------------------------- LLM status
  const pills = $$('[data-llm-status]');
  if (pills.length) {
    const apply = (s) => {
      pills.forEach((p) => {
        p.classList.remove('is-checking', 'is-online', 'is-offline', 'is-warn');
        const label = $('.label', p);
        if (!s.ok) { p.classList.add('is-offline'); label.textContent = t('llm_offline'); }
        else if (!s.model_available) { p.classList.add('is-warn'); label.textContent = t('llm_missing', { model: s.model }); }
        else { p.classList.add('is-online'); label.textContent = t('llm_online', { model: s.model }); }
      });
      const callout = $('[data-llm-callout]');
      if (callout) callout.hidden = s.ok && s.model_available;
      const dl = $('#model-list');
      if (dl && s.models) dl.innerHTML = s.models.map((m) => `<option value="${esc(m)}">`).join('');
    };
    pills.forEach((p) => p.classList.add('is-checking'));
    let cached = null;
    try { cached = JSON.parse(sessionStorage.getItem('cm-llm') || 'null'); } catch {}
    if (cached && Date.now() - cached.at < 60000 && !$('#model-list')) apply(cached.s);
    else api('/api/llm/status').catch(() => ({ ok: false })).then((s) => {
      try { sessionStorage.setItem('cm-llm', JSON.stringify({ at: Date.now(), s })); } catch {}
      apply(s);
    });
  }

  // ---------------------------------------------------------------- dropzone import
  const dz = $('[data-dropzone]');
  if (dz) {
    const fileInput = $('input[type=file]', dz);
    const bar = $('.dz-progress', dz);
    const status = $('.dz-status', dz);
    const upload = (file) => {
      if (!file) return;
      const fd = new FormData(dz);
      fd.set('chat', file);
      const xhr = new XMLHttpRequest();
      xhr.open('POST', dz.action);
      xhr.setRequestHeader('Accept', 'application/json');
      bar.hidden = false; bar.classList.remove('is-indeterminate');
      status.textContent = t('uploading') + ' ' + file.name;
      xhr.upload.onprogress = (e) => { if (e.lengthComputable) $('span', bar).style.width = Math.round((e.loaded / e.total) * 100) + '%'; };
      xhr.upload.onload = () => { bar.classList.add('is-indeterminate'); status.textContent = t('parsing'); };
      xhr.onload = () => {
        let data = {};
        try { data = JSON.parse(xhr.responseText); } catch {}
        if (data.ok && data.url) { location.href = data.url; return; }
        bar.hidden = true; status.textContent = '';
        toast(data.error || t('network_error'), 'error');
        fileInput.value = '';
      };
      xhr.onerror = () => { bar.hidden = true; status.textContent = ''; toast(t('network_error'), 'error'); };
      xhr.send(fd);
    };
    fileInput.addEventListener('change', () => upload(fileInput.files[0]));
    ['dragenter', 'dragover'].forEach((ev) => dz.addEventListener(ev, (e) => { e.preventDefault(); dz.classList.add('is-over'); }));
    ['dragleave', 'drop'].forEach((ev) => dz.addEventListener(ev, (e) => { e.preventDefault(); if (ev === 'dragleave' && dz.contains(e.relatedTarget)) return; dz.classList.remove('is-over'); }));
    dz.addEventListener('drop', (e) => upload(e.dataTransfer.files[0]));
    // Allow dropping anywhere on the dashboard.
    document.addEventListener('dragover', (e) => e.preventDefault());
    document.addEventListener('drop', (e) => { if (!dz.contains(e.target)) { e.preventDefault(); upload(e.dataTransfer?.files[0]); } });
  }

  // ---------------------------------------------------------------- count-up stats
  $$('[data-count]').forEach((el) => {
    const end = Number(el.dataset.count);
    if (!end || matchMedia('(prefers-reduced-motion: reduce)').matches) return;
    const start = performance.now();
    const step = (now) => {
      const p = Math.min(1, (now - start) / 900);
      el.textContent = Math.round(end * (1 - Math.pow(1 - p, 3))).toLocaleString();
      if (p < 1) requestAnimationFrame(step);
    };
    requestAnimationFrame(step);
  });

  // ---------------------------------------------------------------- settings: model list refresh
  const modelInput = $('[data-model-input]');
  if (modelInput) modelInput.addEventListener('focus', () => { try { sessionStorage.removeItem('cm-llm'); } catch {} }, { once: true });

  // ---------------------------------------------------------------- live sidebar & dashboard
  // Synced chats appear on their own: poll a cheap signature, swap server-rendered HTML on change.
  const liveFeed = (() => {
    const list = $('.conv-list');
    if (!list) return { now() {} };
    let sig = '';
    let timer = null;
    const active = $('[data-conversation]')?.dataset.conversation || '';
    const tick = async () => {
      clearTimeout(timer);
      if (!document.hidden) {
        try {
          const data = await api(`/api/conversations?sig=${sig}&active=${active}`);
          if (data.changed && sig !== '') apply(data);
          sig = data.signature;
        } catch { /* offline for a moment */ }
      }
      timer = setTimeout(tick, 5000);
    };
    const apply = (data) => {
      const scroll = list.scrollTop;
      list.innerHTML = data.sidebar;
      list.scrollTop = scroll;
      const folder = $('.folder-filter button.is-active')?.dataset.folder || 'all';
      if (folder !== 'all') $$('.conv-item', list).forEach((it) => { it.hidden = it.dataset.folder !== folder; });
      const grid = $('[data-conv-grid]');
      if (grid) {
        grid.innerHTML = data.grid;
        $('[data-recent]').hidden = !data.grid.trim();
      }
      Object.entries(data.totals || {}).forEach(([k, v]) => { const el = $(`[data-total="${k}"]`); if (el) el.textContent = Number(v).toLocaleString(); });
      if (window.cmConvs) window.cmConvs.splice(0, window.cmConvs.length, ...data.palette);
    };
    tick();
    return { now: () => { timer && tick(); } };
  })();

  // ---------------------------------------------------------------- WhatsApp live connection
  const connectCard = $('[data-connect="whatsapp"]');
  if (connectCard) {
    const els = {
      text: $('[data-connect-text]', connectCard), badge: $('[data-connect-badge]', connectCard),
      stats: $('[data-connect-stats]', connectCard), qr: $('[data-connect-qr]', connectCard),
      qrImg: $('[data-connect-qr-img]', connectCard), note: $('[data-connect-note]', connectCard),
      start: $('[data-connect-start]', connectCard), stop: $('[data-connect-stop]', connectCard),
    };
    const lead = els.text.textContent;
    let timer = null;
    let lastQr = '';
    let knownChats = null;

    const render = (c) => {
      const active = ['pending', 'qr', 'connecting', 'connected', 'logout'].includes(c.status);
      els.start.hidden = active;
      els.stop.hidden = !active;
      els.qr.hidden = c.status !== 'qr' || !c.qr;
      els.badge.hidden = c.status !== 'connected';
      els.badge.textContent = t('badge_live');
      els.stats.hidden = !(c.conversations > 0);
      els.stats.textContent = t('connect_stats', { chats: c.conversations.toLocaleString(), msgs: c.messages.toLocaleString() });
      connectCard.classList.toggle('is-live', c.status === 'connected');
      if (c.status === 'qr' && c.qr && c.qr !== lastQr) {
        lastQr = c.qr;
        els.qrImg.src = 'data:image/svg+xml;base64,' + btoa(unescape(encodeURIComponent(c.qr)));
      }
      const texts = {
        none: lead, disconnected: lead, pending: t('connect_waiting'), qr: t('connect_qr'),
        connecting: t('connect_waiting'), logout: '…',
        connected: c.progress != null && c.progress < 100 ? t('connect_syncing', { p: c.progress }) : t('connect_connected', { name: c.account_name || 'WhatsApp' }),
        error: c.error === 'qr_expired' ? t('connect_expired') : t('connect_error', { error: c.error || '?' }),
      };
      els.text.textContent = texts[c.status] ?? lead;
      // Tell the user if the bridge process isn't running at all.
      const offline = !c.bridge_online && c.status !== 'none' && c.status !== 'disconnected';
      els.note.hidden = !offline;
      if (offline) els.note.textContent = t('connect_offline');
      // New chats show up by themselves: nudge the live feed instead of asking for a reload.
      if (knownChats !== null && c.conversations !== knownChats) liveFeed.now();
      knownChats = c.conversations;
    };

    const refresh = async () => {
      clearTimeout(timer);
      try {
        const { connections } = await api('/api/connections');
        const c = connections.find((x) => x.provider === 'whatsapp');
        if (c) render(c);
        const fast = c && ['pending', 'qr', 'connecting', 'logout'].includes(c.status);
        timer = setTimeout(refresh, fast ? 2000 : 6000);
      } catch { timer = setTimeout(refresh, 8000); }
    };
    els.start.addEventListener('click', async () => {
      els.start.disabled = true;
      try { await api('/api/connections/whatsapp/connect', { method: 'POST', body: form({}) }); } catch (e) { toast(e.message, 'error'); }
      els.start.disabled = false;
      refresh();
    });
    els.stop.addEventListener('click', async () => {
      try { await api('/api/connections/whatsapp/disconnect', { method: 'POST', body: form({}) }); } catch (e) { toast(e.message, 'error'); }
      refresh();
    });
    refresh();
  }

  // ---------------------------------------------------------------- personality (settings)
  const personaBtn = $('[data-persona-run]');
  personaBtn?.addEventListener('click', async () => {
    const body = $('[data-persona-body]');
    const prev = body.innerHTML;
    personaBtn.disabled = true;
    body.innerHTML = `<p class="muted small">${esc(t('persona_running'))}</p><div class="skeleton"><i style="width:92%"></i><i style="width:70%"></i><i style="width:84%"></i></div>`;
    try {
      const { persona: p } = await api('/api/profile/persona', { method: 'POST', body: form({}) });
      const list = (arr) => (arr || []).map((x) => `<li>${esc(x)}</li>`).join('');
      body.innerHTML = `<p class="profile-summary">${esc(p.summary)}</p><div class="profile-cols">
        ${p.interests?.length ? `<div><h4>${esc(t('interests'))}</h4><ul>${list(p.interests)}</ul></div>` : ''}
        ${p.humor ? `<div><h4>${esc(t('humor'))}</h4><p>${esc(p.humor)}</p></div>` : ''}
        ${p.quirks?.length ? `<div><h4>${esc(t('quirks'))}</h4><ul>${list(p.quirks)}</ul></div>` : ''}
      </div><p class="muted small">${esc(t('analyzed_by', { model: p.model }))}</p>`;
      $('span', personaBtn).textContent = t('rerun');
    } catch (e) {
      body.innerHTML = prev;
      toast(e.message, 'error');
    }
    personaBtn.disabled = false;
  });

  // ================================================================= conversation page
  const page = $('[data-conversation]');
  if (!page) return;
  const convId = page.dataset.conversation;
  let me = page.dataset.me;
  const transcript = $('[data-transcript]');
  const msgsEl = $('[data-msgs]');
  const multi = $$('select[data-update="me"] option').length > 2;

  // ---- tabs
  const tabs = $$('.tabs [data-tab]');
  let chartsDrawn = false;
  const showTab = (name) => {
    tabs.forEach((b) => { const on = b.dataset.tab === name; b.classList.toggle('is-active', on); b.setAttribute('aria-selected', on); });
    $$('[data-panel]').forEach((p) => { const on = p.dataset.panel === name; p.hidden = !on; p.classList.toggle('is-active', on); });
    if (name === 'insights' && !chartsDrawn) { chartsDrawn = true; drawCharts(); }
    history.replaceState(null, '', name === 'chat' ? location.pathname + location.search : '#' + name);
    if (name === 'chat') scrollToBottom();
  };
  tabs.forEach((b) => b.addEventListener('click', () => showTab(b.dataset.tab)));
  if (['#insights', '#replies'].includes(location.hash)) showTab(location.hash.slice(1));

  // ---- transcript scrolling
  function scrollToBottom() {
    if (!transcript) return;
    const target = $('.msg.is-target', transcript);
    if (target) target.scrollIntoView({ block: 'center' });
    else transcript.scrollTop = transcript.scrollHeight;
  }
  requestAnimationFrame(scrollToBottom);

  // Stay pinned to the newest message (even as photos load) unless the user scrolled up.
  let stickToBottom = !$('.msg.is-target');
  transcript?.addEventListener('scroll', () => {
    stickToBottom = transcript.scrollHeight - transcript.scrollTop - transcript.clientHeight < 120;
  }, { passive: true });
  transcript?.addEventListener('load', (e) => {
    if (stickToBottom && /^(IMG|VIDEO)$/.test(e.target.tagName)) transcript.scrollTop = transcript.scrollHeight;
  }, true);

  // ---- render helpers (mirror the PHP template)
  const fmtDay = (d) => new Date(d + 'T00:00').toLocaleDateString(document.documentElement.lang, { weekday: 'short', day: 'numeric', month: 'short', year: 'numeric' });
  // ctx lets appended messages continue the day/sender grouping of what's already on screen.
  function renderMessages(list, ctx = { lastDay: null, prev: null }) {
    let html = '';
    let { lastDay, prev } = ctx;
    list.forEach((m) => {
      const day = m.sent_at ? m.sent_at.slice(0, 10) : null;
      if (day && day !== lastDay) { lastDay = day; prev = null; html += `<div class="day-sep"><span>${esc(fmtDay(day))}</span></div>`; }
      const mine = m.sender === me;
      const cont = prev === m.sender;
      prev = m.sender;
      const sender = !mine && !cont && multi ? `<span class="sender" style="--h:${hue(m.sender)}">${esc(m.sender)}</span>` : '';
      const hasMedia = Number(m.has_media) === 1;
      const pending = page.dataset.live && m.kind === 'media' && !hasMedia ? ' data-pending="1"' : '';
      const body = hasMedia && m.kind === 'media' ? '' : `<span class="body">${esc(m.body).replace(/\n/g, '<br>')}</span>`;
      html += `<div class="msg ${mine ? 'me' : 'them'} ${cont ? 'cont' : ''} kind-${esc(m.kind)}" data-id="${m.id}" data-day="${esc(day || '')}" data-sender="${esc(m.sender)}"${pending}><div class="bubble">${sender}${hasMedia ? mediaHtml(m) : ''}${body}<time>${m.sent_at ? esc(m.sent_at.slice(11, 16)) : ''}</time></div></div>`;
    });
    return html;
  }

  // Mirrors views/partials/msg-media.php
  function mediaHtml(m) {
    const mime = String(m.media_mime || '');
    const src = `/media/${Number(m.id)}`;
    if (mime === 'image/webp' && String(m.body).includes('sticker')) return `<img class="msg-sticker" src="${src}" alt="" loading="lazy">`;
    if (mime.startsWith('image/')) return `<a class="msg-media" href="${src}" target="_blank" rel="noopener"><img src="${src}" alt="" loading="lazy"></a>`;
    if (mime.startsWith('video/')) return `<video class="msg-media" src="${src}" controls preload="metadata" playsinline></video>`;
    if (mime.startsWith('audio/')) return `<audio class="msg-audio" src="${src}" controls preload="none"></audio>`;
    const size = Number(m.media_size) > 0 ? fmtBytes(Number(m.media_size)) : '';
    return `<a class="msg-doc" href="${src}?download=1">⤓<span><b>${esc(m.media_name || 'Document')}</b><small>${esc(size)}</small></span></a>`;
  }
  function fmtBytes(n) { const u = ['B', 'KB', 'MB', 'GB']; const i = Math.min(3, Math.floor(Math.log(n) / Math.log(1024))); return (n / 1024 ** i).toFixed(i ? 1 : 0) + ' ' + u[i]; }

  // ---- live updates (conversations synced from WhatsApp)
  if (page.dataset.live && msgsEl) {
    const poll = async () => {
      const last = $$('.msg', msgsEl).at(-1);
      if (!last || document.hidden) return;
      try {
        const pendingIds = $$('.msg[data-pending]', msgsEl).slice(-100).map((el) => el.dataset.id).join(',');
        const data = await api(`/api/c/${convId}/messages?after=${last.dataset.id}&pending=${pendingIds}`);
        // Attachments that finished downloading after their message was shown.
        (data.media_ready || []).forEach((m) => {
          const el = msgsEl.querySelector(`.msg[data-id="${m.id}"]`);
          if (!el) return;
          el.removeAttribute('data-pending');
          const bubble = $('.bubble', el);
          const body = $('.body', bubble);
          bubble.insertAdjacentHTML(body ? 'afterbegin' : 'beforeend', mediaHtml(m));
          if (body && m.kind === 'media') body.remove();
          const sender = $('.sender', bubble);
          if (sender) bubble.prepend(sender);
        });
        const fresh = (data.messages || []).filter((m) => !msgsEl.querySelector(`.msg[data-id="${m.id}"]`));
        if (!fresh.length) return;
        const nearBottom = stickToBottom;
        msgsEl.insertAdjacentHTML('beforeend', renderMessages(fresh, { lastDay: last.dataset.day || null, prev: last.dataset.sender || null }));
        $$('.msg', msgsEl).slice(-fresh.length).forEach((el) => el.classList.add('is-new'));
        if (nearBottom) transcript.scrollTop = transcript.scrollHeight;
        const incoming = fresh.filter((m) => m.sender !== me);
        if (incoming.length) toast(t('new_message', { name: incoming.at(-1).sender }));
      } catch { /* transient: next tick retries */ }
    };
    setInterval(poll, 4000);
  }
  function hue(name) { let h = 0; for (const ch of name) h = (h * 31 + ch.codePointAt(0)) >>> 0; return h % 360; }

  // ---- load older
  const olderBtn = $('[data-load-older]');
  olderBtn?.addEventListener('click', async () => {
    olderBtn.disabled = true;
    try {
      const data = await api(`/api/c/${convId}/messages?before=${olderBtn.dataset.before}`);
      const prevHeight = transcript.scrollHeight;
      msgsEl.insertAdjacentHTML('afterbegin', renderMessages(data.messages));
      transcript.scrollTop += transcript.scrollHeight - prevHeight;
      if (data.messages.length) olderBtn.dataset.before = data.messages[0].id;
      if (!data.has_more) olderBtn.remove();
      runFind();
    } catch (e) { toast(e.message, 'error'); }
    olderBtn.disabled = false;
  });

  // ---- find in chat
  const findInput = $('[data-find]');
  const findCount = $('[data-find-count]');
  let hits = [];
  let hitIdx = -1;
  function runFind() {
    const q = findInput?.value.trim().toLowerCase() || '';
    $$('.msg', msgsEl).forEach((m) => {
      m.classList.remove('is-hit', 'is-hit-current');
      const body = $('.body', m);
      if (body.dataset.raw !== undefined) { body.innerHTML = body.dataset.raw; delete body.dataset.raw; }
    });
    hits = [];
    hitIdx = -1;
    if (q.length < 2) { findCount.textContent = ''; return; }
    $$('.msg', msgsEl).forEach((m) => {
      const body = $('.body', m);
      if (body.textContent.toLowerCase().includes(q)) {
        hits.push(m);
        m.classList.add('is-hit');
        body.dataset.raw = body.innerHTML;
        body.innerHTML = highlight(body.innerText, findInput.value.trim()).replace(/\n/g, '<br>');
      }
    });
    if (!hits.length) { findCount.textContent = t('find_none'); return; }
    hitIdx = hits.length - 1;
    focusHit();
  }
  function focusHit() {
    hits.forEach((h, i) => h.classList.toggle('is-hit-current', i === hitIdx));
    hits[hitIdx]?.scrollIntoView({ block: 'center', behavior: 'smooth' });
    findCount.textContent = t('find_count', { n: hitIdx + 1, total: hits.length });
  }
  findInput?.addEventListener('input', debounce(runFind, 200));
  findInput?.addEventListener('keydown', (e) => {
    if (e.key === 'Enter' && hits.length) { e.preventDefault(); hitIdx = (hitIdx - (e.shiftKey ? -1 : 1) + hits.length) % hits.length; focusHit(); }
  });

  // ---- rename
  const nameEl = $('[data-rename]');
  $('[data-rename-start]')?.addEventListener('click', () => {
    const original = nameEl.textContent.trim();
    nameEl.contentEditable = 'true';
    nameEl.focus();
    document.getSelection().selectAllChildren(nameEl);
    const finish = async (save) => {
      nameEl.contentEditable = 'false';
      nameEl.removeEventListener('keydown', onKey);
      const title = nameEl.textContent.trim();
      if (!save || !title || title === original) { nameEl.textContent = original; return; }
      try {
        await api(`/api/c/${convId}/update`, { method: 'POST', body: form({ title }) });
        document.title = title + ' · ChatMind';
        $$('.conv-item.is-active .conv-title').forEach((el) => (el.textContent = title));
        toast(t('title_saved'));
      } catch (e) { nameEl.textContent = original; toast(e.message, 'error'); }
    };
    const onKey = (e) => { if (e.key === 'Enter') { e.preventDefault(); finish(true); } if (e.key === 'Escape') finish(false); };
    nameEl.addEventListener('keydown', onKey);
    nameEl.addEventListener('blur', () => finish(true), { once: true });
  });

  // ---- me / folder selects
  $$('select[data-update]').forEach((sel) => sel.addEventListener('change', async () => {
    const field = sel.dataset.update;
    try {
      await api(`/api/c/${convId}/update`, { method: 'POST', body: form({ [field]: sel.value }) });
      if (field === 'me') {
        me = sel.value;
        page.dataset.me = me;
        toast(t('me_saved', { name: me }));
        setTimeout(() => location.reload(), 900);
      } else {
        const item = $('.conv-item.is-active');
        if (item && field === 'folder') item.dataset.folder = sel.value;
        toast(t('saved'));
      }
    } catch (e) { toast(e.message, 'error'); }
  }));

  // ---- studio
  const studio = $('[data-studio]');
  const genBtn = $('[data-generate]');
  const out = $('[data-output]');
  const outText = $('[data-output-text]');
  const outEdit = $('[data-output-edit]');
  const outMeta = $('[data-output-meta]');
  const errBox = $('[data-studio-error]');
  const incomingEl = $('[data-incoming]');
  const intentEl = $('[data-intent]');
  const creativity = $('[data-creativity]');
  const creativityLabel = $('[data-creativity-label]');
  const swear = $('[data-swear]');
  const prefs = store.get('cm-studio', {});
  const personaDialog = $('#personas');
  let personas = new Set(prefs.personas || []);
  let controller = null;
  let last = null;

  const setChoice = (group, value) => $$('[data-value]', group).forEach((b) => {
    const on = b.dataset.value === value;
    b.classList.toggle('is-on', on);
    if (b.hasAttribute('aria-checked')) b.setAttribute('aria-checked', on);
  });
  const getChoice = (group) => $('.is-on', group)?.dataset.value;
  [$('[data-tone]'), $('[data-length]')].forEach((group) => {
    group?.addEventListener('click', (e) => { const b = e.target.closest('[data-value]'); if (b) { setChoice(group, b.dataset.value); savePrefs(); } });
  });
  if (prefs.tone) setChoice($('[data-tone]'), prefs.tone);
  if (prefs.length) setChoice($('[data-length]'), prefs.length);
  if (typeof prefs.creativity === 'number') creativity.value = prefs.creativity;
  const syncCreativity = () => { creativityLabel.textContent = creativity.value + '%'; creativity.style.setProperty('--pct', creativity.value + '%'); };
  creativity.addEventListener('input', () => { syncCreativity(); savePrefs(); });
  syncCreativity();
  function savePrefs() {
    store.set('cm-studio', { tone: getChoice($('[data-tone]')), length: getChoice($('[data-length]')), creativity: Number(creativity.value), personas: [...personas] });
  }

  // personas dialog
  const syncPersonas = () => {
    $$('[data-persona]', personaDialog).forEach((b) => b.classList.toggle('is-on', personas.has(b.dataset.persona)));
    $('[data-persona-count]').textContent = personas.size;
    $('[data-persona-chips]').innerHTML = [...personas].map((id) => {
      const b = $(`[data-persona="${CSS.escape(id)}"]`, personaDialog);
      return b ? `<button type="button" class="chip is-on" data-persona-remove="${esc(id)}">${esc(b.dataset.title)} ✕</button>` : '';
    }).join('');
  };
  personas = new Set([...personas].filter((id) => $(`[data-persona="${CSS.escape(id)}"]`, personaDialog)));
  syncPersonas();
  $('[data-personas-open]')?.addEventListener('click', () => personaDialog.showModal());
  $$('[data-close]', personaDialog).forEach((b) => b.addEventListener('click', () => personaDialog.close()));
  personaDialog.addEventListener('click', (e) => {
    if (e.target === personaDialog) return personaDialog.close();
    const b = e.target.closest('[data-persona]');
    if (!b) return;
    const id = b.dataset.persona;
    if (personas.has(id)) personas.delete(id);
    else if (personas.size >= 5) return toast(t('persona_max'), 'error');
    else personas.add(id);
    syncPersonas(); savePrefs();
  });
  $('[data-persona-chips]').addEventListener('click', (e) => {
    const b = e.target.closest('[data-persona-remove]');
    if (b) { personas.delete(b.dataset.personaRemove); syncPersonas(); savePrefs(); }
  });

  // streaming generation
  async function generate() {
    if (controller) { controller.abort(); return; }
    last = null;
    setActions(false);
    errBox.hidden = true;
    out.hidden = false;
    outEdit.hidden = true;
    outText.hidden = false;
    outText.innerHTML = `<span class="placeholder">${esc(t('thinking'))}</span>`;
    outText.classList.add('is-streaming');
    outMeta.textContent = '';
    genBtn.classList.add('is-busy');
    controller = new AbortController();
    const payload = {
      incoming: incomingEl.value,
      intent: intentEl.value,
      tone: getChoice($('[data-tone]')) || 'match',
      length: getChoice($('[data-length]')) || 'match',
      creativity: Number(creativity.value),
      allow_swear: !!swear?.checked,
      personas: [...personas],
    };
    let text = '';
    let started = false;
    try {
      const res = await fetch(`/api/c/${convId}/reply`, {
        method: 'POST', signal: controller.signal, credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json', Accept: 'text/event-stream', 'X-CSRF-Token': csrf() },
        body: JSON.stringify(payload),
      });
      if (!res.ok || !res.body) {
        const data = await res.json().catch(() => ({}));
        throw new Error(data.error || 'HTTP ' + res.status);
      }
      const reader = res.body.getReader();
      const decoder = new TextDecoder();
      let buf = '';
      for (;;) {
        const { value, done } = await reader.read();
        if (done) break;
        buf += decoder.decode(value, { stream: true });
        let idx;
        while ((idx = buf.indexOf('\n\n')) !== -1) {
          const raw = buf.slice(0, idx);
          buf = buf.slice(idx + 2);
          let event = 'message';
          let data = '';
          raw.split('\n').forEach((line) => {
            if (line.startsWith('event:')) event = line.slice(6).trim();
            else if (line.startsWith('data:')) data += line.slice(5).trim();
          });
          if (!data) continue;
          const msg = JSON.parse(data);
          if (event === 'error') throw new Error(msg.error);
          if (event === 'reset') {
            // The server discarded a draft (wrong tone for a personal message) and is writing a new one.
            text = '';
            started = false;
            outText.innerHTML = `<span class="placeholder">${esc(t('thinking'))}</span>`;
            continue;
          }
          if (event === 'ranking') {
            outMeta.textContent = t('ranking', { n: msg.n });
            continue;
          }
          if (event === 'done') {
            last = { ...payload, reply: msg.reply, model: msg.model };
            outText.textContent = msg.reply;
            outMeta.textContent = [
              t('reply_meta', { model: msg.model, temp: payload.creativity + '%' }),
              msg.score ? t('reply_score', { n: msg.score }) : '',
              msg.ranked > 1 ? t('reply_ranked', { n: msg.ranked }) : '',
              msg.sensitive ? t('reply_sensitive') : '',
            ].filter(Boolean).join(' · ');
          } else if (msg.delta) {
            if (!started) { started = true; outText.textContent = ''; }
            text += msg.delta;
            outText.textContent = text;
          }
        }
      }
    } catch (e) {
      if (e.name !== 'AbortError') {
        if (!text) out.hidden = true;
        errBox.innerHTML = esc(e.message || t('network_error'));
        errBox.hidden = false;
      } else if (text) {
        last = { ...payload, reply: text.trim(), model: '' };
      } else {
        out.hidden = true;
      }
    } finally {
      outText.classList.remove('is-streaming');
      genBtn.classList.remove('is-busy');
      controller = null;
      setActions(!!last);
    }
  }
  // Approve/reject/copy/edit only make sense for a finished reply.
  function setActions(on) {
    $$('.output-actions button').forEach((b) => { b.disabled = !on; });
    $('[data-again]').disabled = false;
  }
  genBtn.addEventListener('click', generate);
  studio.addEventListener('keydown', (e) => { if ((e.ctrlKey || e.metaKey) && e.key === 'Enter') { e.preventDefault(); generate(); } });
  $('[data-again]').addEventListener('click', generate);

  const currentReply = () => (outEdit.hidden ? outText.textContent : outEdit.value).trim();
  $('[data-copy]').addEventListener('click', async () => {
    try { await navigator.clipboard.writeText(currentReply()); toast(t('copied')); } catch { toast(t('copy_failed'), 'error'); }
  });
  $('[data-edit]').addEventListener('click', (e) => {
    const btn = e.currentTarget;
    const editing = outEdit.hidden;
    if (editing) { outEdit.value = outText.textContent; outEdit.hidden = false; outText.hidden = true; outEdit.focus(); }
    else { outText.textContent = outEdit.value; outEdit.hidden = true; outText.hidden = false; }
    btn.lastChild.textContent = ' ' + (editing ? t('done_editing') : t('edit'));
  });
  // Send through WhatsApp: always behind a dialog showing the exact text and recipient.
  const sendDialog = $('[data-send-dialog]');
  const sendBtn = $('[data-send]');
  if (sendBtn && sendDialog) {
    sendBtn.addEventListener('click', () => {
      const reply = currentReply();
      if (!reply || controller) return;
      $('[data-send-preview]', sendDialog).textContent = reply;
      sendDialog.dataset.reply = reply;
      sendDialog.showModal();
    });
    sendDialog.addEventListener('close', async () => {
      if (sendDialog.returnValue !== 'send') return;
      const reply = sendDialog.dataset.reply;
      sendBtn.disabled = true;
      try {
        const d = await api(`/api/c/${convId}/send`, { method: 'POST', body: { reply, confirm: true, conversation: Number(convId) } });
        toast(t('send_queued'));
        for (let i = 0; i < 30; i++) {
          await new Promise((r) => setTimeout(r, 1000));
          const s = await api(`/api/outbox/${d.id}`).catch(() => null);
          if (s?.status === 'sent') { toast(t('send_sent')); break; }
          if (s?.status === 'failed') { toast(t('send_failed', { error: s.error || '' }), 'error'); break; }
        }
      } catch (e) { toast(e.message, 'error'); } finally { sendBtn.disabled = false; }
    });
  }

  async function saveReply(status) {
    const reply = currentReply();
    if (!reply || !last || controller) return;
    try {
      const data = await api(`/api/c/${convId}/replies`, {
        method: 'POST',
        // Send the untouched draft too: if it was edited, the server learns from the difference.
        body: { reply, status, incoming: last?.incoming || incomingEl.value, tone: last?.tone, model: last?.model, original: last?.reply },
      });
      if (status === 'approved') {
        toast(t('approved'));
        addReplyCard({ id: data.id, incoming: data.incoming, reply: data.reply, tone: last?.tone });
        out.hidden = true;
        incomingEl.value = '';
        intentEl.value = '';
      } else {
        toast(t('rejected'));
        generate();
      }
    } catch (e) { toast(e.message, 'error'); }
  }
  $('[data-approve]').addEventListener('click', () => saveReply('approved'));
  $('[data-reject]').addEventListener('click', () => saveReply('rejected'));

  // ---- replies tab
  const repliesEl = $('[data-replies]');
  const approvedCount = $('[data-approved-count]');
  function updateReplyCounts() {
    const n = $$('.reply-item', repliesEl).length;
    approvedCount.textContent = n;
    $('[data-replies-empty]').hidden = n > 0;
    const learning = $('[data-learning]');
    if (learning) learning.textContent = learning.textContent.replace(/\d+/, n);
  }
  function addReplyCard(r) {
    const el = document.createElement('article');
    el.className = 'reply-item';
    el.dataset.replyId = r.id;
    el.innerHTML = `<div class="reply-pair"><div class="bubble them">${esc(r.incoming).replace(/\n/g, '<br>')}</div><div class="bubble me">${esc(r.reply).replace(/\n/g, '<br>')}</div></div>
      <footer><span class="muted small">${esc(t('saved'))}</span><button type="button" class="icon-btn icon-btn-sm" data-reply-delete aria-label="✕">✕</button></footer>`;
    repliesEl.prepend(el);
    updateReplyCounts();
  }
  repliesEl.addEventListener('click', async (e) => {
    const btn = e.target.closest('[data-reply-delete]');
    if (!btn) return;
    const card = btn.closest('.reply-item');
    try {
      await api(`/api/replies/${card.dataset.replyId}/delete`, { method: 'POST', body: form({}) });
      card.remove();
      updateReplyCounts();
      toast(t('deleted'));
    } catch (err) { toast(err.message, 'error'); }
  });

  // ---- AI profile
  const runBtn = $('[data-profile-run]');
  runBtn?.addEventListener('click', async () => {
    const body = $('[data-profile-body]');
    const prev = body.innerHTML;
    runBtn.disabled = true;
    body.innerHTML = `<p class="muted small">${esc(t('analyzing'))}</p><div class="skeleton"><i style="width:90%"></i><i style="width:75%"></i><i style="width:82%"></i></div>`;
    try {
      const { profile: p } = await api(`/api/c/${convId}/profile`, { method: 'POST', body: form({}) });
      const list = (arr) => (arr || []).map((x) => `<li>${esc(x)}</li>`).join('');
      body.innerHTML = `<div class="profile">
        <div class="profile-tags">${p.relationship ? `<span class="chip is-on">♥ ${esc(p.relationship)}</span>` : ''}${(p.tone || []).map((x) => `<span class="chip">${esc(x)}</span>`).join('')}</div>
        ${p.summary ? `<p class="profile-summary">${esc(p.summary)}</p>` : ''}
        <div class="profile-cols">
          ${p.topics?.length ? `<div><h4>${esc(t('topics'))}</h4><ul>${list(p.topics)}</ul></div>` : ''}
          ${p.dynamic ? `<div><h4>${esc(t('dynamic'))}</h4><p>${esc(p.dynamic)}</p></div>` : ''}
          ${p.tip ? `<div class="profile-tip"><h4>${esc(t('tip'))}</h4><p>${esc(p.tip)}</p></div>` : ''}
        </div>
        <p class="muted small">${esc(t('analyzed_by', { model: p.model }))}</p></div>`;
      $('span', runBtn).textContent = t('rerun');
    } catch (e) {
      body.innerHTML = prev;
      toast(e.message, 'error');
    }
    runBtn.disabled = false;
  });

  // ================================================================= charts
  function drawCharts() {
    const data = readJSON('cm-stats');
    if (!data) return;
    const tip = document.body.appendChild(Object.assign(document.createElement('div'), { className: 'tooltip' }));
    // Tooltips are built with textContent only: names come from imported files and are untrusted.
    const showTip = (e, el) => {
      tip.textContent = el.dataset.tip;
      if (el.dataset.sub) tip.appendChild(Object.assign(document.createElement('small'), { textContent: el.dataset.sub }));
      tip.style.left = e.clientX + 'px'; tip.style.top = e.clientY + 'px'; tip.classList.add('is-on'); };
    const hideTip = () => tip.classList.remove('is-on');
    const bindTips = (root) => {
      root.addEventListener('pointermove', (e) => { const el = e.target.closest('[data-tip]'); if (el) showTip(e, el); else hideTip(); });
      root.addEventListener('pointerleave', hideTip);
    };
    const nf = (n) => Number(n).toLocaleString();

    // Share of messages: one stacked bar, top 4 people + "Others".
    const share = $('[data-chart="share"]');
    if (share) {
      const total = data.people.reduce((s, p) => s + p.messages, 0) || 1;
      const top = data.people.slice(0, 4);
      const rest = data.people.slice(4).reduce((s, p) => s + p.messages, 0);
      const segs = top.map((p, i) => ({ name: p.name, n: p.messages, color: `var(--series-${i + 1})` }));
      if (rest) segs.push({ name: t('other'), n: rest, color: 'var(--series-other)' });
      share.innerHTML = `<div class="share-bar">${segs.map((s) => {
        const pct = (100 * s.n) / total;
        return `<div style="width:${pct}%;background:${s.color}" data-tip="${esc(s.name)}" data-sub="${esc(nf(s.n) + ' ' + t('msgs') + ' · ' + pct.toFixed(1) + '%')}">${pct >= 9 ? `<span>${Math.round(pct)}%</span>` : ''}</div>`;
      }).join('')}</div>
      <div class="legend">${segs.map((s) => `<span><i style="background:${s.color}"></i>${esc(s.name)}${s.name === data.me ? ` (${esc(t('you'))})` : ''} <b>${nf(s.n)}</b></span>`).join('')}</div>`;
      bindTips(share);
    }

    // Heatmap: weekday x hour, single-hue sequential scale.
    const heat = $('[data-chart="heatmap"]');
    if (heat) {
      const days = t('days').split(',');
      const grid = data.heatmap;
      const max = Math.max(1, ...grid.flat());
      const cell = 22, gap = 0, left = 38, top = 18;
      const w = left + 24 * cell, h = top + 7 * cell;
      let peak = { v: -1 };
      let svg = `<svg viewBox="0 0 ${w} ${h}" role="img" aria-label="${esc(t('messages'))}">`;
      for (let hr = 0; hr < 24; hr += 3) svg += `<text x="${left + hr * cell + cell / 2}" y="11" text-anchor="middle">${String(hr).padStart(2, '0')}h</text>`;
      grid.forEach((row, d) => {
        svg += `<text x="${left - 8}" y="${top + d * cell + cell / 2 + 4}" text-anchor="end">${esc(days[d])}</text>`;
        row.forEach((v, hr) => {
          if (v > peak.v) peak = { v, d, hr };
          const k = v ? 12 + Math.round(88 * Math.sqrt(v / max)) : 0;
          const fill = v ? `color-mix(in oklab, var(--seq) ${k}%, var(--surface-2))` : 'var(--surface-2)';
          svg += `<rect class="cell" x="${left + hr * cell + gap}" y="${top + d * cell + gap}" width="${cell - 2}" height="${cell - 2}" rx="4" style="fill:${fill}" data-tip="${esc(days[d])} ${String(hr).padStart(2, '0')}:00" data-sub="${esc(nf(v) + ' ' + t('msgs'))}"></rect>`;
        });
      });
      svg += '</svg>';
      const steps = [0, 25, 50, 75, 100].map((k) => `<i style="background:${k ? `color-mix(in oklab, var(--seq) ${12 + Math.round(0.88 * k)}%, var(--surface-2))` : 'var(--surface-2)'}"></i>`).join('');
      heat.innerHTML = svg + `<div class="heat-legend"><span class="viz-note" style="margin-right:auto">${peak.v > 0 ? esc(t('peak', { day: days[peak.d], hour: String(peak.hr).padStart(2, '0') + ':00' })) : ''}</span>${esc(t('less'))} ${steps} ${esc(t('more'))}</div>`;
      bindTips(heat);
    }

    // Timeline: messages per month as thin bars with a recessive grid.
    const tl = $('[data-chart="timeline"]');
    if (tl && data.timeline.length) {
      const series = data.timeline;
      const max = Math.max(1, ...series.map((m) => m.count));
      const W = 560, H = 260, L = 36, B = 26, T = 8;
      const bw = (W - L) / series.length;
      const nice = niceMax(max);
      const y = (v) => T + (H - T - B) * (1 - v / nice);
      let svg = `<svg viewBox="0 0 ${W} ${H}" role="img" aria-label="${esc(t('messages'))}">`;
      [0, 0.5, 1].forEach((f) => {
        const v = Math.round(nice * f);
        svg += `<line class="gridline" x1="${L}" x2="${W}" y1="${y(v)}" y2="${y(v)}"></line><text x="${L - 8}" y="${y(v) + 4}" text-anchor="end">${compact(v)}</text>`;
      });
      const every = Math.ceil(series.length / 6);
      series.forEach((m, i) => {
        const x = L + i * bw;
        const bh = Math.max(m.count ? 2 : 0, H - B - y(m.count));
        const width = Math.max(2, Math.min(28, bw - 3));
        const label = new Date(m.month + '-01T00:00').toLocaleDateString(data.locale, { month: 'short', year: '2-digit' });
        svg += `<rect x="${x}" y="${T}" width="${bw}" height="${H - T - B}" fill="transparent" data-tip="${esc(label)}" data-sub="${esc(nf(m.count) + ' ' + t('msgs'))}"></rect>`;
        svg += `<path class="bar${m.count === max ? ' is-max' : ''}" d="${roundedTop(x + (bw - width) / 2, H - B - bh, width, bh, Math.min(4, width / 2))}" pointer-events="none"></path>`;
        if (i % every === 0) svg += `<text x="${x + bw / 2}" y="${H - 8}" text-anchor="middle">${esc(label)}</text>`;
      });
      svg += '</svg>';
      tl.innerHTML = svg;
      bindTips(tl);
    }
  }
  function niceMax(v) { const p = Math.pow(10, Math.floor(Math.log10(v))); return Math.ceil(v / p) * p; }
  function compact(v) { return v >= 1000 ? (v / 1000).toFixed(v >= 10000 ? 0 : 1).replace(/\.0$/, '') + 'k' : String(v); }
  function roundedTop(x, y, w, h, r) {
    if (h <= 0) return '';
    r = Math.min(r, h);
    return `M${x},${y + h}V${y + r}Q${x},${y} ${x + r},${y}H${x + w - r}Q${x + w},${y} ${x + w},${y + r}V${y + h}Z`;
  }
  // ---------------------------------------------------------------- blind test (Spot the real one)
  // Memory: ask your chats, answers cite the messages they come from.
  const memory = $('[data-memory]');
  if (memory) {
    const form = $('[data-memory-form]', memory);
    const out = $('[data-memory-out]', memory);
    const input = form.elements.q;
    const cite = (text) => esc(text).replace(/\[(\d+)\]/g, '<a href="#src-$1" class="cite">[$1]</a>');
    const ask = async () => {
      const q = input.value.trim();
      if (q.length < 3) return;
      history.replaceState(null, '', '/app/memory?q=' + encodeURIComponent(q));
      out.innerHTML = `<p class="muted">${esc(t('memory_thinking'))}</p>`;
      form.querySelector('button').disabled = true;
      const d = await api('/api/memory/ask', { method: 'POST', body: { q } }).catch((e) => { out.innerHTML = `<p class="error">${esc(e.message)}</p>`; return null; });
      form.querySelector('button').disabled = false;
      if (!d) return;
      if (!d.found) { out.innerHTML = `<p class="memory-none">${esc(t('memory_none'))}</p>`; return; }
      out.innerHTML = `<p class="memory-answer">${cite(d.answer)}</p>` + d.sources.map((s) => `
        <a class="memory-src" id="src-${s.n}" href="${esc(s.url)}">
          <span class="memory-src-head"><b>[${s.n}]</b> ${esc(s.title)} · ${esc(s.date)}</span>
          ${s.lines.map((l) => `<span class="memory-line"><b>${esc(l.who)}:</b> ${esc(l.text)}</span>`).join('')}
        </a>`).join('');
    };
    form.addEventListener('submit', (e) => { e.preventDefault(); ask(); });
    if (input.value.trim()) ask();
  }

  // Time Machine: jump to a date, and a cited summary of the day on demand.
  $('[data-time-jump]')?.addEventListener('change', (e) => e.target.form.submit());
  const time = $('[data-time]');
  if (time) {
    const out = $('[data-time-out]', time);
    const btn = $('[data-time-summary]', time);
    const cite = (text) => esc(text).replace(/\[(\d+)\]/g, '<a href="#tsrc-$1" class="cite">[$1]</a>');
    btn?.addEventListener('click', async () => {
      btn.disabled = true;
      out.innerHTML = `<p class="muted">${esc(t('memory_thinking'))}</p>`;
      const d = await api('/api/time/summary', { method: 'POST', body: { date: time.dataset.date } }).catch((e) => { out.innerHTML = `<p class="error">${esc(e.message)}</p>`; return null; });
      btn.disabled = false;
      if (!d) return;
      if (!d.found) { out.innerHTML = `<p class="memory-none">${esc(t('time_none'))}</p>`; return; }
      out.innerHTML = `<p class="memory-answer">${cite(d.answer).replace(/\n/g, '<br>')}</p>` + d.sources.map((s) => `
        <a class="memory-src" id="tsrc-${s.n}" href="${esc(s.url)}">
          <span class="memory-src-head"><b>[${s.n}]</b> ${esc(s.title)}</span>
          ${s.lines.map((l) => `<span class="memory-line"><b>${esc(l.who)}:</b> ${esc(l.text)}</span>`).join('')}
        </a>`).join('');
    });
  }

  const lab = $('[data-lab]');
  if (lab) {
    let track = 'open';
    let current = null;
    const runSel = $('[data-lab-run]', lab);
    const scoreEl = $('[data-lab-score]', lab);
    const contextEl = $('[data-lab-context]', lab);
    const opts = $$('.lab-option', lab);
    const nextBtn = $('[data-lab-next]', lab);
    const rateEl = $('[data-lab-rate]', lab);
    let rated = null; // case id whose draft can be rated (after the reveal)
    let sendable = null;
    async function saveRating() {
      if (!rated || !sendable) return;
      const issues = $$('[data-lab-issue][aria-pressed="true"]', lab).map((b) => b.dataset.labIssue);
      await api('/api/lab/rate', { method: 'POST', body: { case: rated, sendable, issues } }).catch((e) => toast(e.message, 'error'));
    }
    $$('[data-lab-send]', lab).forEach((b) => b.addEventListener('click', () => {
      sendable = b.dataset.labSend;
      $$('[data-lab-send]', lab).forEach((x) => x.classList.toggle('is-on', x === b));
    }));
    $$('[data-lab-issue]', lab).forEach((b) => b.addEventListener('click', () => {
      const on = b.getAttribute('aria-pressed') !== 'true';
      b.setAttribute('aria-pressed', String(on));
      b.classList.toggle('is-on', on);
    }));
    const showScore = (s) => {
      const decided = s.judged - s.unsure;
      scoreEl.textContent = decided
        ? t('lab_score', { right: s.right, decided, pct: Math.round(100 * s.accuracy.mean), lo: Math.round(100 * s.accuracy.lo), hi: Math.round(100 * s.accuracy.hi) })
        : t('lab_none');
    };
    const bubble = (m) => `<div class="msg ${m.mine ? 'me' : 'them'}"><div class="bubble">${esc(m.text).replace(/\n/g, '<br>')}</div></div>`;
    async function load() {
      opts.forEach((o) => { o.classList.remove('is-real', 'is-draft', 'is-picked'); o.disabled = false; });
      nextBtn.hidden = true;
      rateEl.hidden = true;
      rated = sendable = null;
      $$('[data-lab-send], [data-lab-issue]', lab).forEach((b) => { b.classList.remove('is-on'); b.setAttribute('aria-pressed', 'false'); });
      const d = await api(`/api/lab/next?run=${encodeURIComponent(runSel.value)}&track=${track}`);
      showScore(d.score);
      if (d.done) {
        current = null;
        contextEl.innerHTML = `<p class="muted">${esc(t('lab_done'))}</p>`;
        opts.forEach((o) => { o.disabled = true; });
        return;
      }
      current = d.case;
      contextEl.innerHTML = d.context.map(bubble).join('') + bubble({ mine: false, text: d.them });
      $('[data-lab-a]', lab).textContent = d.a;
      $('[data-lab-b]', lab).textContent = d.b;
    }
    $$('[data-lab-pick]', lab).forEach((btn) => btn.addEventListener('click', async () => {
      if (!current) return;
      const pick = btn.dataset.labPick;
      const d = await api('/api/lab/judge', { method: 'POST', body: { case: current, pick } }).catch((e) => { toast(e.message, 'error'); return null; });
      if (d) d.case = current;
      if (!d) return;
      current = null;
      opts.forEach((o) => {
        o.disabled = true;
        o.classList.add(o.dataset.labPick === d.real_side ? 'is-real' : 'is-draft');
        if (o.dataset.labPick === pick) o.classList.add('is-picked');
      });
      const msg = d.choice === 'real' ? t('lab_right') : d.choice === 'draft' ? t('lab_wrong') : t('lab_unsure', { side: d.real_side.toUpperCase() });
      toast(msg, d.choice === 'draft' ? 'error' : 'ok');
      showScore(d.score);
      rated = d.case;
      rateEl.hidden = false;
      nextBtn.hidden = false;
      nextBtn.focus();
    }));
    nextBtn.addEventListener('click', () => saveRating().then(load).catch((e) => toast(e.message, 'error')));
    runSel.addEventListener('change', () => load().catch((e) => toast(e.message, 'error')));
    $$('[data-lab-track]', lab).forEach((b) => b.addEventListener('click', () => {
      track = b.dataset.labTrack;
      $$('[data-lab-track]', lab).forEach((x) => x.classList.toggle('is-on', x === b));
      load().catch((e) => toast(e.message, 'error'));
    }));
    load().catch((e) => toast(e.message, 'error'));
  }

  // Head-to-head: which of two runs' drafts would you send?
  const duel = $('[data-duel]');
  if (duel) {
    let key = null;
    const runA = $('[data-duel-run="a"]', duel);
    const runB = $('[data-duel-run="b"]', duel);
    const scoreEl = $('[data-duel-score]', duel);
    const opts = $$('.lab-option', duel);
    const bubble = (m) => `<div class="msg ${m.mine ? 'me' : 'them'}"><div class="bubble">${esc(m.text).replace(/\n/g, '<br>')}</div></div>`;
    const showScore = (s) => {
      scoreEl.textContent = s.duels ? t('duel_score', { n: s.duels, pct: Math.round(100 * s.b_share.mean), lo: Math.round(100 * s.b_share.lo), hi: Math.round(100 * s.b_share.hi) }) : t('lab_none');
    };
    async function load() {
      key = null;
      opts.forEach((o) => { o.disabled = false; o.classList.remove('is-picked'); });
      if (runA.value === runB.value) { scoreEl.textContent = t('duel_same'); return; }
      const d = await api(`/api/lab/duel?a=${encodeURIComponent(runA.value)}&b=${encodeURIComponent(runB.value)}`);
      // Score is reported as "the higher-numbered run wins x%".
      showScore(d.score);
      if (d.done) { $('[data-duel-context]', duel).innerHTML = `<p class="muted">${esc(t('lab_done'))}</p>`; opts.forEach((o) => { o.disabled = true; }); return; }
      key = d.key;
      $('[data-duel-context]', duel).innerHTML = d.context.map(bubble).join('') + bubble({ mine: false, text: d.them });
      $('[data-duel-left]', duel).textContent = d.left;
      $('[data-duel-right]', duel).textContent = d.right;
    }
    $$('[data-duel-pick]', duel).forEach((btn) => btn.addEventListener('click', async () => {
      if (!key) return;
      const k = key;
      key = null;
      const d = await api('/api/lab/duel', { method: 'POST', body: { key: k, pick: btn.dataset.duelPick } }).catch((e) => { toast(e.message, 'error'); return null; });
      if (!d) return;
      showScore(d.score);
      load().catch((e) => toast(e.message, 'error'));
    }));
    [runA, runB].forEach((s) => s.addEventListener('change', () => load().catch((e) => toast(e.message, 'error'))));
    load().catch((e) => toast(e.message, 'error'));
  }

})();
