# Excel-style table view on list pages (owner FEATURE 2026-12-07)

Owner, 2026-12-07: "Make sure for most pages just like our HMS for example we have an amazing excel table view."
Reference: the HMS grid `Liwonde_Sun_Hotel_2026/admin/js/sheet-grid.js` + `admin/css/sheet-grid.css` (read for feel and
gestures only; do not copy hotel code wholesale, this app is ES modules and has its own scripts/sheet_grid.js editor).

## What it is
A shared READ-ONLY enhancer, NEW `scripts/bn_table_grid.js` (+ its css in styles/design-system.css, classes `bntg-`):
`enhanceTable(tableEl, opts)` turns an existing list `<table>` into a spreadsheet-feel view IN PLACE. It must keep the
page's own rows and cells (buttons such as Approve / Reject / Pay keep their handlers): it never rebuilds cells and
never reads or writes money values except as the text already shown.
- Look: compact 36px rows, 1px grid lines on every cell, header row and first column sticky (the box scrolls both
  ways inside its card), zebra off, hover row tint, numbers right-aligned tabular, row count in the toolbar.
- Sort: click a head = ascending, again = descending, third = original order; arrow shown. Numbers (amounts shown as
  "MWK 1,234.00") sort by their numeric value parsed from the shown text, dates by date, text natural/case-insensitive;
  blanks last. Display order only.
- Filter: a filter row under the head (text box per column; a select for columns with few distinct values such as
  Status/Type). Filters combine. "Clear filters" in the toolbar. Count "Showing N of M".
- Select + copy: click a cell, drag or Shift+click a range, Ctrl/Cmd+C copies the selection as tab-separated text
  (pastes straight into Excel); toolbar "Copy table" copies the visible rows with headers. Arrow keys move the
  selected cell. Clicks on buttons/links inside cells still do their own thing.
- Paging: 10 / 25 / 50 / All (RULES.md), default 25 in grid view; respects the page's own pagination if it has one
  (then the enhancer only sorts/filters the rows the page gives it: say which in the code comment).
- Switch: "Table view | Cards view" in the toolbar, remembered per page in localStorage; table view by default from
  768px up; phones keep the page's existing responsive cards (the enhancer does nothing below 768px).
- Expand (owner 2026-12-07: "be able to expand tables full screen"): an Expand button opens the table full screen over the page (own scroll, sticky head/first column, filters/sort/copy still work); Esc / Close puts it back in the same state; hidden on phones.
- Re-applies itself when the page re-renders the tbody (MutationObserver on tbody, debounced), keeping sort/filter.
- Accessible: real <table> stays, aria-sort on heads, filter inputs labelled, focus ring on the active cell.
- No innerHTML with data; textContent only. No API calls. No money arithmetic (sorting by parsed shown value is
  display ordering only and must never feed back into a figure).

## Pages (the list tables)
manage_payments (pendingPaymentsList table), manage_loans (both tables), manage_members, seed_money_overview,
contributions_overview (its member table), loan_payments, approve_registrations, cycle_shareout (payout table: also
fixes its sideways scroll), financial_reports, analytics (member performance), platform_groups, user_dashboard
(members' loans), user_analytics (statement tables). Each page adds one import + one enhanceTable() call after its
render (or once, relying on the observer).

## Proof
node --check; ui_shots of the pages at 1280 and 375; a headless check per page: click a head -> rows reorder; type in
a filter -> "Showing N of M" drops; select 2x2 cells + Ctrl+C -> clipboard text has a tab and a newline; Approve /
Pay buttons in an enhanced table still fire (click one on the demo group in a read path only: open, then cancel);
full_pass stays green.

## Log

### 2026-12-07 build (Sonnet, UI builder)
Built `scripts/bn_table_grid.js` (`enhanceTable(table, opts)`, `revealRow(tr)`), css block `bntg-*` appended to
styles/design-system.css. Read-only, in place: rows/cells are only re-ordered (insertBefore) and hidden with a class,
never rebuilt, so Approve/Reject/Edit/Detail handlers survive. Sorts by the number/date parsed from SHOWN text
(display order only; `data-sort` on a td overrides). Filter row is made of `td` cells (column_help.js walks `thead th`).
Last column that holds only buttons is pinned at the right edge. Below 769px nothing is added (cards kept); a table
that stops being in the page (SPA swap) lets go of its listeners.
Added (owner, same day: "expand tables full screen"): toolbar Expand/Close. Toolbar + table box + pager are MOVED
(same nodes) into a fixed layer (z 1300); Esc or Close moves them back before a comment marker, restores scroll
position, unlocks page scroll (class `bntg-locked` on html: page scripts also write body.style.overflow), focus back on
Expand. Hidden on phones and in Cards view. Esc keeps the selection.
Pager decision per page (code comment at each call):
- grid pages it (10/25/50/All, default 25): manage_payments, manage_members, seed_money_overview,
  contributions_overview, loan_payments, cycle_shareout, financial_reports (member contributions + loan summary
  tables only), analytics (member performance), user_dashboard (members' loans).
- page keeps its own pager, grid pager off (`pager:false`): approve_registrations, platform_groups.
Left alone on purpose: financial_reports accounting key/value table and statement ledgers (running balances; total
rows). manage_loans + user_analytics: another builder is in them (not wired yet: add `enhanceTable()` after their render).
Sentence-case pass on the pages' own Title Case labels (text nodes only; ids/values/JS strings untouched):
manage_payments, manage_members, loan_payments, cycle_shareout, contributions_overview, analytics, user_dashboard.
Proof: node --check on every touched JS; tests/browser/ui_shots.mjs table_v (tests/out/ui_refresh/table_v/);
headless check (scratchpad grid_check.mjs, CDP, demo admin, read-only): per page sort/filter/clear/2x2 select/Ctrl+C
(tab + newline)/drag/arrows/Copy table, Expand open + sort inside + Esc back in place, Close button, Edit/Reject only
OPEN their box and are cancelled; widths 800 and 375 (no sideways scroll, grid off on phone).
Known gaps: approve_registrations and platform_groups have no rows on the demo group/owner login, so sort/copy were
not exercised there (loaded without exceptions only). Not tried on a real touch device.
Fixes after review (same day): sentence-cased headings now match their `attachColumnHelp` keys (cycle_shareout, analytics: "?" count verified 9 and 5 on those heads); page scroll position restored on Collapse (the page was shorter while the table sat in the layer); Ctrl+C copy listener is on the document so it still copies after Close returns focus to the Expand button; Expand layer (z 1300) sits below modals (Edit box opened from inside the expanded table verified on top via elementFromPoint). Final headless run: all pages as demo admin, 81/81 on manage_payments, manage_members, cycle_shareout, analytics (earlier full run 147/154, the 7 were fixed or are test artefacts: financial_reports has two grids so my selector grabbed the wrong one; platform_groups returns 403 for the demo admin; approve_registrations has no invitations). Screens: tests/out/ui_refresh/table_v/ (chair + member, 1280 and 375, no sideways scroll).
Round 2 (same day, after review PASS): wired manage_loans (pending loan payments + loans tables; grid pages both) and
user_analytics (three statement ledgers: they end in a totals row, so look/select/copy/Expand only, no sort/filter/
paging; penalties totals row carries data-bntg-skip). All bn_table_grid imports now carry ?v=20261208. New rule in the
grid: on a row the page makes clickable (tr.is-clickable, manage_loans), a plain click only selects, a double-click
opens the row (page handler via tr.click()), buttons act at once; toolbar shows "Double-click a row to open it".
Headless on manage_loans: 23/23 (sort, filter, 2x2 copy, drag, arrows, Expand/Esc/Close, View details opens then closed,
click selects without opening, double-click opens, 2 toolbars, 800/375 widths). Shots: tests/out/ui_refresh/table_v2/
(chair + member, manage_loans and user_analytics, 1280 and 375: no overflow, no errors). Nothing approved/rejected/disbursed.
