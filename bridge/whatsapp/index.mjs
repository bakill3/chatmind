/*
 * ChatMind WhatsApp bridge.
 *
 * Runs next to ChatMind (started automatically by `php bin/chatmind serve`).
 * When a user clicks "Connect WhatsApp", this links ChatMind as a WhatsApp
 * linked device (like WhatsApp Web) via QR code, imports the history WhatsApp
 * shares on link, then streams every new message into ChatMind as it arrives.
 *
 * Talks to ChatMind only over its local HTTP API, authenticated with the key
 * in storage/bridge.key. Session files live in storage/whatsapp/<user id>/,
 * encrypted (see auth.mjs).
 */
import makeWASocket, {
  Browsers, DisconnectReason, downloadMediaMessage, fetchLatestWaWebVersion, getContentType, isJidBroadcast,
  isJidGroup, isJidNewsletter, isJidStatusBroadcast, jidNormalizedUser, normalizeMessageContent,
  toNumber,
} from 'baileys';
import crypto from 'node:crypto';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import pino from 'pino';
import QRCode from 'qrcode';
import { sessionKey, useEncryptedAuthState } from './auth.mjs';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const BASE = (process.env.CHATMIND_URL || 'http://127.0.0.1:8000').replace(/\/$/, '');
const POLL_MS = 3000;
const MAX_QR = 6; // ~2 minutes of unscanned QR codes before giving up
const BATCH = 800;
const SYNC_MEDIA = process.env.SYNC_MEDIA !== '0';               // download photos, videos, audio, documents
const MEDIA_MAX_BYTES = Number(process.env.MEDIA_MAX_MB || 64) * 1024 * 1024;
const MEDIA_WORKERS = 2;
const AVATAR_REFRESH_MS = 3 * 24 * 3600 * 1000;                  // re-check profile pictures every 3 days
const logger = pino({ level: process.env.BRIDGE_DEBUG ? 'debug' : 'silent' });

const EXT = {
  'image/jpeg': 'jpg', 'image/png': 'png', 'image/webp': 'webp', 'image/gif': 'gif',
  'video/mp4': 'mp4', 'video/3gpp': '3gp', 'audio/ogg': 'ogg', 'audio/mpeg': 'mp3', 'audio/mp4': 'm4a',
  'audio/aac': 'aac', 'application/pdf': 'pdf',
};
const hash = (s) => crypto.createHash('sha256').update(s).digest('hex').slice(0, 32);
const pause = (ms) => new Promise((r) => setTimeout(r, ms));

const log = (...a) => console.log(new Date().toISOString().slice(11, 19), '[whatsapp]', ...a);

// ---------------------------------------------------------------- ChatMind API
let KEY = process.env.BRIDGE_KEY || '';
function loadKey() {
  if (KEY) return KEY;
  const file = path.join(ROOT, 'storage', 'bridge.key');
  if (fs.existsSync(file)) KEY = fs.readFileSync(file, 'utf8').trim();
  return KEY;
}

async function api(action, body) {
  const res = await fetch(`${BASE}/api/bridge/whatsapp/${action}`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-Bridge-Key': loadKey() },
    body: JSON.stringify(body ?? {}),
  });
  const data = await res.json().catch(() => ({}));
  if (!res.ok) throw new Error(`${action}: HTTP ${res.status} ${data.error ?? ''}`);
  return data;
}

let waVersion = null;
async function latestVersion() {
  if (waVersion) return waVersion;
  try { waVersion = (await fetchLatestWaWebVersion({})).version; } catch { /* fall back to Baileys' built-in version */ }
  return waVersion;
}

const authDir = (userId) => path.join(ROOT, 'storage', 'whatsapp', String(userId));
const wipe = (userId) => fs.rmSync(authDir(userId), { recursive: true, force: true });

// ---------------------------------------------------------------- One linked account
class Session {
  constructor(userId) {
    this.userId = userId;
    this.names = new Map();   // jid/lid/pn -> display name
    this.groups = new Map();  // group jid -> subject
    this.lidToPn = new Map(); // privacy ids -> phone-number ids, for stable chat ids
    this.queue = new Map();   // chat jid -> pending messages
    this.timer = null;
    this.flushAt = 0;
    this.stopped = false;
    this.opened = false;
    this.qrCount = 0;
    this.retry = 0;
    this.browserIdx = 0;
    this.imported = 0;
    this.mediaQueue = [];       // { msg, chat, id, mime, name, size, ts }
    this.mediaBusy = 0;
    this.avatarQueue = new Set();
    this.avatarRunning = false;
    this.avatarCache = this.loadAvatarCache();
  }

  state(status, extra = {}) {
    return api('state', { user_id: this.userId, status, ...extra }).catch((e) => log('state failed', e.message));
  }

  async start() {
    const { state, saveCreds } = await useEncryptedAuthState(authDir(this.userId), sessionKey(ROOT));
    const browsers = [Browsers.macOS('Desktop'), Browsers.ubuntu('Chrome')];
    const sock = makeWASocket({
      auth: state,
      version: await latestVersion(),
      browser: browsers[this.browserIdx % browsers.length],
      logger,
      syncFullHistory: true,
      shouldSyncHistoryMessage: () => true,
      markOnlineOnConnect: false,
      generateHighQualityLinkPreview: false,
    });
    this.sock = sock;
    sock.ev.on('creds.update', saveCreds);
    sock.ev.on('connection.update', (u) => this.onConnection(u).catch((e) => log('connection handler', e.message)));
    sock.ev.on('messaging-history.set', (h) => this.onHistory(h));
    sock.ev.on('messages.upsert', (u) => this.onUpsert(u));
    sock.ev.on('contacts.upsert', (cs) => cs.forEach((c) => this.learnContact(c)));
    sock.ev.on('contacts.update', (cs) => cs.forEach((c) => this.learnContact(c)));
    sock.ev.on('chats.upsert', (cs) => cs.forEach((c) => this.learnChat(c)));
    sock.ev.on('groups.upsert', (gs) => gs.forEach((g) => g.subject && this.groups.set(g.id, g.subject)));
    sock.ev.on('groups.update', (gs) => gs.forEach((g) => g.id && g.subject && this.groups.set(g.id, g.subject)));
  }

  async onConnection({ connection, lastDisconnect, qr }) {
    if (this.stopped) return;
    if (qr) {
      this.qrCount++;
      const svg = await QRCode.toString(qr, { type: 'svg', margin: 1, errorCorrectionLevel: 'M' });
      await this.state('qr', { qr: svg });
      log(`user ${this.userId}: QR ready (${this.qrCount}/${MAX_QR}), scan it in ChatMind`);
    }
    if (connection === 'open') {
      this.opened = true;
      this.retry = 0;
      const me = this.sock.user ?? {};
      await this.state('connected', { account_name: me.name || me.verifiedName || '', account_id: jidNormalizedUser(me.id || '') });
      log(`user ${this.userId}: connected as ${me.name || me.id}`);
      try {
        const groups = await this.sock.groupFetchAllParticipating();
        for (const g of Object.values(groups)) if (g.subject) this.groups.set(g.id, g.subject);
      } catch { /* group names are a nicety */ }
      if (this.avatarQueue.size && !this.avatarRunning) this.runAvatars();
    }
    if (connection === 'close') {
      const code = lastDisconnect?.error?.output?.statusCode;
      if (this.stopped) return;
      if (code === DisconnectReason.loggedOut) {
        log(`user ${this.userId}: logged out from the phone, removing session`);
        this.stopped = true;
        wipe(this.userId);
        await this.state('disconnected');
        return;
      }
      if (!this.opened && this.qrCount >= MAX_QR) {
        log(`user ${this.userId}: QR not scanned in time`);
        this.stopped = true;
        wipe(this.userId);
        await this.state('error', { error: 'qr_expired' });
        return;
      }
      // 428 before the first QR is usually transient. Retry the Desktop profile a few times:
      // WhatsApp only sends full history to desktop clients, the Chrome profile gets ~15 messages per chat.
      if (!this.opened && this.qrCount === 0 && code === 428) {
        this.desktopTries = (this.desktopTries ?? 0) + 1;
        if (this.desktopTries >= 4) this.browserIdx++;
      }
      const delay = code === DisconnectReason.restartRequired ? 200 : Math.min(30000, 1000 * 2 ** this.retry++);
      log(`user ${this.userId}: connection closed (${code ?? 'unknown'}), reconnecting in ${delay}ms`);
      setTimeout(() => { if (!this.stopped) this.start().catch((e) => log('restart failed', e.message)); }, delay);
    }
  }

  // ---- names
  learnContact(c) {
    const name = c.name || c.notify || c.verifiedName;
    if (c.lid && c.phoneNumber) this.lidToPn.set(c.lid, jidNormalizedUser(c.phoneNumber));
    if (!name) return;
    for (const id of [c.id, c.lid, c.phoneNumber]) if (id) this.names.set(jidNormalizedUser(id), name);
  }

  learnChat(chat) {
    const id = chat.id && jidNormalizedUser(chat.id);
    const name = chat.name || chat.displayName;
    if (!id || !name) return;
    if (isJidGroup(id)) this.groups.set(id, name);
    else if (!this.names.has(id)) this.names.set(id, name);
  }

  canonical(jid, alt) {
    const id = jidNormalizedUser(jid);
    if (id.endsWith('@lid')) {
      const pn = (alt && jidNormalizedUser(alt)) || this.lidToPn.get(id);
      if (pn) {
        this.lidToPn.set(id, pn);
        return pn;
      }
    }
    return id;
  }

  nameFor(jid) {
    const id = jidNormalizedUser(jid);
    const named = this.names.get(id) || this.names.get(this.lidToPn.get(id) || '');
    if (named) return named;
    const [user, server] = id.split('@');
    return server === 's.whatsapp.net' ? `+${user}` : 'Unknown';
  }

  // ---- messages
  convert(msg) {
    const key = msg.key ?? {};
    const raw = key.remoteJid;
    if (!raw || !key.id || isJidStatusBroadcast(raw) || isJidBroadcast(raw) || isJidNewsletter(raw)) return null;
    const content = normalizeMessageContent(msg.message);
    if (!content) return null;
    const type = getContentType(content);
    if (!type) return null;

    const media = {
      imageMessage: '[photo]', videoMessage: '[video]', audioMessage: content.audioMessage?.ptt ? '[voice note]' : '[audio]',
      stickerMessage: '[sticker]', documentMessage: '[document]', contactMessage: '[contact]', contactsArrayMessage: '[contacts]',
      locationMessage: '[location]', liveLocationMessage: '[location]', ptvMessage: '[video note]',
    };
    let body = content.conversation || content.extendedTextMessage?.text
      || content.imageMessage?.caption || content.videoMessage?.caption || content.documentMessage?.caption || '';
    let kind = 'text';
    if (!body) {
      if (media[type]) { body = media[type]; kind = 'media'; }
      else if (type.startsWith('pollCreationMessage')) body = `[poll] ${content[type]?.name ?? ''}`.trim();
      else return null; // reactions, protocol messages, edits, receipts…
    }

    const group = isJidGroup(raw);
    const chat = group ? jidNormalizedUser(raw) : this.canonical(raw, key.remoteJidAlt);
    let sender = '';
    if (!key.fromMe) {
      if (group) {
        const participant = key.participantAlt || key.participant || '';
        if (msg.pushName && participant && !this.names.has(jidNormalizedUser(participant))) this.names.set(jidNormalizedUser(participant), msg.pushName);
        sender = participant ? this.nameFor(participant) : (msg.pushName || 'Unknown');
      } else {
        if (msg.pushName && !this.names.has(chat)) this.names.set(chat, msg.pushName);
        sender = this.nameFor(chat);
      }
    }
    let attachment = null;
    if (['imageMessage', 'videoMessage', 'audioMessage', 'stickerMessage', 'documentMessage', 'ptvMessage'].includes(type)) {
      const c = content[type] ?? {};
      attachment = { mime: String(c.mimetype || 'application/octet-stream').split(';')[0].trim(), name: c.fileName || null, size: toNumber(c.fileLength) || 0 };
    }
    const ts = toNumber(msg.messageTimestamp);
    return { chat, group, media: attachment, message: { external_id: key.id, from_me: !!key.fromMe, sender, body, kind, ts } };
  }

  enqueue(msgs, delay) {
    let n = 0;
    const live = delay < 1000;
    for (const m of msgs) {
      const c = this.convert(m);
      if (!c) continue;
      if (!this.queue.has(c.chat)) this.queue.set(c.chat, { group: c.group, messages: [] });
      this.queue.get(c.chat).messages.push(c.message);
      if (c.media) this.queueMedia(m, c, live);
      this.queueAvatar(c.chat);
      n++;
    }
    if (n) this.schedule(delay);
    return n;
  }

  // ---- media: background downloads, live messages first
  queueMedia(msg, c, live) {
    if (!SYNC_MEDIA || (c.media.size && c.media.size > MEDIA_MAX_BYTES)) return;
    const job = { msg, chat: c.chat, id: c.message.external_id, ts: c.message.ts, ...c.media };
    if (live) this.mediaQueue.unshift(job);
    else this.mediaQueue.push(job);
    this.runMedia();
  }

  runMedia() {
    while (this.mediaBusy < MEDIA_WORKERS && this.mediaQueue.length && !this.stopped) {
      const job = this.mediaQueue.shift();
      this.mediaBusy++;
      this.downloadMedia(job)
        .catch((e) => log(`user ${this.userId}: media skipped (${e.message})`))
        .finally(() => { this.mediaBusy--; this.runMedia(); });
    }
  }

  async downloadMedia(job) {
    const month = new Date((job.ts || Date.now() / 1000) * 1000).toISOString().slice(0, 7);
    const ext = EXT[job.mime] || (job.name && path.extname(job.name).slice(1).toLowerCase().replace(/[^a-z0-9]/g, '').slice(0, 5)) || 'bin';
    const rel = `media/${this.userId}/${month}/${hash(`${this.userId}|${job.chat}|${job.id}`)}.${ext}`;
    const abs = path.join(ROOT, 'storage', rel);
    let size = job.size;
    if (!fs.existsSync(abs)) {
      // reuploadRequest asks the phone to re-upload media WhatsApp's servers no longer keep.
      const buffer = await downloadMediaMessage(job.msg, 'buffer', {}, { logger, reuploadRequest: this.sock.updateMediaMessage });
      if (buffer.length > MEDIA_MAX_BYTES) return;
      fs.mkdirSync(path.dirname(abs), { recursive: true });
      fs.writeFileSync(abs, buffer);
      size = buffer.length;
    }
    // The message may still be waiting in the import queue: retry briefly.
    for (let attempt = 0; attempt < 6; attempt++) {
      try {
        await api('media', { user_id: this.userId, chat: job.chat, message: job.id, file: rel, mime: job.mime, size, name: job.name });
        return;
      } catch (e) {
        if (!String(e.message).includes('404')) throw e;
        await pause(3000 + attempt * 2000);
      }
    }
  }

  // ---- profile pictures
  avatarCacheFile() { return path.join(authDir(this.userId), 'avatars.json'); }
  loadAvatarCache() {
    try { return JSON.parse(fs.readFileSync(this.avatarCacheFile(), 'utf8')); } catch { return {}; }
  }
  saveAvatarCache() {
    try { fs.writeFileSync(this.avatarCacheFile(), JSON.stringify(this.avatarCache)); } catch { /* best effort */ }
  }

  queueAvatar(jid) {
    const seen = this.avatarCache[jid];
    if (seen && Date.now() - seen.at < AVATAR_REFRESH_MS && seen.done) return;
    this.avatarQueue.add(jid);
    if (!this.avatarRunning && this.opened) this.runAvatars();
  }

  async runAvatars() {
    this.avatarRunning = true;
    // Give the first message import a head start so conversations exist.
    await pause(5000);
    while (this.avatarQueue.size && !this.stopped) {
      const jid = this.avatarQueue.values().next().value;
      this.avatarQueue.delete(jid);
      try {
        await this.fetchAvatar(jid);
      } catch (e) {
        logger.debug({ e, jid }, 'avatar failed');
      }
      await pause(700); // be gentle with WhatsApp
    }
    this.avatarRunning = false;
    this.saveAvatarCache();
  }

  async fetchAvatar(jid) {
    let url;
    try {
      url = await this.sock.profilePictureUrl(jid, 'image');
    } catch {
      url = undefined; // no photo, or hidden by their privacy settings
    }
    if (!url) {
      this.avatarCache[jid] = { at: Date.now(), done: true, file: null };
      return;
    }
    const res = await fetch(url);
    if (!res.ok) throw new Error(`avatar HTTP ${res.status}`);
    const buffer = Buffer.from(await res.arrayBuffer());
    const rel = `avatars/${this.userId}/${hash(`${this.userId}|${jid}|${buffer.length}|${crypto.createHash('md5').update(buffer).digest('hex')}`)}.jpg`;
    const abs = path.join(ROOT, 'storage', rel);
    fs.mkdirSync(path.dirname(abs), { recursive: true });
    fs.writeFileSync(abs, buffer);
    try {
      await api('avatar', { user_id: this.userId, chat: jid, file: rel });
      this.avatarCache[jid] = { at: Date.now(), done: true, file: rel };
    } catch (e) {
      fs.rmSync(abs, { force: true });
      // Conversation not imported yet: try again on the next pass.
      this.avatarCache[jid] = { at: 0, done: false };
      if (String(e.message).includes('404')) setTimeout(() => this.queueAvatar(jid), 15000);
    }
  }

  onHistory({ chats = [], contacts = [], messages = [], lidPnMappings = [], progress }) {
    for (const m of lidPnMappings) if (m?.lid && m?.pn) this.lidToPn.set(jidNormalizedUser(m.lid), jidNormalizedUser(m.pn));
    contacts.forEach((c) => this.learnContact(c));
    chats.forEach((c) => this.learnChat(c));
    const n = this.enqueue(messages, 4000); // wait a little so contact names arrive first
    if (n) log(`user ${this.userId}: history chunk, ${n} messages${progress != null ? ` (${progress}%)` : ''}`);
    if (progress != null) this.state('connected', { progress });
  }

  onUpsert({ messages, type }) {
    const n = this.enqueue(messages, type === 'notify' ? 700 : 3000);
    if (n && type === 'notify') log(`user ${this.userId}: ${n} new message(s)`);
  }

  schedule(delay) {
    const at = Date.now() + delay;
    if (this.timer && this.flushAt <= at) return;
    clearTimeout(this.timer);
    this.flushAt = at;
    this.timer = setTimeout(() => { this.timer = null; this.flush(); }, delay);
  }

  async flush() {
    if (!this.queue.size) return;
    const pending = this.queue;
    this.queue = new Map();
    let batch = [];
    let size = 0;
    const send = async () => {
      if (!batch.length) return;
      const chats = batch;
      batch = [];
      size = 0;
      try {
        const r = await api('messages', { user_id: this.userId, chats });
        this.imported += r.messages ?? 0;
        if (r.messages) log(`user ${this.userId}: imported ${r.messages} message(s), ${r.conversations ?? 0} new conversation(s)`);
      } catch (e) {
        log('import failed, will retry', e.message);
        for (const c of chats) {
          const q = this.queue.get(c.external_id) ?? { group: c.is_group, messages: [] };
          q.messages.push(...c.messages);
          this.queue.set(c.external_id, q);
        }
        this.schedule(5000);
      }
    };
    for (const [jid, q] of pending) {
      // Titles are resolved at send time, when the most contact names are known.
      const title = q.group ? (this.groups.get(jid) || this.names.get(jid) || 'Group') : this.nameFor(jid);
      for (let i = 0; i < q.messages.length; i += BATCH) {
        const part = q.messages.slice(i, i + BATCH);
        batch.push({ external_id: jid, title, is_group: q.group, messages: part });
        size += part.length;
        if (size >= BATCH) await send();
      }
    }
    await send();
  }

  async stop(logout) {
    this.stopped = true;
    clearTimeout(this.timer);
    await this.flush().catch(() => {});
    try {
      if (logout) await this.sock?.logout();
      else this.sock?.end(undefined);
    } catch { /* already closed */ }
    if (logout) {
      wipe(this.userId);
      await this.state('disconnected');
      log(`user ${this.userId}: disconnected and session removed`);
    }
  }
}

// ---------------------------------------------------------------- Main loop
const sessions = new Map();
let warned = false;

async function tick() {
  if (!loadKey()) {
    if (!warned) log('waiting for storage/bridge.key. Start ChatMind first (php bin/chatmind serve)');
    warned = true;
    return;
  }
  let res;
  try {
    res = await api('poll');
  } catch (e) {
    if (!warned) log(`ChatMind not reachable at ${BASE} (${e.message}), retrying…`);
    warned = true;
    return;
  }
  warned = false;
  // Messages the user confirmed in ChatMind. Each is tried once and always reported back.
  for (const o of res.outbox ?? []) {
    const session = sessions.get(o.user_id);
    let ok = false;
    let error = null;
    try {
      if (!session?.sock || !session.opened || session.stopped) throw new Error('WhatsApp is not connected');
      await session.sock.sendMessage(o.chat, { text: o.body });
      ok = true;
      log(`user ${o.user_id}: sent outbox #${o.id}`);
    } catch (e) {
      error = e.message;
      log(`user ${o.user_id}: outbox #${o.id} failed`, e.message);
    }
    await api('sent', { id: o.id, ok, error }).catch((e) => log('sent report failed', e.message));
  }
  const wanted = new Map((res.sessions ?? []).map((s) => [s.user_id, s]));
  for (const s of wanted.values()) {
    const existing = sessions.get(s.user_id);
    if (s.action === 'run' && (!existing || existing.stopped)) {
      const session = new Session(s.user_id);
      sessions.set(s.user_id, session);
      log(`user ${s.user_id}: starting`);
      session.start().catch((e) => log(`user ${s.user_id}: failed to start`, e.message));
    } else if (s.action === 'logout') {
      sessions.delete(s.user_id);
      if (existing) await existing.stop(true);
      else { wipe(s.user_id); await api('state', { user_id: s.user_id, status: 'disconnected' }).catch(() => {}); }
    }
  }
  for (const [userId, session] of sessions) {
    if (!wanted.has(userId)) {
      sessions.delete(userId);
      await session.stop(false);
    }
  }
}

// One bridge per install. Two bridges run two sessions per user, and the one stuck on a
// QR code wipes the session files the connected one is using. A bridge left running by a
// hard-killed server (Windows does not stop child processes) is replaced by the new one.
const PID_FILE = path.join(ROOT, 'storage', 'whatsapp', '.bridge.pid');
fs.mkdirSync(path.dirname(PID_FILE), { recursive: true });
try {
  const old = Number(fs.readFileSync(PID_FILE, 'utf8'));
  // Only a file touched in the last 15s belongs to a live bridge (it heartbeats every 5s),
  // so a stale pid that Windows reused for another program is never killed.
  const fresh = Date.now() - fs.statSync(PID_FILE).mtimeMs < 15000;
  if (old && old !== process.pid && fresh) {
    process.kill(old, 0); // throws if it is not running
    log(`replacing the bridge already running (pid ${old})`);
    process.kill(old);
    for (let i = 0; i < 50; i++) {
      try { process.kill(old, 0); } catch { break; }
      await new Promise((r) => setTimeout(r, 100));
    }
  }
} catch { /* no previous bridge */ }
fs.writeFileSync(PID_FILE, String(process.pid));
const releasePid = () => { try { if (fs.readFileSync(PID_FILE, 'utf8') === String(process.pid)) fs.unlinkSync(PID_FILE); } catch {} };
process.on('exit', releasePid);
// A newer bridge took over: stop polling so two never run at once.
setInterval(() => {
  try {
    if (fs.readFileSync(PID_FILE, 'utf8') !== String(process.pid)) { log('another bridge took over, exiting'); process.exit(0); }
    const now = new Date();
    fs.utimesSync(PID_FILE, now, now); // heartbeat
  } catch {}
}, 5000).unref();
log(`bridge started, ChatMind at ${BASE}`);
tick();
setInterval(tick, POLL_MS);

const shutdown = async () => {
  await Promise.all([...sessions.values()].map((s) => s.stop(false)));
  process.exit(0);
};
process.on('SIGINT', shutdown);
process.on('SIGTERM', shutdown);
