// Screenshot every page as anon / chair / member at 1280 and 375 px (UI refresh before/after proof).
//   node tests/browser/ui_shots.mjs <label> [pageFilter...]  -> tests/out/ui_refresh/<label>/<role>_<page>_<w>.jpg + report.json
// Logins come from the environment, never from a file: BN_SHOT_CHAIR_EMAIL, BN_SHOT_CHAIR_PW, BN_SHOT_MEMBER_EMAIL,
// BN_SHOT_MEMBER_PW (the demo group's admin and a demo member). ROLES=anon,chair limits the roles. SKIP_EXISTING=1 resumes.
// Runs on the mail sink (aborts without its header), so no page can send real mail. Read-only: it only opens pages.
import { spawn, spawnSync } from 'node:child_process';
import http from 'node:http';
import { writeFileSync, mkdtempSync, rmSync, mkdirSync, readFileSync, readdirSync, existsSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';
const HERE = dirname(fileURLToPath(import.meta.url));
const PROJ = join(HERE, '..', '..').replace(/\\/g, '/');
const SINK = `${PROJ}/tests/browser/mail_sink.php`;
const seed = { chairEmail: process.env.BN_SHOT_CHAIR_EMAIL, chairPw: process.env.BN_SHOT_CHAIR_PW, memberEmail: process.env.BN_SHOT_MEMBER_EMAIL, memberPw: process.env.BN_SHOT_MEMBER_PW };
const label = process.argv[2] || 'before';
const filt = process.argv.slice(3);
const PORT = Number(process.env.BN_SHOT_PORT || 8070), BASE = `http://127.0.0.1:${PORT}`, cdp = 9700 + (process.pid % 100);
const OUT = join(PROJ, 'tests/out/ui_refresh', label); mkdirSync(OUT, { recursive: true });
const sleep = (ms) => new Promise(r => setTimeout(r, ms));
const hreq = (u) => new Promise((res, rej) => { http.get(u, { agent: false }, r => { let b = ''; r.on('data', d => b += d); r.on('end', () => res({ status: r.statusCode, headers: r.headers, body: b })); }).on('error', rej); });
let php, chrome, profile, browserWs, bid = 0; const bpend = new Map();
const killAll = () => { try { chrome && spawnSync('taskkill', ['/PID', String(chrome.pid), '/T', '/F'], { stdio: 'ignore' }); } catch {} try { php && spawnSync('taskkill', ['/PID', String(php.pid), '/T', '/F'], { stdio: 'ignore' }); } catch {} try { profile && rmSync(profile, { recursive: true, force: true }); } catch {} };
process.on('exit', killAll);
const bsend = (method, params = {}) => { const i = ++bid; browserWs.send(JSON.stringify({ id: i, method, params })); return new Promise(r => bpend.set(i, r)); };
let cur = null;
class Tab {
  constructor(wsUrl) { this.wsUrl = wsUrl; this.id = 0; this.pending = new Map(); this.loaded = false; this.errs = []; }
  async open() { this.ws = new WebSocket(this.wsUrl); await new Promise(r => this.ws.addEventListener('open', r)); this.ws.addEventListener('message', ev => this.onMsg(JSON.parse(ev.data))); for (const m of ['Runtime.enable','Page.enable','Log.enable','Network.enable']) await this.send(m); return this; }
  onMsg(m) { if (m.id && this.pending.has(m.id)) { this.pending.get(m.id)(m); this.pending.delete(m.id); return; } const p = m.params || {};
    if (m.method === 'Page.loadEventFired') this.loaded = true; if (m.method === 'Network.requestWillBeSent') this.inflight = (this.inflight||0) + 1; if (m.method === 'Network.loadingFinished' || m.method === 'Network.loadingFailed') this.inflight = (this.inflight||0) - 1;
    if (m.method === 'Runtime.exceptionThrown') this.errs.push('exception: ' + (p.exceptionDetails.exception?.description || p.exceptionDetails.text).split('\n')[0]);
    if (m.method === 'Runtime.consoleAPICalled' && p.type === 'error') this.errs.push('console.error: ' + (p.args || []).map(a => a.value ?? a.description ?? '').join(' ').slice(0, 200));
    if (m.method === 'Log.entryAdded' && p.entry.level === 'error') this.errs.push('log: ' + p.entry.text + ' ' + (p.entry.url || '').replace(BASE,''));
    if (m.method === 'Page.javascriptDialogOpening') this.send('Page.handleJavaScriptDialog', { accept: false }); }
  send(method, params = {}) { const i = ++this.id; this.ws.send(JSON.stringify({ id: i, method, params })); return new Promise(r => this.pending.set(i, r)); }
  async js(expression) { const r = await this.send('Runtime.evaluate', { expression, awaitPromise: true, returnByValue: true }); if (r.result?.exceptionDetails) throw new Error(r.result.exceptionDetails.text); return r.result?.result?.value; }
  async nav(path) { this.loaded = false; this.inflight = 0; await this.send('Page.navigate', { url: path.startsWith('http') ? path : BASE + path }); const t = Date.now(); while (!this.loaded && Date.now() - t < 30000) await sleep(100); let quiet = 0; const t2 = Date.now(); while (Date.now() - t2 < 18000 && quiet < 5) { quiet = this.inflight <= 0 ? quiet + 1 : 0; await sleep(300); } await sleep(500); }
  async emulate(w, h, mobile) { await this.send('Emulation.setDeviceMetricsOverride', { width: w, height: h, deviceScaleFactor: 1, mobile }); }
  async shot(file) { const lm = await this.send('Page.getLayoutMetrics'); const h = Math.min(Math.ceil(lm.result.cssContentSize?.height || lm.result.contentSize.height), 4000); const w = Math.ceil(lm.result.cssContentSize?.width || lm.result.contentSize.width);
    const r = await this.send('Page.captureScreenshot', { format: 'jpeg', quality: 70, captureBeyondViewport: true, clip: { x: 0, y: 0, width: w, height: h, scale: 1 } }); writeFileSync(file, Buffer.from(r.result.data, 'base64')); }
}
async function newTab(ctxId) { const t = await bsend('Target.createTarget', { url: 'about:blank', ...(ctxId ? { browserContextId: ctxId } : {}) }); let wsUrl; for (let i = 0; i < 40 && !wsUrl; i++) { const list = JSON.parse((await hreq(`http://127.0.0.1:${cdp}/json`)).body); wsUrl = list.find(x => x.id === t.result.targetId)?.webSocketDebuggerUrl; if (!wsUrl) await sleep(150); } return new Tab(wsUrl).open(); }

const pagesDir = join(PROJ, 'pages');
const pages = ['index.html', 'login.html', ...readdirSync(pagesDir).filter(f => f.endsWith('.html')).map(f => 'pages/' + f)];
const report = [];
try {
  php = spawn('php', ['-d', `auto_prepend_file=${SINK}`, '-S', `127.0.0.1:${PORT}`], { cwd: PROJ, stdio: 'ignore' });
  let ok = false; for (let i = 0; i < 40; i++) { try { const r = await hreq(`${BASE}/api/index.php?action=session`); ok = r.headers['x-bn-mail-sink'] === '1'; break; } catch {} await sleep(250); }
  if (!ok) throw new Error('sink header missing; abort');
  profile = mkdtempSync(join(tmpdir(), 'bn-ui-'));
  chrome = spawn('C:/Program Files/Google/Chrome/Application/chrome.exe', ['--headless=new', `--remote-debugging-port=${cdp}`, `--user-data-dir=${profile}`, '--no-first-run', '--hide-scrollbars', 'about:blank'], { stdio: 'ignore' });
  let ver; for (let i = 0; i < 80; i++) { try { ver = JSON.parse((await hreq(`http://127.0.0.1:${cdp}/json/version`)).body); if (ver.webSocketDebuggerUrl) break; } catch {} await sleep(200); }
  browserWs = new WebSocket(ver.webSocketDebuggerUrl); await new Promise(r => browserWs.addEventListener('open', r));
  browserWs.addEventListener('message', ev => { const m = JSON.parse(ev.data); if (m.id && bpend.has(m.id)) { bpend.get(m.id)(m); bpend.delete(m.id); } });
  const roles = [['anon', null, null], ['chair', seed.chairEmail, seed.chairPw], ['member', seed.memberEmail, seed.memberPw]].filter(r => (r[0] === 'anon' || r[1]) && (!process.env.ROLES || process.env.ROLES.split(',').includes(r[0])));
  for (const [role, email, pw] of roles) {
    const ctx = (await bsend('Target.createBrowserContext', { disposeOnDetach: false })).result.browserContextId;
    const tab = await newTab(ctx); await tab.emulate(1280, 900, false);
    if (email) {
      await tab.nav('/login.html');
      await tab.js(`(()=>{const s=(id,v)=>{const e=document.getElementById(id);Object.getOwnPropertyDescriptor(HTMLInputElement.prototype,'value').set.call(e,v);e.dispatchEvent(new Event('input',{bubbles:true}));};s('email',${JSON.stringify(email)});s('password',${JSON.stringify(pw)});document.getElementById('loginBtn').click();})()`);
      await sleep(5000); console.log(role, 'after login at', await tab.js('location.pathname'));
    }
    for (const p of pages) {
      if (role === 'anon' && !['index.html','login.html'].includes(p) && !/accept_invitation|reset_password|verify_email|admin_registration/.test(p)) continue;
      if (role !== 'anon' && ['index.html','login.html'].includes(p)) continue;
      if (filt.length && !filt.some(f => p.includes(f))) continue;
      for (const w of [1280, 375]) {
        await tab.emulate(w, w === 375 ? 812 : 900, w === 375); tab.errs = [];
        const name = `${role}_${p.replace(/^pages\//, '').replace('.html', '')}_${w}.jpg`;
        if (process.env.SKIP_EXISTING && existsSync(join(OUT, name))) continue; try { await tab.nav('/' + p); const sw = await tab.js(`({sw:document.documentElement.scrollWidth,iw:innerWidth,path:location.pathname})`);
          await tab.shot(join(OUT, name)); report.push({ role, page: p, w, ...sw, over: sw.sw > sw.iw, errs: [...tab.errs] });
        } catch (e) { report.push({ role, page: p, w, fatal: String(e.message).slice(0, 100) }); }
      }
    }
  }
} catch (e) { console.log('FATAL', e.message); }
writeFileSync(join(OUT, 'report.json'), JSON.stringify(report, null, 1));
console.log(report.filter(r => r.over || r.errs?.length || r.fatal).map(r => `${r.role} ${r.page} ${r.w}: ${r.over ? 'HSCROLL ' + r.sw + '>' + r.iw : ''} ${r.fatal || ''} ${(r.errs || []).slice(0, 2).join(' | ')}`).join('\n'));
console.log('done', report.length);
killAll(); process.exit(0);
