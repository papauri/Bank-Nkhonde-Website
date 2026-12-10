// Small browser harness for tests/browser/quick_pass.mjs (helpers copied from full_pass.mjs / mobile_pass.mjs, which are
// left untouched). Dependency-free: headless Chrome over the DevTools protocol, php -S with the mail sink prepended
// (so no mail can ever leave: the run aborts unless the sink header answers), killAll on exit.
import { spawn, spawnSync } from 'node:child_process';
import http from 'node:http';
import { writeFileSync, mkdtempSync, rmSync, mkdirSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';

export const PROJECT = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const PROJECT_ABS = PROJECT.replace(/\\/g, '/');
const SINK = `${PROJECT_ABS}/tests/browser/mail_sink.php`;
export const SHOTS = join(tmpdir(), 'bn-quick-pass');
mkdirSync(SHOTS, { recursive: true });
export const PORT = 8041;
export const BASE = `http://127.0.0.1:${PORT}`;
const cdp = 9660 + (process.pid % 100);
export const sleep = (ms) => new Promise(r => setTimeout(r, ms));

export const hreq = (u) => new Promise((res, rej) => {
  http.get(u, { agent: false }, r => { let b = ''; r.on('data', d => b += d); r.on('end', () => res({ status: r.statusCode, headers: r.headers, body: b })); }).on('error', rej);
});

let php, chrome, profile, browserWs;
export function killAll() {
  try { if (chrome) spawnSync('taskkill', ['/PID', String(chrome.pid), '/T', '/F'], { stdio: 'ignore' }); } catch {}
  try { if (php) spawnSync('taskkill', ['/PID', String(php.pid), '/T', '/F'], { stdio: 'ignore' }); } catch {}
  try { if (profile) rmSync(profile, { recursive: true, force: true }); } catch {}
  chrome = php = profile = undefined;
}
process.on('exit', killAll);

/** Runs in the page: what sticks out or is cut off (same probe as tests/browser/mobile_pass.mjs). */
export const PROBE = `(() => {
  const vw = innerWidth, out = { sw: document.documentElement.scrollWidth, vw, sticking: [], clipped: [] };
  const name = (e) => e.tagName.toLowerCase() + (e.id ? '#' + e.id : '') + (e.classList.length ? '.' + [...e.classList].slice(0, 2).join('.') : '');
  const inScroller = (e) => { for (let p = e.parentElement; p && p !== document.body; p = p.parentElement) { const o = getComputedStyle(p).overflowX; if (o === 'auto' || o === 'scroll' || o === 'hidden') return true; } return false; };
  const inFixed = (e) => { for (let p = e.parentElement; p && p !== document.body; p = p.parentElement) { if (getComputedStyle(p).position === 'fixed') return true; } return false; };
  const matters = (e) => /^(a|button|input|select|textarea|img|label)$/i.test(e.tagName) || [...e.childNodes].some(n => n.nodeType === 3 && n.textContent.trim());
  const shown = (e) => { const r = e.getBoundingClientRect(); const cs = getComputedStyle(e); return r.width > 0 && r.height > 0 && cs.visibility !== 'hidden' && cs.display !== 'none' && +cs.opacity !== 0; };
  for (const e of document.body.querySelectorAll('*')) {
    if (!shown(e) || ['svg','path','g','rect','line','text','circle','option','br'].includes(e.tagName.toLowerCase())) continue;
    if (e.closest('[hidden],.hidden,dialog:not([open])')) continue;
    const pos = getComputedStyle(e).position;
    const r = e.getBoundingClientRect();
    const partly = r.right > 0 && r.left < vw;
    if ((r.right > vw + 1 || r.left < -1) && partly && pos !== 'fixed' && !inFixed(e) && !inScroller(e) && matters(e)) out.sticking.push(name(e) + ' [' + Math.round(r.left) + '..' + Math.round(r.right) + ']');
    const tag = e.tagName.toLowerCase();
    if (tag === 'select' || tag === 'input' || tag === 'button' || tag === 'a' && e.classList.contains('btn')) {
      const cs = getComputedStyle(e);
      const inner = e.clientHeight - parseFloat(cs.paddingTop) - parseFloat(cs.paddingBottom);
      const fs = parseFloat(cs.fontSize);
      if (tag !== 'input' || !['checkbox','radio','range','file','hidden','color'].includes(e.type)) {
        if (inner + 1 < fs) out.clipped.push(name(e) + ' height ' + Math.round(inner) + '<font ' + fs);
        if ((tag === 'button' || tag === 'a') && e.scrollWidth > e.clientWidth + 2 && cs.overflow !== 'visible' && cs.textOverflow !== 'ellipsis') out.clipped.push(name(e) + ' text wider than button');
      }
    }
  }
  out.sticking = [...new Set(out.sticking)].slice(0, 8); out.clipped = [...new Set(out.clipped)].slice(0, 8);
  return out;
})()`;

/** Runs in the page: true while a loader / "Loading ..." placeholder is on screen. */
export const LOADING = `(() => {
  const vis = (e) => { const r = e.getBoundingClientRect(); const cs = getComputedStyle(e); return r.width > 0 && r.height > 0 && cs.display !== 'none' && cs.visibility !== 'hidden' && +cs.opacity !== 0; };
  if ([...document.querySelectorAll('.spinner-overlay, .spinner')].some(vis)) return true;
  return [...document.querySelectorAll('body *')].some(e => e.children.length === 0 && /^Loading\\b/.test(e.textContent.trim()) && vis(e));
})()`;

// ---- a tab = one CDP page connection -----------------------------------------------------------------------------
export class Tab {
  constructor(label, wsUrl) {
    this.label = label; this.wsUrl = wsUrl; this.id = 0; this.pending = new Map(); this.loaded = false;
    this.reqUrl = new Map(); this.inflight = new Set();
    this.errors = []; this.bad = []; this.failed = []; // reset by quick_pass before each page
  }
  async open() {
    this.ws = new WebSocket(this.wsUrl);
    await new Promise(r => this.ws.addEventListener('open', r));
    this.ws.addEventListener('message', (ev) => this.onMsg(JSON.parse(ev.data)));
    await this.send('Runtime.enable'); await this.send('Page.enable'); await this.send('Network.enable'); await this.send('Log.enable');
    return this;
  }
  onMsg(m) {
    if (m.id && this.pending.has(m.id)) { this.pending.get(m.id)(m); this.pending.delete(m.id); return; }
    const p = m.params || {};
    if (m.method === 'Page.loadEventFired') this.loaded = true;
    if (m.method === 'Runtime.exceptionThrown') this.errors.push('exception: ' + (p.exceptionDetails.exception?.description || p.exceptionDetails.text).split('\n')[0]);
    if (m.method === 'Runtime.consoleAPICalled' && p.type === 'error') this.errors.push('console.error: ' + (p.args || []).map(a => a.value ?? a.description ?? '').join(' ').slice(0, 300));
    // A 4xx is shown by Chrome as a "Failed to load resource" log line; only a 5xx counts as a failure here (tracked below).
    if (m.method === 'Log.entryAdded' && p.entry.level === 'error' && !/status of 4\d\d/.test(p.entry.text)) this.errors.push(`log: ${p.entry.text} ${p.entry.url || ''}`.slice(0, 300));
    if (m.method === 'Network.requestWillBeSent') { this.reqUrl.set(p.requestId, p.request.url); this.inflight.add(p.requestId); }
    if (m.method === 'Network.responseReceived' && p.response.status >= 500) this.bad.push(`${p.response.status} ${p.response.url.replace(BASE, '')}`);
    if (m.method === 'Network.loadingFinished') this.inflight.delete(p.requestId);
    if (m.method === 'Network.loadingFailed') {
      this.inflight.delete(p.requestId);
      if (!p.canceled && p.errorText !== 'net::ERR_ABORTED') this.failed.push(`${p.errorText} ${(this.reqUrl.get(p.requestId) || '').replace(BASE, '')}`);
    }
    if (m.method === 'Page.javascriptDialogOpening') this.send('Page.handleJavaScriptDialog', { accept: true });
  }
  send(method, params = {}) { const i = ++this.id; this.ws.send(JSON.stringify({ id: i, method, params })); return new Promise(r => this.pending.set(i, r)); }
  async js(expression) {
    const r = await this.send('Runtime.evaluate', { expression, awaitPromise: true, returnByValue: true });
    if (r.result?.exceptionDetails) throw new Error(r.result.exceptionDetails.exception?.description || r.result.exceptionDetails.text);
    return r.result?.result?.value;
  }
  async shot(name) {
    const r = await this.send('Page.captureScreenshot', { format: 'jpeg', quality: 50 });
    const p = join(SHOTS, `${name}.jpg`);
    writeFileSync(p, Buffer.from(r.result.data, 'base64'));
    return p;
  }
  async waitFor(expr, ms = 20000, label = expr) {
    const t = Date.now(); let last;
    while (Date.now() - t < ms) { try { if (await this.js(expr)) return true; } catch (e) { last = e; } await sleep(120); }
    throw new Error(`[${this.label}] timeout waiting for ${label}${last ? ' (' + String(last.message).slice(0, 80) + ')' : ''}`);
  }
  /** Navigate and wait for the load event only (no fixed sleep). */
  async nav(path) {
    this.loaded = false;
    await this.send('Page.navigate', { url: path.startsWith('http') ? path : BASE + path });
    const t = Date.now();
    while (!this.loaded && Date.now() - t < 30000) await sleep(50);
  }
  /**
   * Wait until the page has settled: no loader / "Loading" text, and no request in flight for ~300 ms.
   * Returns true when settled, false when the loader was still showing at the timeout.
   */
  async settle(ms = 15000) {
    const t = Date.now(); let quietSince = 0;
    while (Date.now() - t < ms) {
      let loading = true;
      try { loading = await this.js(LOADING); } catch {}
      if (!loading && this.inflight.size === 0) { quietSince ||= Date.now(); if (Date.now() - quietSince >= 300) return true; }
      else quietSince = 0;
      await sleep(100);
    }
    try { return !(await this.js(LOADING)); } catch { return false; }
  }
  setVal(id, v) {
    return this.js(`(()=>{const e=document.getElementById(${JSON.stringify(id)});if(!e)return 'MISSING';
      const proto=e.tagName==='SELECT'?HTMLSelectElement.prototype:e.tagName==='TEXTAREA'?HTMLTextAreaElement.prototype:HTMLInputElement.prototype;
      Object.getOwnPropertyDescriptor(proto,'value').set.call(e,${JSON.stringify(v)});
      e.dispatchEvent(new Event('input',{bubbles:true}));e.dispatchEvent(new Event('change',{bubbles:true}));return 'ok';})()`);
  }
  click(sel) { return this.js(`(()=>{const e=document.querySelector(${JSON.stringify(sel)});if(!e)return 'MISSING';e.click();return 'ok';})()`); }
  async emulate(width, height, mobile) { await this.send('Emulation.setDeviceMetricsOverride', { width, height, deviceScaleFactor: 1, mobile }); }
  clearEvents() { this.errors = []; this.bad = []; this.failed = []; }
  async close() { try { this.ws.close(); } catch {} }
}

// ---- browser-level connection: new tabs and isolated contexts ----------------------------------------------------
let bid = 0; const bpend = new Map();
const bsend = (method, params = {}) => { const i = ++bid; browserWs.send(JSON.stringify({ id: i, method, params })); return new Promise(r => bpend.set(i, r)); };
export async function newTab(label, ctxId, width = 1280, height = 900, mobile = false) {
  const t = await bsend('Target.createTarget', { url: 'about:blank', ...(ctxId ? { browserContextId: ctxId } : {}) });
  const targetId = t.result.targetId;
  let wsUrl;
  for (let i = 0; i < 40 && !wsUrl; i++) { const list = JSON.parse((await hreq(`http://127.0.0.1:${cdp}/json`)).body); wsUrl = list.find(x => x.id === targetId)?.webSocketDebuggerUrl; if (!wsUrl) await sleep(100); }
  const tab = await new Tab(label, wsUrl).open();
  await tab.emulate(width, height, mobile);
  return tab;
}
export async function newContext() { const r = await bsend('Target.createBrowserContext', { disposeOnDetach: false }); return r.result.browserContextId; }

/** Starts php -S with the mail sink and Chrome. Throws (after killing what started) if the sink header is missing. */
export async function start() {
  php = spawn('php', ['-d', `auto_prepend_file=${SINK}`, '-S', `127.0.0.1:${PORT}`], { cwd: PROJECT, stdio: 'ignore' });
  let sinkOk = false, info = 'no answer';
  for (let i = 0; i < 60; i++) {
    try { const r = await hreq(`${BASE}/api/index.php?action=session`); info = `HTTP ${r.status}, X-BN-Mail-Sink=${r.headers['x-bn-mail-sink']}`; sinkOk = r.headers['x-bn-mail-sink'] === '1'; break; } catch {} await sleep(150);
  }
  if (!sinkOk) throw new Error('ABORT: mail sink header missing (' + info + '); nothing sent.');
  profile = mkdtempSync(join(tmpdir(), 'bn-cdp-'));
  chrome = spawn('C:/Program Files/Google/Chrome/Application/chrome.exe', [
    '--headless=new', `--remote-debugging-port=${cdp}`, `--user-data-dir=${profile}`, '--no-first-run',
    '--hide-scrollbars', '--window-size=1280,900', 'about:blank'], { stdio: 'ignore' });
  let ver;
  for (let i = 0; i < 100; i++) { try { ver = JSON.parse((await hreq(`http://127.0.0.1:${cdp}/json/version`)).body); if (ver.webSocketDebuggerUrl) break; } catch {} await sleep(150); }
  if (!ver?.webSocketDebuggerUrl) throw new Error('ABORT: Chrome did not start');
  browserWs = new WebSocket(ver.webSocketDebuggerUrl);
  await new Promise(r => browserWs.addEventListener('open', r));
  browserWs.addEventListener('message', (ev) => { const m = JSON.parse(ev.data); if (m.id && bpend.has(m.id)) { bpend.get(m.id)(m); bpend.delete(m.id); } });
  return info;
}
