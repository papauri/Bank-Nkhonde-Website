// Browser flows for the accounting download panel and (task 10) the sheet / members screens.
// NOT run on its own: tests/browser/full_pass.mjs imports runSheetFlows() and calls it after its own flows, before
// its cleanup, reusing its PHP server (mail sink), Chrome, Tab class, step() and the users it already created.
// TEST DB only; nothing is sent. Downloaded files go to a temp dir under the full-pass screenshot folder.
//
// ctx (built by full_pass.mjs):
//   step(flow, name, fn)   one recorded check (same helper full_pass uses)
//   main                   the chair's Tab (signed in, group created), 1280x900
//   newTab(label, ctxId, w, h, mobile), newContext(), bsend(method, params)   Chrome helpers
//   login(tab, email, pw)  fills login.html and clicks sign-in
//   setPhase(name)         tags console errors with the running flow
//   sleep(ms)
//   gid                    the fixture group id ('[TEST] Full Pass Group')
//   chair {email, pw}, member {email, pw}   the users full_pass already made (member's password is the reset one)
//   here                   temp folder for downloads and screenshots
//   project                absolute project path
import { spawnSync } from 'node:child_process';
import { mkdirSync, readdirSync, readFileSync, rmSync } from 'node:fs';
import { join } from 'node:path';

const PANEL_ID = '#accountingDownload';

/** Wait for ONE finished file to appear in dir; returns its full path. */
async function waitForFile(ctx, dir, ms = 20000) {
  const t = Date.now();
  while (Date.now() - t < ms) {
    const done = readdirSync(dir).filter(f => !/\.(crdownload|tmp)$/i.test(f));
    if (done.length) { await ctx.sleep(300); return join(dir, done[0]); }
    await ctx.sleep(250);
  }
  throw new Error('no file arrived in ' + dir);
}

/** Point Chrome's downloads for one browser context (undefined = the default one) at a fresh dir; returns the dir. */
async function freshDownloadDir(ctx, ctxId, name) {
  const dir = join(ctx.here, 'downloads', name);
  mkdirSync(dir, { recursive: true });
  for (const f of readdirSync(dir)) { try { rmSync(join(dir, f), { force: true }); } catch {} }
  const r = await ctx.bsend('Browser.setDownloadBehavior', { behavior: 'allow', downloadPath: dir, ...(ctxId ? { browserContextId: ctxId } : {}) });
  if (r.error) throw new Error('setDownloadBehavior: ' + JSON.stringify(r.error));
  return dir;
}

function readWorkbook(ctx, file) {
  const r = spawnSync('php', [join(ctx.project, 'tests', 'browser', 'read_xlsx.php'), file], { encoding: 'utf8' });
  if (r.status !== 0) throw new Error('read_xlsx: ' + ((r.stderr || r.stdout || '').trim().slice(0, 200)));
  return JSON.parse(r.stdout);
}

/** Change a filter and prove the panel asked for a fresh preview (not just text left from page load). */
async function previewAfterChange(tab, change) {
  const count = () => tab.js(`performance.getEntriesByType('resource').filter(e=>/exports\.preview/.test(e.name)).length`);
  const before = await count();
  await change();
  await tab.waitFor(`performance.getEntriesByType('resource').filter(e=>/exports\.preview/.test(e.name)).length>${before}`, 20000, 'new exports.preview request');
  await tab.waitFor(`/will be included/.test(document.getElementById('acctPreview').textContent)`, 20000, 'preview "will be included" text');
  const t = await tab.text('#acctPreview'); const err = await tab.text('#acctError');
  return { ok: t.length > 0 && !err, detail: `preview="${t.slice(0, 80)}"; error="${err || ''}"` };
}

const sheetNames = (wb) => wb.sheets.map(s => s.name);

/** Panel visible, and at 375px nothing in it sticks out and the page does not scroll sideways. */
async function checkNarrow(tab) {
  await tab.emulate(375, 812, true);
  await tab.nav(tab.currentPath);
  await tab.waitFor(tab.visible(PANEL_ID) + ` && !!document.getElementById('acctDownloadXlsx')`, 20000, 'panel at 375px');
  const info = await tab.js(`(()=>{
    const p=document.querySelector(${JSON.stringify(PANEL_ID)}), pr=p.getBoundingClientRect();
    const out=[...p.querySelectorAll('input,select,button,textarea')].filter(e=>{const r=e.getBoundingClientRect();return r.width>0&&r.right>375.5;}).map(e=>e.id||e.name||e.tagName);
    return {scrollWidth:document.documentElement.scrollWidth, panelRight:Math.round(pr.right), overflowing:out};
  })()`);
  await tab.shot('11_panel_375');
  await tab.emulate(1280, 900, false);
  return { ok: info.scrollWidth <= 375 && info.panelRight <= 376 && info.overflowing.length === 0, detail: JSON.stringify(info) };
}

async function downloadsFlow(ctx) {
  const { step, main } = ctx;
  ctx.setPhase('sheet-downloads');
  const api = (tab, action, body) => tab.js(`fetch('/api/index.php?action=${action}',{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/json'},body:JSON.stringify(${JSON.stringify(body)})}).then(async r=>({status:r.status,body:await r.text()}))`);

  // A fresh browser context signed in as the member (the full_pass member tab is a separate, unrelated session).
  const mctx = await ctx.newContext();
  const mem = await ctx.newTab('member-dl', mctx, 1280, 900, false);
  let memberUid = null;
  await step('downloads', 'member signs in (fresh context)', async () => {
    await ctx.login(mem, ctx.member.email, ctx.member.pw);
    await mem.waitFor(`!/login\\.html/.test(location.pathname)`, 20000, 'leave login');
    await ctx.sleep(1500);
    const s = await mem.js(`fetch('/api/index.php?action=session',{credentials:'same-origin'}).then(r=>r.json())`);
    const u = s.data || s;
    memberUid = u.uid || (u.user && u.user.uid) || null;
    return { ok: !!memberUid, detail: memberUid ? 'uid found' : 'no uid in session: ' + JSON.stringify(Object.keys(u)) };
  });

  // Rows to download: one seed-money payment for the member (recorded by the chair on their behalf) and one for the chair.
  await step('downloads', 'fixture: chair records one payment for the member and one for self', async () => {
    const base = { groupId: ctx.gid, paymentType: 'seed_money', paymentMethod: 'cash', amount: '100.00' };
    const a = await api(main, 'payments.record', { ...base, targetUid: memberUid });
    const b = await api(main, 'payments.record', base);
    return { ok: a.status === 201 && b.status === 201, detail: `member=${a.status} ${a.status === 201 ? '' : a.body.slice(0, 120)}; chair=${b.status} ${b.status === 201 ? '' : b.body.slice(0, 120)}` };
  });

  // ---- admin (chair): financial_reports.html ----
  let adminWb = null;
  await step('downloads', 'chair: Accounting download panel is on Financial Reports', async () => {
    await main.nav('/pages/financial_reports.html');
    main.currentPath = '/pages/financial_reports.html';
    await main.waitFor(main.visible(PANEL_ID) + ` && !!document.getElementById('acctDownloadXlsx')`, 30000, 'panel controls');
    const has = await main.js(`['acctFrom','acctTo','acctCycle','acctUid','acctPreview','acctDownloadXlsx','acctDownloadCsv','acctError'].filter(id=>!document.getElementById(id))`);
    await main.shot('11_admin_panel');
    return { ok: has.length === 0, detail: has.length ? 'missing ids: ' + has.join(',') : '' };
  });
  await step('downloads', 'chair: Excel download has a Members sheet and rows for both people', async () => {
    const dir = await freshDownloadDir(ctx, undefined, 'admin');
    await main.click('#acctDownloadXlsx');
    const file = await waitForFile(ctx, dir);
    adminWb = readWorkbook(ctx, file);
    const contrib = adminWb.sheets.find(s => s.name === 'Contributions');
    const uids = contrib ? contrib.uids : [];
    return { ok: /\.xlsx$/i.test(file) && sheetNames(adminWb).includes('Members') && !!contrib && contrib.rows >= 2 && uids.length >= 2 && uids.includes(memberUid),
      detail: `sheets=${sheetNames(adminWb).join('|')}; contributions rows=${contrib ? contrib.rows : '-'}; people=${uids.length}` };
  });
  await step('downloads', 'chair: preview shows text after a filter change', async () => {
    const r = await previewAfterChange(main, async () => {
      await main.setVal('acctFrom', '2000-01-01');
      await main.js(`(()=>{const c=document.querySelector('input[name="acctStatus"]');if(c){c.checked=!c.checked;c.dispatchEvent(new Event('change',{bubbles:true}));}})()`);
    });
    await main.shot('11_admin_preview');
    return r;
  });
  await step('downloads', 'chair: panel fits at 375px', () => checkNarrow(main));

  // ---- member: user_analytics.html ----
  await step('downloads', 'member: Accounting download panel is on My Analytics, no member picker', async () => {
    await mem.nav('/pages/user_analytics.html');
    mem.currentPath = '/pages/user_analytics.html';
    await mem.waitFor(mem.visible(PANEL_ID) + ` && !!document.getElementById('acctDownloadXlsx')`, 30000, 'panel controls');
    const info = await mem.js(`({picker:!!document.getElementById('acctUid'), missing:['acctFrom','acctTo','acctCycle','acctPreview','acctDownloadXlsx','acctDownloadCsv','acctError'].filter(id=>!document.getElementById(id))})`);
    await mem.shot('11_member_panel');
    return { ok: !info.picker && info.missing.length === 0, detail: `memberPicker=${info.picker}; missing=${info.missing.join(',')}` };
  });
  await step('downloads', 'member: Excel download has no Members sheet and only own rows', async () => {
    const dir = await freshDownloadDir(ctx, mctx, 'member');
    await mem.click('#acctDownloadXlsx');
    const file = await waitForFile(ctx, dir);
    const wb = readWorkbook(ctx, file);
    const names = sheetNames(wb);
    const foreign = wb.sheets.flatMap(s => s.uids).filter(u => u !== memberUid);
    const contrib = wb.sheets.find(s => s.name === 'Contributions');
    return { ok: !names.includes('Members') && !!contrib && contrib.rows >= 1 && foreign.length === 0 && wb.sheets.every(s => s.members.length <= 1),
      detail: `sheets=${names.join('|')}; contributions rows=${contrib ? contrib.rows : '-'}; otherPeopleUids=${foreign.length}` };
  });
  await step('downloads', 'member: CSV download is sectioned text with no Members section', async () => {
    const dir = await freshDownloadDir(ctx, mctx, 'member-csv');
    await mem.click('#acctDownloadCsv');
    const file = await waitForFile(ctx, dir);
    const lines = readFileSync(file, 'utf8').replace(/^\uFEFF/, '').split(/\r?\n/);
    const hasMembers = lines.some(l => l.replace(/^"|"$/g, '') === 'Members');
    return { ok: /\.csv$/i.test(file) && lines[0].replace(/^"|"$/g, '') === 'Summary' && !hasMembers && !lines.some(l => l.includes(ctx.chair.email)), detail: `first line="${lines[0]}"; membersSection=${hasMembers}` };
  });
  await step('downloads', 'member: preview shows text after a filter change', async () => {
    return previewAfterChange(mem, () => mem.setVal('acctFrom', '2000-01-01'));
  });
  await step('downloads', 'member: panel fits at 375px', () => checkNarrow(mem));
}

export async function runSheetFlows(ctx) {
  await downloadsFlow(ctx);

  // ======== TASK 10 appends its flows here: ========
  // await sheetFlow(ctx);    // flow "sheet"   (contribution sheet grid)
  // await membersFlow(ctx);  // flow "members" (members screen)
  // =================================================
}
