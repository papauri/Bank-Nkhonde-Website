// Phone sweep (owner 2026-12-09: "everything looks good on mobile devices starting from the landing page. Perfectly
// aligned, no cut offs"). Every page at 360 x 800 (the narrowest common Android width) as a visitor, the chair and a
// member: no sideways scroll, nothing sticking out of the screen, no form control or button whose text is cut off.
// NOT run on its own: tests/browser/full_pass.mjs imports runMobileSweep() and calls it at the end, before cleanup,
// reusing its server, Chrome and users. Read-only: it only opens pages. Screenshots: <here>/fp_NN_m_<role>_<page>.jpg.
//
// ctx: step, main (chair Tab), newTab, newContext, login, sleep, gid, member {email, pw}, here, project, setPhase.
import { readdirSync } from 'node:fs';
import { join } from 'node:path';

const W = 360, H = 800;

/** Runs in the page: what sticks out or is cut off. Elements inside a sideways-scrolling box (tables) are skipped. */
const PROBE = `(() => {
  const vw = innerWidth, out = { sw: document.documentElement.scrollWidth, vw, sticking: [], clipped: [] };
  const name = (e) => e.tagName.toLowerCase() + (e.id ? '#' + e.id : '') + (e.classList.length ? '.' + [...e.classList].slice(0, 2).join('.') : '');
  const inScroller = (e) => { for (let p = e.parentElement; p && p !== document.body; p = p.parentElement) { const o = getComputedStyle(p).overflowX; if (o === 'auto' || o === 'scroll' || o === 'hidden') return true; } return false; };
  // A closed slide-out menu (fixed, moved off screen) and empty decoration are not "cut off": only text, controls and
  // images that are PART visible on screen count. A whole element off screen shows up in sw (sideways scroll) instead.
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

async function sweep(ctx, tab, role, pages, shotsDir) {
  const { step, sleep } = ctx;
  await tab.emulate(W, H, true);
  for (const page of pages) {
    const path = page.startsWith('pages/') ? `/${page}?groupId=${ctx.gid}` : `/${page}`;
    await step('mobile', `${role} ${page} at ${W}px: aligned, nothing cut off`, async () => {
      await tab.nav(path); await sleep(1500);
      // Wait (up to 10s) for "Loading ..." placeholders to go, so the shot shows the real page.
      await tab.waitFor(`![...document.querySelectorAll('body *')].some(e => e.offsetParent !== null && e.children.length === 0 && /^Loading\\b/.test(e.textContent.trim()))`, 10000, 'page loaded').catch(() => {});
      const r = await tab.js(PROBE);
      const file = `${role}_${page.replace(/^pages\//, '').replace(/\.html$/, '')}`;
      try { await tab.shot('m_' + file); } catch {}
      const ok = r.sw <= r.vw + 1 && r.sticking.length === 0 && r.clipped.length === 0;
      const at = await tab.js('location.pathname');
      return { ok, detail: `at=${at} sw=${r.sw}/${r.vw}` + (r.sticking.length ? ' STICKING ' + r.sticking.join(', ') : '') + (r.clipped.length ? ' CLIPPED ' + r.clipped.join(', ') : '') };
    });
  }
  await tab.emulate(1280, 900, false);
}

export async function runMobileSweep(ctx) {
  ctx.setPhase('mobile');
  const shotsDir = null;
  const all = readdirSync(join(ctx.project, 'pages')).filter(f => f.endsWith('.html')).sort().map(f => 'pages/' + f);
  const publicPages = ['index.html', 'login.html', 'pages/admin_registration.html', 'pages/reset_password.html', 'pages/accept_invite.html', 'pages/verify_email.html']
    .filter(p => p.startsWith('pages/') ? all.includes(p) : true);

  const anonCtx = await ctx.newContext();
  const anon = await ctx.newTab('anon-mobile', anonCtx, W, H, true);
  await sweep(ctx, anon, 'visitor', publicPages, shotsDir);

  await sweep(ctx, ctx.main, 'chair', ['index.html', ...all], shotsDir);

  const mctx = await ctx.newContext();
  const mem = await ctx.newTab('member-mobile', mctx, 1280, 900, false);
  await ctx.login(mem, ctx.member.email, ctx.member.pw);
  await mem.waitFor(`!location.pathname.endsWith('login.html')`, 30000, 'member left login');
  await sweep(ctx, mem, 'member', all, shotsDir);
}
