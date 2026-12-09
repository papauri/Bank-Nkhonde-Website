// Browser flows for My statement (SIMPLIFY_PLAN C14), money in the group (C12), the select-box text fix, and the
// admin "Send reset email" button (SECURITY_PLAN A).
// NOT run on its own: tests/browser/full_pass.mjs imports runStatementFlows() and calls it LAST (after the share-out
// flows, which move the test group's cycle start to this year and approve the seed payments, so the figures are real),
// before its cleanup, reusing its PHP server (mail sink), Chrome, step(), login() and users. TEST DB only; nothing is
// sent (mail goes to the sink outbox).
//
// ctx: step, main (chair Tab), newTab, newContext, login, sleep, gid, member {email, pw}, waitMail, setPhase.

const api = (tab, action, params) => tab.js(
  `fetch('/api/index.php?action=${action}&' + new URLSearchParams(${JSON.stringify(params)}),{credentials:'same-origin'})`
  + `.then(r=>r.json()).then(j=>j.data ?? j)`);

/** Every visible select on the page: is its text inside the box (not clipped)? */
const selectsFit = (tab) => tab.js(`[...document.querySelectorAll('select')].filter(s=>s.offsetParent!==null).map(s=>{
  const cs=getComputedStyle(s); const lh=parseFloat(cs.fontSize)*1.15;
  const inner=s.clientHeight-parseFloat(cs.paddingTop)-parseFloat(cs.paddingBottom);
  return {id:s.id||s.className, h:s.clientHeight, inner:Math.round(inner), fits: inner>=lh};})`);

export async function runStatementFlows(ctx) {
  const { step, main, sleep, gid } = ctx;
  ctx.setPhase('statement');

  const mctx = await ctx.newContext();
  const mem = await ctx.newTab('member-stmt', mctx, 1280, 900, false);
  await step('stmt', 'member signs in (fresh context)', async () => {
    await ctx.login(mem, ctx.member.email, ctx.member.pw);
    await mem.waitFor(`!location.pathname.endsWith('login.html')`, 30000, 'left login page');
  });

  // ---- My statement ----
  await mem.nav(`/pages/user_analytics.html?groupId=${gid}`);
  await sleep(2500);
  const st = await api(mem, 'statement.get', { groupId: gid });
  await step('stmt', 'statement.get carries summary, monthly and ifCycleEndedToday', () => ({
    ok: !!(st && st.summary && Array.isArray(st.monthly) && st.ifCycleEndedToday),
    detail: JSON.stringify({ summary: st?.summary?.contributed, months: st?.monthly?.length, cycle: st?.ifCycleEndedToday }).slice(0, 300) }));
  await step('stmt', 'chart draws one bar pair per month with a legend', async () => {
    await mem.waitFor(`!!document.querySelector('#savedBorrowedChart svg') || /No money/i.test(document.getElementById('savedBorrowedChart')?.textContent||'')`, 15000, 'chart');
    const n = await mem.js(`document.querySelectorAll('#savedBorrowedChart svg rect').length`);
    const legend = await mem.js(`document.getElementById('savedBorrowedBlock').innerText`);
    const months = (st?.monthly || []).length;
    await mem.shot('stmt_1280');
    return { ok: months === 0 || (n >= months && /Saved/.test(legend) && /Borrowed/.test(legend)), detail: `months=${months} rects=${n}` };
  });
  await step('stmt', '"Show by month" opens a table with one row per month', async () => {
    if (!(st?.monthly || []).length) return { ok: true, detail: 'no months (toggle hidden)' };
    await mem.click('#savedBorrowedToggle'); await sleep(400);
    const rows = await mem.js(`document.querySelectorAll('#savedBorrowedTable tbody tr').length`);
    const shown = await mem.js(mem.visible('#savedBorrowedTable'));
    return { ok: shown && rows >= st.monthly.length, detail: `rows=${rows} months=${st.monthly.length}` };
  });
  await step('stmt', '"If the cycle ended today" line shows the server figure', async () => {
    const t = await mem.text('#cycleLineText');
    const c = st?.ifCycleEndedToday || {};
    const want = c.hidden ? 'Hidden' : (c.available === false ? (c.reason || '') : String(c.takeHome || '').replace(/\.00$/, ''));
    const digits = (s) => String(s).replace(/[^0-9]/g, '');
    const ok = !!t && (c.hidden ? /Hidden/.test(t) : c.available === false ? t.length > 0 : digits(t).includes(digits(want)));
    return { ok, detail: `line="${(t || '').slice(0, 160)}" takeHome=${c.takeHome}` };
  });
  await step('stmt', 'Recent activity table lists rows with a See all link', async () => {
    const rows = await mem.js(`document.querySelectorAll('#recentActivity tbody tr').length`);
    const href = await mem.js(`document.getElementById('recentActivitySeeAll')?.getAttribute('href')||''`);
    return { ok: rows >= 1 && rows <= 10 && /activity\.html/.test(href), detail: `rows=${rows} href=${href}` };
  });
  await step('stmt', 'My statement fits at 375px', async () => {
    await mem.emulate(375, 800, true); await sleep(800);
    const w = await mem.scrollW(); await mem.shot('stmt_375'); await mem.emulate(1280, 900, false);
    return { ok: w.scrollWidth <= w.innerWidth + 1, detail: JSON.stringify(w) };
  });

  // ---- Money in the group (member dashboard + loan request) ----
  await mem.nav(`/pages/user_dashboard.html?groupId=${gid}`);
  await sleep(3000);
  const gm = await api(mem, 'payments.groupMoney', { groupId: gid });
  await step('money', 'dashboard shows Money in the group = payments.groupMoney', async () => {
    await mem.waitFor(mem.visible('#groupLendingCard'), 30000, 'group lending card');
    // The card starts folded ("Show"); open it the way a member would.
    await mem.js(`(()=>{const t=document.getElementById('groupLendingToggle');if(t&&t.getAttribute('aria-expanded')!=='true')t.click();})()`);
    await mem.waitFor(mem.visible('#groupLendingBody'), 10000, 'group lending body');
    await mem.js(`document.getElementById('groupLendingCard').scrollIntoView({block:'start'})`);
    const txt = await mem.js(`document.body.innerText`);
    const i = txt.toLowerCase().indexOf('money in the group');
    const near = i >= 0 ? txt.slice(i, i + 160) : '';
    const digits = (s) => String(s).replace(/[^0-9]/g, '');
    await mem.shot('money_dashboard');
    return { ok: i >= 0 && digits(near).includes(digits(gm?.moneyInGroupNow).replace(/00$/, '')), detail: `server=${gm?.moneyInGroupNow} card="${near.replace(/\s+/g, ' ').slice(0, 120)}"` };
  });
  await step('money', 'loan request shows "can lend up to" and warns above it without blocking', async () => {
    // The test member already holds the most loans allowed, so the button only says why (a toast). The dashboard's
    // own deep link (?open=loan-request, used by the Loan payments page) opens the same form; the server still
    // decides on submit, and nothing is submitted here.
    await mem.nav(`/pages/user_dashboard.html?groupId=${gid}&open=loan-request`);
    await mem.waitFor(`/can lend up to/i.test(document.getElementById('loanGroupMoneyLine')?.textContent||'')`, 20000, 'can-lend line');
    const line = await mem.text('#loanGroupMoneyLine');
    const over = Math.floor(Number(gm?.availableToLend || 0)) + 1000;
    await mem.js(`(()=>{const e=document.getElementById('loanAmount');e.focus();e.value='${over}';e.dispatchEvent(new Event('input',{bubbles:true}));})()`);
    await sleep(500);
    const warn = await mem.js(mem.visible('#loanAmountOverPot'));
    const submitDisabled = await mem.js(`(()=>{const f=document.getElementById('loanAmount')?.form;const b=f&&f.querySelector('[type=submit]');return b?b.disabled:null})()`);
    await mem.shot('money_loan_modal');
    return { ok: /can lend up to/i.test(line || '') && warn && submitDisabled !== true, detail: `line="${line}" warn=${warn} submitDisabled=${submitDisabled}` };
  });

  // ---- select boxes never clip their text (Activity filters, owner screenshot 2026-12-09) ----
  await step('selects', 'Activity filters: every select shows its whole text (member)', async () => {
    await mem.nav(`/pages/activity.html?groupId=${gid}`); await sleep(2500);
    const r = await selectsFit(mem); await mem.shot('activity_member');
    return { ok: r.length > 0 && r.every(x => x.fits), detail: JSON.stringify(r).slice(0, 300) };
  });
  await step('selects', 'Activity filters: every select shows its whole text (chair)', async () => {
    await main.nav(`/pages/activity.html?groupId=${gid}`); await sleep(2500);
    const r = await selectsFit(main); await main.shot('activity_chair');
    return { ok: r.length > 0 && r.every(x => x.fits), detail: JSON.stringify(r).slice(0, 300) };
  });

  // ---- admin "Send reset email" (SECURITY_PLAN A) ----
  await step('reset', 'chair: Send reset email on Manage members -> toast + mail to the member only', async () => {
    const before = await ctx.waitMail(ctx.member.email, /Reset your/i, 400);
    await main.nav(`/pages/manage_members.html?groupId=${gid}`);
    await main.waitFor(`[...document.querySelectorAll('tr')].some(r=>r.textContent.includes(${JSON.stringify(ctx.member.email.slice(0, 12))}))`, 30000, 'member row');
    // The action sits in the member row's "More" menu.
    const opened = await main.js(`(()=>{const r=[...document.querySelectorAll('tr')].find(r=>r.textContent.includes(${JSON.stringify(ctx.member.email.slice(0, 12))}));
      const m=r&&[...r.querySelectorAll('button')].find(b=>/^More/.test(b.textContent.trim())); if(!m)return 'no More'; m.click(); return 'ok';})()`);
    await sleep(500);
    const clicked = await main.js(`(()=>{const bs=[...document.querySelectorAll('button')].filter(b=>b.textContent.trim()==='Send reset email'&&b.offsetParent!==null);
      if(!bs.length)return 'none'; bs[0].click(); return 'ok:'+bs.length;})()`);
    await main.waitFor(`/Reset email sent/i.test(document.body.innerText)`, 20000, 'toast').catch(() => {});
    const toast = await main.js(`[...document.querySelectorAll('.toast,.bn-toast,[role=status],[role=alert]')].map(e=>e.textContent.trim()).join(' | ')`);
    let mail = null; const t0 = Date.now();
    while (Date.now() - t0 < 15000) { const m = await ctx.waitMail(ctx.member.email, /Reset your/i, 400); if (m && (!before || m.file !== before.file)) { mail = m; break; } await sleep(300); }
    await main.shot('reset_toast');
    return { ok: opened === 'ok' && String(clicked).startsWith('ok') && /Reset email sent/i.test(toast || '') && !!mail, detail: `more=${opened} click=${clicked} toast="${(toast || '').slice(0, 100)}" newMail=${mail ? mail.subject : 'none'}` };
  });
}
