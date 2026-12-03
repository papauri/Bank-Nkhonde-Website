// Bank Nkhonde email screenshots (EMAIL_PLAN T16): node tests/browser/email_shots.mjs
// Run `php tests/render_emails.php` first. Dependency-free (Chrome over the DevTools protocol).
// Serves the PROJECT ROOT with `php -S 127.0.0.1:8039` (so the group logo <img> resolves), opens each
// tests/out/emails/<type>.html at 600px and 375px width and saves a full-page PNG to tests/out/emails/shots/.
// Makes no database connection and sends nothing. Both servers are killed at the end.
import { spawn, spawnSync } from 'node:child_process';
import http from 'node:http';
import { mkdtempSync, mkdirSync, readdirSync, writeFileSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';

const hget = (u) => new Promise((res, rej) => { http.get(u, { agent: false }, r => { let b = ''; r.on('data', d => b += d); r.on('end', () => res({ ok: r.statusCode < 400, status: r.statusCode, json: () => JSON.parse(b) })); }).on('error', rej); });

const PROJECT = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const MAIL_DIR = join(PROJECT, 'tests', 'out', 'emails');
const SHOT_DIR = join(MAIL_DIR, 'shots');
const PORT = 8039, BASE = `http://127.0.0.1:${PORT}`;
const cdp = 9560 + (process.pid % 100);
const WIDTHS = [600, 375];
const sleep = (ms) => new Promise(r => setTimeout(r, ms));

let php, chrome, profile, ws;
function killAll() {
  try { if (chrome) spawnSync('taskkill', ['/PID', String(chrome.pid), '/T', '/F'], { stdio: 'ignore' }); } catch {}
  try { if (php) spawnSync('taskkill', ['/PID', String(php.pid), '/T', '/F'], { stdio: 'ignore' }); } catch {}
  try { if (profile) rmSync(profile, { recursive: true, force: true }); } catch {}
}
process.on('exit', killAll);

let id = 0; const pending = new Map();
function send(method, params = {}) { const i = ++id; ws.send(JSON.stringify({ id: i, method, params })); return new Promise(r => pending.set(i, r)); }
async function js(expression) {
  const r = await send('Runtime.evaluate', { expression, awaitPromise: true, returnByValue: true });
  if (r.result?.exceptionDetails) throw new Error(r.result.exceptionDetails.exception?.description || r.result.exceptionDetails.text);
  return r.result?.result?.value;
}
let loaded = false;
async function nav(url) {
  loaded = false;
  await send('Page.navigate', { url });
  const t = Date.now();
  while (!loaded && Date.now() - t < 30000) await sleep(100);
  // let every <img> finish (or fail) before the shot
  await js(`Promise.all(Array.from(document.images).map(i=>i.complete?1:new Promise(r=>{i.onload=i.onerror=r;})))`);
  await sleep(300);
}

let failed = false;
try {
  const types = readdirSync(MAIL_DIR).filter(f => f.endsWith('.html')).map(f => f.slice(0, -5)).sort();
  if (!types.length) throw new Error('no .html in tests/out/emails: run php tests/render_emails.php first');
  mkdirSync(SHOT_DIR, { recursive: true });

  php = spawn('php', ['-S', `127.0.0.1:${PORT}`], { cwd: PROJECT, stdio: 'ignore' });
  let up = false;
  for (let i = 0; i < 40 && !up; i++) { try { up = (await hget(BASE + '/tests/out/emails/' + types[0] + '.html')).ok; } catch {} if (!up) await sleep(250); }
  if (!up) throw new Error('php -S did not serve tests/out/emails on ' + BASE);

  profile = mkdtempSync(join(tmpdir(), 'bn-cdp-'));
  chrome = spawn('C:/Program Files/Google/Chrome/Application/chrome.exe', [
    '--headless=new', `--remote-debugging-port=${cdp}`, `--user-data-dir=${profile}`, '--no-first-run',
    '--hide-scrollbars', '--window-size=1280,900', 'about:blank'], { stdio: 'ignore' });
  let targets;
  for (let i = 0; i < 80; i++) { try { targets = await (await hget(`http://127.0.0.1:${cdp}/json`)).json(); if (targets.length) break; } catch {} await sleep(200); }
  ws = new WebSocket(targets.find(t => t.type === 'page').webSocketDebuggerUrl);
  await new Promise(r => ws.addEventListener('open', r));
  ws.addEventListener('message', (ev) => {
    const m = JSON.parse(ev.data);
    if (m.id && pending.has(m.id)) { pending.get(m.id)(m); pending.delete(m.id); return; }
    if (m.method === 'Page.loadEventFired') loaded = true;
  });
  await send('Runtime.enable'); await send('Page.enable');

  let count = 0;
  for (const type of types) {
    for (const w of WIDTHS) {
      await send('Emulation.setDeviceMetricsOverride', { width: w, height: 900, deviceScaleFactor: 1, mobile: w < 500 });
      await nav(`${BASE}/tests/out/emails/${type}.html`);
      const m = await js(`({h: Math.ceil(document.documentElement.scrollHeight), sw: document.documentElement.scrollWidth,
        imgs: document.images.length, imgOk: Array.from(document.images).every(i=>i.naturalWidth>0)})`);
      const r = await send('Page.captureScreenshot', { format: 'png', captureBeyondViewport: true,
        clip: { x: 0, y: 0, width: w, height: m.h, scale: 1 } });
      const file = join(SHOT_DIR, `${type}_${w}.png`);
      writeFileSync(file, Buffer.from(r.result.data, 'base64'));
      count++;
      const overflow = m.sw > w ? '  HORIZONTAL OVERFLOW (scrollWidth ' + m.sw + ')' : '';
      const img = m.imgs ? `  img=${m.imgOk ? 'loaded' : 'BROKEN'}` : '';
      console.log(`${type}_${w}.png  ${w}x${m.h}${img}${overflow}`);
    }
  }
  console.log(`${count} PNGs in tests/out/emails/shots`);
} catch (e) {
  console.error('SHOTS FAILED: ' + (e && e.message || e));
  failed = true;
}
killAll();
process.exit(failed ? 1 : 0);
