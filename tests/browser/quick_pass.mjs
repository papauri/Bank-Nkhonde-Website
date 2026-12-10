// Bank Nkhonde QUICK pass (a few minutes, not the 15-45 of full_pass.mjs): node tests/browser/quick_pass.mjs
//   --only=chair,member,visitor     run only these roles
//   --pages=manage_loans,user_dashboard   run only these pages (file name without .html; index / login for the visitor)
// One fixture group with sample data is built straight in the TEST DB (tests/browser/quick_fixture.php), then every
// page below is opened at 1280x900 and 360x800 as chair / member / visitor. Per page: no console errors, no 5xx API
// call, no sideways scroll, nothing cut off (the mobile_pass PROBE), a screenshot in %TEMP%\bn-quick-pass. Then the
// TARGETED list. TEST DB only; no mail can leave (mail sink); the fixture users are always removed in a finally.
// Exit code 1 on any FAIL. It does NOT cover sign-up, invites, password reset, uploads: that is full_pass.mjs.
import { spawnSync } from 'node:child_process';
import { join } from 'node:path';
import * as H from './harness.mjs';

const { PROJECT, BASE, PROBE, SHOTS, sleep } = H;

// ============================ EDIT HERE: pages and targeted checks ============================
const CHAIR_PAGES = ['admin_dashboard', 'manage_payments', 'manage_loans', 'manage_members', 'activity', 'financial_reports', 'settings'];
const MEMBER_PAGES = ['user_dashboard', 'user_analytics', 'loan_payments', 'activity'];
const VISITOR_PAGES = ['index', 'login'];
const VIEWPORTS = [{ w: 1280, h: 900, mobile: false }, { w: 360, h: 800, mobile: true }];

// A check is a JS expression run in the page after it settled; it returns true or { ok, detail }.
const TARGETED = [
  { role: 'chair', page: 'manage_loans', vp: 1280, name: 'loans table fits its box at 1280', expr: `(() => {
      const t = document.getElementById('loansTable'); if (!t) return { ok: false, detail: 'no #loansTable' };
      const b = t.closest('.table-container') || t.parentElement;
      return { ok: b.scrollWidth <= b.clientWidth + 1, detail: 'scrollWidth ' + b.scrollWidth + ' / clientWidth ' + b.clientWidth };
    })()` },
  { role: 'member', page: 'user_dashboard', vp: 1280, name: 'pool card shows ESTIMATE or is hidden', expr: `(() => {
      const c = document.getElementById('poolCard'); if (!c) return { ok: false, detail: 'no #poolCard' };
      const shown = !c.hidden && getComputedStyle(c).display !== 'none';
      const stamp = (document.getElementById('poolCardStamp')?.textContent || '').trim();
      return { ok: !shown || /estimate/i.test(stamp), detail: shown ? 'shown, stamp "' + stamp + '"' : 'hidden' };
    })()` },
  { role: 'chair', page: 'manage_payments', vp: 1280, name: 'payments "at a glance" renders', expr: `(() => {
      const s = document.getElementById('accountantSummary'); if (!s) return { ok: false, detail: 'no #accountantSummary' };
      const shown = getComputedStyle(s).display !== 'none' && s.getBoundingClientRect().height > 0;
      return { ok: shown && s.textContent.trim().length > 20, detail: shown ? 'text ' + s.textContent.trim().length + ' chars' : 'not displayed' };
    })()` },
  { role: 'chair', page: 'manage_payments', vp: 1280, name: 'payments follow-up table has the overdue member', expr: `(() => {
      const w = document.getElementById('acctFollowups'); const box = document.getElementById('followupsBox');
      if (!w || !box) return { ok: false, detail: 'no follow-up block' };
      const rows = box.querySelectorAll('tbody tr').length;
      return { ok: !w.hidden && rows >= 1, detail: (w.hidden ? 'hidden' : 'shown') + ', ' + rows + ' row(s)' };
    })()` },
  // Owner 2026-12-11: on a phone the opened Detail split was squeezed beside the label, words broken letter by letter.
  ...[360, 1280].map((vp) => ({ role: 'chair', page: 'manage_payments', vp, name: 'follow-up Detail reads in full at ' + vp, expr: `(() => {
      const box = document.getElementById('followupsBox');
      const btn = box && [...box.querySelectorAll('tbody tr button')].find(b => b.textContent.trim() === 'Detail');
      if (!btn) return { ok: false, detail: 'no Detail button' };
      btn.click();
      const d = btn.closest('tr').querySelector('.cell-detail'); const td = d && d.closest('td');
      if (!d || d.hidden) return { ok: false, detail: 'detail did not open' };
      const dw = d.getBoundingClientRect().width, tw = td.getBoundingClientRect().width;
      const items = [...d.querySelectorAll('.followup-detail-item > span:first-child')];
      const narrow = items.filter(s => s.getBoundingClientRect().width < 90).map(s => s.textContent.slice(0, 20));
      const cut = getComputedStyle(td).overflow === 'hidden' && td.scrollHeight > td.clientHeight + 1;
      btn.click();
      return { ok: (${vp} > 768 || dw >= tw * 0.9) && narrow.length === 0 && !cut,
        detail: 'detail ' + Math.round(dw) + ' / cell ' + Math.round(tw) + ' px; narrow: ' + (narrow.join(' | ') || 'none') + '; cut: ' + cut };
    })()` })),
];
// ==============================================================================================

const args = Object.fromEntries(process.argv.slice(2).filter(a => a.startsWith('--')).map(a => { const [k, v] = a.slice(2).split('='); return [k, v ?? '1']; }));
const onlyRoles = args.only ? args.only.split(',') : ['chair', 'member', 'visitor'];
const onlyPages = args.pages ? args.pages.split(',') : null;
const wantPage = (p) => !onlyPages || onlyPages.includes(p);

const t0 = Date.now();
const rand = () => Math.random().toString(36).slice(2, 10);
const CHAIR = `test_bp_${rand()}@example.invalid`;
const MEMBER = `test_bp_${rand()}@example.invalid`;

const results = [];
const record = (area, name, pass, detail = '') => {
  results.push({ area, name, pass: !!pass, detail });
  console.log(`${pass ? 'PASS' : 'FAIL'}  [${area}] ${name}${detail ? '  -> ' + String(detail).slice(0, 260) : ''}`);
};
async function step(area, name, fn) {
  try { const r = await fn(); record(area, name, r.ok, r.detail); }
  catch (e) { record(area, name, false, String(e.message || e).split('\n')[0]); }
}

function cleanup() {
  let left = 0, ran = 0;
  for (const email of [MEMBER, CHAIR]) { // member first, then the chair (and its group)
    const r = spawnSync('php', [join(PROJECT, 'tests', 'browser', 'cleanup_rows.php'), email], { cwd: PROJECT, encoding: 'utf8' });
    const m = /left: (\d+)/.exec(r.stdout || '');
    if (m) { left += +m[1]; ran++; } else { left += 1; console.log(`cleanup ${email}: ${(r.stderr || r.stdout || 'no output').trim().slice(0, 200)}`); }
  }
  return left;
}

async function login(tab, who) {
  await tab.nav('/login.html');
  await tab.waitFor(`!!document.getElementById('loginBtn')`, 20000, 'login form');
  await tab.setVal('email', who.email); await tab.setVal('password', who.pw);
  await tab.click('#loginBtn');
  await tab.waitFor(`!location.pathname.endsWith('login.html')`, 30000, 'left login');
  await tab.settle();
}

/** One role: every page at every viewport, then the targeted checks for that page+viewport. */
async function sweep(role, tab, pages, gid) {
  for (const vp of VIEWPORTS) {
    await tab.emulate(vp.w, vp.h, vp.mobile);
    for (const page of pages) {
      const file = role === 'visitor' ? `${page}.html` : `pages/${page}.html`;
      const url = role === 'visitor' ? `/${file}` : `/${file}?groupId=${gid}`;
      const area = `${role} ${vp.w}`;
      tab.clearEvents();
      await step(area, `${page}: loads clean, no sideways scroll, nothing cut off`, async () => {
        await tab.nav(url);
        const settled = await tab.settle();
        const r = await tab.js(PROBE);
        const at = await tab.js('location.pathname');
        try { await tab.shot(`${role}_${page}_${vp.w}`); } catch {}
        const problems = [];
        if (!at.endsWith(`/${page}.html`) && !(page === 'index' && at === '/')) problems.push(`ended on ${at}`);
        if (!settled) problems.push('loader still showing');
        if (tab.errors.length) problems.push('console: ' + [...new Set(tab.errors)].slice(0, 3).join(' | '));
        if (tab.bad.length) problems.push('HTTP 5xx: ' + [...new Set(tab.bad)].slice(0, 3).join(', '));
        if (tab.failed.length) problems.push('request failed: ' + [...new Set(tab.failed)].slice(0, 3).join(', '));
        if (r.sw > r.vw + 1) problems.push(`sideways scroll ${r.sw}/${r.vw}`);
        if (r.sticking.length) problems.push('STICKING ' + r.sticking.join(', '));
        if (r.clipped.length) problems.push('CLIPPED ' + r.clipped.join(', '));
        return { ok: problems.length === 0, detail: problems.join('; ') || `sw=${r.sw}/${r.vw}` };
      });
      for (const t of TARGETED.filter(t => t.role === role && t.page === page && t.vp === vp.w)) {
        await step('targeted', `${t.name} (${role} ${page} ${vp.w})`, async () => {
          const r = await tab.js(t.expr);
          return typeof r === 'object' && r !== null ? r : { ok: !!r };
        });
      }
    }
  }
}

let fx;
try {
  const needFixture = onlyRoles.includes('chair') || onlyRoles.includes('member');
  const info = await H.start();
  record('0', 'server up, mail sink active', true, info);

  if (needFixture) {
    const r = spawnSync('php', [join(PROJECT, 'tests', 'browser', 'quick_fixture.php'), CHAIR, MEMBER], { cwd: PROJECT, encoding: 'utf8' });
    if (r.status !== 0) throw new Error('fixture failed: ' + (r.stderr || r.stdout || '').trim().slice(0, 300));
    fx = JSON.parse(r.stdout.trim().split('\n').pop());
    record('0', 'fixture built (group + chair + member + data)', true, `${((Date.now() - t0) / 1000).toFixed(0)}s so far`);
  }

  if (onlyRoles.includes('chair')) {
    const tab = await H.newTab('chair', await H.newContext());
    await login(tab, fx.chair);
    await sweep('chair', tab, CHAIR_PAGES.filter(wantPage), fx.groupId);
    await tab.close();
  }
  if (onlyRoles.includes('member')) {
    const tab = await H.newTab('member', await H.newContext());
    await login(tab, fx.member);
    await sweep('member', tab, MEMBER_PAGES.filter(wantPage), fx.groupId);
    await tab.close();
  }
  if (onlyRoles.includes('visitor')) {
    const tab = await H.newTab('visitor', await H.newContext());
    await sweep('visitor', tab, VISITOR_PAGES.filter(wantPage), null);
    await tab.close();
  }
} catch (e) {
  record('fatal', 'run aborted', false, String(e.message || e).split('\n')[0]);
} finally {
  H.killAll();
  const left = cleanup();
  const fails = results.filter(r => !r.pass);
  const secs = Math.round((Date.now() - t0) / 1000);
  console.log('\n---- summary ----');
  for (const f of fails) console.log(`FAIL  [${f.area}] ${f.name}  -> ${f.detail}`);
  console.log(`test_bp_ users left in DB: ${left}`);
  console.log(`${fails.length ? 'FAIL' : 'PASS'}: ${results.length - fails.length}/${results.length} checks passed, runtime ${Math.floor(secs / 60)}m${String(secs % 60).padStart(2, '0')}s, screenshots in ${SHOTS}`);
  process.exitCode = fails.length || left ? 1 : 0;
}
