/*
 * Encrypted WhatsApp session storage.
 *
 * A linked-device session is as good as the phone itself, so the files Baileys
 * keeps are sealed with AES-256-GCM. The key comes from CHATMIND_SESSION_KEY
 * (base64, 32 bytes) or from storage/whatsapp/.key. On Windows that file is
 * wrapped with DPAPI, so a copied storage folder (backup, cloud sync) cannot be
 * opened by another account or machine. Elsewhere it is a 0600 file: point
 * CHATMIND_SESSION_KEY at a secret store for real protection.
 *
 * Plaintext sessions from older versions are encrypted on first read.
 */
import { BufferJSON, initAuthCreds, proto } from 'baileys';
import { execFileSync } from 'node:child_process';
import crypto from 'node:crypto';
import fs from 'node:fs';
import fsp from 'node:fs/promises';
import path from 'node:path';

const DPAPI = (verb, b64) => execFileSync('powershell.exe', [
  '-NoProfile', '-NonInteractive', '-Command',
  'Add-Type -AssemblyName System.Security; [Convert]::ToBase64String([Security.Cryptography.ProtectedData]::'
    + verb + '([Convert]::FromBase64String($env:CM_DPAPI_IN), $null, "CurrentUser"))',
], { env: { ...process.env, CM_DPAPI_IN: b64 }, encoding: 'utf8', windowsHide: true }).trim();

let cached = null;

/** The 32-byte session key, created on first use. */
export function sessionKey(root) {
  if (cached) return cached;
  const env = process.env.CHATMIND_SESSION_KEY;
  if (env) {
    const k = Buffer.from(env, 'base64');
    if (k.length !== 32) throw new Error('CHATMIND_SESSION_KEY must be 32 bytes, base64');
    return (cached = k);
  }
  const file = path.join(root, 'storage', 'whatsapp', '.key');
  const win = process.platform === 'win32';
  if (fs.existsSync(file)) {
    const raw = fs.readFileSync(file, 'utf8').trim();
    cached = Buffer.from(raw.startsWith('dpapi:') ? DPAPI('Unprotect', raw.slice(6)) : raw, 'base64');
    return cached;
  }
  const k = crypto.randomBytes(32);
  let stored = k.toString('base64');
  if (win) {
    try { stored = 'dpapi:' + DPAPI('Protect', stored); } catch { /* no PowerShell: keep the 0600 file */ }
  }
  fs.mkdirSync(path.dirname(file), { recursive: true });
  fs.writeFileSync(file, stored, { mode: 0o600 });
  return (cached = k);
}

export function seal(key, text) {
  const iv = crypto.randomBytes(12);
  const c = crypto.createCipheriv('aes-256-gcm', key, iv);
  const body = Buffer.concat([c.update(text, 'utf8'), c.final()]);
  return Buffer.concat([iv, c.getAuthTag(), body]);
}

export function open(key, buf) {
  const d = crypto.createDecipheriv('aes-256-gcm', key, buf.subarray(0, 12));
  d.setAuthTag(buf.subarray(12, 28));
  return Buffer.concat([d.update(buf.subarray(28)), d.final()]).toString('utf8');
}

/** Drop-in replacement for Baileys' useMultiFileAuthState, with every file encrypted. */
export async function useEncryptedAuthState(folder, key) {
  await fsp.mkdir(folder, { recursive: true });
  const locks = new Map();
  const locked = (file, fn) => {
    const prev = locks.get(file) || Promise.resolve();
    const next = prev.then(fn, fn);
    locks.set(file, next.catch(() => {}));
    return next;
  };
  const name = (file) => file.split('/').join('__').split(':').join('-');
  const enc = (file) => path.join(folder, name(file) + '.enc');
  const plain = (file) => path.join(folder, name(file) + '.json');

  const write = (data, file) => locked(file, async () => {
    const tmp = enc(file) + '.tmp';
    await fsp.writeFile(tmp, seal(key, JSON.stringify(data, BufferJSON.replacer)), { mode: 0o600 });
    await fsp.rename(tmp, enc(file));
  });
  const read = (file) => locked(file, async () => {
    try {
      return JSON.parse(open(key, await fsp.readFile(enc(file))), BufferJSON.reviver);
    } catch (e) {
      if (e.code !== 'ENOENT') throw e; // a wrong key must fail loudly, not start a new session
    }
    let text;
    try {
      text = await fsp.readFile(plain(file), 'utf8');
    } catch (e) {
      if (e.code === 'ENOENT') return null;
      throw e;
    }
    const data = JSON.parse(text, BufferJSON.reviver);
    await fsp.writeFile(enc(file), seal(key, text), { mode: 0o600 });
    await fsp.unlink(plain(file));
    return data;
  });
  const remove = (file) => locked(file, async () => {
    await fsp.unlink(enc(file)).catch(() => {});
    await fsp.unlink(plain(file)).catch(() => {});
  });

  // Encrypt every plaintext session file left by older versions now, not lazily.
  for (const f of await fsp.readdir(folder)) {
    if (f.endsWith('.json') && f !== 'avatars.json') await read(f.slice(0, -5));
  }

  const creds = (await read('creds')) || initAuthCreds();
  return {
    state: {
      creds,
      keys: {
        get: async (type, ids) => {
          const out = {};
          await Promise.all(ids.map(async (id) => {
            let v = await read(`${type}-${id}`);
            if (type === 'app-state-sync-key' && v) v = proto.Message.AppStateSyncKeyData.fromObject(v);
            out[id] = v;
          }));
          return out;
        },
        set: async (data) => {
          const tasks = [];
          for (const category in data) {
            for (const id in data[category]) {
              const v = data[category][id];
              tasks.push(v ? write(v, `${category}-${id}`) : remove(`${category}-${id}`));
            }
          }
          await Promise.all(tasks);
        },
      },
    },
    saveCreds: () => write(creds, 'creds'),
  };
}
