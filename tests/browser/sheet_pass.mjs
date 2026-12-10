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
  // C2: the chair is the group's only admin, so both records count at once (the chair's own is selfApproved).
  const waits = (r) => { try { return JSON.parse(r.body).data.awaitingApproval; } catch { return 'n/a'; } };
  await step('downloads', 'fixture: chair records one payment for the member and one for self; both count at once', async () => {
    const base = { groupId: ctx.gid, paymentType: 'seed_money', paymentMethod: 'cash', amount: '100.00' };
    const a = await api(main, 'payments.record', { ...base, targetUid: memberUid });
    const b = await api(main, 'payments.record', base);
    return { ok: a.status === 201 && b.status === 201 && waits(a) === false && waits(b) === false,
      detail: `member=${a.status} awaiting=${waits(a)} ${a.status === 201 ? '' : a.body.slice(0, 120)}; chair=${b.status} awaiting=${waits(b)} ${b.status === 201 ? '' : b.body.slice(0, 120)}` };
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

  // A PENDING row the real way (C2): the member's own upload waits for an admin. The sheet's pending list and the
  // share-out fixture use it. Made after the export checks so their row counts are unchanged.
  await step('downloads', 'fixture: the member uploads 100.00 more seed money -> waits for approval', async () => {
    const r = await api(mem, 'payments.record', { groupId: ctx.gid, paymentType: 'seed_money', paymentMethod: 'cash', amount: '100.00' });
    return { ok: r.status === 201 && waits(r) === true, detail: `status=${r.status} awaiting=${waits(r)} ${r.status === 201 ? '' : r.body.slice(0, 160)}` };
  });
}

// ---------------------------------------------------------------------------------------------------------------
// Task 10: the admin Sheet view (pages/group_sheet.html). Keys go through CDP Input.dispatchKeyEvent so the grid's
// real keyboard handlers run; a paste is a real ClipboardEvent on the focused cell.
// ---------------------------------------------------------------------------------------------------------------
const SHEET_PAGE = '/pages/group_sheet.html';
const CYCLE_YEAR = String(new Date().getFullYear() + 1); // full_pass makes the group with cycleStartDate = 1 January next year (CYCLE_START)
const MONTHLY_DUE = '5000.00';        // set by the fixture below (the preset has no monthly contribution)
const CHAIR_NAME = 'Test Browser Chair', MEMBER_NAME = 'Test Browser Member';
const CP = '#gsPanelContrib', MP = '#gsPanelMembers';

const KEYS = { ArrowRight: 39, ArrowLeft: 37, ArrowUp: 38, ArrowDown: 40, Enter: 13, Escape: 27 };
async function press(ctx, tab, key, modifiers = 0) {
  let p;
  if (KEYS[key]) p = { key, code: key, windowsVirtualKeyCode: KEYS[key], nativeVirtualKeyCode: KEYS[key] };
  else {
    const vk = key.toUpperCase().charCodeAt(0);
    p = { key, code: /\d/.test(key) ? 'Digit' + key : 'Key' + key.toUpperCase(), windowsVirtualKeyCode: vk, nativeVirtualKeyCode: vk };
  }
  const printable = !KEYS[key] && !modifiers;
  await tab.send('Input.dispatchKeyEvent', { type: printable ? 'keyDown' : 'rawKeyDown', modifiers, ...p, ...(printable ? { text: key } : {}) });
  await tab.send('Input.dispatchKeyEvent', { type: 'keyUp', modifiers, ...p });
  await ctx.sleep(120);
}
/** Type into the selected cell: the first key starts the editor, the rest is inserted; returns the editor's value. */
async function typeCell(ctx, tab, text) {
  await press(ctx, tab, text[0]);
  if (text.length > 1) await tab.send('Input.insertText', { text: text.slice(1) });
  await ctx.sleep(100);
  return tab.js(`(()=>{const e=document.querySelector('.bnsg-editor');return e?e.value:null})()`);
}
const cellText = (tab, panel, r, c) => tab.js(`(()=>{const t=document.querySelector(${JSON.stringify(panel)}+' td.bnsg-cell[data-r="${r}"][data-c="${c}"]');return t?t.textContent:null})()`);
const colIndex = (tab, panel, key) => tab.js(`[...document.querySelectorAll(${JSON.stringify(panel)}+' thead tr:first-child th')].findIndex(th=>th.dataset.key===${JSON.stringify(key)})`);
const rowIndex = (tab, panel, name) => tab.js(`[...document.querySelectorAll(${JSON.stringify(panel)}+' tbody td.bnsg-cell[data-c="0"]')].findIndex(td=>td.textContent.startsWith(${JSON.stringify(name)}))`);
const unsavedText = (tab, panel) => tab.text(panel + ' .bnsg-count');
const saveCalls = (tab, action) => tab.js(`performance.getEntriesByType('resource').filter(e=>/action=${action}\\b/.test(e.name)).length`);

/** View only off for one panel's grid (the toggle is per grid). */
async function editingOn(tab, panel) {
  return tab.js(`(()=>{const b=document.querySelector(${JSON.stringify(panel)}+' .bnsg-toggle input');if(!b)return 'MISSING';if(b.checked)b.click();return b.checked?'still on':'ok';})()`);
}

/** At 375px: no page-level sideways scroll, and the grid scrolls inside its own box. */
async function narrowCheck(tab, panel) {
  return tab.js(`(()=>{const s=document.querySelector(${JSON.stringify(panel)}+' .bnsg-scroll');const r=s?s.getBoundingClientRect():null;
    return {scrollWidth:document.documentElement.scrollWidth, gridScrolls:!!s&&s.scrollWidth>s.clientWidth, gridRight:r?Math.round(r.right):null};})()`);
}

async function pendingMonthly(tab, gid, uids) {
  const r = await tab.js(`fetch('/api/index.php?action=payments.list&groupId='+encodeURIComponent(${JSON.stringify(gid)})+'&year=${CYCLE_YEAR}',{credentials:'same-origin'}).then(r=>r.json())`);
  const list = (r && r.data && r.data.payments) || [];
  return list.filter(p => p.paymentType === 'monthly_contribution' && p.approvalStatus === 'pending' && uids.includes(p.uid)).length;
}

async function countedMonthly(tab, gid, uids) {
  const r = await tab.js(`fetch('/api/index.php?action=payments.list&groupId='+encodeURIComponent(${JSON.stringify(gid)})+'&year=${CYCLE_YEAR}',{credentials:'same-origin'}).then(r=>r.json())`);
  const list = (r && r.data && r.data.payments) || [];
  return list.filter(p => p.paymentType === 'monthly_contribution' && ['approved', 'completed'].includes(p.approvalStatus) && uids.includes(p.uid)).length;
}

async function openSheet(tab, year) {
  await tab.nav(SHEET_PAGE);
  await tab.waitFor(`!!document.querySelector('${CP} .bnsg-table tbody td.bnsg-cell')`, 30000, 'contributions grid');
  if (year) {
    await tab.setVal('gsYear', year);
    await tab.waitFor(`(()=>{const t=document.querySelector('${CP} tbody td.bnsg-cell[data-r="0"][data-c="2"]');return !!t&&/^(Due|Owes|Paid|Pending)/.test(t.textContent)&&!/Not owed/.test(t.textContent);})()`, 20000, 'year ' + year + ' loaded');
  }
}

async function sheetFlow(ctx) {
  const { step, main } = ctx;
  ctx.setPhase('sheet-grid');
  const api = (action, body) => main.js(`fetch('/api/index.php?action=${action}',{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/json'},body:JSON.stringify(${JSON.stringify(body)})}).then(async r=>({status:r.status,body:await r.text()}))`);
  let uids = {};

  await step('sheet', 'fixture: monthly contribution of 5000.00 set through rules.update', async () => {
    const r = await api('rules.update', { groupId: ctx.gid, monthlyContributionRequired: true, monthlyContributionAmount: MONTHLY_DUE });
    return { ok: r.status === 200, detail: `rules.update=${r.status} ${r.status === 200 ? '' : r.body.slice(0, 200)}` };
  });
  await step('sheet', `fixture: ${CYCLE_YEAR} January-April cells editable for both people; a validate row is accepted`, async () => {
    const g = await main.js(`fetch('/api/index.php?action=sheet.contributions&groupId='+encodeURIComponent(${JSON.stringify(ctx.gid)})+'&year=${CYCLE_YEAR}',{credentials:'same-origin'}).then(r=>r.json())`);
    const rows = (g.data && g.data.rows) || [];
    for (const r of rows) { if (r.fullName === CHAIR_NAME) uids.chair = r.uid; if (r.fullName === MEMBER_NAME) uids.member = r.uid; }
    const months = ['January', 'February', 'March', 'April'];
    const locked = rows.flatMap(r => months.filter(m => !(r.cells[m] && r.cells[m].editable)).map(m => `${r.fullName}/${m}:${r.cells[m] && r.cells[m].lockReason}`));
    const v = await api('sheet.saveContributions', { groupId: ctx.gid, mode: 'validate', idempotencyKey: '00000000-0000-4000-8000-000000000001', paymentMethod: 'cash',
      changes: [{ uid: uids.chair, paymentType: 'monthly_contribution', year: Number(CYCLE_YEAR), month: 'January', amount: MONTHLY_DUE }] });
    const vb = JSON.parse(v.body); const row = vb.data && vb.data.rows && vb.data.rows[0];
    return { ok: rows.length === 2 && !!uids.chair && !!uids.member && locked.length === 0 && v.status === 200 && row && row.status === 'ok' && vb.data.saved === false,
      detail: `rows=${rows.length}; locked=${locked.join(',') || 'none'}; validate=${v.status} ${row ? row.status + ' ' + (row.reason || '') : v.body.slice(0, 160)}` };
  });

  let jan = -1, chairR = -1, memberR = -1;
  await step('sheet', 'Sheet view opens from the nav; cells show status words; locked seed cells link to Payments', async () => {
    await main.nav('/pages/admin_dashboard.html');
    await main.waitFor(`!!document.querySelector('a[href$="group_sheet.html"]')`, 20000, 'nav item');
    const navLabel = await main.js(`document.querySelector('a[href$="group_sheet.html"]').textContent.trim()`);
    await openSheet(main, CYCLE_YEAR);
    jan = await colIndex(main, CP, 'January'); chairR = await rowIndex(main, CP, CHAIR_NAME); memberR = await rowIndex(main, CP, MEMBER_NAME);
    const seed = await colIndex(main, CP, 'seed_money');
    const info = await main.js(`(()=>{const a=[...document.querySelectorAll('#gsPendingList a')];return {links:a.length, hrefOk:a.every(x=>/manage_payments\\.html\\?groupId=.+&tab=pending&paymentId=.+/.test(x.getAttribute('href'))), helps:document.querySelectorAll('${CP} thead .bnsg-help').length, cols:document.querySelectorAll('${CP} thead tr:first-child th').length, figureHelps:document.querySelectorAll('#gsFigures .gs-help').length}})()`);
    const seedText = await cellText(main, CP, chairR, seed); const janText = await cellText(main, CP, chairR, jan);
    const memberSeed = await cellText(main, CP, memberR, seed);
    await main.shot('10_sheet_loaded');
    // C2: the chair's own seed counted at once (only admin); the member's own upload waits and is in the pending list.
    const ok = /Sheet view/.test(navLabel) && chairR === 0 && memberR === 1 && jan > 0 && /^Paid 100\.00/.test(seedText) && /^Pending \d/.test(memberSeed)
      && janText === 'Due 5,000.00' && info.links >= 1 && info.hrefOk && info.helps === info.cols - 0 && info.figureHelps === 2;
    return { ok, detail: `nav="${navLabel}"; rows chair=${chairR} member=${memberR}; seed="${seedText}"; memberSeed="${memberSeed}"; jan="${janText}"; ${JSON.stringify(info)}` };
  });

  await step('sheet', 'arrows + type 2 cells (View only off)', async () => {
    const t = await editingOn(main, CP);
    await main.click(`${CP} td.bnsg-cell[data-r="${chairR}"][data-c="0"]`);
    for (let i = 0; i < jan; i++) await press(ctx, main, 'ArrowRight');
    const ed1 = await typeCell(ctx, main, '5000');
    await press(ctx, main, 'Enter');                 // saves and moves down to the member's January
    const ed2 = await typeCell(ctx, main, '5000');
    await press(ctx, main, 'Enter');
    const a = await cellText(main, CP, chairR, jan), b = await cellText(main, CP, memberR, jan), n = await unsavedText(main, CP);
    return { ok: t === 'ok' && ed1 === '5,000' && ed2 === '5,000' && a === '+5,000.00 new' && b === '+5,000.00 new' && n === '2 unsaved changes',
      detail: `toggle=${t}; editors=${ed1},${ed2}; cells="${a}","${b}"; count="${n}"` };
  });

  await step('sheet', 'paste a 2x2 TSV block (February-March, both people)', async () => {
    await press(ctx, main, 'ArrowUp'); await press(ctx, main, 'ArrowRight');   // to the chair's February
    const r = await main.js(`(()=>{const td=document.activeElement;if(!td||!td.classList.contains('bnsg-cell'))return 'no focused cell: '+(td&&td.tagName);
      const dt=new DataTransfer();dt.setData('text/plain','5,000.00\\t5000\\r\\n5000\\t5000.00\\r\\n');
      td.dispatchEvent(new ClipboardEvent('paste',{clipboardData:dt,bubbles:true,cancelable:true}));return 'ok';})()`);
    await ctx.sleep(300);
    const cells = [];
    for (const rr of [chairR, memberR]) for (const cc of [jan + 1, jan + 2]) cells.push(await cellText(main, CP, rr, cc));
    const note = await main.text(`${CP} .bnsg-note`), n = await unsavedText(main, CP);
    return { ok: r === 'ok' && cells.every(c => c === '+5,000.00 new') && /Pasted 4 cells/.test(note) && n === '6 unsaved changes',
      detail: `dispatch=${r}; cells=${cells.join('|')}; note="${note}"; count="${n}"` };
  });

  await step('sheet', 'Esc cancels an edit; Ctrl+Z undoes the last one', async () => {
    await press(ctx, main, 'ArrowRight'); await press(ctx, main, 'ArrowRight');  // chair's April
    const apr = jan + 3;
    const ed = await typeCell(ctx, main, '1000');
    await press(ctx, main, 'Escape');
    const afterEsc = { editor: await main.js(`!!document.querySelector('.bnsg-editor')`), cell: await cellText(main, CP, chairR, apr), n: await unsavedText(main, CP) };
    await typeCell(ctx, main, '1000');
    await press(ctx, main, 'Enter');
    const afterEnter = await unsavedText(main, CP);
    await press(ctx, main, 'z', 2);                    // Ctrl+Z
    const afterUndo = { cell: await cellText(main, CP, chairR, apr), n: await unsavedText(main, CP) };
    return { ok: ed === '1,000' && !afterEsc.editor && afterEsc.cell === 'Due 5,000.00' && afterEsc.n === '6 unsaved changes' && afterEnter === '7 unsaved changes' && afterUndo.cell === 'Due 5,000.00' && afterUndo.n === '6 unsaved changes',
      detail: `afterEsc=${JSON.stringify(afterEsc)}; afterEnter="${afterEnter}"; afterUndo=${JSON.stringify(afterUndo)}` };
  });

  let before = 0, countedBefore = 0;
  await step('sheet', 'Review lists the 6 rows with "verified + adding = of due", "will count at once" and server totals; writes nothing', async () => {
    before = await pendingMonthly(main, ctx.gid, [uids.chair, uids.member]);
    countedBefore = await countedMonthly(main, ctx.gid, [uids.chair, uids.member]);
    await main.click('#gsReviewBtn');               // no method chosen yet: refused on the client
    const noMethod = await main.text('#gsContribStatus');
    await main.setVal('gsMethod', 'cash');
    await main.click('#gsReviewBtn');
    await main.waitFor(`document.querySelectorAll('#gsReview .gs-review-list li').length===6`, 20000, '6 review rows');
    const info = await main.js(`({h:document.querySelector('#gsReview h3').textContent, tot:document.querySelector('#gsReview .gs-review-totals').textContent,
      rows:[...document.querySelectorAll('#gsReview .gs-review-list li')].map(li=>li.textContent), confirm:!!document.querySelector('#gsReview .gs-confirm:not(:disabled)'), methodLocked:document.getElementById('gsMethod').disabled})`);
    const after = await pendingMonthly(main, ctx.gid, [uids.chair, uids.member]);
    await main.shot('10_sheet_review');
    const rowsOk = info.rows.every(t => /Verified 0\.00 \+ adding 5,000\.00 = 5,000\.00 of due 5,000\.00\.Ready to save\. Will count at once\./.test(t))
      && info.rows.filter(t => t.startsWith(CHAIR_NAME)).length === 3 && info.rows.some(t => t.includes('January ' + CYCLE_YEAR));
    return { ok: /payment method/i.test(noMethod) && /nothing is saved/.test(info.h) && /6 change\(s\): 6 accepted, 0 refused/.test(info.tot) && /30,000\.00/.test(info.tot) && rowsOk && info.confirm && info.methodLocked && after === before,
      detail: `noMethod="${noMethod}"; totals="${info.tot}"; first="${info.rows[0]}"; pendingBefore=${before} after=${after}` };
  });

  await step('sheet', 'an edit after Review makes it stale (Confirm off, nothing saved); Cancel + Review again restores it', async () => {
    const apr = jan + 3;
    await main.click(`${CP} td.bnsg-cell[data-r="${chairR}"][data-c="${apr}"]`);
    await typeCell(ctx, main, '1000');
    await press(ctx, main, 'Enter');
    const stale = await main.js(`({confirmOff:!!document.querySelector('#gsReview .gs-confirm:disabled'), msg:document.querySelector('#gsReview .gs-review-msg').textContent})`);
    await press(ctx, main, 'z', 2);                    // Ctrl+Z: back to the 6 reviewed changes
    const n = await unsavedText(main, CP);
    const stillOff = await main.js(`!!document.querySelector('#gsReview .gs-confirm:disabled')`);
    const mid = await pendingMonthly(main, ctx.gid, [uids.chair, uids.member]);
    await main.click('#gsReview .gs-review-close');   // Cancel
    await main.click('#gsReviewBtn');                 // Review again
    await main.waitFor(`document.querySelectorAll('#gsReview .gs-review-list li').length===6 && !!document.querySelector('#gsReview .gs-confirm:not(:disabled)')`, 20000, 'fresh review');
    return { ok: stale.confirmOff && /changed after this review/.test(stale.msg) && n === '6 unsaved changes' && stillOff && mid === before,
      detail: `stale=${JSON.stringify(stale)}; afterUndo="${n}"; stillOff=${stillOff}; pending ${before}->${mid}` };
  });
  await step('sheet', 'Confirm (double-clicked) -> one save call, 6 counted rows in the DB (none pending), "Saved 6: 6 counted", grid reloads', async () => {
    const calls0 = await saveCalls(main, 'sheet\\.saveContributions');
    const r = await main.js(`(()=>{const b=document.querySelector('#gsReview .gs-confirm');if(!b)return 'MISSING';b.click();b.click();b.dispatchEvent(new MouseEvent('dblclick',{bubbles:true}));return 'ok';})()`);
    await main.waitFor(`/^Saved$/.test((document.querySelector('#gsReview h3')||{}).textContent||'')`, 30000, 'Saved heading');
    await main.waitFor(`/reloaded/.test(document.querySelector('#gsReview .gs-review-msg').textContent)`, 20000, 'grid reloaded');
    const calls1 = await saveCalls(main, 'sheet\\.saveContributions');
    const after = await pendingMonthly(main, ctx.gid, [uids.chair, uids.member]);
    const counted = await countedMonthly(main, ctx.gid, [uids.chair, uids.member]);
    const info = await main.js(`({rows:[...document.querySelectorAll('#gsReview .gs-review-list li')].filter(li=>/Saved\\. Counted\\./.test(li.textContent)).length, msg:document.querySelector('#gsReview .gs-review-msg').textContent, confirmLeft:!!document.querySelector('#gsReview .gs-confirm')})`);
    const jt = await cellText(main, CP, chairR, jan), n = await unsavedText(main, CP);
    await main.shot('10_sheet_saved');
    return { ok: r === 'ok' && calls1 - calls0 === 1 && after === before && counted - countedBefore === 6 && info.rows === 6 && !info.confirmLeft
      && /^Saved 6: 6 counted\. The sheet has been reloaded\./.test(info.msg) && /^Paid 5,000\.00/.test(jt) && n === 'No unsaved changes',
      detail: `saveCalls=+${calls1 - calls0}; pending ${before}->${after}; counted ${countedBefore}->${counted}; savedRows=${info.rows}; msg="${info.msg}"; chairJan="${jt}"; count="${n}"` };
  });

  await step('sheet', 'after the save, clicking again records nothing more (still 6)', async () => {
    const r = await main.click('#gsReview .gs-confirm');
    await ctx.sleep(1500);
    const after = await pendingMonthly(main, ctx.gid, [uids.chair, uids.member]);
    const counted = await countedMonthly(main, ctx.gid, [uids.chair, uids.member]);
    return { ok: r === 'MISSING' && after === before && counted - countedBefore === 6, detail: `confirm=${r}; pending ${before}->${after}; counted ${countedBefore}->${counted}` };
  });

  // ---- U8 (amount typing) + U9 (discard): nothing here is saved through the sheet ----
  const apr = jan + 3;
  let reviewBodies = [];
  await step('sheet', 'U8: typing 50000 in an amount cell shows 50,000 and the cell "+50,000.00 new"; Review sends "50000.00" (server refuses: over the 5,000 due)', async () => {
    await openSheet(main, CYCLE_YEAR);
    const t = await editingOn(main, CP);
    await main.click(`${CP} td.bnsg-cell[data-r="${chairR}"][data-c="${apr}"]`);
    const ed = await typeCell(ctx, main, '50000');
    await press(ctx, main, 'Enter');
    const cell = await cellText(main, CP, chairR, apr);
    await main.js(`(()=>{window.__bodies=[];const f=window.fetch;window.fetch=function(u,o){try{if(o&&o.body)window.__bodies.push({u:String(u),b:String(o.body)})}catch(e){}return f.apply(this,arguments)};return true})()`);
    await main.setVal('gsMethod', 'cash');
    await main.click('#gsReviewBtn');
    await main.waitFor(`document.querySelectorAll('#gsReview .gs-review-list li').length===1`, 20000, 'review row');
    reviewBodies = await main.js(`window.__bodies.filter(x=>/sheet\\.saveContributions/.test(x.u)).map(x=>x.b)`);
    const sent = reviewBodies.length ? JSON.parse(reviewBodies[0]) : null;
    const row = await main.text('#gsReview .gs-review-list li');
    await main.click('#gsReview .gs-review-close');
    return { ok: t === 'ok' && ed === '50,000' && cell === '+50,000.00 new' && !!sent && sent.mode === 'validate' && sent.changes.length === 1 && sent.changes[0].amount === '50000.00' && /Refused/.test(row),
      detail: `editor="${ed}"; cell="${cell}"; sent=${sent ? sent.mode + ' ' + sent.changes[0].amount : 'none'}; review row="${row.slice(0, 120)}"` };
  });

  await step('sheet', 'U9: Discard changes with 2 edits -> confirm "Discard 2 unsaved changes?" -> loaded values back, no save call; cancelling the confirm keeps them', async () => {
    await main.click(`${CP} td.bnsg-cell[data-r="${memberR}"][data-c="${apr}"]`);
    await typeCell(ctx, main, '1000');
    await press(ctx, main, 'Enter');
    const before2 = await unsavedText(main, CP);
    const btn = () => main.js(`(()=>{const b=[...document.querySelectorAll('${CP} .bnsg-btn')].find(x=>x.textContent==='Discard changes');return b?{disabled:b.disabled}:null})()`);
    const b1 = await btn();
    await main.js(`window.__asked=[];window.confirm=(m)=>{window.__asked.push(m);return false};true`);
    const calls0 = await saveCalls(main, 'sheet\\.saveContributions');
    await main.js(`[...document.querySelectorAll('${CP} .bnsg-btn')].find(x=>x.textContent==='Discard changes').click();true`);
    const keptCount = await unsavedText(main, CP);
    await main.js(`window.confirm=(m)=>{window.__asked.push(m);return true};true`);
    await main.js(`[...document.querySelectorAll('${CP} .bnsg-btn')].find(x=>x.textContent==='Discard changes').click();true`);
    await ctx.sleep(300);
    const asked = await main.js(`window.__asked`);
    const a = await cellText(main, CP, chairR, apr), m = await cellText(main, CP, memberR, apr), n = await unsavedText(main, CP);
    const b2 = await btn();
    const undoOff = await main.js(`[...document.querySelectorAll('${CP} .bnsg-btn')].find(x=>x.textContent==='Undo').disabled`);
    const reviewOff = await main.js(`document.getElementById('gsReviewBtn').disabled`);
    const calls1 = await saveCalls(main, 'sheet\\.saveContributions');
    await main.shot('10_sheet_discard');
    return { ok: before2 === '2 unsaved changes' && b1 && !b1.disabled && keptCount === '2 unsaved changes' && asked.length === 2 && asked.every(q => q === 'Discard 2 unsaved changes?')
      && a === 'Due 5,000.00' && m === 'Due 5,000.00' && n === 'No unsaved changes' && b2 && b2.disabled && undoOff && reviewOff && calls1 === calls0,
      detail: `before="${before2}"; asked=${JSON.stringify(asked)}; afterCancel="${keptCount}"; cells="${a}","${m}"; count="${n}"; discardDisabled=${b2 && b2.disabled}; undoOff=${undoOff}; saveCalls ${calls0}->${calls1}` };
  });

  await step('sheet', 'U8: Payments > Record payment: typing 50000 shows 50,000; the server records exactly 50000.00 more seed money for the person recorded for', async () => {
    // The member already has a seed payment awaiting approval (fixture: the member's own upload, kept pending for the Sheet list and the share-out),
    // and the server allows ONE waiting payment per obligation (409). So this records for the chair, whose seed is counted; as the group's only admin it counts at once.
    const seedMinor = async () => {
      const r = await main.js(`fetch('/api/index.php?action=payments.list&groupId='+encodeURIComponent(${JSON.stringify(ctx.gid)}),{credentials:'same-origin'}).then(r=>r.json())`);
      const list = (r && r.data && r.data.payments) || [];
      return list.filter(p => p.uid === uids.chair && p.paymentType === 'seed_money').reduce((t, p) => t + BigInt(String(p.amountPaid).replace('.', '')), 0n);
    };
    const before = await seedMinor();
    await main.nav('/pages/manage_payments.html');
    await main.waitFor(`!!document.querySelector('.bn-actionbar-right .btn-primary')`, 45000, 'payments bar');
    await ctx.sleep(1500);
    await main.click('.bn-actionbar-right .btn-primary');
    await main.waitFor(main.visible('#recordPaymentModal'), 20000, 'record modal');
    await main.setVal('memberSelect', uids.chair);
    await main.setVal('paymentType', 'seed_money');
    await ctx.sleep(2000);
    await main.js(`(()=>{const e=document.getElementById('paymentAmount');e.focus();e.select();return true})()`);
    await main.send('Input.insertText', { text: '50000' });
    await ctx.sleep(200);
    const shown = await main.js(`document.getElementById('paymentAmount').value`);
    const typeAttr = await main.js(`document.getElementById('paymentAmount').type`);
    await main.shot('10_payments_amount_commas');
    await main.click('#recordPaymentForm button[type="submit"], button[form="recordPaymentForm"]');
    await main.waitFor(`!${main.visible('#recordPaymentModal')} || !!document.querySelector('#toastContainer .toast-error')`, 30000, 'modal closed or refusal shown');
    const refusal = await main.js(`(()=>{const t=document.querySelector('#toastContainer .toast-error');return t?t.textContent:null})()`);
    if (refusal) return { ok: false, detail: `the server refused the payment; the page shows: "${refusal}"; modal still open=${await main.js(main.visible('#recordPaymentModal'))}` };
    const after = await seedMinor();
    return { ok: shown === '50,000' && typeAttr === 'text' && after - before === 5000000n, detail: `input="${shown}" type=${typeAttr}; chair seed paid ${before} -> ${after} (minor units)` };
  });

  await step('sheet', 'contributions tab at 375px: no page sideways scroll, grid scrolls in its box', async () => {
    await main.emulate(375, 812, true);
    await openSheet(main, CYCLE_YEAR);
    const info = await narrowCheck(main, CP);
    await main.shot('10_sheet_375');
    await main.emulate(1280, 900, false);
    return { ok: info.scrollWidth <= 375 && info.gridScrolls && info.gridRight <= 376, detail: JSON.stringify(info) };
  });

  await step('sheet', 'a pending-list link opens Payments on that exact payment (row marked)', async () => {
    await openSheet(main, CYCLE_YEAR);
    const href = await main.js(`(()=>{const a=document.querySelector('#gsPendingList a');return a?a.getAttribute('href'):null})()`);
    if (!href) return { ok: false, detail: 'no pending link' };
    const want = new URLSearchParams(href.split('?')[1] || '').get('paymentId');
    await main.nav('/pages/' + href);
    await main.waitFor(`!!document.querySelector('#pendingPaymentsList tr.row-focus')`, 30000, 'focused payment row');
    const got = await main.js(`(()=>{const r=document.querySelector('#pendingPaymentsList tr.row-focus');return {id:r.dataset.paymentId, marked:document.querySelectorAll('#pendingPaymentsList tr.row-focus').length, active:document.activeElement===r}})()`);
    await main.shot('10_payments_deeplink');
    return { ok: got.id === want && got.marked === 1 && got.active, detail: `want=${want}; ${JSON.stringify(got)}` };
  });
}

async function membersFlow(ctx) {
  const { step, main } = ctx;
  ctx.setPhase('sheet-members');
  const phone = '0881' + String(Math.floor(Math.random() * 1e6)).padStart(6, '0');
  let r = -1, c = -1;

  await step('members', 'Members tab: edit one phone -> Review -> Confirm -> saved', async () => {
    await main.nav(SHEET_PAGE);
    await main.waitFor(`!!document.querySelector('${CP} .bnsg-table')`, 30000, 'page');
    await main.click('#gsTabMembers');
    await main.waitFor(`!!document.querySelector('${MP} .bnsg-table tbody td.bnsg-cell')`, 20000, 'members grid');
    r = await rowIndex(main, MP, MEMBER_NAME); c = await colIndex(main, MP, 'phone');
    const helps = await main.js(`document.querySelectorAll('${MP} thead .bnsg-help').length`);
    const t = await editingOn(main, MP);
    await main.click(`${MP} td.bnsg-cell[data-r="${r}"][data-c="0"]`);
    for (let i = 0; i < c; i++) await press(ctx, main, 'ArrowRight');
    const ed = await typeCell(ctx, main, phone);
    // F2-free full replace: the first key replaced the old text, so the editor holds exactly the new phone
    await press(ctx, main, 'Enter');
    await main.click('#gsMembersReviewBtn');
    await main.waitFor(`document.querySelectorAll('#gsMembersReview .gs-review-list li').length===1`, 20000, 'members review row');
    const rv = await main.text('#gsMembersReview .gs-review-list li');
    await main.click('#gsMembersReview .gs-confirm');
    await main.waitFor(`/^Saved$/.test((document.querySelector('#gsMembersReview h3')||{}).textContent||'')`, 20000, 'members Saved');
    const res = await main.text('#gsMembersReview .gs-review-list li');
    await main.shot('10_members_saved');
    return { ok: t === 'ok' && r >= 0 && c > 0 && helps === 6 && ed === phone && rv.includes(`becomes "${phone}"`) && /Saved\./.test(res),
      detail: `row=${r} col=${c} helps=${helps}; editor=${ed}; review="${rv}"; result="${res}"` };
  });

  await step('members', 'the new phone is shown after a reload', async () => {
    await main.nav(SHEET_PAGE);
    await main.waitFor(`!!document.querySelector('${CP} .bnsg-table')`, 30000, 'page');
    await main.click('#gsTabMembers');
    await main.waitFor(`!!document.querySelector('${MP} .bnsg-table tbody td.bnsg-cell')`, 20000, 'members grid');
    const rr = await rowIndex(main, MP, MEMBER_NAME), cc = await colIndex(main, MP, 'phone');
    const shown = await cellText(main, MP, rr, cc);
    return { ok: shown === phone, detail: `shown="${shown}" expected="${phone}"` };
  });

  await step('members', 'members tab at 375px: no page sideways scroll, grid scrolls in its box', async () => {
    await main.emulate(375, 812, true);
    await main.nav(SHEET_PAGE);
    await main.waitFor(`!!document.querySelector('${CP} .bnsg-table')`, 30000, 'page');
    await main.click('#gsTabMembers');
    await main.waitFor(`!!document.querySelector('${MP} .bnsg-table tbody td.bnsg-cell')`, 20000, 'members grid');
    const info = await narrowCheck(main, MP);
    await main.shot('10_members_375');
    await main.emulate(1280, 900, false);
    return { ok: info.scrollWidth <= 375 && info.gridScrolls && info.gridRight <= 376, detail: JSON.stringify(info) };
  });

  await step('sheet', 'a pending-list link opens Payments on that exact payment (row marked)', async () => {
    await openSheet(main, CYCLE_YEAR);
    const href = await main.js(`(()=>{const a=document.querySelector('#gsPendingList a');return a?a.getAttribute('href'):null})()`);
    if (!href) return { ok: false, detail: 'no pending link' };
    const want = new URLSearchParams(href.split('?')[1] || '').get('paymentId');
    await main.nav('/pages/' + href);
    await main.waitFor(`!!document.querySelector('#pendingPaymentsList tr.row-focus')`, 30000, 'focused payment row');
    const got = await main.js(`(()=>{const r=document.querySelector('#pendingPaymentsList tr.row-focus');return {id:r.dataset.paymentId, marked:document.querySelectorAll('#pendingPaymentsList tr.row-focus').length, active:document.activeElement===r}})()`);
    await main.shot('10_payments_deeplink');
    return { ok: got.id === want && got.marked === 1 && got.active, detail: `want=${want}; ${JSON.stringify(got)}` };
  });
}

/** U3 page shell: the top-bar title is the nav label (no "Manage ..." titles), also after an in-app (SPA) switch. */
async function shellFlow(ctx) {
  const { step, main } = ctx;
  ctx.setPhase('shell');
  const PAGES = [['/pages/manage_payments.html', 'payments'], ['/pages/manage_loans.html', 'loans'], ['/pages/manage_members.html', 'members']];
  const state = () => main.js(`(()=>{const t=document.querySelector('.topbar-title'),d=document.getElementById('currentDate');
    const a=document.querySelector('.sidebar-nav-item.active[data-nav] span');
    return {title:t?t.textContent.trim():null,label:a?a.textContent.trim():null,date:d?d.textContent.trim():null,active:(document.querySelector('.sidebar-nav-item.active')||{dataset:{}}).dataset.nav||null};})()`);
  await step('shell', 'top bar title = nav label on Payments, Loans and Members (full page load)', async () => {
    const seen = [];
    let ok = true;
    for (const [path, nav] of PAGES) {
      await main.nav(path);
      await main.waitFor(`!!document.querySelector('.topbar-title') && !!document.querySelector('.sidebar-nav-item.active')`, 30000, 'top bar on ' + path);
      const st = await state();
      seen.push(`${nav}: "${st.title}" / nav "${st.label}"`);
      if (!(st.active === nav && st.title && st.title === st.label && !/^Manage /.test(st.title))) ok = false;
    }
    await main.shot('12_shell_members');
    return { ok, detail: seen.join('; ') };
  });
  await step('shell', 'top bar title follows the nav label after an in-app switch; date reads "5 Dec 2026"', async () => {
    await main.nav('/pages/manage_payments.html');
    await main.waitFor(`!!document.querySelector('.sidebar-nav-item[data-nav="loans"]')`, 30000, 'sidebar');
    await main.click('.sidebar-nav-item[data-nav="loans"]');
    await main.waitFor(`(document.querySelector('.topbar-title')||{}).textContent==='Loans'`, 20000, 'title Loans after switch');
    const st = await state();
    return { ok: st.title === st.label && /^\d{1,2} [A-Z][a-z]{2} \d{4}$/.test(st.date || ''), detail: JSON.stringify(st) };
  });
}

/** U1a + U2 (money pages): Dashboard, Payments, Loans and Sheet view are plain and compact. 1280 + 375 shots of each. */
async function moneyPagesFlow(ctx) {
  const { step, main } = ctx;
  ctx.setPhase('money-pages');
  const gate = `/\\b(arrears|disbursed|accounting summary|senior admin)\\b/i`;
  const PAGES = [
    ['Dashboard', '/pages/admin_dashboard.html', `(()=>{const v=document.getElementById('cashLeftValue');return !!v && v.textContent.trim()!=='Loading...' && !/Loading members who owe/.test(document.body.innerText)})()`],
    ['Payments', '/pages/manage_payments.html', `!!document.querySelector('#pendingPaymentsList tr') && !!document.querySelector('.bn-actionbar-right .btn-primary') && (document.getElementById('spinner')||{classList:{contains:()=>true}}).classList.contains('hidden')`],
    ['Loans', '/pages/manage_loans.html', `!!document.querySelector('#loansContainer tr') && !!document.querySelector('.bn-actionbar-right .btn-primary') && (document.getElementById('spinner')||{classList:{contains:()=>true}}).classList.contains('hidden')`],
    ['Sheet', '/pages/group_sheet.html', `!!document.querySelector('#gsPanelContrib .bnsg-table tbody td.bnsg-cell')`],
  ];
  for (const [name, path, ready] of PAGES) {
    await step('money pages', `${name}: no Arrears / Disbursed / Accounting Summary / Senior Admin in the text; no sideways scroll at 375px`, async () => {
      await main.nav(path);
      await main.waitFor(ready, 45000, name + ' loaded');
      await ctx.sleep(2500);
      const bad = await main.js(`(()=>{const m=document.body.innerText.match(${gate});return m?m[0]:null})()`);
      await main.shot('14_' + name.toLowerCase() + '_1280');
      await main.emulate(375, 812, true);
      await ctx.sleep(900);
      const w = await main.js(`({sw:document.documentElement.scrollWidth, iw:window.innerWidth})`);
      await main.shot('14_' + name.toLowerCase() + '_375');
      await main.emulate(1280, 900, false);
      await ctx.sleep(300);
      return { ok: !bad && w.sw <= w.iw + 1, detail: JSON.stringify({ forbidden: bad, widths: w }) };
    });
  }
  await step('money pages', 'Dashboard shows Cash left = accountingSummary.cashPosition, and no Group health / Collection trends', async () => {
    await main.nav('/pages/admin_dashboard.html');
    await main.waitFor(`(()=>{const v=document.getElementById('cashLeftValue');return !!v && v.textContent.trim()!=='Loading...'})()`, 45000, 'cash left');
    const shown = await main.js(`document.getElementById('cashLeftValue').textContent.trim()`);
    const api = await main.js(`fetch('/api/index.php?action=payments.accountingSummary&groupId='+encodeURIComponent(${JSON.stringify(ctx.gid)}),{credentials:'same-origin'}).then(r=>r.json())`);
    const cash = api && api.data ? api.data.cashPosition : null;
    const num = (t) => parseFloat(String(t).replace(/[^0-9.\-]/g, ''));
    const gone = await main.js(`!document.getElementById('groupHealthCard') && !document.getElementById('collectionTrendsCard') && !/Group health|Collection trends/.test(document.body.innerText)`);
    const help = await main.js(`!!document.querySelector('#cashLeftRow .bn-info-toggle')`);
    return { ok: cash != null && num(shown) === num(cash) && gone && help, detail: `shown="${shown}" server=${cash}; sectionsGone=${gone}; help=${help}` };
  });
  await step('money pages', 'Payments: action bar (Record payment + More), 3 period options (month, year, cycle), no banner, no Summary cards, one Remind all', async () => {
    await main.nav('/pages/manage_payments.html');
    await main.waitFor(`!!document.querySelector('.bn-actionbar-right .btn-primary')`, 45000, 'action bar');
    await ctx.sleep(2500);
    const r = await main.js(`({primary:document.querySelector('.bn-actionbar-right .btn-primary').textContent.trim(),
      more:[...document.querySelectorAll('.bn-actionbar-right .bn-more-item')].map(e=>e.textContent.trim()),
      periods:[...document.querySelectorAll('#acctPeriodFilter option')].map(o=>o.value),
      banner:!!document.getElementById('acctStatusBanner'), cats:!!document.getElementById('acctCategories'), oldBtn:!!document.getElementById('sendRemindersBtn'),
      remind:[...document.querySelectorAll('button')].filter(b=>!b.closest('.modal-overlay')&&b.offsetParent!==null&&/^Send reminders$/.test(b.textContent.trim())).length, remindAll:[...document.querySelectorAll('button')].filter(b=>b.offsetParent!==null&&/^Remind all$/.test(b.textContent.trim())).length,
      cards:document.querySelectorAll('#acctTotals > *').length})`);
    const ok = r.primary === 'Record payment' && ['Payment details', 'Edit rates in Rules > Group settings', 'Export to Excel'].every((x) => r.more.includes(x))
      && r.periods.join() === 'month,year,cycle' && !r.banner && !r.cats && !r.oldBtn && r.remind === 0 && r.remindAll <= 1 && r.cards === 0;
    return { ok, detail: JSON.stringify(r) };
  });
  await step('money pages', 'C15 Payments: Money by type shows payments.byType exactly (DOM = server), All row last + bold = sum of the 4 types (month and cycle), a ? per figure column (3: Expected, Paid, Still to pay); Seed money opens the Seed tab', async () => {
    // Still on Payments (the step above). Money parsed as text -> BigInt minor units: no float.
    const toMinor = (t) => { const m = String(t).replace(/[^0-9.]/g, ''); const [a, b = ''] = m.split('.'); return BigInt(a || '0') * 100n + BigInt((b + '00').slice(0, 2)); };
    const check = async (period) => {
      await main.js(`(()=>{const s=document.getElementById('acctPeriodFilter');s.value=${JSON.stringify(period)};s.dispatchEvent(new Event('change'));return true})()`);
      const api = await main.js(`fetch('/api/index.php?action=payments.byType&period=${period}&groupId='+encodeURIComponent(${JSON.stringify(ctx.gid)}),{credentials:'same-origin'}).then(r=>r.json())`);
      const rows = (api && api.data && api.data.rows) || [];
      const want = JSON.stringify(rows.map((r) => r.type));
      await main.waitFor(`JSON.stringify([...document.querySelectorAll('#moneyByTypeBody tr')].map(t=>t.dataset.type))===${JSON.stringify(want)}`, 30000, 'money by type rows');
      await ctx.sleep(1500); // the change handler's own fetch lands
      const dom = await main.js(`[...document.querySelectorAll('#moneyByTypeBody tr')].map(tr=>({type:tr.dataset.type, weight:Number(getComputedStyle(tr.cells[1]).fontWeight), cells:[...tr.cells].slice(1).map(td=>td.textContent.trim())}))`);
      const keys = ['dueSoFar', 'paid', 'stillOwed']; // Expected, Paid, Still to pay (a zero shows as a dash: toMinor('—') is 0n)
      const bad = [];
      rows.forEach((r, i) => keys.forEach((k, c) => { if (!dom[i] || toMinor(dom[i].cells[c]) !== toMinor(r[k])) bad.push(`${period} ${r.type}.${k} dom=${dom[i] && dom[i].cells[c]} server=${r[k]}`); }));
      keys.forEach((k, c) => {
        const sum = dom.slice(0, 4).reduce((t, d) => t + toMinor(d.cells[c]), 0n);
        if (!dom[4] || sum !== toMinor(dom[4].cells[c])) bad.push(`${period} All ${k} ${dom[4] && dom[4].cells[c]} != sum ${sum}`);
      });
      const last = dom[dom.length - 1] || {};
      return { bad, n: dom.length, lastType: last.type, lastBold: last.weight >= 700, firstWeight: (dom[0] || {}).weight, all: last.cells };
    };
    const month = await check('month');
    const cycle = await check('cycle');
    const helps = await main.js(`document.querySelectorAll('#moneyByTypeTable thead th .bn-info-toggle').length`);
    await main.shot('14_payments_money_by_type');
    await main.js(`document.querySelector('#moneyByTypeBody tr[data-type="seed_money"] a').click()`);
    await main.waitFor(`(document.querySelector('.payment-tab.active')||{dataset:{}}).dataset.tab==='seed'`, 10000, 'seed tab active');
    const opened = await main.js(`({tab:document.querySelector('.payment-tab.active').dataset.tab, url:new URLSearchParams(location.search).get('tab'), title:(document.getElementById('paymentsListTitle')||{}).textContent})`);
    const ok = month.bad.length === 0 && cycle.bad.length === 0 && month.n === 5 && cycle.n === 5 && month.lastType === 'all' && month.lastBold
      && month.firstWeight < 700 && helps === 3 && opened.tab === 'seed' && opened.url === 'seed';
    return { ok, detail: JSON.stringify({ month, cycle, helps, opened }) };
  });
  await step('money pages', 'Loans: action bar (New loan + More with Record repayment), no Accounting summary block, interest charged line kept', async () => {
    await main.nav('/pages/manage_loans.html');
    await main.waitFor(`!!document.querySelector('.bn-actionbar-right .btn-primary') && !!document.querySelector('#loansContainer tr')`, 45000, 'loans bar');
    await ctx.sleep(2500);
    const r = await main.js(`({primary:document.querySelector('.bn-actionbar-right .btn-primary').textContent.trim(),
      more:[...document.querySelectorAll('.bn-actionbar-right .bn-more-item')].map(e=>e.textContent.trim()),
      totals:!!document.getElementById('acctTotals'), cats:!!document.getElementById('acctCategories'), types:!!document.getElementById('acctLoanTypes'),
      cards:document.querySelectorAll('.bn-stat-grid > *').length, interest:(document.getElementById('loanInterestValue')||{}).textContent||null,
      tab:(document.querySelector('.action-tab.active')||{dataset:{}}).dataset.tab||null})`);
    const ok = r.primary === 'New loan' && ['Record repayment', 'Export to Excel'].every((x) => r.more.includes(x))
      && !r.totals && !r.cats && !r.types && r.cards === 4 && !!r.interest && r.interest !== 'Unavailable';
    return { ok, detail: JSON.stringify(r) };
  });
  await step('money pages', 'Sheet view: two figure cards (Waiting for approval, Still owed), each with a ?', async () => {
    await main.nav(SHEET_PAGE);
    await main.waitFor(`!!document.querySelector('${CP} .bnsg-table tbody td.bnsg-cell')`, 30000, 'grid');
    const r = await main.js(`({labels:[...document.querySelectorAll('#gsFigures .gs-figure-label')].map(e=>e.firstChild.textContent.trim()), helps:document.querySelectorAll('#gsFigures .gs-help').length})`);
    return { ok: r.labels.join('|') === 'Waiting for approval|Still owed' && r.helps === 2, detail: JSON.stringify(r) };
  });
}

/** U1c member pages: the dashboard shows 3 figure cards; My statement shows 3, no trend chart, plain words. Saves 1280 + 375 shots. */
async function memberPagesFlow(ctx) {
  const { step } = ctx;
  ctx.setPhase('member-pages');
  const mctx = await ctx.newContext();
  const mem = await ctx.newTab('member-u1c', mctx, 1280, 900, false);
  await step('member pages', 'member signs in (fresh context)', async () => {
    await ctx.login(mem, ctx.member.email, ctx.member.pw);
    await mem.waitFor(`!/login\.html/.test(location.pathname)`, 20000, 'leave login');
    return { ok: true };
  });
  const cards = () => mem.js(`(()=>{const g=document.getElementById('statGrid')||document.querySelector('.bn-stat-grid');
    const c=g?Array.from(g.children).filter(e=>e.offsetParent!==null):[];
    return {n:c.length,labels:c.map(e=>{const l=e.querySelector('.bn-stat-label');return l?l.textContent.replace('?','').trim():''}),
      h1:document.querySelectorAll('.bn-page-title, .page-subtitle').length, scrollW:document.documentElement.scrollWidth, innerW:window.innerWidth};})()`);
  await step('member pages', 'member dashboard shows Paid + My loans cards and the Overdue card under What needs doing, no second heading, no sideways scroll at 375px', async () => {
    await mem.nav('/pages/user_dashboard.html');
    await mem.waitFor(`!!document.getElementById('statGrid') && !!document.querySelector('#whatIOweBody')`, 30000, 'dashboard');
    await ctx.sleep(3000);
    await mem.waitFor(`!document.getElementById('spinner') || document.getElementById('spinner').classList.contains('hidden')`, 30000, 'spinner gone');
    const w = await cards();
    // Group lending: closed by default; one click opens it (only present when the server returned the data).
    const lend = await mem.js(`(()=>{const c=document.getElementById('groupLendingCard'),b=document.getElementById('groupLendingBody'),t=document.getElementById('groupLendingToggle');
      if(!c||c.hidden)return {present:false};const closed=b.hidden;t.click();return {present:true,closed,openAfterClick:!b.hidden,width:b.getBoundingClientRect().width};})()`);
    await mem.shot('13_member_dashboard_1280');
    await mem.emulate(375, 812, true);
    await ctx.sleep(800);
    const n = await cards();
    await mem.shot('13_member_dashboard_375');
    await mem.emulate(1280, 900, false);
    // Since dd0e4a0 (STORY_PLAN) Overdue is its own card at the top of "What needs doing" (#overdueGrid), not in the figure band.
    const overdueCard = await mem.js(`!!document.querySelector('#overdueGrid [data-info-label]')`);
    const ok = w.n === 2 && /^Paid /.test(w.labels[0]) && /^My loans$/.test(w.labels[1]) && overdueCard
      && w.h1 === 0 && n.scrollW <= n.innerW + 1 && (!lend.present || (lend.closed && lend.openAfterClick && lend.width > 100));
    return { ok, detail: JSON.stringify({ wide: w, narrow: n, lend }) };
  });
  await step('member pages', 'My statement: 3 cards, no trend chart, no raw codes, no sideways scroll at 375px', async () => {
    await mem.nav('/pages/user_analytics.html');
    await mem.waitFor(`!!document.getElementById('statementContributions') && document.querySelectorAll('#statementContributions tr').length>0`, 30000, 'statement');
    await ctx.sleep(2500);
    const w = await cards();
    const info = await mem.js(`({chart:!!document.getElementById('chartContainer'), raw:/\b(seed_money|monthly_contribution|service_fee|disbursement)\b/.test(document.getElementById('statement').innerText), accounting:!!document.getElementById('acctDownloadXlsx')})`);
    await mem.shot('13_member_statement_1280');
    await mem.emulate(375, 812, true);
    await ctx.sleep(800);
    const n = await cards();
    await mem.shot('13_member_statement_375');
    await mem.emulate(1280, 900, false);
    const ok = w.n === 3 && /^Contributed$/.test(w.labels[0]) && /^Loan balance$/.test(w.labels[1]) && /^Overdue$/.test(w.labels[2])
      && !info.chart && !info.raw && info.accounting && w.h1 === 0 && n.scrollW <= n.innerW + 1;
    return { ok, detail: JSON.stringify({ wide: w, narrow: n, info }) };
  });
  await step('member pages', 'Loan payments shows 3 tabs; Rules has no empty card or Back to Dashboard', async () => {
    await mem.nav('/pages/loan_payments.html');
    await mem.waitFor(`document.querySelectorAll('.action-tab[data-tab]').length>0`, 30000, 'tabs');
    const tabs = await mem.js(`Array.from(document.querySelectorAll('.action-tab[data-tab]')).map(t=>t.dataset.tab+':'+t.textContent.replace(/[0-9]/g,'').trim())`);
    await mem.nav('/pages/view_rules.html');
    await mem.waitFor(`!!document.getElementById('ruleMonthlyContribution')`, 30000, 'rules');
    await ctx.sleep(2000);
    const r = await mem.js(`({noRules:(()=>{const e=document.getElementById('noRulesContainer');return !!e && getComputedStyle(e).display!=='none'})(), back:/Back to Dashboard/.test(document.body.innerText)})`);
    return { ok: tabs.length === 3 && tabs[0].startsWith('active:Still owing') && tabs[1].startsWith('pending:Pending') && tabs[2].startsWith('history:History') && !r.noRules && !r.back,
      detail: JSON.stringify({ tabs, r }) };
  });
}

/**
 * U10 dates and times: a loan repayment and a payment show WHEN they happened ("8 Dec 2026, 10:15"), not just the day.
 * Fixture (test group only): rates set, the member asks for a loan, the chair approves it, then the chair records a
 * repayment for the member (counts at once). Then: Loan payments history (member) and the Payments list (chair).
 */
async function dateTimeFlow(ctx) {
  const { step, main } = ctx;
  ctx.setPhase('date-time');
  const post = (tab, action, body) => tab.js(`fetch('/api/index.php?action=${action}',{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/json'},body:JSON.stringify(${JSON.stringify(body)})}).then(async r=>({status:r.status,body:await r.text()}))`);
  const mctx = await ctx.newContext();
  const mem = await ctx.newTab('member-u10', mctx, 1280, 900, false);
  const WHEN = /\d{1,2} [A-Z][a-z]{2} \d{4}, \d{1,2}:\d{2}/;
  let ready = false;
  await step('date time', 'fixture: rates set, member loan approved, repayment recorded for the member (counts at once)', async () => {
    await ctx.login(mem, ctx.member.email, ctx.member.pw);
    await mem.waitFor(`!/login\\.html/.test(location.pathname)`, 20000, 'leave login');
    const rates = await post(main, 'rules.update', { groupId: ctx.gid, loanInterestRateMonth1: '10.00', loanInterestRateMonth2: '10.00', loanInterestRateMonth3: '10.00', loanInterestCalculationMethod: 'flat_rate' });
    const req = await post(mem, 'loans.request', { groupId: ctx.gid, principalAmount: '1000.00', repaymentPeriod: 1, purpose: '[TEST] date and time' });
    let loanId = null;
    try { loanId = JSON.parse(req.body).data.loan.loanId; } catch { /* reported below */ }
    if (!loanId) return { ok: false, detail: `rules=${rates.status} request=${req.status} ${req.body.slice(0, 200)}` };
    const ap = await post(main, 'loans.approve', { loanId });
    const rp = await post(main, 'repayments.record', { loanId, amount: '100.00', paymentMethod: 'cash' });
    ready = ap.status === 200 && rp.status === 201;
    return { ok: ready, detail: `rules=${rates.status} request=${req.status} approve=${ap.status} record=${rp.status} ${rp.status === 201 ? '' : rp.body.slice(0, 200)}` };
  });
  if (!ready) return;
  await step('date time', 'Loan payments history shows date and time (paid and counted)', async () => {
    await mem.nav('/pages/loan_payments.html');
    await mem.waitFor(`!!document.querySelector('#paymentHistoryList .list-item')`, 30000, 'history row');
    const t = await mem.js(`document.querySelector('#paymentHistoryList .list-item').innerText`);
    return { ok: WHEN.test(t) && /Counted/.test(t) && /\d{1,2}:\d{2}/.test(t), detail: t.replace(/\s+/g, ' ').slice(0, 160) };
  });
  await step('date time', 'Payments list shows date and time', async () => {
    await main.nav('/pages/manage_payments.html');
    await main.waitFor(`!!document.querySelector('#pendingPaymentsList tr[data-payment-id]')`, 45000, 'payment rows');
    const t = await main.js(`document.querySelector('#pendingPaymentsList tr[data-payment-id]').innerText`);
    return { ok: WHEN.test(t), detail: t.replace(/\s+/g, ' ').slice(0, 160) };
  });
}

/**
 * U14 table grid on Manage Loans (a body with a "Borrower standing" detail row under each pending loan): every head
 * sorts, the Applied column starts newest first, each detail row stays directly under its loan; a column edge drags
 * (full text shown, hover title on a cut cell), double-click fits, the width survives a reload; 375px is unchanged.
 */
async function gridFlow(ctx) {
  const { step, main } = ctx;
  ctx.setPhase('table-grid');
  const post = (tab, action, body) => tab.js(`fetch('/api/index.php?action=${action}',{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/json'},body:JSON.stringify(${JSON.stringify(body)})}).then(async r=>({status:r.status,body:await r.text()}))`);
  let ready = false;
  // One snapshot of the loans body: each loan row's Applied key, and for every detail row the key of the row above it.
  const SNAP = `(()=>{const tb=document.getElementById('loansContainer');const kids=[...tb.children];
    const isDetail=r=>r.classList.contains('loan-standing-row');
    const key=r=>r.cells[1].getAttribute('data-sort')||'';
    const data=kids.filter(r=>!isDetail(r)&&r.cells.length>1);
    const th=[...document.querySelectorAll('#loansTable thead th')].find(t=>[...t.childNodes].filter(n=>n.nodeType===3).map(n=>n.textContent).join('').trim()==='Applied');
    return {sort:th?th.getAttribute('aria-sort'):null,keys:data.map(key),
      under:kids.map((r,i)=>isDetail(r)?(kids[i-1]&&!isDetail(kids[i-1])&&kids[i-1].cells.length>1?key(kids[i-1]):'ORPHAN'):null).filter(v=>v!==null),
      standing:kids.filter(isDetail).length};})()`;
  const HEAD_CLICK = (label) => `(()=>{const th=[...document.querySelectorAll('#loansTable thead th')].find(t=>[...t.childNodes].filter(n=>n.nodeType===3).map(n=>n.textContent).join('').trim()===${JSON.stringify(label)});if(!th)return 'MISSING';th.click();return 'ok'})()`;
  await step('table grid', 'fixture: the chair requests a loan for self (the member already has one), so Manage Loans has a pending loan with a detail row', async () => {
    const req = await post(main, 'loans.request', { groupId: ctx.gid, principalAmount: '500.00', repaymentPeriod: 1, purpose: '[TEST] table grid' });
    ready = req.status === 200 || req.status === 201;
    return { ok: ready, detail: `request=${req.status} ${ready ? '' : req.body.slice(0, 200)}` };
  });
  if (!ready) return;
  await step('table grid', 'sort by date column, newest first, detail rows stay under their loan', async () => {
    await main.send('Page.bringToFront');
    await main.nav('/pages/manage_loans.html?tab=all');
    await main.waitFor(`!!document.querySelector('#loansContainer tr.loan-standing-row') && document.querySelectorAll('#loansContainer tr:not(.loan-standing-row)').length>=2`, 45000, 'loans with a detail row');
    await ctx.sleep(600);
    const noOrphan = (x) => x.standing > 0 && !x.under.includes('ORPHAN');
    const desc = (k) => k.every((v, i) => i === 0 || k[i - 1] >= v);
    const asc = (k) => k.every((v, i) => i === 0 || k[i - 1] <= v);
    const a = await main.js(SNAP); // as opened: newest first
    await main.js(HEAD_CLICK('Applied'));  // 1st click on the head the table started sorted on: ascending
    await ctx.sleep(300);
    const b = await main.js(SNAP);
    await main.js(HEAD_CLICK('Applied'));  // 2nd: descending again
    await ctx.sleep(300);
    const c = await main.js(SNAP);
    await main.js(HEAD_CLICK('Borrower')); // another head sorts too
    await ctx.sleep(300);
    const d = await main.js(SNAP);
    const checks = {
      openedNewestFirst: a.sort === 'descending' && desc(a.keys) && noOrphan(a),
      ascending: b.sort === 'ascending' && asc(b.keys) && noOrphan(b),
      sameDetailRows: JSON.stringify([...a.under].sort()) === JSON.stringify([...b.under].sort()),
      descendingAgain: c.sort === 'descending' && desc(c.keys) && noOrphan(c),
      borrowerSort: d.sort === 'none' && noOrphan(d) && d.keys.length === a.keys.length,
    };
    return { ok: Object.values(checks).every(Boolean), detail: JSON.stringify({ checks, first: a, asc: b }).slice(0, 700) };
  });
  await step('table grid', 'drag a column wider -> full text shown, width kept after reload', async () => {
    await main.nav('/pages/manage_loans.html?tab=all');
    await main.waitFor(`!!document.querySelector('#loansTable .bntg-rz') && !!document.querySelector('#loansContainer td[data-label="Borrower"]')`, 45000, 'resize handles and loan rows');
    await main.js(`Object.keys(localStorage).filter(k=>/^bntg:w:/.test(k)).forEach(k=>localStorage.removeItem(k));true`);
    const col = 'Borrower';
    const COLCELLS = `(()=>{const th=[...document.querySelectorAll('#loansTable thead th')].find(t=>[...t.childNodes].filter(n=>n.nodeType===3).map(n=>n.textContent).join('').trim()===${JSON.stringify(col)});const i=th.cellIndex;return {th,tds:[...document.querySelectorAll('#loansContainer tr')].filter(t=>t.cells.length>1).map(t=>t.cells[i])}})()`;
    const geom = () => main.js(`(()=>{const {th,tds}=${COLCELLS};th.scrollIntoView({block:'center'});
      const r=th.querySelector('.bntg-rz').getBoundingClientRect();
      return {x:r.left+r.width/2,y:r.top+r.height/2,w:Math.round(th.getBoundingClientRect().width),cut:tds.filter(td=>[td,...td.querySelectorAll('*')].some(e=>e.scrollWidth>e.clientWidth+1)).length,n:tds.length}})()`);
    const move = (x, y, down) => main.send('Input.dispatchMouseEvent', { type: 'mouseMoved', x, y, button: down ? 'left' : 'none', buttons: down ? 1 : 0 });
    const dragBy = async (g, dx) => {
      await move(g.x, g.y, false);
      await main.send('Input.dispatchMouseEvent', { type: 'mousePressed', x: g.x, y: g.y, button: 'left', buttons: 1, clickCount: 1 });
      for (let i = 1; i <= 8; i++) await move(g.x + (dx * i) / 8, g.y, true);
      await main.send('Input.dispatchMouseEvent', { type: 'mouseReleased', x: g.x + dx, y: g.y, button: 'left', buttons: 0, clickCount: 1 });
      await ctx.sleep(250);
    };
    const g0 = await geom();
    await dragBy(g0, 70 - g0.w); // narrow: the names are cut
    const g1 = await geom();
    // Since 39a203d (tables fit the screen) long text WRAPS instead of being cut, so a narrowed column may cut nothing.
    const narrowOk = g1.w < g0.w;
    // hover a cut cell: its full text becomes its title
    const hov = await main.js(`(()=>{const {tds}=${COLCELLS};const td=tds.find(td=>[td,...td.querySelectorAll('*')].some(e=>e.scrollWidth>e.clientWidth+1));if(!td)return null;td.scrollIntoView({block:'center'});const r=td.getBoundingClientRect();return {x:r.left+r.width/2,y:r.top+r.height/2}})()`);
    if (hov) { await move(hov.x, hov.y, false); await ctx.sleep(250); }
    const titled = await main.js(`(()=>{const {tds}=${COLCELLS};return tds.filter(td=>[td,...td.querySelectorAll('*')].some(e=>e.scrollWidth>e.clientWidth+1)&&td.title.length>0).length})()`);
    const g2 = await geom();
    await dragBy(g2, 380); // wider: every name shows in full
    const g3 = await geom();
    const wideOk = g3.w >= g1.w + 300 && g3.cut === 0;
    const stored = await main.js(`Object.entries(localStorage).filter(([k])=>/^bntg:w:/.test(k)).map(([k,v])=>k+'='+v).join(';')`);
    await main.nav('/pages/manage_loans.html?tab=all');
    await main.waitFor(`!!document.querySelector('#loansTable .bntg-rz') && !!document.querySelector('#loansContainer td[data-label="Borrower"]')`, 45000, 'resize handles and rows after reload');
    await ctx.sleep(500);
    const g4 = await geom();
    const keptOk = Math.abs(g4.w - g3.w) <= 2 && g4.cut === 0;
    // double-click the edge: fits to the text (narrower than the wide drag, nothing cut)
    await move(g4.x, g4.y, false);
    for (const n of [1, 2]) {
      await main.send('Input.dispatchMouseEvent', { type: 'mousePressed', x: g4.x, y: g4.y, button: 'left', buttons: 1, clickCount: n });
      await main.send('Input.dispatchMouseEvent', { type: 'mouseReleased', x: g4.x, y: g4.y, button: 'left', buttons: 0, clickCount: n });
    }
    await ctx.sleep(300);
    const g5 = await geom();
    const fitOk = g5.cut === 0 && g5.w < g4.w;
    // phone width: card layout untouched (no handles, no inline widths), no sideways scroll
    await main.send('Page.bringToFront'); // a hidden tab never fires media-query change events
    await main.emulate(375, 812, true);
    await main.waitFor(`!matchMedia('(min-width: 769px)').matches && document.querySelectorAll('.bntg-rz').length===0`, 8000, 'grid torn down at phone width').catch(() => {}); // the change event needs a visible tab
    const ph = await main.js(`({handles:document.querySelectorAll('.bntg-rz').length,sized:document.querySelectorAll('#loansTable .bntg-w').length,sw:document.documentElement.scrollWidth,iw:window.innerWidth})`);
    await main.emulate(1280, 900, false);
    await ctx.sleep(600);
    const phoneOk = ph.handles === 0 && ph.sized === 0 && ph.sw <= ph.iw + 1;
    await main.js(`Object.keys(localStorage).filter(k=>/^bntg:w:/.test(k)).forEach(k=>localStorage.removeItem(k));true`);
    return { ok: narrowOk && (g1.cut === 0 || titled > 0) && wideOk && keptOk && fitOk && phoneOk, detail: JSON.stringify({ narrow: [g0.w, g1.w, g1.cut], titled, wide: [g3.w, g3.cut], reload: [g4.w, g4.cut], fit: [g5.w, g5.cut], phone: ph, stored }).slice(0, 600) };
  });
}

/**
 * C8 rates in ONE place: Rules > Group settings saves the amounts, interest and late fees (rules.get shows them as
 * typed), the late-fee guard refuses an enabled fee with no price and writes nothing, Payments and Loans only link
 * there, and the retired interest_penalties.html lands on Rules keeping its query. Restores the group's original
 * rules at the end (the share-out flow runs next on the same group). Saves Rules 1280 + 375 shots.
 */
async function ratesFlow(ctx) {
  const { step, main, gid } = ctx;
  ctx.setPhase('rates');
  const G = JSON.stringify(gid);
  const getRules = () => main.js(`fetch('/api/index.php?action=rules.get&groupId='+encodeURIComponent(${G}),{credentials:'same-origin'}).then(r=>r.json()).then(j=>j.data)`);
  const RULES_URL = `/pages/manage_rules.html?tab=governance&groupId=${encodeURIComponent(gid)}`;
  const ready = `(()=>{const t=document.getElementById('governanceTab'),b=document.getElementById('saveGovernanceBtn');return !!t&&t.classList.contains('active')&&!!b&&!b.hidden&&!b.disabled&&document.getElementById('seedMoneyAmountInput').value!==''})()`;
  const toast = (re) => `[...document.querySelectorAll('#toastContainer .toast')].some(t=>${re}.test(t.textContent))`;
  const KEYS = ['seedMoneyAmount', 'monthlyContributionAmount', 'monthlyContributionDayOfMonth', 'loanInterestRateMonth1',
    'loanInterestRateMonth2', 'loanInterestRateMonth3', 'loanInterestCalculationMethod', 'loanPenaltyEnabled', 'loanPenaltyType',
    'loanPenaltyPeriod', 'loanPenaltyDailyAmount', 'loanPenaltyGracePeriodDays', 'contributionPenaltyEnabled',
    'contributionPenaltyType', 'contributionPenaltyPeriod', 'contributionPenaltyDailyAmount', 'contributionPenaltyGracePeriodDays'];
  const before = await getRules();
  const WANT = { seedMoneyAmount: '1234.50', monthlyContributionAmount: '2345.75', monthlyContributionDayOfMonth: '7',
    loanInterestRateMonth1: '12.50', loanInterestRateMonth2: '11.25', loanInterestRateMonth3: '10.00', loanInterestCalculationMethod: 'flat_rate',
    loanPenaltyDailyAmount: '250.00', loanPenaltyGracePeriodDays: '2', contributionPenaltyDailyAmount: '150.00', contributionPenaltyGracePeriodDays: '4' };
  const FORM = { seedMoneyAmountInput: '1234.50', monthlyContributionAmountInput: '2345.75', monthlyContributionDayInput: '7',
    loanInterestMonth1Input: '12.50', loanInterestMonth2Input: '11.25', loanInterestMonth3Input: '10.00', loanInterestMethodInput: 'flat_rate',
    loanPenaltyPeriodInput: 'day', loanPenaltyTypeInput: 'fixed', loanPenaltyDailyAmountInput: '250.00', loanPenaltyGraceInput: '2',
    contributionPenaltyPeriodInput: 'day', contributionPenaltyTypeInput: 'fixed', contributionPenaltyDailyAmountInput: '150.00', contributionPenaltyGraceInput: '4' };

  await step('rates', 'Group settings saves rates -> rules.get shows them (strings as typed)', async () => {
    await main.nav(RULES_URL);
    await main.waitFor(ready, 30000, 'Group settings loaded');
    for (const [id, v] of Object.entries(FORM)) { const r = await main.setVal(id, v); if (r !== 'ok') return { ok: false, detail: `${id} ${r}` }; }
    await main.js(`document.getElementById('loanPenaltyEnabledInput').checked=true;document.getElementById('contributionPenaltyEnabledInput').checked=true;true`);
    await main.click('#saveGovernanceBtn');
    await main.waitFor(toast('/Group settings saved/'), 20000, 'saved toast');
    const R = await getRules();
    const diffs = Object.entries(WANT).filter(([k, v]) => String(R[k]) !== v).map(([k, v]) => `${k}: want ${v} got ${R[k]}`);
    const on = Number(R.loanPenaltyEnabled) === 1 && Number(R.contributionPenaltyEnabled) === 1;
    await main.js(`document.getElementById('seedMoneyAmountInput').scrollIntoView({block:'start'});true`);
    await ctx.sleep(400);
    await main.shot('15_rules_group_settings_1280');
    await main.emulate(375, 812, true);
    await ctx.sleep(900);
    const w = await main.js(`({sw:document.documentElement.scrollWidth, iw:window.innerWidth})`);
    await main.js(`document.getElementById('seedMoneyAmountInput').scrollIntoView({block:'start'});true`);
    await ctx.sleep(300);
    await main.shot('15_rules_group_settings_375');
    await main.emulate(1280, 900, false);
    return { ok: diffs.length === 0 && on && w.sw <= w.iw + 1, detail: diffs.join('; ') || `penaltiesOn=${on}; widths=${JSON.stringify(w)}` };
  });

  await step('rates', 'an enabled late fee with no price is refused in plain words and nothing is written', async () => {
    await main.nav(RULES_URL);
    await main.waitFor(ready, 30000, 'Group settings loaded');
    await main.setVal('seedMoneyAmountInput', '999.00');
    await main.setVal('contributionPenaltyDailyAmountInput', '');
    await main.js(`document.getElementById('contributionPenaltyEnabledInput').checked=true;true`);
    await main.click('#saveGovernanceBtn');
    await main.waitFor(toast('/late-contribution penalty/i'), 20000, 'guard toast');
    const msg = await main.js(`[...document.querySelectorAll('#toastContainer .toast')].map(t=>t.textContent.replace('\u00d7','').trim()).find(t=>/late-contribution penalty/i.test(t))`);
    const R = await getRules();
    const unchanged = String(R.seedMoneyAmount) === '1234.50' && String(R.contributionPenaltyDailyAmount) === '150.00';
    await main.shot('15_rules_guard');
    return { ok: unchanged && /Set the late-contribution penalty amount per day, or turn the penalty off/.test(msg), detail: `toast="${msg}"; seed=${R.seedMoneyAmount}; fee=${R.contributionPenaltyDailyAmount}` };
  });

  await step('rates', 'Payments and Loans show the link (Loans keeps limits and gates)', async () => {
    await main.nav('/pages/manage_payments.html');
    await main.waitFor(`!!document.querySelector('.bn-actionbar-right .btn-primary')`, 45000, 'payments bar');
    const more = await main.js(`[...document.querySelectorAll('.bn-actionbar-right .bn-more-item')].map(e=>e.textContent.trim())`);
    const oldModal = await main.js(`!!document.getElementById('paymentSettingsModal')`);
    await main.nav('/pages/manage_loans.html');
    await main.waitFor(`!!document.querySelector('.bn-actionbar-right .btn-primary') && (document.getElementById('spinner')||{classList:{contains:()=>true}}).classList.contains('hidden')`, 45000, 'loans bar');
    await ctx.sleep(1500);
    await main.js(`[...document.querySelectorAll('.bn-actionbar-right .bn-more-item')].find(e=>e.textContent.trim()==='Loan settings').click();true`);
    await main.waitFor(main.visible('#loanSettingsModal'), 20000, 'loan settings modal');
    const L = await main.js(`({href:(document.getElementById('loanRatesLink')||{}).getAttribute?document.getElementById('loanRatesLink').getAttribute('href'):null,
      text:(document.getElementById('loanRatesLink')||{}).textContent||null, interest:!!document.getElementById('interestMonth1'), penalty:!!document.getElementById('loanPenaltyRate'),
      keep:['minLoanAmount','maxLoanAmount','maxActiveLoans','requireArrearsClearedBeforeLoan','requirePenaltiesClearedBeforeLoan'].every(id=>!!document.getElementById(id))})`);
    await main.shot('15_loans_settings_link');
    const okLoans = L.href === `manage_rules.html?tab=governance&groupId=${encodeURIComponent(gid)}` && L.text === 'Edit in Rules > Group settings' && !L.interest && !L.penalty && L.keep;
    const okPay = more.includes('Edit rates in Rules > Group settings') && !more.includes('Rates & penalties') && !oldModal;
    return { ok: okLoans && okPay, detail: JSON.stringify({ more, oldModal, loans: L }) };
  });

  await step('rates', 'the Payments link opens Rules on the Group settings tab for the same group', async () => {
    await main.nav('/pages/manage_payments.html');
    await main.waitFor(`!!document.querySelector('.bn-actionbar-right .btn-primary')`, 45000, 'payments bar');
    await ctx.sleep(1500);
    await main.js(`[...document.querySelectorAll('.bn-actionbar-right .bn-more-item')].find(e=>/^Edit rates in Rules/.test(e.textContent.trim())).click();true`);
    await main.waitFor(`/manage_rules\\.html$/.test(location.pathname)`, 20000, 'on Rules');
    await main.waitFor(ready, 30000, 'Group settings loaded');
    const q = await main.js(`Object.fromEntries(new URLSearchParams(location.search))`);
    return { ok: q.tab === 'governance' && q.groupId === gid, detail: JSON.stringify(q) };
  });

  await step('rates', 'interest_penalties.html?groupId=X lands on Rules > Group settings with groupId kept; not in the sidebar', async () => {
    await main.nav(`/pages/interest_penalties.html?groupId=${encodeURIComponent(gid)}&x=1&tab=old`);
    await main.waitFor(`/manage_rules\\.html$/.test(location.pathname)`, 20000, 'redirected to Rules');
    await main.waitFor(ready, 30000, 'Group settings loaded');
    const r = await main.js(`({q:Object.fromEntries(new URLSearchParams(location.search)), nav:!!document.querySelector('a[href*="interest_penalties"]')})`);
    return { ok: r.q.groupId === gid && r.q.x === '1' && r.q.tab === 'governance' && !r.nav, detail: JSON.stringify(r) };
  });

  await step('rates', 'the group\'s original rules are restored (API)', async () => {
    const body = { groupId: gid };
    for (const k of KEYS) if (before && before[k] !== null && before[k] !== undefined) body[k] = before[k];
    const res = await main.js(`fetch('/api/index.php?action=rules.update',{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/json'},body:${JSON.stringify(JSON.stringify(body))}}).then(r=>r.status)`);
    const R = await getRules();
    // A column that was NULL cannot be set back to NULL through rules.update (it takes amounts only); those are listed,
    // and the test group is deleted at the end of the run anyway.
    const settable = KEYS.filter(k => before && before[k] !== null && before[k] !== undefined);
    const diffs = settable.filter(k => String(before[k]) !== String(R[k])).map(k => `${k}: was ${before[k]} now ${R[k]}`);
    const leftFromNull = KEYS.filter(k => !settable.includes(k)).map(k => `${k}=${R[k]}`);
    return { ok: res === 200 && diffs.length === 0, detail: `status=${res}; ${diffs.join('; ') || 'restored'}; was null, left: ${leftFromNull.join(', ') || 'none'}` };
  });
}

/** U12: Settings is drawn in the shell the person came from (member -> member sidebar; admin in User View -> member sidebar; admin in Admin View -> admin sidebar). */
async function settingsViewFlow(ctx) {
  const { step, main } = ctx;
  ctx.setPhase('settings-view');
  const mctx = await ctx.newContext();
  const mem = await ctx.newTab('member-u12', mctx, 1280, 900, false);
  await step('settings view', 'member signs in (fresh context)', async () => {
    await ctx.login(mem, ctx.member.email, ctx.member.pw);
    await mem.waitFor(`!/login\.html/.test(location.pathname)`, 20000, 'leave login');
    return { ok: true };
  });
  const shell = (tab) => tab.js(`({path:location.pathname.split('/').pop(), user:!!document.querySelector('.sidebar-nav-item[data-nav="user_dashboard"]'), admin:!!document.querySelector('.sidebar-nav-item[data-nav="payments"]'),
    settingsActive:!!document.querySelector('.sidebar-nav-item.active[data-nav="settings"]'), title:(document.querySelector('.topbar-title')||{}).textContent||null, view:sessionStorage.getItem('viewMode')})`);
  const clickSettings = async (tab, fromPath, readyNav) => {
    await tab.nav(fromPath);
    await tab.waitFor(`!!document.querySelector('.sidebar-nav-item[data-nav="${readyNav}"]') && !!document.querySelector('.sidebar-nav-item[data-nav="settings"]')`, 30000, 'sidebar on ' + fromPath);
    await ctx.sleep(1500); // the router and the group lookup settle
    await tab.click('.sidebar-nav-item[data-nav="settings"]');
    await tab.waitFor(`/settings\.html$/.test(location.pathname) && !!document.querySelector('.sidebar-nav-item.active[data-nav="settings"]')`, 30000, 'Settings opened');
    await ctx.sleep(800);
    const swapped = await shell(tab);
    await tab.js(`location.reload()`);   // a fresh load of the same page keeps the same shell
    await tab.waitFor(`!!document.querySelector('.sidebar-nav-item[data-nav="settings"]')`, 30000, 'sidebar after reload');
    await ctx.sleep(1500);
    return { swapped, reloaded: await shell(tab) };
  };
  await step('settings view', 'member clicks Settings -> member sidebar (also after a reload)', async () => {
    const r = await clickSettings(mem, '/pages/user_dashboard.html', 'user_dashboard');
    await mem.shot('16_settings_member');
    await mem.emulate(375, 812, true);
    await ctx.sleep(900);
    const w = await mem.js(`({sw:document.documentElement.scrollWidth, iw:window.innerWidth})`);
    await mem.shot('16_settings_member_375');
    await mem.emulate(1280, 900, false);
    const good = (x) => x.path === 'settings.html' && x.user && !x.admin && x.settingsActive && x.view === 'user';
    return { ok: good(r.swapped) && good(r.reloaded) && w.sw <= w.iw + 1, detail: JSON.stringify({ ...r, widths375: w }) };
  });
  await step('settings view', 'admin in User View clicks Settings -> member sidebar (also after a reload)', async () => {
    const r = await clickSettings(main, '/pages/user_dashboard.html', 'user_dashboard');
    await main.shot('16_settings_admin_userview');
    const good = (x) => x.path === 'settings.html' && x.user && !x.admin && x.settingsActive && x.view === 'user';
    return { ok: good(r.swapped) && good(r.reloaded), detail: JSON.stringify(r) };
  });
  await step('settings view', 'admin in Admin View clicks Settings -> admin sidebar (also after a reload)', async () => {
    const r = await clickSettings(main, '/pages/admin_dashboard.html', 'payments');
    await main.shot('16_settings_admin_adminview');
    const good = (x) => x.path === 'settings.html' && x.admin && !x.user && x.settingsActive && x.view === 'admin';
    return { ok: good(r.swapped) && good(r.reloaded), detail: JSON.stringify(r) };
  });
  await step('settings view', 'a person who administers no group never gets the admin sidebar, even with viewMode=admin', async () => {
    await mem.js(`sessionStorage.setItem('viewMode','admin');true`);
    await mem.nav('/pages/settings.html');
    await mem.waitFor(`!!document.querySelector('.sidebar-nav-item[data-nav="settings"]')`, 30000, 'sidebar');
    await ctx.sleep(1000);
    const x = await shell(mem);
    return { ok: x.user && !x.admin && x.view === 'user', detail: JSON.stringify(x) };
  });
}

export async function runSheetFlows(ctx) {
  await downloadsFlow(ctx);

  // ======== TASK 10 appends its flows here: ========
  await sheetFlow(ctx);    // flow "sheet"   (contribution sheet grid)
  await membersFlow(ctx);  // flow "members" (members screen)
  await shellFlow(ctx);    // flow "shell"   (U3 page shell: top bar title = nav label)
  await moneyPagesFlow(ctx); // flow "money pages" (U1a + U2: plain words, fewer cards)
  await memberPagesFlow(ctx); // flow "member pages" (U1c: 3 cards, plain words)
  await ratesFlow(ctx);       // flow "rates" (C8: rates and late fees in ONE place, Rules > Group settings)
  await settingsViewFlow(ctx); // flow "settings view" (U12: Settings keeps the shell the person came from)
  await dateTimeFlow(ctx);     // flow "date time" (U10: repayment and payment rows show date and time)
  await gridFlow(ctx);         // flow "table grid" (U14: sort any head, detail rows glued, resizable columns)
  // =================================================
}
