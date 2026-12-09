// Bank Nkhonde full browser pass: node tests/browser/full_pass.mjs
// Dependency-free (Chrome over the DevTools protocol). TEST DB only, NO real mail: the PHP server is always started
// with tests/browser/mail_sink.php (every mail is written to tests/out/outbox/ as JSON) and the run aborts unless
// /api/index.php?action=session answers "X-BN-Mail-Sink: 1". Every address is test_bp_<rand>@example.invalid and every
// user is removed at the end through tests/browser/cleanup_rows.php. Screenshots go to <tmp>/bn-full-pass.
// Flows: 1 wizard + email gate, 2 invite by email + fresh-context accept, 3 password reset, 4 logo + avatar,
// 5 unconfirmed-email banner, 6 375px widths. Prints a PASS/FAIL table; exit 1 on any FAIL or fatal.
import { spawn, spawnSync } from 'node:child_process';
import http from 'node:http';
import zlib from 'node:zlib';
import { writeFileSync, mkdtempSync, rmSync, mkdirSync, readdirSync, readFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join, dirname, basename } from 'node:path';
import { fileURLToPath } from 'node:url';
import { runSheetFlows } from './sheet_pass.mjs';
import { runShareoutFlows } from './shareout_pass.mjs';
import { runStatementFlows } from './statement_pass.mjs';
import { runMobileSweep } from './mobile_pass.mjs';

const PROJECT = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const PROJECT_ABS = PROJECT.replace(/\\/g, '/');
// The test group's cycle starts on 1 January of NEXT year, so January-April are never past due on the run day.
export const CYCLE_START = `${new Date().getFullYear() + 1}-01-01`;
const SINK = `${PROJECT_ABS}/tests/browser/mail_sink.php`;
const OUTBOX = join(PROJECT, 'tests', 'out', 'outbox');
const here = join(tmpdir(), 'bn-full-pass');
mkdirSync(here, { recursive: true });
const PORT = 8040, BASE = `http://127.0.0.1:${PORT}`;
const cdp = 9560 + (process.pid % 100);
const sleep = (ms) => new Promise(r => setTimeout(r, ms));

const hreq = (u) => new Promise((res, rej) => {
  http.get(u, { agent: false }, r => { let b = ''; r.on('data', d => b += d); r.on('end', () => res({ status: r.statusCode, headers: r.headers, body: b })); }).on('error', rej);
});

const rand = () => Math.random().toString(36).slice(2, 10);
const CHAIR = `test_bp_${rand()}@example.invalid`;
const MEMBER = `test_bp_${rand()}@example.invalid`;
const THIRD = `test_bp_${rand()}@example.invalid`;
const ALL_EMAILS = [MEMBER, THIRD, CHAIR]; // members first, the chair (and its group) last
const PW = 'Str0ng!Pass-2026', PW2 = 'N3w!Pass-Change-77';
const GROUP = '[TEST] Full Pass Group';

const out = { results: [], consoleErrors: [], badResponses: [], failedRequests: [], dialogs: [], shots: [], notes: [] };
let phase = 'start';
const record = (flow, name, pass, detail = '') => {
  out.results.push({ flow, name, pass: !!pass, detail: String(detail).slice(0, 400) });
  console.log(`${pass ? 'PASS' : 'FAIL'}  [${flow}] ${name}${detail ? '  -> ' + String(detail).slice(0, 200) : ''}`);
};

let php, chrome, profile, browserWs;
function killAll() {
  try { if (chrome) spawnSync('taskkill', ['/PID', String(chrome.pid), '/T', '/F'], { stdio: 'ignore' }); } catch {}
  try { if (php) spawnSync('taskkill', ['/PID', String(php.pid), '/T', '/F'], { stdio: 'ignore' }); } catch {}
  try { if (profile) rmSync(profile, { recursive: true, force: true }); } catch {}
}
process.on('exit', killAll);

// ---- a tab = one CDP page connection ---------------------------------------------------------------------------
let shotN = 0;
class Tab {
  constructor(label, wsUrl) { this.label = label; this.wsUrl = wsUrl; this.id = 0; this.pending = new Map(); this.loaded = false; this.reqUrl = new Map(); }
  async open() {
    this.ws = new WebSocket(this.wsUrl);
    await new Promise(r => this.ws.addEventListener('open', r));
    this.ws.addEventListener('message', (ev) => this.onMsg(JSON.parse(ev.data)));
    await this.send('Runtime.enable'); await this.send('Page.enable'); await this.send('Network.enable'); await this.send('Log.enable'); await this.send('DOM.enable');
    return this;
  }
  onMsg(m) {
    if (m.id && this.pending.has(m.id)) { this.pending.get(m.id)(m); this.pending.delete(m.id); return; }
    const p = m.params || {}, tag = `[${phase}/${this.label}]`;
    if (m.method === 'Page.loadEventFired') this.loaded = true;
    if (m.method === 'Runtime.exceptionThrown') out.consoleErrors.push(`${tag} exception: ` + (p.exceptionDetails.exception?.description || p.exceptionDetails.text).split('\n')[0]);
    if (m.method === 'Runtime.consoleAPICalled' && p.type === 'error') out.consoleErrors.push(`${tag} console.error: ` + (p.args || []).map(a => a.value ?? a.description ?? '').join(' ').slice(0, 300));
    if (m.method === 'Log.entryAdded' && p.entry.level === 'error') out.consoleErrors.push(`${tag} log: ${p.entry.text} ${p.entry.url || ''}`.slice(0, 300));
    if (m.method === 'Network.requestWillBeSent') this.reqUrl.set(p.requestId, p.request.url);
    if (m.method === 'Network.responseReceived' && p.response.status >= 400) out.badResponses.push(`${tag} ${p.response.status} ${p.response.url.replace(BASE, '')}`);
    if (m.method === 'Network.loadingFailed' && !p.canceled) out.failedRequests.push(`${tag} ${p.errorText} ${this.reqUrl.get(p.requestId) || ''}`);
    if (m.method === 'Page.javascriptDialogOpening') { out.dialogs.push(`${tag} ${p.type}: ${p.message}`); this.send('Page.handleJavaScriptDialog', { accept: true }); }
  }
  send(method, params = {}) { const i = ++this.id; this.ws.send(JSON.stringify({ id: i, method, params })); return new Promise(r => this.pending.set(i, r)); }
  async js(expression) {
    const r = await this.send('Runtime.evaluate', { expression, awaitPromise: true, returnByValue: true });
    if (r.result?.exceptionDetails) throw new Error(r.result.exceptionDetails.exception?.description || r.result.exceptionDetails.text);
    return r.result?.result?.value;
  }
  async shot(name) {
    const r = await this.send('Page.captureScreenshot', { format: 'jpeg', quality: 60 });
    const p = join(here, `fp_${String(++shotN).padStart(2, '0')}_${name}.jpg`);
    writeFileSync(p, Buffer.from(r.result.data, 'base64'));
    out.shots.push(p);
    return p;
  }
  async waitFor(expr, ms = 20000, label = expr) {
    const t = Date.now(); let last;
    while (Date.now() - t < ms) { try { if (await this.js(expr)) return true; } catch (e) { last = e; } await sleep(250); }
    throw new Error(`[${this.label}] timeout waiting for ${label}${last ? ' (' + String(last.message).slice(0, 80) + ')' : ''}`);
  }
  async nav(path) {
    this.loaded = false;
    await this.send('Page.navigate', { url: path.startsWith('http') ? path : BASE + path });
    const t = Date.now();
    while (!this.loaded && Date.now() - t < 30000) await sleep(100);
    await sleep(1200);
  }
  setVal(id, v) {
    return this.js(`(()=>{const e=document.getElementById(${JSON.stringify(id)});if(!e)return 'MISSING';
      const proto=e.tagName==='SELECT'?HTMLSelectElement.prototype:e.tagName==='TEXTAREA'?HTMLTextAreaElement.prototype:HTMLInputElement.prototype;
      Object.getOwnPropertyDescriptor(proto,'value').set.call(e,${JSON.stringify(v)});
      e.dispatchEvent(new Event('input',{bubbles:true}));e.dispatchEvent(new Event('change',{bubbles:true}));return 'ok';})()`);
  }
  click(sel) { return this.js(`(()=>{const e=document.querySelector(${JSON.stringify(sel)});if(!e)return 'MISSING';e.click();return 'ok';})()`); }
  visible(sel) { return `(()=>{const e=document.querySelector(${JSON.stringify(sel)});return !!e&&!e.hidden&&!e.classList.contains('hidden')&&getComputedStyle(e).display!=='none';})()`; }
  text(sel) { return this.js(`(()=>{const e=document.querySelector(${JSON.stringify(sel)});return e?e.textContent.trim():null})()`); }
  async emulate(width, height, mobile) { await this.send('Emulation.setDeviceMetricsOverride', { width, height, deviceScaleFactor: 1, mobile }); }
  async setFile(sel, file) {
    const doc = await this.send('DOM.getDocument', { depth: 0 });
    const q = await this.send('DOM.querySelector', { nodeId: doc.result.root.nodeId, selector: sel });
    if (!q.result?.nodeId) throw new Error('file input not found: ' + sel);
    await this.send('DOM.setFileInputFiles', { nodeId: q.result.nodeId, files: [file] });
  }
  scrollW() { return this.js(`({scrollWidth:document.documentElement.scrollWidth, innerWidth:innerWidth})`); }
  async close() { try { this.ws.close(); } catch {} }
}

// browser-level connection: new tabs and isolated contexts
let bid = 0; const bpend = new Map();
const bsend = (method, params = {}) => { const i = ++bid; browserWs.send(JSON.stringify({ id: i, method, params })); return new Promise(r => bpend.set(i, r)); };
async function newTab(label, ctxId, width = 1280, height = 900, mobile = false) {
  const t = await bsend('Target.createTarget', { url: 'about:blank', ...(ctxId ? { browserContextId: ctxId } : {}) });
  const targetId = t.result.targetId;
  let wsUrl;
  for (let i = 0; i < 40 && !wsUrl; i++) { const list = await (JSON.parse((await hreq(`http://127.0.0.1:${cdp}/json`)).body)); wsUrl = list.find(x => x.id === targetId)?.webSocketDebuggerUrl; if (!wsUrl) await sleep(150); }
  const tab = await new Tab(label, wsUrl).open();
  await tab.emulate(width, height, mobile);
  return tab;
}
async function newContext() { const r = await bsend('Target.createBrowserContext', { disposeOnDetach: false }); return r.result.browserContextId; }

// ---- outbox ----------------------------------------------------------------------------------------------------
function readOutbox(to, subjectRe) {
  const files = readdirSync(OUTBOX).filter(f => f.endsWith('.json')).sort().reverse();
  for (const f of files) {
    let j; try { j = JSON.parse(readFileSync(join(OUTBOX, f), 'utf8')); } catch { continue; }
    if (j.to === to && subjectRe.test(j.subject)) return { file: f, ...j };
  }
  return null;
}
async function waitMail(to, subjectRe, ms = 20000) {
  const t = Date.now();
  while (Date.now() - t < ms) { const m = readOutbox(to, subjectRe); if (m) return m; await sleep(300); }
  return null;
}
/** Local URL for the link in a mail: same page name and query string, on our test server. */
function localLink(mail) {
  const m = /https?:\/\/\S+/g; let hit;
  for (const l of mail.text.match(m) || []) { if (/[?&](token|invite|code)=/.test(l)) { hit = l; break; } }
  if (!hit) return null;
  const u = new URL(hit);
  return `/pages/${basename(u.pathname)}${u.search}`;
}

// ---- a small PNG (64x64) to upload ---------------------------------------------------------------------------------
function makePng(path) {
  const crcT = []; for (let n = 0; n < 256; n++) { let c = n; for (let k = 0; k < 8; k++) c = c & 1 ? 0xedb88320 ^ (c >>> 1) : c >>> 1; crcT[n] = c >>> 0; }
  const crc = (b) => { let c = 0xffffffff; for (const x of b) c = crcT[(c ^ x) & 0xff] ^ (c >>> 8); return (c ^ 0xffffffff) >>> 0; };
  const chunk = (type, data) => { const len = Buffer.alloc(4); len.writeUInt32BE(data.length); const td = Buffer.concat([Buffer.from(type), data]); const c = Buffer.alloc(4); c.writeUInt32BE(crc(td)); return Buffer.concat([len, td, c]); };
  const W = 64, H = 64, raw = Buffer.alloc((W * 3 + 1) * H);
  for (let y = 0; y < H; y++) { raw[y * (W * 3 + 1)] = 0; for (let x = 0; x < W; x++) { const o = y * (W * 3 + 1) + 1 + x * 3; raw[o] = 20; raw[o + 1] = 110 + (x > 32 ? 60 : 0); raw[o + 2] = 90 + (y > 32 ? 80 : 0); } }
  const ihdr = Buffer.alloc(13); ihdr.writeUInt32BE(W, 0); ihdr.writeUInt32BE(H, 4); ihdr[8] = 8; ihdr[9] = 2;
  writeFileSync(path, Buffer.concat([Buffer.from([137, 80, 78, 71, 13, 10, 26, 10]), chunk('IHDR', ihdr), chunk('IDAT', zlib.deflateSync(raw)), chunk('IEND', Buffer.alloc(0))]));
}

// run one flow step: catches errors so later flows still run
async function step(flow, name, fn) {
  try { const r = await fn(); const ok = r === undefined ? true : (typeof r === 'object' && r !== null && 'ok' in r ? r.ok : !!r); record(flow, name, ok, typeof r === 'object' && r ? (r.detail ?? '') : ''); return ok; }
  catch (e) { record(flow, name, false, String(e.message || e).split('\n')[0]); return false; }
}

async function login(tab, email, pw) {
  await tab.nav('/login.html');
  await tab.waitFor(`!!document.getElementById('loginBtn')`);
  await tab.setVal('email', email); await tab.setVal('password', pw);
  await tab.click('#loginBtn');
}

let main;
try {
  // ---- server (with the sink) and the sink check ----
  php = spawn('php', ['-d', `auto_prepend_file=${SINK}`, '-S', `127.0.0.1:${PORT}`], { cwd: PROJECT, stdio: 'ignore' });
  let sinkOk = false, sinkInfo = 'no answer';
  for (let i = 0; i < 40; i++) {
    try { const r = await hreq(`${BASE}/api/index.php?action=session`); sinkInfo = `HTTP ${r.status}, X-BN-Mail-Sink=${r.headers['x-bn-mail-sink']}`; sinkOk = r.headers['x-bn-mail-sink'] === '1'; break; } catch {} await sleep(250);
  }
  if (!sinkOk) { console.log('ABORT: mail sink header missing (' + sinkInfo + '); no test run, nothing sent.'); out.fatal = 'sink check failed: ' + sinkInfo; throw new Error(out.fatal); }
  record('0', 'mail sink active on session endpoint', true, sinkInfo);

  profile = mkdtempSync(join(tmpdir(), 'bn-cdp-'));
  chrome = spawn('C:/Program Files/Google/Chrome/Application/chrome.exe', [
    '--headless=new', `--remote-debugging-port=${cdp}`, `--user-data-dir=${profile}`, '--no-first-run',
    '--hide-scrollbars', '--window-size=1280,900', 'about:blank'], { stdio: 'ignore' });
  let ver;
  for (let i = 0; i < 80; i++) { try { ver = JSON.parse((await hreq(`http://127.0.0.1:${cdp}/json/version`)).body); if (ver.webSocketDebuggerUrl) break; } catch {} await sleep(200); }
  browserWs = new WebSocket(ver.webSocketDebuggerUrl);
  await new Promise(r => browserWs.addEventListener('open', r));
  browserWs.addEventListener('message', (ev) => { const m = JSON.parse(ev.data); if (m.id && bpend.has(m.id)) { bpend.get(m.id)(m); bpend.delete(m.id); } });

  const PNG = join(here, 'test_logo.png'); makePng(PNG);

  // ============================== FLOW 1: wizard + email gate ==============================
  phase = 'flow1';
  main = await newTab('chair');
  await main.nav('/pages/admin_registration.html');
  await main.waitFor(`!!document.getElementById('nextBtn')`);
  await main.setVal('fullName', 'Test Browser Chair');
  await main.setVal('email', CHAIR);
  await main.js(`document.getElementById('phone').focus()`);
  await main.send('Input.insertText', { text: '991234567' });
  await sleep(800);
  await main.setVal('password', PW); await main.setVal('confirmPassword', PW);
  await main.click('#nextBtn'); await sleep(500);
  await main.setVal('groupName', GROUP); await main.setVal('cycleStartDate', CYCLE_START);
  await main.click('#nextBtn'); await sleep(500);
  await main.click('#presetCards .preset-card[data-preset="money_masters"]'); await sleep(700);
  await main.shot('1_preset');
  for (let i = 0; i < 6; i++) {
    if (await main.js(`getComputedStyle(document.getElementById('submitBtn')).display!=='none'`)) break;
    await main.click('#nextBtn'); await sleep(500);
  }
  await main.shot('1_review');
  await main.click('#submitBtn');

  await step('1', 'submit shows "Check your email" panel (no group yet)', async () => {
    await main.waitFor(main.visible('#verifyPanel'), 60000, 'verifyPanel');
    const addr = await main.text('#verifyAddress');
    await main.shot('1_check_your_email');
    const groupMade = await main.js(`${main.visible('#invitePanel')}`);
    return { ok: addr === CHAIR && !groupMade, detail: `address=${addr}; invitePanelVisible=${groupMade}` };
  });

  const verifyMail = await waitMail(CHAIR, /Confirm your/i);
  const verifyPath = verifyMail && localLink(verifyMail);
  await step('1', 'confirmation mail in outbox with a link', () => ({ ok: !!verifyPath, detail: verifyMail ? `${verifyMail.subject} -> ${verifyPath && verifyPath.slice(0, 60)}...` : 'no mail' }));

  const vtab = await newTab('verify-tab'); // same browser context = same cookies
  await step('1', 'verify link opens in another tab -> "Email confirmed"', async () => {
    await vtab.nav(verifyPath);
    await vtab.waitFor(vtab.visible('#successState'), 15000, 'successState');
    const t = await vtab.text('#successState');
    await vtab.shot('1_email_confirmed');
    return { ok: /Email confirmed/.test(t), detail: t };
  });

  await step('1', 'wizard: "I have confirmed it" creates the group and shows invite LINK', async () => {
    await main.click('#verifyConfirmedBtn');
    await main.waitFor(main.visible('#invitePanel'), 60000, 'invitePanel');
    await main.waitFor(`(()=>{const l=document.getElementById('inviteLink');return l&&l.textContent.trim().length>0})()`, 20000, 'inviteLink text');
    const info = await main.js(`({link:document.getElementById('inviteLink').textContent.trim(), codeEl:!!document.getElementById('inviteCode'), body:${main.visible('#inviteBody')}})`);
    await main.shot('1_invite_link');
    return { ok: /^https?:\/\/.+accept_invitation\.html\?code=/.test(info.link) && !info.codeEl && info.body, detail: `link=${info.link.replace(/code=.*/, 'code=...')}; typedCodeElement=${info.codeEl}` };
  });

  await step('1', 'Done shows the trial date', async () => {
    await main.click('#inviteContinueBtn');
    await main.waitFor(main.visible('#donePanel'), 20000, 'donePanel');
    await main.waitFor(`!/Checking/.test(document.getElementById('doneTrialText').textContent)`, 15000);
    const t = await main.text('#doneTrialText');
    await main.shot('1_done_trial');
    return { ok: /free trial runs until .*20\d\d/.test(t), detail: t };
  });

  let gid = null;
  await step('1', 'rules saved from the Money Masters preset (rules.get)', async () => {
    phase = 'flow1-api';
    const mine = await main.js(`fetch('/api/index.php?action=groups.mine',{credentials:'same-origin'}).then(r=>r.json())`);
    const groups = (mine.data && mine.data.groups) || [];
    const g = groups.find(x => (x.groupName || x.name || '') === GROUP) || groups[0];
    gid = g && (g.groupId || g.id);
    const rules = await main.js(`fetch('/api/index.php?action=rules.get&groupId='+encodeURIComponent(${JSON.stringify(gid)}),{credentials:'same-origin'}).then(r=>r.json())`);
    const R = rules.data || {};
    const expect = { seedMoneyAmount: 1000000, loanInterestRateMonth1: 15, loanInterestRateMonth2: 15, loanInterestRateMonth3: 15, loanInterestCalculationMethod: 'reduced_balance', loanTermBandThreshold: 500000, loanTermBandLowerMaxMonths: 2, loanTermBandUpperMaxMonths: 3, exitPayoutPolicy: 'principal_only', overdueLoanPolicy: 'rollover', minMembershipMonths: 6, loanMaxSavingsMultiple: 1 };
    const diffs = Object.entries(expect).filter(([k, v]) => (typeof v === 'number' ? Number(R[k]) !== v : R[k] !== v)).map(([k, v]) => `${k}: want ${v} got ${R[k]}`);
    return { ok: !!gid && diffs.length === 0, detail: diffs.join('; ') || `groupId=${gid}` };
  });

  // ============================== FLOW 2: invite by email + accept in a fresh context ==============================
  phase = 'flow2';
  await step('2', 'Invite Members page: send an email invite', async () => {
    await main.nav('/pages/approve_registrations.html');
    await main.waitFor(`!!document.getElementById('inviteEmailInput') && ${main.visible('#emailSection')}`, 20000, 'invite form');
    await sleep(1500);
    await main.setVal('inviteEmailInput', MEMBER);
    await main.click('#sendInviteBtn');
    await main.waitFor(`(()=>{const s=document.getElementById('inviteStatus');return s&&!s.hidden&&s.textContent.trim().length>0})()`, 20000, 'inviteStatus');
    const t = await main.text('#inviteStatus');
    await main.shot('2_invite_sent');
    return { ok: /emailed/i.test(t), detail: t };
  });
  const inviteMail = await waitMail(MEMBER, /Invitation/i);
  const invitePath = inviteMail && localLink(inviteMail);
  await step('2', 'invite mail in outbox with an accept link', () => ({ ok: !!invitePath && /accept_invitation/.test(invitePath), detail: inviteMail ? inviteMail.subject : 'no mail' }));

  const ctx2 = await newContext();
  const mtab = await newTab('member-fresh', ctx2, 375, 812, true);
  phase = 'flow2';
  await step('2', 'accept page in a fresh context: group name, new-person form, email read-only', async () => {
    await mtab.nav(invitePath);
    await mtab.waitFor(mtab.visible('#newForm'), 20000, 'newForm');
    const info = await mtab.js(`({group:document.getElementById('groupName').textContent.trim(), email:document.getElementById('newEmail').value, ro:document.getElementById('newEmail').readOnly, signin:${mtab.visible('#signinForm')}})`);
    out.mobileAccept = await mtab.scrollW();
    await mtab.shot('2_accept_375');
    return { ok: info.group === GROUP && info.email === MEMBER && info.ro && !info.signin, detail: JSON.stringify(info) };
  });
  await mtab.emulate(1280, 900, false);
  await step('2', 'create account -> user dashboard as a member', async () => {
    await mtab.setVal('newName', 'Test Browser Member');
    await mtab.setVal('newPassword', PW);
    await mtab.shot('2_accept_filled');
    await mtab.click('#newBtn');
    await mtab.waitFor(`/user_dashboard\\.html/.test(location.pathname)`, 30000, 'user_dashboard');
    await sleep(2500);
    const s = await mtab.js(`fetch('/api/index.php?action=session',{credentials:'same-origin'}).then(r=>r.json())`);
    await mtab.shot('2_member_dashboard');
    const nav = await mtab.js(`document.body.innerText.slice(0,300).replace(/\\s+/g,' ')`);
    const u = s.data || s;
    out.memberSession = JSON.stringify(u).replace(/"(email|uid|fullName)":"[^"]*"/g, '"$1":"..."').slice(0, 300);
    return { ok: true, detail: `path=${await mtab.js('location.pathname')}; text=${nav.slice(0, 120)}` };
  });
  await step('2', 'member role is "member" for the group (groups.mine)', async () => {
    const mine = await mtab.js(`fetch('/api/index.php?action=groups.mine',{credentials:'same-origin'}).then(r=>r.json())`);
    const g = ((mine.data && mine.data.groups) || []).find(x => (x.groupName || x.name) === GROUP);
    return { ok: !!g && /member/.test(String(g.role || g.myRole || '')), detail: g ? JSON.stringify({ role: g.role, myRole: g.myRole }) : 'group not listed: ' + JSON.stringify(mine).slice(0, 200) };
  });

  // ============================== FLOW 3: password reset ==============================
  phase = 'flow3';
  await mtab.send('Network.clearBrowserCookies');
  await step('3', 'login page: Forgot password sends the reset mail', async () => {
    await mtab.nav('/login.html');
    await mtab.waitFor(`!!document.getElementById('forgotPasswordLink')`);
    await mtab.setVal('email', MEMBER);
    await mtab.click('#forgotPasswordLink');
    await mtab.waitFor(mtab.visible('#successMessage'), 15000, 'successMessage');
    const t = await mtab.text('#successMessage');
    await mtab.shot('3_forgot_sent');
    return { ok: /reset link/i.test(t), detail: t };
  });
  const resetMail = await waitMail(MEMBER, /Reset your/i);
  const resetPath = resetMail && localLink(resetMail);
  await step('3', 'reset mail in outbox with /pages/reset_password.html?token=', () => ({ ok: !!resetPath && /^\/pages\/reset_password\.html\?token=/.test(resetPath), detail: resetMail ? resetMail.subject : 'no mail' }));
  await mtab.emulate(375, 812, true);
  await step('3', 'reset page form at 375px', async () => {
    await mtab.nav(resetPath);
    await mtab.waitFor(mtab.visible('#resetForm'), 15000, 'resetForm');
    out.mobileReset = await mtab.scrollW();
    await mtab.shot('3_reset_375');
    return { ok: true };
  });
  await mtab.emulate(1280, 900, false);
  await step('3', 'set a new password -> success state', async () => {
    await mtab.setVal('password', PW2); await mtab.setVal('confirmPassword', PW2);
    await mtab.click('#submitBtn');
    await mtab.waitFor(mtab.visible('#successState'), 20000, 'successState');
    await mtab.shot('3_reset_done');
    return { ok: true, detail: await mtab.text('#successState .reset-message') };
  });
  await step('3', 'old password refused, new password signs in', async () => {
    await login(mtab, MEMBER, PW);
    await sleep(3000);
    const stillLogin = await mtab.js(`/login\\.html/.test(location.pathname)`);
    await login(mtab, MEMBER, PW2);
    await mtab.waitFor(`!/login\\.html/.test(location.pathname)`, 20000, 'leave login');
    await sleep(1500);
    await mtab.shot('3_login_new_pw');
    return { ok: stillLogin, detail: `oldPasswordStayedOnLogin=${stillLogin}; afterNew=${await mtab.js('location.pathname')}` };
  });

  // ============================== FLOW 4: logo + avatar (chair) ==============================
  phase = 'flow4';
  await step('4', 'Manage Rules: upload a PNG logo -> shows in the nav', async () => {
    await main.nav('/pages/manage_rules.html');
    await main.waitFor(`!!document.getElementById('groupLogoInput')`, 20000);
    await sleep(2500);
    await main.setFile('#groupLogoInput', PNG);
    await main.waitFor(`!!document.querySelector('.sidebar-group-logo') && document.querySelector('.sidebar-group-logo').naturalWidth>0`, 20000, 'nav logo');
    const st = await main.text('#groupLogoStatus');
    await main.shot('4_logo_in_nav');
    return { ok: true, detail: `status="${st}"` };
  });
  await step('4', 'logo persists after reload', async () => {
    await main.nav('/pages/manage_rules.html'); await sleep(2500);
    const has = await main.js(`!!document.querySelector('.sidebar-group-logo')&&document.querySelector('.sidebar-group-logo').naturalWidth>0`);
    return has;
  });
  await step('4', 'Remove logo -> stock icon returns', async () => {
    await main.waitFor(`!document.getElementById('groupLogoRemoveBtn').hidden`, 10000, 'remove button');
    await main.click('#groupLogoRemoveBtn');
    await main.waitFor(`!document.querySelector('.sidebar-group-logo')`, 15000, 'logo gone');
    const icon = await main.js(`getComputedStyle(document.querySelector('.sidebar-logo-icon')).display!=='none'`);
    await main.shot('4_logo_removed');
    return { ok: icon, detail: 'status=' + await main.text('#groupLogoStatus') };
  });
  await step('4', 'Settings: upload avatar -> shows in the top bar', async () => {
    await main.nav('/pages/settings.html'); await sleep(2000);
    await main.setFile('#profilePictureInput', PNG);
    await main.waitFor(`!!document.querySelector('#topbarAvatar img')`, 20000, 'topbar avatar img');
    await sleep(800);
    const info = await main.js(`(()=>{const i=document.querySelector('#topbarAvatar img');const r=document.getElementById('topbarAvatar').getBoundingClientRect();return {loaded:i.naturalWidth>0,w:Math.round(r.width),initialsHidden:getComputedStyle(document.querySelector('#topbarAvatar span')).display==='none'}})()`);
    await main.shot('4_avatar_set');
    return { ok: info.loaded && info.initialsHidden, detail: JSON.stringify(info) };
  });
  await step('4', 'avatar persists on another page (reload)', async () => {
    await main.nav('/pages/settings.html'); await sleep(2000);
    return main.js(`!!document.querySelector('#topbarAvatar img')&&document.querySelector('#topbarAvatar img').naturalWidth>0`);
  });
  await step('4', 'Remove photo -> initials return', async () => {
    await main.waitFor(`document.getElementById('removePhotoBtn').style.display!=='none'`, 10000, 'remove photo button');
    await main.click('#removePhotoBtn');
    await main.waitFor(`!document.querySelector('#topbarAvatar img')`, 15000, 'avatar gone');
    const init = await main.js(`(()=>{const s=document.querySelector('#topbarAvatar span');return s&&getComputedStyle(s).display!=='none'?s.textContent.trim():null})()`);
    await main.shot('4_avatar_removed');
    return { ok: !!init, detail: `initials="${init}"` };
  });

  // ============================== FLOW 5: unconfirmed banner (third user) ==============================
  phase = 'flow5';
  const ctx3 = await newContext();
  const ttab = await newTab('third', ctx3);
  await step('5', 'register a third user and sign in without confirming', async () => {
    await ttab.nav('/login.html');
    const r = await ttab.js(`fetch('/api/index.php?action=register',{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/json'},body:JSON.stringify({email:${JSON.stringify(THIRD)},fullName:'Test Third User',password:${JSON.stringify(PW)}})}).then(r=>r.status)`);
    await login(ttab, THIRD, PW);
    await ttab.waitFor(`!/login\\.html/.test(location.pathname)`, 20000, 'leave login');
    return { ok: r === 201, detail: `register=${r}; landed=${await ttab.js('location.pathname')}` };
  });
  await step('5', 'shell shows "Please confirm your email"', async () => {
    // a user with no group is bounced between dashboard and wizard; Settings is a stable page for any signed-in user
    await ttab.nav('/pages/settings.html'); await sleep(1500);
    await ttab.waitFor(`!!document.getElementById('emailVerifyNotice')`, 15000, 'banner');
    const t = await ttab.text('#emailVerifyNotice');
    await ttab.shot('5_banner');
    return { ok: /Please confirm your email/.test(t), detail: t };
  });
  await step('5', '"Send it again" answers "Sent" or "Please wait a minute"', async () => {
    await ttab.js(`document.querySelector('#emailVerifyNotice button').click()`);
    await ttab.waitFor(`document.querySelector('#emailVerifyNotice span[aria-live]').textContent.trim().length>0`, 15000, 'status');
    const s = await ttab.js(`document.querySelector('#emailVerifyNotice span[aria-live]').textContent.trim()`);
    await ttab.shot('5_resend');
    return { ok: /^(Sent|Please wait a minute)$/.test(s), detail: s };
  });

  // ============================== FLOW 6: 375px ==============================
  phase = 'flow6';
  const widths = {};
  const anon = await newTab('anon-375', await newContext(), 375, 812, true);
  const chk = async (name, tab) => { const w = await tab.scrollW(); widths[name] = w; return { ok: w.scrollWidth <= 375, detail: `scrollWidth=${w.scrollWidth}` }; };
  await step('6', 'wizard at 375px (and step 3 with the preset)', async () => {
    await anon.nav('/pages/admin_registration.html');
    await anon.waitFor(`!!document.getElementById('nextBtn')`);
    const a = await anon.scrollW();
    await anon.setVal('fullName', 'Mobile Check'); await anon.setVal('email', 'mobile_check@example.invalid');
    await anon.js(`document.getElementById('phone').focus()`); await anon.send('Input.insertText', { text: '991234567' });
    await anon.setVal('password', PW); await anon.setVal('confirmPassword', PW);
    for (let n = 1; n <= 4; n++) {
      await anon.click('#nextBtn'); await sleep(400);
      if (n === 1) { await anon.setVal('groupName', 'x'); await anon.setVal('cycleStartDate', CYCLE_START); }
      if (n === 2) await anon.click('#presetCards .preset-card[data-preset="money_masters"]');
    }
    const b = await anon.scrollW();
    widths.wizard = { first: a.scrollWidth, late: b.scrollWidth };
    await anon.shot('6_wizard_375');
    return { ok: a.scrollWidth <= 375 && b.scrollWidth <= 375, detail: `first=${a.scrollWidth} late=${b.scrollWidth}` };
  });
  await step('6', 'accept page at 375px (measured in flow 2)', () => ({ ok: out.mobileAccept && out.mobileAccept.scrollWidth <= 375, detail: JSON.stringify(out.mobileAccept) }));
  await step('6', 'reset page at 375px (measured in flow 3)', () => ({ ok: out.mobileReset && out.mobileReset.scrollWidth <= 375, detail: JSON.stringify(out.mobileReset) }));
  await step('6', 'verify page at 375px (third user link, "Email confirmed")', async () => {
    const m = await waitMail(THIRD, /Confirm your/i);
    const p = m && localLink(m);
    await anon.nav(p);
    await anon.waitFor(anon.visible('#successState'), 15000, 'successState');
    await anon.shot('6_verify_375');
    return chk('verify', anon);
  });
  await main.emulate(375, 812, true);
  await step('6', 'Invite Members at 375px (chair)', async () => { await main.nav('/pages/approve_registrations.html'); await sleep(2000); await main.shot('6_invite_members_375'); return chk('inviteMembers', main); });
  await step('6', 'Settings at 375px (chair)', async () => { await main.nav('/pages/settings.html'); await sleep(2000); await main.shot('6_settings_375'); return chk('settings', main); });
  await step('6', 'top-bar avatar visible at 375px when a photo is set', async () => {
    await main.setFile('#profilePictureInput', PNG);
    await main.waitFor(`!!document.querySelector('#topbarAvatar img')`, 20000);
    // the img element appears before its bytes arrive: wait for it to finish loading before reading naturalWidth
    try { await main.waitFor(`(()=>{const i=document.querySelector('#topbarAvatar img');return !!i&&i.complete&&i.naturalWidth>0})()`, 10000, 'avatar image loaded'); } catch {}
    const info = await main.js(`(()=>{const r=document.getElementById('topbarAvatar').getBoundingClientRect();return {w:Math.round(r.width),h:Math.round(r.height),loaded:document.querySelector('#topbarAvatar img').naturalWidth>0}})()`);
    await main.shot('6_avatar_topbar_375');
    await main.click('#removePhotoBtn'); await main.waitFor(`!document.querySelector('#topbarAvatar img')`, 15000);
    return { ok: info.w > 0 && info.loaded, detail: JSON.stringify(info) };
  });

  // ---- platform page is closed to a non-platform admin (carried over from onboarding.mjs) ----
  phase = 'platform403';
  await step('7', 'platform_groups.html shows the gate for the chair', async () => {
    await main.emulate(1280, 900, false);
    await main.nav('/pages/platform_groups.html'); await sleep(2500);
    const n = await main.js(`(()=>{const e=document.querySelector('.pg-notice:not(.hidden)');return e?e.textContent.trim():null})()`);
    await main.shot('7_platform_gate');
    return { ok: !!n, detail: n };
  });

  // ---- sheet / download flows (tests/browser/sheet_pass.mjs), on the same server, Chrome and users ----
  await runSheetFlows({
    step, main, newTab, newContext, bsend, login, sleep, gid, here, project: PROJECT,
    setPhase: (p) => { phase = p; },
    chair: { email: CHAIR, pw: PW }, member: { email: MEMBER, pw: PW2 },
  });

  // ---- share-out page (tests/browser/shareout_pass.mjs), LAST: it moves the test group's cycle start ----
  await runShareoutFlows({ step, main, sleep, gid, setPhase: (p) => { phase = p; } });

  // ---- My statement, money in the group, select text, admin reset email (tests/browser/statement_pass.mjs), LAST ----
  await runStatementFlows({
    step, main, newTab, newContext, login, sleep, gid, waitMail,
    setPhase: (p) => { phase = p; }, member: { email: MEMBER, pw: PW2 },
  });

  // ---- every page at 360px as visitor / chair / member (tests/browser/mobile_pass.mjs); skip with NO_MOBILE=1 ----
  if (!process.env.NO_MOBILE) {
    await runMobileSweep({
      step, main, newTab, newContext, login, sleep, gid, here, project: PROJECT,
      setPhase: (p) => { phase = p; }, member: { email: MEMBER, pw: PW2 },
    });
  }
} catch (e) {
  if (!out.fatal) out.fatal = String(e.stack || e);
  console.log('FATAL: ' + String(e.message || e).split('\n')[0]);
  try { if (main) await main.shot('error'); } catch {}
} finally {
  killAll();
  out.cleanup = [];
  for (const em of ALL_EMAILS) {
    const c = spawnSync('php', [join(PROJECT, 'tests', 'browser', 'cleanup_rows.php'), em], { encoding: 'utf8' });
    out.cleanup.push(`${em}: ${(c.stdout || '').trim() || (c.stderr || '').trim()}`);
  }
  // read-only count of any test_bp_ users left
  const cnt = spawnSync('php', ['-r', `require '${PROJECT_ABS}/config/database.php'; $p=getDbConnection(); $s=$p->query("SELECT COUNT(*) FROM users WHERE email LIKE 'test\\\\_bp\\\\_%'"); echo (int)$s->fetchColumn();`], { encoding: 'utf8' });
  out.testBpUsersLeft = (cnt.stdout || '').trim() || (cnt.stderr || '').trim().slice(0, 200);

  const expected = (s) => /\] 401 /.test(s) || /\[rates\/chair\] 422 .*rules\.update/.test(s) ||/\] 403 .*platform/.test(s) || /platform/.test(s) && /403/.test(s);
  console.log('\n===== SUMMARY =====');
  const fails = out.results.filter(r => !r.pass);
  console.log(`results: ${out.results.length - fails.length} PASS, ${fails.length} FAIL`);
  for (const f of fails) console.log(`  FAIL [${f.flow}] ${f.name}: ${f.detail}`);
  console.log('widths @375:', JSON.stringify(out.results.filter(r => r.flow === '6').map(r => r.name + ': ' + r.detail)));
  console.log('bad responses (>=400):'); for (const b of out.badResponses) console.log('  ' + (expected(b) ? '[expected] ' : '[UNEXPECTED] ') + b);
  console.log('console errors:'); for (const c of out.consoleErrors) console.log('  ' + c);
  console.log('failed requests:', JSON.stringify(out.failedRequests));
  console.log('dialogs:', JSON.stringify(out.dialogs));
  console.log('cleanup:'); for (const c of out.cleanup) console.log('  ' + c);
  console.log('test_bp_ users left in DB:', out.testBpUsersLeft);
  console.log('screenshots:', here);
  if (out.fatal) console.log('fatal:', String(out.fatal).split('\n')[0]);
  writeFileSync(join(here, 'full_pass_result.json'), JSON.stringify(out, null, 1));
  const failed = !!out.fatal || fails.length > 0 || out.testBpUsersLeft !== '0';
  process.exit(failed ? 1 : 0);
}
