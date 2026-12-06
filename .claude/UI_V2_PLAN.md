# UI v2: complete shake-down (owner 2026-12-07)

Owner, 2026-12-07: "The overall UI page by page is not compelling enough. It's not interactive and not great. When I
click for example my contributions card nothing happens. We want a complete shake down of the UI. Remove what's not
necessary. Change colors and fonts, etc autonomously."
Supersedes the look of UI_REFRESH_PLAN.md (its rules still hold: no gradients/glows/emoji/uppercase eyebrows, "?"
helpers, DOM contract). Visual + navigation only: no API, money maths or data changes.

## 1. Identity (decided; builders do not re-decide)
- Font: **IBM Plex Sans** 400/500/600/700 everywhere (replaces Manrope: the @import in design-system.css and every
  page's <link>). Figures use `font-variant-numeric: tabular-nums`. Scale: 12 caption, 14 table/labels, 16 body,
  18 card title, 22 page title, 28 key figure. Line-height 1.5 body, 1.2 figures. No letter-spacing on labels.
- Brand: ONE accent, **petrol teal** `#0E5E6F` (hover `#0B4C5A`, pressed `#093E4A`, tint `#E7F1F3`, tint border
  `#B9D6DC`). Used for primary buttons, links, active nav, focus ring, selected tab. Gold is retired everywhere.
- Ink and neutrals (stone): text `#1C1917`, secondary `#44403C`, muted `#78716C`; 50 `#FAFAF9`, 100 `#F5F5F4`,
  200 `#E7E5E4`, 300 `#D6D3D1`, 400 `#A8A29E`, 500 `#78716C`, 600 `#57534E`, 700 `#44403C`, 800 `#292524`,
  900 `#1C1917`.
- Status (meaning only): paid/success `#15803D` (tint `#DCFCE7`, text `#166534`); pending/due soon `#B45309`
  (tint `#FEF3C7`, text `#92400E`); owed/late/danger `#B91C1C` (tint `#FEE2E2`, text `#991B1B`).
- Surfaces: page `#F5F5F4`; cards white, 1px `#E7E5E4`, radius 10px, no shadow (hover on clickable: border brand
  tint + `0 1px 2px rgba(28,25,23,.06)`). Modals radius 12, one soft shadow.
- Sidebar: WHITE, 1px right border, items ink-secondary 14px with 20px plain line icons; active item = tint bg +
  petrol text + 3px petrol bar on the left. Group name under the logo. Top bar white, page title 22px left.
- Existing `--bn-*` token NAMES stay (pages use them); their VALUES move to the above. `--bn-accent*` -> petrol,
  `--bn-primary`/`--bn-dark` -> ink `#1C1917` (text/dark surfaces), gray scale -> stone. Primary buttons = petrol.

## 2. Interaction rules (the owner's main complaint)
- **Every figure card is a way in.** It is an `<a>` (or `<button>` when it opens a panel) that takes the user to the
  rows behind the figure, filtered: another page via its existing URL params, or the section on the same page
  scrolled to and filtered, or a drill-down panel listing the rows already loaded. Hover/focus: brand border + a
  chevron, pointer cursor, Enter/Space work. A figure with no rows behind it is plain text, not a card.
- Member examples: Contributed -> my payments list (statement, contributions only); Contributions owed -> What I
  owe; Loan balance -> my loan; Borrowing power -> the loan request with the reason shown.
  Admin examples: Collections -> Payments (approved, that month); Pending -> Payments pending tab; Overdue ->
  Payments arrears tab / Members who owe; Active loans -> Manage loans active tab.
- Table rows that have a detail view open it on click (whole row, keyboard Enter); rows that do not are not styled
  as clickable.
- Tabs and filter chips show counts. Buttons show a busy state while saving. 120-150 ms hover/press transitions
  only; no entrance animations.

## 3. Remove what is not necessary (decided removals; builders log any further ones in §5 with why)
- Admin dashboard: Quick actions grid (repeats the sidebar); the Breakdowns donuts (Payment type 100%, Member
  participation 8/8, Income sources 97%: one number each, shown better as figures); "Who owes what" inside Group
  health (repeats "Members who owe"). Pending approvals moves to the top as "Needs attention" (pending payments,
  pending loans, members past due), each row a link.
- Member dashboard: the Quick actions row (keep two buttons in the page header: Upload payment, Request loan);
  "Contributions: paid vs outstanding" donut; "Overdue payments" and "What I owe" merge into ONE "What I owe" list
  with Pay buttons and the overdue chip; "Upcoming payments" card when empty; the month calendar (repeats What I
  owe and Payments) unless it is the only place a feature lives (then make it compact and collapsed).
- Everywhere: duplicate figures on the same page, "Quick action" grids that repeat the sidebar, decorative
  charts whose only content is one ratio, empty cards (hide them; the page's main list keeps an empty state with
  one action).

## 4. Order
(1) foundation: tokens, font, components (card-link, tables, tabs with counts, buttons, sidebar, top bar) in
styles/* + nav_sql.js presentation; (2) dashboards + analytics pages; (3) all other pages; (4) screenshots of every
page (tests/browser/ui_shots.mjs), full_pass, review, commit.

## 5. Log (removed / added, one line why each)
- Step 1 foundation (2026-12-07, styles/* + nav_sql.js; page html/scripts untouched):
  - Tokens: every --bn-* value moved to section 1 (petrol accent, ink primary, stone grays; gray-200/300/500/600 now defined);
    radius lg/xl 10, 2xl/3xl 12; status *-light are solid tints, *-dark the text colour; --bn-info* = petrol (one accent);
    shadow-xs..xl and glow/inset are zero shadows (names kept so comma lists parse); added --bn-accent-hover/-pressed/-tint/-border,
    --bn-text-secondary/-muted, --bn-shadow-hover, --bn-shadow-modal. Transitions 130-150 ms.
  - Removed: Manrope @import (now IBM Plex Sans 400-700, font-weight 800 gone), gold/navy rgba literals, glass blur, pulse dot,
    uppercase labels, spinner pop animation, scale on modal close, table-totals dark bar (now grey), tr:hover tint on every row
    (only tr.is-clickable), mobile-nav active dot + shadow, dark sidebar (now white), dark .page-header band (now white).
  - Added (design-system.css, documented block at the end): .bn-stat-link, .bn-stat, .bn-stat-grid (.bn-stat-label/-value/-sub),
    .bn-tabs/.bn-tab/.bn-tab-count, .bn-chip(+variants, button.bn-chip.is-selected, .bn-chip-count), .bn-section(-head/-title/-actions/-body),
    .bn-empty, .bn-page-head (.bn-page-title/-context/-actions), .bn-toolbar, .btn.is-busy, global :focus-visible ring.
    Existing .page-stat clickable tiles, .filter-tab(s), .tab(s), .action-tab(s), .info-card, .quick-action-card restyled to match.
  - nav_sql.js: group name under the logo (#sidebarGroupName, from groups.get groupName, textContent), logo text wrapped in .sidebar-logo-copy,
    email-notice button text white. No ids/classes renamed.
  - Left for the page phase (inline <style> in pages, seen in shots): dark text on petrol fill in .btn-login (login.html), .stat-modal-action-btn-primary
    (admin_dashboard), .step.active .step-number (admin_registration), .inv-btn.is-primary (approve_registrations), .pg-btn.is-primary (platform_groups),
    .admin-tool-summary-state[data-state=on] (manage_loans), user_dashboard .current-group-icon/.calendar-day.today/.active/.group-card-active-badge;
    gold literals in contacts.html, manage_members.html, login.html focus ring, index.html, scripts/contacts_sql.js, scripts/spa-router.js, scripts/sheet_grid.js;
    page <link> to Manrope everywhere (manage_payments.html also hardcodes it); olive "Loans" series colour on the admin dashboard group-health bars.
  - Also page phase: login.html logo square is ink with a petrol icon (low contrast; make it petrol with a white icon). --bn-shadow-lg stays zero (cards); --bn-shadow-xl = modal shadow. Token check: every var(--bn-*) used in pages/styles/scripts is defined (0 undefined).

- 2026-12-07 review FAIL fixed: the manage_members rewrite had dropped the group switch, Export, Add, Edit save, Remove and modal close handlers; restored and click-checked (add/edit open+close, export downloads .xlsx, admin card -> ?tab=admin 2 rows).
- LATER (review): cycle_shareout_sql.js:439 stray /** in a comment; borrowing-power card skips the reason toast of requestLoanBtn (server still enforces); dead lookups for removed ids (myStanding*, viewPaymentDetailsBtn, analytics headline tiles); dead modal helpers in user_dashboard_sql.js; Payments 'Pending approval now' card vs tab counts and 'Collected this month' vs month progress use different bases (check wording); index.html decorative animation/blur; spa-router.js + sheet_grid.js gold literals.
