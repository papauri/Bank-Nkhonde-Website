// Browser flow for the share-out page (pages/cycle_shareout.html, SHAREOUT_PLAN D3 + D8).
// NOT run on its own: tests/browser/full_pass.mjs imports runShareoutFlows() and calls it LAST (after the sheet
// flows), before its cleanup, reusing its PHP server (mail sink), Chrome, step() and the chair's tab.
// TEST DB only (the '[TEST] Full Pass Group' that full_pass creates and cleanup_rows.php removes). Nothing is sent and
// the cycle is NEVER settled: cycle.payout.adjust writes nothing, and the test never calls cycle.settle.
//
// ctx (built by full_pass.mjs): step, main (chair Tab, 1280x900), sleep, gid, setPhase. Same as sheet_pass.mjs.
//
// Fixture: full_pass makes the group with cycleStartDate = 1 Jan NEXT year, and the share-out counts payments by
// paidAt inside the cycle window, so every figure would be 0.00. The flow moves the TEST group's cycle start to
// 1 Jan this year, turns "savings back" on, and approves the pending seed-money payment the downloads flow made (the
// member's own upload; C2: the chair's records counted at once), so the chair and the member each have a real gross
// payout to adjust.

const PAGE = '/pages/cycle_shareout.html';
const THIS_YEAR = new Date().getFullYear();

/** "MWK 1,234.50" / "1234.50" / "(MWK 1.00)" -> integer minor units as a string of digits with sign. Test-side only. */
function minor(text) {
  const s = String(text == null ? '' : text).trim();
  const neg = /^\(|^-|^MWK\s*-/.test(s);
  const m = /(\d[\d,]*)(?:\.(\d{1,2}))?/.exec(s);
  if (!m) return null;
  const v = BigInt(m[1].replace(/,/g, '')) * 100n + BigInt((m[2] || '0').padEnd(2, '0'));
  return neg ? -v : v;
}
const fromMinor = (v) => `${v / 100n}.${String(v % 100n).padStart(2, '0')}`;

async function api(tab, action, body) {
  return tab.js(`fetch('/api/index.php?action=${action}',{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/json'},body:JSON.stringify(${JSON.stringify(body)})}).then(async r=>({status:r.status,body:await r.text()}))`);
}
async function get(tab, action, params) {
  const q = new URLSearchParams(params).toString();
  return tab.js(`fetch('/api/index.php?action=${action}&${q}',{credentials:'same-origin'}).then(async r=>({status:r.status,json:await r.json().catch(()=>null)}))`);
}

/** The table as the page shows it: one entry per tbody row, plus the tfoot totals. */
function readTable(tab) {
  return tab.js(`(()=>{
    const cell=(tr,i)=>{const td=tr.children[i];return td?td.textContent.replace(/\\s+/g,' ').trim():null;};
    const rows=[...document.querySelectorAll('#payoutTableBody tr[data-uid]')].map(tr=>({uid:tr.dataset.uid,
      gross:cell(tr,3), takeHome:cell(tr,5), pinned:tr.classList.contains('so-pinned')}));
    const f=document.querySelector('#payoutTableFoot tr');
    return {rows, totals:f?{gross:cell(f,3), loan:cell(f,4), takeHome:cell(f,5)}:null};
  })()`);
}

async function openPage(tab) {
  await tab.nav(PAGE);
  await tab.waitFor(`!!document.querySelector('#payoutTableFoot tr') && !document.getElementById('shareoutContent').hidden`, 40000, 'share-out table');
}

async function shareoutFlow(ctx) {
  const { step, main } = ctx;
  ctx.setPhase('shareout');
  let before = null; // the server preview before any adjustment

  await step('shareout', `fixture: test group's cycle starts 1 Jan ${THIS_YEAR}, savings back on, pending seed money approved`, async () => {
    const r = await api(main, 'rules.update', { groupId: ctx.gid, cycleDurationStartDate: `${THIS_YEAR}-01-01`, shareOutReturnsCapital: true });
    if (r.status !== 200) return { ok: false, detail: `rules.update=${r.status} ${r.body.slice(0, 200)}` };
    const list = await get(main, 'payments.list', { groupId: ctx.gid });
    const pend = ((list.json && list.json.data && list.json.data.payments) || [])
      .filter(p => p.paymentType === 'seed_money' && p.approvalStatus === 'pending');
    const codes = [];
    for (const p of pend) codes.push((await api(main, 'payments.approve', { paymentId: p.paymentId })).status);
    const pv = await get(main, 'cycle.payout.preview', { groupId: ctx.gid });
    before = pv.json && pv.json.data;
    const withGross = before ? before.members.filter(m => minor(m.payoutAmount) >= 100n).length : 0;
    return { ok: codes.length >= 1 && codes.every(c => c === 200) && pv.status === 200 && withGross >= 2,
      detail: `approved=${JSON.stringify(codes)}; preview=${pv.status}; members=${before ? before.members.length : '-'}; with gross>=1.00: ${withGross}` };
  });
  if (!before) return;

  await step('shareout', 'page shows one row per member, totals row = server totals, Settle follows canSettle', async () => {
    await openPage(main);
    const t = await readTable(main);
    const s = before.summary;
    const uidsOk = t.rows.length === before.members.length && before.members.every(m => t.rows.some(r => r.uid === m.uid));
    const totOk = !!t.totals && minor(t.totals.gross) === minor(s.totalPayout) && minor(t.totals.takeHome) === minor(s.totalNetPayout)
      && minor(t.totals.loan) === minor(s.totalLoanOffset);
    const rowsOk = before.members.every(m => { const r = t.rows.find(x => x.uid === m.uid); return r && minor(r.gross) === minor(m.payoutAmount) && minor(r.takeHome) === minor(m.netPayout); });
    const ui = await main.js(`(()=>({settleDisabled:document.getElementById('settleBtn').disabled, settleShown:!document.getElementById('settleSection').hidden,
      blockers:document.getElementById('blockersSection').hidden?0:document.querySelectorAll('#blockerList li').length,
      pendingLink:!!document.querySelector('#blockerList a[href*="tab=pending"]'), helps:document.querySelectorAll('#payoutTable thead .bn-info-toggle').length,
      lines:document.querySelectorAll('#summaryList li').length}))()`);
    const settleOk = ui.settleShown && ui.settleDisabled === (s.canSettle !== true);
    const pendingOk = s.pendingPayments > 0 ? ui.pendingLink : true;
    await main.shot('12_shareout_1280');
    return { ok: uidsOk && totOk && rowsOk && settleOk && pendingOk && ui.helps >= 5 && ui.lines >= 3,
      detail: `rows=${t.rows.length}/${before.members.length}; totals=${JSON.stringify(t.totals)} vs ${s.totalPayout}/${s.totalNetPayout}; canSettle=${s.canSettle}; pending=${s.pendingPayments}; ui=${JSON.stringify(ui)}` };
  });

  // Who to adjust: the first member with a gross of at least 1.00; lower them by exactly 1.00.
  const target = before.members.find(m => minor(m.payoutAmount) >= 100n);
  const origGross = minor(target.payoutAmount);
  const newAmount = fromMinor(origGross - 100n);
  const reason = 'Test: lower by 1.00';

  await step('shareout', 'a payout that would take another member below 0 is refused next to the row (422), table unchanged', async () => {
    const tooBig = fromMinor(minor(before.summary.totalPayout) + 100n);
    await main.click(`#payoutTableBody button[data-adjust-uid="${target.uid}"]`);
    await main.waitFor(main.visible('#adjustPanel'), 10000, 'adjust panel');
    await main.setVal('adjAmount', tooBig); await main.setVal('adjReason', reason);
    await main.click('#adjApply');
    await main.waitFor(main.visible('#adjError'), 20000, 'refusal message');
    const msg = await main.text('#adjError');
    const t = await readTable(main);
    const same = minor(t.totals.gross) === minor(before.summary.totalPayout) && t.rows.every(r => !r.pinned);
    await main.click('#adjCancel');
    return { ok: !!msg && /below/i.test(msg) && same, detail: `msg="${msg}"; unchanged=${same}` };
  });

  await step('shareout', `Set payout ${target.fullName} -1.00 with a reason -> others change, total unchanged (DOM = server answer)`, async () => {
    await main.click(`#payoutTableBody button[data-adjust-uid="${target.uid}"]`);
    await main.waitFor(main.visible('#adjustPanel'), 10000, 'adjust panel');
    await main.setVal('adjAmount', newAmount); await main.setVal('adjReason', reason);
    await main.click('#adjApply');
    await main.waitFor(`!!document.querySelector('#payoutTableBody tr.so-pinned[data-uid="${target.uid}"]')`, 20000, 'pinned row');
    const t = await readTable(main);
    const srv = await api(main, 'cycle.payout.adjust', { groupId: ctx.gid, adjustments: [{ uid: target.uid, amount: newAmount, reason }] });
    const after = srv.status === 200 ? JSON.parse(srv.body).data : null;
    if (!after) return { ok: false, detail: `adjust=${srv.status} ${srv.body.slice(0, 200)}` };
    const domMatchesServer = after.members.every(m => { const r = t.rows.find(x => x.uid === m.uid); return r && minor(r.gross) === minor(m.payoutAmount) && minor(r.takeHome) === minor(m.netPayout); });
    const targetRow = t.rows.find(r => r.uid === target.uid);
    const othersChanged = before.members.filter(m => m.uid !== target.uid)
      .some(m => minor(t.rows.find(r => r.uid === m.uid).gross) !== minor(m.payoutAmount));
    const totalSame = minor(t.totals.gross) === minor(before.summary.totalPayout) && minor(after.summary.totalPayout) === minor(before.summary.totalPayout);
    const takeHomeTotal = minor(t.totals.takeHome) === minor(after.summary.totalNetPayout);
    const clearShown = await main.js(`!document.getElementById('clearAdjBtn').hidden`);
    await main.shot('12_shareout_adjusted');
    return { ok: domMatchesServer && minor(targetRow.gross) === origGross - 100n && othersChanged && totalSame && takeHomeTotal && clearShown,
      detail: `target ${fromMinor(origGross)} -> ${targetRow.gross}; total ${t.totals.gross} (was ${before.summary.totalPayout}); domMatchesServer=${domMatchesServer}; othersChanged=${othersChanged}; clearShown=${clearShown}` };
  });

  await step('shareout', 'Discard changes (confirm accepted) puts every figure back to the plain preview', async () => {
    await main.click('#clearAdjBtn');
    await main.waitFor(`!document.querySelector('#payoutTableBody tr.so-pinned') && document.getElementById('clearAdjBtn').hidden`, 20000, 'adjustments cleared');
    const t = await readTable(main);
    const back = before.members.every(m => { const r = t.rows.find(x => x.uid === m.uid); return r && minor(r.gross) === minor(m.payoutAmount); });
    return { ok: back && minor(t.totals.gross) === minor(before.summary.totalPayout), detail: `back=${back}; total=${t.totals.gross}` };
  });

  await step('shareout', 'share-out page at 375px: no page sideways scroll', async () => {
    await main.emulate(375, 812, true);
    await openPage(main);
    const w = await main.scrollW();
    await main.shot('12_shareout_375');
    await main.emulate(1280, 900, false);
    return { ok: w.scrollWidth <= 375, detail: JSON.stringify(w) };
  });
}

export async function runShareoutFlows(ctx) {
  await shareoutFlow(ctx);
}
