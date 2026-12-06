# UI refresh plan (owner brief 2026-12-04). Visual only: no behaviour, API or money logic.

Status: BUILT 2026-12-07 (steps a-d; approve_registrations.html not restyled yet). Proof: tests/browser/ui_shots.mjs over every page as anon/admin/member at 1280+375 (tests/out/ui_refresh/after_all/: no sideways scroll, no new console errors); full_pass 61 PASS 0 FAIL; reviewer PASS (no logic in the JS diffs).
Before-shots: tests/out/ui_refresh/before/<role>_<page>_<1280|375>.jpg + report.json (git-ignored). Seed: throwaway
[TEST] group with 1 chair + 5 members, seed/contributions paid, 1 approved loan, 1 pending loan (test DB, ledger cleanup at end).

## 1. Rejected patterns (owner: "boring and very AI looking", My Analytics, 2026-12-04)
Remove app-wide, never reproduce:
- centred hero on a faint gradient/tinted panel with a thin gold gradient rule on top
- uppercase letter-spaced eyebrow ("YOUR FINANCIAL SUMMARY") over a big generic title ("Member")
- centred pill dropdown floating in a hero
- grids of identical white cards, each with a different coloured left stripe, huge figure, tiny UPPERCASE letter-spaced label, hairline divider, grey sub-line
- "i" badges floating on a card border
- mustard "Send it again" button on a full-width grey strip
- gradients (`--bn-gradient-*`), glows (`--bn-shadow-glow`), shimmer, emoji as icons (hourglass/calendar/tick in empty states)

## 2. Direction
- Left-aligned, dense, purposeful finance/back-office tool (like the hotel HMS). Title + context line (group, period) top left; controls (group, period) in one toolbar row.
- Figures in a compact summary band / table-like rows. Sentence-case labels, "?" inline right after the label.
- Colour only for meaning: paid = green, owed/late = red, due soon/pending = amber. No decorative stripes.
- Real content over decoration. Member: "what I owe next and by when", "my recent payments", "my loan", each clickable.
- One type scale, no shouting uppercase.
- Cards that have a matching list/page are links (or buttons) to it, filtered where a filter exists; hover, focus-visible, pointer; chevron cue.
- Hover/focus/tap on a "?" or figure shows a small tooltip (HMS feel: dark small bubble, 500ms hover, tap toggles, Enter/Space on keyboard, Esc closes).

## 3. Tokens (verify each exists before use; all below exist in design-system.css :root)
- Accent: ONE = gold `--bn-accent` #C9A227, used for primary button fill (navy text), active nav marker, focus ring. Gold is never body text on white (fails AA): links/labels use `--bn-primary` navy; `--bn-accent-dark` only on tinted chips.
- Neutrals: `--bn-gray-900/800/700/gray(#64748B)/400/light/lighter/100/50` + white. (200/300/500/600 now defined, still prefer the named ones.)
- Status: success `--bn-success(-dark/-light)`, warning, danger, info. Chips = tinted bg (`-light`) + `-dark` text.
- Type scale (Manrope only): 12 caption, 14 body-sm/table/labels, 16 body, 20 section title, 24 page title, 28 key figure (tabular-nums). Weights 400/600/700. No uppercase, no letter-spacing on labels. Phone body >=16px for inputs.
- Spacing: 4/8/12/16/24/32 (`--bn-space-*`). Phone gutter 16px.
- Radius: 8 (controls, chips 999) / 12 (cards). Remove 16/20/24 on cards.
- Elevation: cards = 1px `--bn-gray-lighter` border + `--bn-shadow-xs`; hover on clickable cards `--bn-shadow-sm`; modals `--bn-shadow-lg`. No glow.
- Fix: stat inline `style=""` margins in HTML replaced by classes.

## 4. Shared components to (re)style, step (a)
Top bar + page header (title 20-24px, context line group + date muted; JS-built title in admin_dashboard_sql.js moves from inline 14/11px to classes); page toolbar; card (`.content-card`, `.page-stat`, `.stat-card`) -> metric card (label + "?" inline top-left, figure, sub-line, chevron when clickable); "?" helper (`.bn-info-toggle`, inline in the label, 18px dot, 44px touch area) + one tooltip bubble in card_info.js (hover 500ms, focus, tap); buttons (primary gold/navy text, secondary outline, ghost, danger; 44px phone); chips (`.badge`, status); tables (header sentence-case, sticky head optional, row hover, phone card mode); pagination bar (10/25/50/All); notices (inline strip for email-confirm, subscription: tidy row with text left, small outline button right, built by nav_sql.js so CSS only); empty states (plain icon, one sentence, one action; no emoji); forms (label above, 16px inputs, inline error); modals (`.stat-modal`, `.modal`); sidebar (solid navy, no gradient logo tile); tabs/filters.
Known blocker for CSS-only changes: admin_dashboard.html and user_dashboard.html each carry 2.4k-3k lines of INLINE css (admin_dashboard repeats the full sidebar/topbar css at lines 22-480 and its mobile copy ~2000-2180). Inline wins over the shared sheets, so those copies are deleted in step (b), not patched.

## 5. Removals / additions (one line why each; reviewed per step)
(filled as built, 2026-12-07)
- REMOVED ~460 lines of duplicate sidebar/topbar/mobile css in admin_dashboard.html and ~360 dead top-nav css in user_dashboard.html: the shared sheets own them.
- REMOVED gradients, glows, card lifts, entrance animations, red pulse, coloured left stripes, uppercase letter-spaced eyebrows/labels, the centred hero, emoji icons, the fixed "+12%" chip on Financial Reports (it was not data).
- ADDED compact summary band for the dashboard figures, "?" inline after each label (card_info.js tooltip), scripts/column_help.js ("?" on table columns), plain empty-state icon (CSS mask), .bn-notice strip, sidebar role says "Admin view"/"Member view" (it called every member "Administrator").
- CHANGED contributions_overview: the two tiles that both showed Collected now read Collected + Expected for the month picked.
- §6 wording done: "Contributions overdue", "Showing 5 of N", "Members who owe", "Verified collections, all periods", "My analytics".
- LATER: approve_registrations.html restyle; Pending approvals "View all" still opens approve_registrations (invitations) although the items are payments/loans; "Needs attention" row and status chips on due rows not built.
- planned REMOVE: duplicate sidebar/topbar css copies in admin_dashboard.html (shared admin-layout.css already owns them) - one source of truth.
- planned REMOVE: floating stat-card-info-toggle markup (already replaced at runtime by attachCardInfo) - dead element.
- planned REMOVE: emoji icons in empty states - replaced by one plain SVG icon class.
- planned ADD: status chip (Past due / Owes penalty / Due soon) on Due Payments rows - states were only colour.
- planned ADD: "Needs attention" first row (pending approvals, owed) as plain linked rows - answers "what do I do now".

## 6. "?" / "i" helper audit (old text -> new text -> proof file:line)
Glyph: the floating "i" becomes a "?" dot inline after the label (RULES say "?"; the other helpers already show "?"). Same `.bn-info-toggle` class and aria-label, so settings_sql.js still finds it. Hover (fine pointer, 350ms), keyboard focus, tap and Enter/Space all open it; Esc closes and returns focus.
Findings so far (read-only audit of scripts/admin_dashboard_sql.js; fixes land in step (b)):
- Dashboard "Collections": the card follows the month filter (applyDashboardMonthFilter, admin_dashboard_sql.js:365-387, current year, approved/completed rows) but the panel row "Verified collections" quotes the unscoped `groupData.summary.verifiedCollected` (admin_dashboard_sql.js:2926, payments.list summary). They can disagree. Wording fix only: row label becomes "Verified collections, all periods" and the description says the card shows the month picked above.
- Dashboard "Contributions Owed" (600K) = `groupArrears.totalArrears`, overdue + penalties as of today (admin_dashboard_sql.js:343-349), while "Who owes what" and manage_payments "Still owed today" show 900K because they add the 300K "not yet due" this month. The label and helper must say "overdue". Planned wording: label "Contributions overdue"; helper "Overdue contributions plus penalties, as of today. Not-yet-due amounts are excluded; the full position is under Group health -> Position." (label text is set in admin_dashboard_sql.js:427 and admin_dashboard.html:2522).
- Dashboard "Pending" (7) = pending payments + pending loans (admin_dashboard_sql.js:326-339) but the Pending Approvals card lists only the first 5 (admin_dashboard_sql.js:990). Fix: heading shows "Showing 5 of 7"; helper already says payments + loans.
- "Due Payments This Month" actually lists members with an arrears balance of any age (payments.memberBreakdown figure=arrears, admin_dashboard_sql.js:1129, top 6 by amount), not only this month's. Heading becomes "Members who owe" and helper says "overdue amounts, largest first, top 6".
- "View All" on Pending Approvals links to approve_registrations.html (the invitations page) while the items are payments and loans: reported as NEXT, not changed by me (navigation target).
- Financial reports "Total income" tile carries a "+12%" chip (financial_reports page): check in step (c) whether it is data or a fixed string; if fixed it is removed (a made-up number).
- user_analytics.html top bar says "Dashboard" (no data-nav-page-title): set to "My analytics" in step (c).

## 7. Page order
(a) tokens + components -> (b) admin_dashboard, user_dashboard -> (c) manage_payments, manage_loans, contributions_overview, seed_money_overview, financial_reports, user_analytics -> (d) the rest: analytics, interest_penalties, loan_payments, cycle_shareout, manage_members, manage_rules, view_rules, approve_registrations, broadcast_notifications, messages, contacts, settings, platform_groups, complete_profile, accept_invitation, verify_email, reset_password, admin_registration, index (login.html belongs to the other agent). group_sheet.html is read-only for me (never edited; CSS-only effects through shared classes are checked by screenshot).

## 8. DOM contract rules
No id/data-attribute/class that scripts query is removed or renamed; new classes are added next to old ones. Before touching any class: `grep scripts/` for it. `node --check` on every JS file touched. JS edits limited to presentation (class names instead of inline styles, helper wording, tooltip behaviour in card_info.js).
