// Bank Nkhonde onboarding browser pass: node tests/browser/onboarding.mjs
// Dependency-free (Chrome over the DevTools protocol). Signs up a "[TEST]" chair through the wizard on the TEST DB
// (local php -S), checks the preset rules, the invite step, the trial text, the platform 403 and the 375px width,
// then removes its own rows through tests/browser/cleanup_rows.php (ledger cleanup). Screenshots go to the OS temp dir.
import { spawn, spawnSync } from 'node:child_process';
import http from 'node:http';
const hget=(u)=>new Promise((res,rej)=>{http.get(u,{agent:false},r=>{let b='';r.on('data',d=>b+=d);r.on('end',()=>res({ok:r.statusCode<400,status:r.statusCode,json:()=>JSON.parse(b)}));}).on('error',rej);});
import { writeFileSync, mkdtempSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';

const PROJECT = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const here = join(tmpdir(), 'bn-browser-pass');
(await import('node:fs')).mkdirSync(here, { recursive: true });
const PORT = 8031, BASE = `http://127.0.0.1:${PORT}`;
const cdp = 9460 + (process.pid % 100);
const sleep = (ms) => new Promise(r => setTimeout(r, ms));
const out = { steps: {}, consoleErrors: [], badResponses: [], failedRequests: [], dialogs: [], shots: [] };
const rand = Math.random().toString(36).slice(2, 10);
const EMAIL = `test_bp_${rand}@example.invalid`;
out.email = EMAIL;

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
async function shot(name) {
  const r = await send('Page.captureScreenshot', { format: 'jpeg', quality: 60 });
  const p = join(here, name + '.jpg');
  writeFileSync(p, Buffer.from(r.result.data, 'base64'));
  out.shots.push(p);
}
async function waitFor(expr, ms = 20000, label = expr) {
  const t = Date.now();
  while (Date.now() - t < ms) { try { if (await js(expr)) return true; } catch {} await sleep(250); }
  throw new Error('timeout waiting for ' + label);
}
let loaded = false;
async function nav(path) {
  loaded = false;
  await send('Page.navigate', { url: BASE + path });
  const t = Date.now();
  while (!loaded && Date.now() - t < 30000) await sleep(100);
  await sleep(1500);
}
const setVal = (id, v) => js(`(()=>{const e=document.getElementById(${JSON.stringify(id)});if(!e)return 'MISSING';
  const proto=e.tagName==='SELECT'?HTMLSelectElement.prototype:e.tagName==='TEXTAREA'?HTMLTextAreaElement.prototype:HTMLInputElement.prototype;
  Object.getOwnPropertyDescriptor(proto,'value').set.call(e,${JSON.stringify(v)});
  e.dispatchEvent(new Event('input',{bubbles:true}));e.dispatchEvent(new Event('change',{bubbles:true}));return 'ok';})()`);
const click = (sel) => js(`(()=>{const e=document.querySelector(${JSON.stringify(sel)});if(!e)return 'MISSING';e.click();return 'ok';})()`);
const rec = (ids) => js(`(()=>{const o={};for(const id of ${JSON.stringify(ids)}){const e=document.getElementById(id);o[id]=e?(e.type==='checkbox'?e.checked:(e.value!==undefined&&e.tagName!=='DIV'&&e.tagName!=='SPAN'&&e.tagName!=='P'?e.value:e.textContent.trim())):'MISSING';}return o;})()`);

let phase = 'start';
try {
  // php server
  php = spawn('php', ['-S', `127.0.0.1:${PORT}`], { cwd: PROJECT, stdio: 'ignore' });
  for (let i = 0; i < 40; i++) { try { const r = await hget(BASE + '/pages/admin_registration.html'); if (r.ok) break; } catch {} await sleep(250); }

  profile = mkdtempSync(join(tmpdir(), 'bn-cdp-'));
  chrome = spawn('C:/Program Files/Google/Chrome/Application/chrome.exe', [
    '--headless=new', `--remote-debugging-port=${cdp}`, `--user-data-dir=${profile}`, '--no-first-run',
    '--hide-scrollbars', '--window-size=1280,900', 'about:blank'], { stdio: 'ignore' });
  let targets;
  for (let i = 0; i < 80; i++) { try { targets = await (await hget(`http://127.0.0.1:${cdp}/json`)).json(); if (targets.length) break; } catch {} await sleep(200); }
  ws = new WebSocket(targets.find(t => t.type === 'page').webSocketDebuggerUrl);
  await new Promise(r => ws.addEventListener('open', r));
  const reqUrl = new Map();
  ws.addEventListener('message', (ev) => {
    const m = JSON.parse(ev.data);
    if (m.id && pending.has(m.id)) { pending.get(m.id)(m); pending.delete(m.id); return; }
    const p = m.params || {};
    if (m.method === 'Page.loadEventFired') loaded = true;
    if (m.method === 'Runtime.exceptionThrown') out.consoleErrors.push(`[${phase}] exception: ` + (p.exceptionDetails.exception?.description || p.exceptionDetails.text).split('\n')[0]);
    if (m.method === 'Runtime.consoleAPICalled' && p.type === 'error') out.consoleErrors.push(`[${phase}] console.error: ` + (p.args || []).map(a => a.value ?? a.description ?? '').join(' ').slice(0, 300));
    if (m.method === 'Log.entryAdded' && p.entry.level === 'error') out.consoleErrors.push(`[${phase}] log: ${p.entry.text} ${p.entry.url || ''}`.slice(0, 300));
    if (m.method === 'Network.responseReceived' && p.response.status >= 400) out.badResponses.push(`[${phase}] ${p.response.status} ${p.response.url}`);
    if (m.method === 'Network.requestWillBeSent') reqUrl.set(p.requestId, p.request.url);
    if (m.method === 'Network.loadingFailed') out.failedRequests.push(`[${phase}] ${p.errorText} ${reqUrl.get(p.requestId) || ''}`);
    if (m.method === 'Page.javascriptDialogOpening') { out.dialogs.push(`[${phase}] ${p.type}: ${p.message}`); send('Page.handleJavaScriptDialog', { accept: true }); }
  });
  await send('Runtime.enable'); await send('Page.enable'); await send('Network.enable'); await send('Log.enable');
  await send('Emulation.setDeviceMetricsOverride', { width: 1280, height: 900, deviceScaleFactor: 1, mobile: false });

  // ---- STEP 1 ----
  phase = 'wizard';
  await nav('/pages/admin_registration.html');
  await waitFor(`!!document.getElementById('nextBtn')`);
  await setVal('fullName', 'Test Browser Chair'); // the name validator allows letters, spaces, hyphens, apostrophes only
  await setVal('email', EMAIL);
  await js(`document.getElementById('phone').focus()`);
  await send('Input.insertText', { text: '991234567' });
  await sleep(800);
  await setVal('password', 'Str0ng!Pass-2026');
  await setVal('confirmPassword', 'Str0ng!Pass-2026');
  out.steps.s1_phone = await js(`({value:document.getElementById('phone').value, err:(document.getElementById('phoneError')||{}).textContent||null, itiLoaded: typeof window.intlTelInput})`);
  await shot('bn_1_step1');
  await click('#nextBtn'); await sleep(500);
  out.steps.s1_after_next = await js(`document.querySelector('.form-step.active').dataset.step`);

  // ---- STEP 2 ----
  await setVal('groupName', '[TEST] Browser Pass Group');
  await setVal('cycleStartDate', '2027-01-01');
  await shot('bn_2_step2');
  await click('#nextBtn'); await sleep(500);
  out.steps.s2_after_next = await js(`document.querySelector('.form-step.active').dataset.step`);

  // ---- STEP 3 ----
  out.steps.s3_cards = await js(`Array.from(document.querySelectorAll('#presetCards .preset-card')).map(c=>c.dataset.preset+'|'+c.textContent.trim().slice(0,40))`);
  out.steps.s3_click = await click('#presetCards .preset-card[data-preset="money_masters"]');
  await sleep(700);
  out.steps.s3_values = await rec(['seedMoney', 'monthlyContribution', 'interestRateMonth1', 'interestRateMonth2', 'interestRateMonth3', 'interestMethod', 'maxMembers', 'seedMoneyDueDate', 'cycleStartDate', 'cycleLength']);
  out.steps.s3_rateInputs = await js(`Array.from(document.querySelectorAll('#interestRatesContainer input')).map(i=>i.id+'='+i.value)`);
  out.steps.s3_status = await js(`(document.getElementById('presetStatus')||{}).textContent||null`);
  await shot('bn_3_step3_preset');
  // continue to review (step 5)
  for (let i = 0; i < 6; i++) {
    const onReview = await js(`getComputedStyle(document.getElementById('submitBtn')).display!=='none'`);
    if (onReview) break;
    await click('#nextBtn'); await sleep(500);
    const st = await js(`document.querySelector('.form-step.active').dataset.step`);
    await shot('bn_4_step' + st);
  }
  out.steps.review_step = await js(`document.querySelector('.form-step.active').dataset.step`);
  out.steps.review_values = await rec(['exitPayoutPolicy', 'minMembershipMonths', 'overdueLoanPolicy', 'summaryAdminName', 'summaryGroupName', 'summarySeedMoney', 'summaryMonthly', 'summaryInterestRates', 'summaryInterestMethod']);
  await shot('bn_5_review');

  // ---- SUBMIT ----
  async function submitAndWait() {
    await click('#submitBtn');
    await js(`new Promise(r=>setTimeout(r,500))`);
    const t = Date.now();
    while (Date.now() - t < 60000) {
      const s = await js(`(()=>{const ip=document.getElementById('invitePanel');
        if(ip&&!ip.classList.contains('hidden'))return 'invite';
        const em=document.getElementById('errorMessage'); if(em&&!em.classList.contains('hidden')&&em.textContent.trim())return 'err:'+em.textContent.trim();
        const md=document.getElementById('errorModal'); if(md&&!md.classList.contains('hidden'))return 'modal:'+document.getElementById('errorModalMessage').textContent.trim();
        const sm=document.getElementById('successModal'); if(sm&&!sm.classList.contains('hidden'))return 'success-modal:'+document.getElementById('successModalMessage').textContent.trim();
        return null;})()`);
      if (s) return s;
      await sleep(400);
    }
    return 'timeout';
  }
  let r1 = await submitAndWait();
  out.steps.submit1 = r1;
  await shot('bn_6_after_submit1');
  if (!r1.startsWith('invite') && /Name can only contain/.test(r1)) {
    out.steps.nameFinding = 'Name "[TEST] Browser Chair" rejected by validateName (letters only). Retrying with "Test Browser Chair".';
    await js(`document.getElementById('errorMessage').classList.add('hidden')`);
    await setVal('fullName', 'Test Browser Chair');
    r1 = await submitAndWait();
    out.steps.submit2 = r1;
    await shot('bn_6b_after_submit2');
  }
  if (r1 === 'invite') {
    await waitFor(`(()=>{const c=document.getElementById('inviteCode');return c&&c.textContent.trim().length>0})()`, 20000, 'invite code').catch(() => {});
    out.steps.invite = await js(`({code:document.getElementById('inviteCode').textContent.trim(), link:document.getElementById('inviteLink').textContent.trim(), err:(document.getElementById('inviteError')||{}).textContent||'', errHidden:(document.getElementById('inviteError')||{classList:{contains:()=>true}}).classList.contains('hidden')})`);
    await shot('bn_7_invite');
    await click('#inviteContinueBtn');
    await waitFor(`(()=>{const d=document.getElementById('donePanel');return d&&!d.classList.contains('hidden')})()`, 20000, 'donePanel');
    await waitFor(`!/Checking/.test(document.getElementById('doneTrialText').textContent)`, 15000).catch(() => {});
    out.steps.doneTrial = await js(`document.getElementById('doneTrialText').textContent.trim()`);
    await shot('bn_8_done');

    // ---- STEP 2: rules via API ----
    phase = 'api';
    const mine = await js(`fetch('/api/index.php?action=groups.mine',{credentials:'same-origin'}).then(r=>r.json())`);
    out.steps.groups_mine = JSON.stringify(mine).slice(0, 600);
    const groups = (mine.data && mine.data.groups) || [];
    const g = groups.find(x => (x.groupName || x.name || '').startsWith('[TEST] Browser Pass')) || groups[0];
    const gid = g && (g.groupId || g.id);
    out.steps.groupId = gid;
    if (gid) {
      const rules = await js(`fetch('/api/index.php?action=rules.get&groupId='+encodeURIComponent(${JSON.stringify(gid)}),{credentials:'same-origin'}).then(r=>r.json())`);
      writeFileSync(join(here, 'bn_rules_get.json'), JSON.stringify(rules, null, 2));
      const R = rules.data || {};
      const expect = {
        seedMoneyAmount: 1000000, loanInterestRateMonth1: 15, loanInterestRateMonth2: 15, loanInterestRateMonth3: 15,
        loanInterestCalculationMethod: 'reduced_balance', loanTermBandThreshold: 500000, loanTermBandLowerMaxMonths: 2,
        loanTermBandUpperMaxMonths: 3, exitPayoutPolicy: 'principal_only', overdueLoanPolicy: 'rollover',
        minMembershipMonths: 6, loanMaxSavingsMultiple: 1,
      };
      out.steps.rulesCompare = {};
      for (const [k, v] of Object.entries(expect)) {
        const got = R[k];
        const ok = typeof v === 'number' ? Number(got) === v : got === v;
        out.steps.rulesCompare[k] = `${ok ? 'OK' : 'DIFF'} expected=${v} got=${got}`;
      }
    }

    // ---- STEP 3: platform page as non-admin ----
    phase = 'platform403';
    await nav('/pages/platform_groups.html');
    await sleep(2500);
    out.steps.platform = await js(`(()=>{const n=document.querySelector('.pg-notice:not(.hidden)');const tw=document.getElementById('tableWrap');
      return {notice:n?n.textContent.trim():null, tableWrapHidden: tw?tw.classList.contains('hidden'):'n/a', rows: document.querySelectorAll('#groupsTable tbody tr').length, url: location.pathname};})()`);
    await shot('bn_9_platform_403');
  }

  // ---- STEP 4: 375px ----
  phase = 'mobile';
  await send('Network.clearBrowserCookies');
  await send('Emulation.setDeviceMetricsOverride', { width: 375, height: 812, deviceScaleFactor: 1, mobile: true });
  out.steps.mobile = {};
  await nav('/pages/admin_registration.html');
  out.steps.mobile.registration = await js(`({scrollWidth:document.documentElement.scrollWidth, innerWidth:innerWidth})`);
  await shot('bn_10_mobile_registration');
  // step 3 with preset at 375
  await setVal('fullName', 'Mobile Check'); await setVal('email', 'mobile_check@example.invalid');
  await js(`document.getElementById('phone').focus()`); await send('Input.insertText', { text: '991234567' });
  await setVal('password', 'Str0ng!Pass-2026'); await setVal('confirmPassword', 'Str0ng!Pass-2026');
  for (let n = 1; n <= 4; n++) {
    await click('#nextBtn'); await sleep(400);
    if (n === 1) { await setVal('groupName', 'x'); await setVal('cycleStartDate', '2027-01-01'); }
    if (n === 2) await click('#presetCards .preset-card[data-preset="money_masters"]');
  }
  out.steps.mobile.registrationStepNow = await js(`document.querySelector('.form-step.active').dataset.step`);
  out.steps.mobile.registrationWizardWidth = await js(`document.documentElement.scrollWidth`);
  await shot('bn_11_mobile_wizard_late');
  await nav('/pages/platform_groups.html'); await sleep(1500);
  out.steps.mobile.platform = await js(`({scrollWidth:document.documentElement.scrollWidth, url:location.pathname, text:document.body.innerText.slice(0,200)})`);
  await shot('bn_12_mobile_platform');
} catch (e) {
  out.fatal = String(e.stack || e);
  try { await shot('bn_error'); } catch {}
} finally {
  killAll();
  // Remove the rows this run created (the chair, its group and children) via the ledger cleanup.
  const c = spawnSync('php', [join(PROJECT, 'tests', 'browser', 'cleanup_rows.php'), EMAIL], { encoding: 'utf8' });
  out.cleanup = (c.stdout || '').trim() || (c.stderr || '').trim();
  console.log(JSON.stringify(out, null, 1));
  const failed = !!out.fatal || out.consoleErrors.length > 0 || !/left: 0/.test(out.cleanup || '');
  process.exit(failed ? 1 : 0);
}
