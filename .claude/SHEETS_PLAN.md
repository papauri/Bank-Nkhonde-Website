# Plan: Excel exports, filtered accounting downloads, admin Sheet view (2026-12-03)

Owner requests, 2026-12-03, verbatim:
1. "Make sure and its important that the groups admins can export excel spreadsheets and can edit several updates
   through a table looking view too like a spreadsheet with same sort of controls like they would with excel to make
   things easier or just to see with guardrails of course"
2. "Users can also download different filtered versions of the accounting"

GOAL: Every export downloads as a real .xlsx (CSV kept as an option). Anyone can download a filtered accounting
workbook: admins get the whole group, members only their own rows. Admins get a spreadsheet-style Sheet view that
records several contribution payments at once and edits member contact details. Every save is reviewed, then
validated on the server by the same code that records a single payment, then audited.

DONE WHEN:
- [x] (2026-12-07: 237 passed, 0 failed) `php tests/run.php` shows 0 failed, including the new tests: unit XlsxTest, db RecordCoreTest, ExportScopeTest,
      SheetGridTest, SheetSaveTest, SheetMembersTest, and static WriteGateTest with the 2 new POST routes (sheet.saveContributions, sheet.saveMembers) gated.
- [x] (2026-12-07: grid unit ALL PASS; full_pass incl. sheet_pass 58 PASS 0 FAIL) node tests/browser/sheet_grid_unit.mjs and node tests/browser/sheet_pass.mjs print PASS on the mail sink
      server against the TEST DB.
- [x] (2026-12-07: the demo group's exports.workbook opened in real Excel via COM: 7 sheets, bold frozen header, filters, #,##0.00 money, yyyy-mm-dd hh:mm dates) The main session opens one exported workbook in real Excel: no repair prompt, frozen bold header, filter
      arrows, money shown as 2-dp numbers, dates as dates.
- [x] (SheetSaveTest parity + replay tests; browser: one save call, pending 0->6, re-click adds nothing) A bulk save writes the same payments rows as the same N single records: every row stays pending, approval
      happens in Payments as it does today, one audit_logs row per save, and a repeated idempotency key records
      nothing twice.

## Design decisions (main session may override; none needs the owner)
1. **One money path.** `record_payment` (`api/handlers/payments.php:2790-3137`) is split into a thin handler plus
   `payment_record_core()`. The core throws `BnRefusal` (code + public message, extends Exception, NOT
   RuntimeException: some handlers catch RuntimeException) instead of calling `json_error`. It runs inside the caller's
   transaction when `$pdo->inTransaction()`. The grid calls this same core per row. There is no second money path.
2. **An admin-recorded payment stays PENDING** (:3041, :3083, recordedManually=1). The grid records claims, and they
   are approved in Payments as today. No bulk approve, because nobody asked for it.
3. **A typed or pasted cell means "amount received now", added to what is already there, never a new total.** A
   partly paid approved cell takes a top-up exactly as a hand entry does, and the row turns pending, keeping
   priorVerifiedAmount (:3068-3075). Review states it plainly: "verified X + adding Y = Z of due D, pending approval".
4. **Locked cells**: fully paid, pending (shown with a link to approve/reject in Payments), out of cycle, rule not
   configured, member not active. Corrections go through the existing reject/waive flows (links only). The grid never
   deletes or overwrites money.
5. **Scope gate.** A save accepts a cell only if the server-side grid builder (task 5), re-run at save time, marks it
   editable. This is how the "month in cycle" rule applies to the grid without changing single entry (record_payment
   has no cycle check). There is one change per (uid, type, year, month) per batch, so validate and save cannot
   disagree.
6. **Grid period = one calendar year with a year picker**, mirroring `my_obligations` (`payments.php:1308-1530`), the
   per-year model every screen uses. Monthly columns are editable for months in the cycle window that have started,
   plus future months in the window (sent as advance; the core re-derives the advance flag). Seed money and the
   service fee are one column each.
7. **All-or-nothing save with a dry run.** `mode=validate` runs the real core inside a transaction and always rolls
   back, so Review shows exactly what Save will do. `mode=save` commits only if every row passes. Otherwise nothing is
   written and every row reports "saved" or "refused: <reason>". Each save locks the `groups` row FOR UPDATE, which
   serialises bulk saves per group. The limit is 200 changes per save. The batch has one payment method (required by
   the core) and an optional note.
8. **Idempotency with no DDL.** The audit row is inserted FIRST in the save transaction, with logId =
   'sheet:' + sha256(groupId|callerUid|key). A duplicate primary key means a replay, so the stored changesAfterJson is
   returned with replayed:true. The audit row also stores payloadHash = sha256 of the sorted changes + method; a replay
   whose hash differs gets 409 "this save key was already used for different changes" (never a silent "saved").
   A rolled-back save leaves no row, so a retry works. Nothing in api/ writes audit_logs
   today, so this is a new writer that fills every NOT NULL column (`database/schema.sql:10-31`).
9. **Members tab**: phone and whatsappNumber (members), nextOfKinName/Phone/Relationship (users), never role, status
   or money. The shared core adds length checks from the schema (20/20/255/20/100). As a side effect, members.update
   returns a 422 where it used to 500 on an over-long value (PATCH). Note: the users-table next-of-kin fields are per
   person, so they are shared across that person's groups, as members.update already does today.
10. **Exports**: format=xlsx|csv, default xlsx (every button already says "Export to Excel"). One shared filter + scope
    builder feeds both the preview count and the file, so the two cannot drift.
    - Filters:
      - from/to date: the transaction date of each sheet (payments.paidAt, loans.requestedAt,
        loan_payments.paidAt, penalty_settlements.settledAt, cycle_payouts.settledAt, members.exitSettledAt)
      - uid
      - type: seed_money, monthly_contribution, service_fee, loan_repayment, penalty
      - status: pending, approved (includes completed), rejected. Status applies to Contributions and Repayments only.
    - Cycle choices are presets for from/to: the current cycle from group_rules plus the distinct cycle_payouts
      windows.
    - A member sending a foreign uid gets the existing 403 (`api/handlers/statement.php:331-345` pattern), never a
      silent swap.
    - Payouts/Exits sheet = cycle_payouts rows (written at `api/handlers/cycle.php:1313`; status, payoutAmount,
      settledAt) plus exit settlements from members (exitReason, exitSettledAmount, exitSettledAt, exitLoanWrittenOff;
      written at `api/handlers/lifecycle.php:474`), one Source column telling them apart.
    - Members sheet: admins only.
    - Penalties sheet = recorded settlements (paid/waived), labelled as such. Live unpaid accruals are not stored.
    - No running-balance columns in filtered sheets.
    - Summary sheet: the filters echoed, plus the row count and money totals per sheet, summed in minor units on the
      server.
11. **XLSX writer** (dependency-free):
    - inline strings only, never a formula element, so formula injection cannot happen in xlsx
    - XML-invalid control characters stripped
    - sheet names cut to 31 characters with []:*?/\ replaced
    - worksheet child order: sheetViews, cols, sheetData, autoFilter
    - money `<v>` = the `money_from_minor()` string, never `/100`
    - dates as Excel serials computed from integer day counts
    - ZIP is STORE by default; gzdeflate (raw deflate) only when function_exists
    - a new `file_download()` in http.php, stubbed in tests/bootstrap.php, so export handlers run in call_handler
      without exit
12. **Client**: no money maths. Totals for saved figures come from sheet.contributions. Totals for unsaved edits come
    from the validate response. The client only checks the amount format (digits, 2 dp, thousands commas stripped) and
    sends strings.

## Main-session amendments (2026-12-03, binding)
- Browser proof = `node tests/browser/full_pass.mjs` (owner's words). tests/browser/sheet_pass.mjs exports its flows
  (downloads, sheet, members) and full_pass.mjs imports and runs them after its 34 steps; sheet_pass.mjs also runs
  standalone. Final proof: one full_pass run, old 34 steps + new flows, exit 0.
- Suite baseline is 176 passed (95b3283), not 170. Old tests are never edited: `git diff --stat tests/` shows new
  files only (bootstrap.php excepted for the file_download stub).
- Never two uncommitted tasks on the same file (http.php: 1 then 3; routes.php: 4, 5, 6, 7 in order).

## Spec-check corrections (2026-12-03, binding; tasks 1, 4, 6)
- SC1 (task 1) Every exit in record_payment becomes a BnRefusal with the same text and code: shape 422s
  (payments.php:2803-2827), the on-behalf 403 (:2841), member 404/409 (:2851/:2854), amount 422s (:2860/:2864),
  'Invalid amount.' 422 inside payment_money_input_to_string (:81), the 409s at :2872/:2883/:2932/:2990, the 422s at
  :2935/:2962/:2965/:2993, and the 501 at :477 through :2976/:3028 (the :3028 one runs on EVERY record).
  - The core's first step repeats the type/method/month/year checks, because the grid bypasses the handler.
  - require_role (401/403/402) stays in the handlers only.
  - payment_penalty_or_501 stays unchanged (about 20 callers). Add a new variant that throws BnRefusal(501).
  - InvalidArgumentException and PDOException stay a 500 for the whole batch, never a per-row reason.
- SC2 (task 1) The catch at :3116-3120 rolls back any open transaction. When the core does not own the transaction,
  it rethrows without rolling back.
- SC3 (task 1 tests) In tests json_error throws BnTestResponse (bootstrap.php:62), so a json_error left in the core
  could look like a pass. RecordCoreTest calls the core directly for every refusal and asserts:
  - the class is BnRefusal
  - $GLOBALS['__bn_first'] is still null
  - this includes amount=[] giving 'Invalid amount.'
- SC4 (task 1/6) Lost update: inside an outer transaction the core reads the obligation row FOR UPDATE
  (payment_fetch_row :864), and the :2898 settled read is a locking read too.
- SC5 (task 5/6) The grid builder used as the save-time scope gate never calls payment_penalty_or_501 or json_*. It
  either skips penalties or uses the throwing variant. A batch is one year (mixed years -> 422).
- SC6 (task 6) Audit row (schema.sql:10-31):
  - Columns: entityType='group', entityId=groupId, performedByName=users.fullName, performedByRole, groupName (read
    in the groups FOR UPDATE select), timestamp.
  - payloadHash goes into changesBeforeJson.
  - Replay = errorInfo[1]===1062 only.
  - logId hash = sha256(action|groupId|callerUid|key).
  - json_encode with JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE.
  - Batch note capped (length checked -> 422).
- SC7 (D2) recordedManually=1 only when target != caller (:3064). An admin's own cell records 0; that is the same as
  a hand entry.
- SC8 (D6) isAdvancedPayment is sent only for months that have not started yet, never for the current month.
- SC9 (task 4) Every sheet is scoped by groupId AND uid:
  - payments.uid, loans.borrowerId, loan_payments joined to loans (borrowerId), penalty_settlements.uid,
    cycle_payouts.uid, members.uid with exitSettledAt NOT NULL
  - An admin's unknown uid gives 404 (statement.php:340).
  - Payouts show loanOffsetAmount next to payoutAmount (gross).
  - Rows with a NULL paidAt / 'unpaid' fall out of date/status filters: the Summary says so.

## TASKS
Waves (max 2 in parallel, disjoint files): W1 = 1 + 2, W2 = 3 + 5, W3 = 4 + 9, W4 = 6 + 8, W5 = 7 + 11, W6 = 10.
**W1 gate:** the running penalty-config work (uncommitted `api/handlers/rules.php`, tests/db/*) is committed first, so
the suite baseline is known and no file is held by another session.
**spec-check (Fable)** reads this plan's tasks 1, 4 and 6 once, before W1 (money + access). Its corrections are
binding.

| # | What | Files (exact) | Risk | Owner | Depends | Proof (command -> expected) |
|---|---|---|---|---|---|---|
| 1 | Extract `payment_record_core(PDO $pdo, array $caller, string $groupId, array $input): array` from record_payment (D1). Shape checks (type, method, month, year) stay BEFORE `require_role` in the handler, so 422-before-403 order holds. Core calls compute_contribution_penalty and maps RuntimeException to BnRefusal(501). It skips begin/commit when already in a transaction. Every message and code stays byte-identical. Add class BnRefusal to http.php. DONE WHEN the handler is a thin wrapper, the existing suite passes unedited, and the new test proves codes/messages and no commit inside an outer transaction. | `api/handlers/payments.php:2790-3137`, `api/handlers/payments.php:461-481`, `api/lib/http.php:1-40`; NEW tests/db/RecordCoreTest.php | CRITICAL (money, decision logic) | builder-critical | spec-check | `php tests/run.php` -> 0 failed; the earlier 170 still pass with no edits to old tests |
| 2 | NEW api/lib/xlsx.php: `bn_zip_build(array $files): string` (local headers, crc32, central dir, EOCD, STORE / raw deflate) and `xlsx_build(array $sheets): string` (D11). Sheet spec: name, columns [{header, type text\|money\|date\|datetime\|int, width}], rows, optional totals row. Money cells take int minor and are written via money_from_minor. Styles: bold header, #,##0.00, yyyy-mm-dd, yyyy-mm-dd hh:mm. Frozen row 1, autoFilter over the data range. Shared test reader NEW tests/lib/xlsx_reader.php (central dir, crc match, gzinflate; returns parts by name), used by the unit test and task 11, every part well-formed via XMLReader, [Content_Types]/rels/workbook/styles present, 2026-12-03 -> serial 46359, 123450 minor -> `<v>1234.50</v>`, "=HYPERLINK(..)" stays inlineStr with no `<f>`, a 40-char name with ":" is cleaned. | NEW api/lib/xlsx.php, NEW tests/lib/xlsx_reader.php, NEW tests/unit/XlsxTest.php | CRITICAL (money figures in files) | builder-critical | - | `php tests/run.php --unit` -> 0 failed, XlsxTest cases PASS |
| 3 | Exports to xlsx/csv + shared filters. Add `file_download($bytes, $mime, $filename)` to http.php and a test stub in bootstrap that records the bytes in a global and throws BnTestResponse(200). In exports.php add `export_parse_request()`: format, from/to (Y-m-d, from<=to), uid, type list, status list, unknowns -> 422, plus `export_emit($name, $groupId, $format, $sheets)`. CSV is built in memory with the existing formula guard; xlsx uses xlsx_build. Refactor the 4 exports into row builders `export_rows_<x>(PDO, scope, filters)` + emit. Payments accepts all filters, loans accepts from/to/uid, members/report accept format only. export_statement gets format only. Role gates are unchanged. | `api/handlers/exports.php:1-397`, `api/handlers/statement.php:425-492`, `api/lib/http.php:1-40`, `tests/bootstrap.php:49-70`; NEW tests/db/ExportScopeTest.php | CRITICAL (access, people's data, money) | builder-critical | 2 | `php tests/run.php --db` -> 0 failed. The test checks: each export as xlsx and csv for an admin; a member gets 403 on admin exports; the payments filters (dates, type, status, uid) return exactly the fixture rows; an invalid filter gives 422 |
| 4 | GET exports.workbook + GET exports.preview (same params, one shared `export_workbook_sheets(PDO, caller, filters)`; preview returns per-sheet counts, the filter echo and the cycle list). Sheets: Summary, Contributions, Loans, Repayments, Penalties, Payouts/Exits (D10 sources), Members (admin only). Type filter limits the sheets. Scope: an admin gets the group. A member is forced to own uid (loans by borrowerId), and a foreign uid gives 403. The routes call require_role with all 4 roles. | `api/handlers/exports.php` (append after :397), `api/routes.php:162-166` | CRITICAL (access, people's data, money) | builder-critical | 3, 5 (routes.php) | `php tests/run.php --db` -> 0 failed. Tests added to ExportScopeTest: a member's workbook holds only their rows and no Members sheet; a member's foreign uid gives 403; preview counts equal the file's rows; Summary echoes the filters; summary totals equal the sum of the sheet rows in minor units |
| 5 | NEW api/handlers/sheet.php with GET sheet.contributions?groupId&year. Builder `sheet_contribution_grid(PDO, groupId, year)` makes one batched payments query for the year (seed verified across all years, as in my_obligations) and returns per cell: due, verified, pending, status, paymentId, editable + lockReason (D4), plus server row/column totals as money strings. Add a pure helper `payment_cycle_months_in_year(rules, year)` (the same window without the today bound), refactoring `payment_cycle_months_to_date` to share it with unchanged output. Admin roles only. Register the require in routes.php and add the route. | `api/handlers/payments.php:690-737`, `api/routes.php:40-43`, `api/routes.php:94-107`; NEW api/handlers/sheet.php, NEW tests/db/SheetGridTest.php | CRITICAL (money, time) | builder-critical | 1 | `php tests/run.php` -> 0 failed. Parity test: for every member of a fixture group with unpaid/partial/pending/approved/rejected/top-up-pending rows, each cell's due/verified/status equals `my_obligations` for that uid and year; a member gets 403 |
| 6 | POST sheet.saveContributions `{groupId, mode: validate\|save, idempotencyKey (UUID), paymentMethod, notes?, changes[{uid, paymentType, year, month, amount}]}`. `require_role($groupId, PAYMENT_ADMIN_ROLES)` is written literally in the handler body (WriteGateTest strpos). Checks: 1-200 changes, one change per cell, then begin a transaction, lock groups FOR UPDATE, and on save insert the audit row first with payloadHash (D8). Per row: scope gate (task 5 builder), then payment_record_core with targetUid and isAdvancedPayment for monthly rows. Results per row: saved/refused + reason + effect (verified, adding, new pending total, due). Any refusal or validate mode -> rollback, return saved:false. Otherwise UPDATE the audit changesAfterJson -> commit. Do not touch BN_WRITE_GATE_EXEMPT. | api/handlers/sheet.php (NEW in task 5), `api/routes.php:94-107`, `database/schema.sql:10-31` (read only); NEW tests/db/SheetSaveTest.php | CRITICAL (money, state/concurrency, decision logic) | builder-critical | 1, 5, spec-check | `php tests/run.php` -> 0 failed. Tests: N bulk rows = the same payments columns as N `payments.record` calls on a twin group (ids/timestamps excluded); validate writes nothing; one refused row -> zero rows written plus per-row reasons; a locked/pending/paid/out-of-cycle cell is refused; a duplicate cell is refused; 201 changes -> 422; the same key twice -> one set of rows, replayed:true; the same key with different changes -> 409, nothing written; a lapsed group -> 402; a member -> 403; the audit row has who/when/count/total |
| 7 | Members tab. Extract `member_update_contacts_core(PDO, groupId, uid, array fields)` from update_member (whitelist, member_optional_text, plus D9 length checks; throws BnRefusal). update_member then calls it with the same responses. Add GET sheet.members (uid, fullName read-only, the 5 contact fields; admin roles) and POST sheet.saveMembers (validate\|save, changes[{uid, field, value}], max 200, one per uid+field, one transaction, idempotent audit row 'sheet.saveMembers' with before/after values, require_role literal). | `api/handlers/members.php:268-366`, api/handlers/sheet.php (NEW in task 5), `api/routes.php:68-74`; NEW tests/db/SheetMembersTest.php | CRITICAL (people's data, access) | builder-critical | 6 | `php tests/run.php` -> 0 failed. Tests: an allowed field saves; a role/status/money field is refused; over-length -> refused + nothing written; a uid not in the group -> refused; replay; 402/403; the audit row; members.update still behaves the same (except 422 over-length) |
| 8 | Accounting download panel. NEW scripts/accounting_download.js renders the filters (date range, cycle preset, member select for admins only, type, status), calls exports.preview on change to show "N contributions, N repayments... will be included" with ? helpers, and has buttons Download Excel / Download CSV via downloadExport("exports.workbook", {format...}). Mount it in a new section on financial_reports (admin) and user_analytics (member, no member select). | `pages/financial_reports.html:143-195`, `scripts/financial_reports_sql.js:128-158`, `pages/user_analytics.html:460-482`, `scripts/user_analytics_sql.js:135-147`, `scripts/api.js:174-197` (read only); NEW scripts/accounting_download.js | NORMAL (screens; scoping is server-side, proven in 4) | ui-builder | 4 | accepted on task 11's run (next wave): node tests/browser/sheet_pass.mjs -> flow "downloads" PASS incl. 375 px check |
| 9 | Grid engine, no API. NEW scripts/sheet_grid.js (ES module): `createSheetGrid(container, {columns, rows, cellView, isEditable, onEdit, readOnly})`; sticky header row and first column; arrows/Tab/Enter navigation, type-to-edit, Esc cancels; paste of a TSV block from the selected cell (locked cells skipped and reported); column sort plus a per-column text/status filter; totals row/column rendered from given strings; "View only" toggle (default on); undo of unsaved edits (Ctrl+Z); changed cells highlighted; createElement/textContent only. Exports pure `parsePastedText()` and `parseAmountText()` (2 dp; "1,000.00" ok; returns a string or an error). | NEW scripts/sheet_grid.js, NEW tests/browser/sheet_grid_unit.mjs | NORMAL (UI, no data writes) | ui-builder | - | node tests/browser/sheet_grid_unit.mjs -> PASS: TSV with CRLF/trailing newline/quoted cells; amount parse "1,000.00"->"1000.00", "-5"/"1.234"/"abc" -> error |
| 10 | NEW pages/group_sheet.html + NEW scripts/group_sheet_sql.js. Layout: group selector, year picker, tabs Contributions / Members, the task 9 grid. Cells show paid/owed/pending with colour + text; locked cells link to `pages/manage_payments.html` to approve/reject. "Review changes" shows the validate result (member, period, verified + adding = new of due, effect "pending approval in Payments", refusals in red, server totals), a required method picker and a note. Confirm saves with a crypto.randomUUID() made when Review opens and reused on retry; the button is disabled while saving; per-row results stay on screen; the grid reloads. Members tab uses the same Review/Save. ? helpers on every column and total. Non-admins see "Admins only" (the server gates). Phone: the grid scrolls inside its box. Nav: add an item {nav: "sheet", label: "Sheet view"} under Money in ADMIN_NAV_ITEMS. Also add to tests/browser/sheet_pass.mjs (task 11 file) flow "sheet": arrows + type 2 cells, paste a 2x2 TSV, Esc + undo, Review lists 4 rows with totals, Confirm -> DB has 4 pending rows, double-click Confirm -> still 4; flow "members": edit one phone -> saved; both at 375 px with no page-level horizontal scroll. | NEW pages/group_sheet.html, NEW scripts/group_sheet_sql.js, `scripts/nav_sql.js:72-91`, tests/browser/sheet_pass.mjs (NEW in task 11) | CRITICAL (money UI, people's data) | builder-critical | 6, 7, 9, 11 | node tests/browser/sheet_pass.mjs -> flows downloads, sheet, members all PASS, exit 0 |
| 11 | NEW tests/browser/sheet_pass.mjs, modelled on `tests/browser/full_pass.mjs:1-60` (sink server, TEST DB, test_bp_ users, cleanup via `tests/browser/cleanup_rows.php`), built so task 10 can append flows. Flow "downloads": an admin and a member each download a workbook; NEW tests/browser/read_xlsx.php unzips it via tests/lib/xlsx_reader.php (task 2) and prints sheet names/row counts as JSON; the member file has only their rows. At 375 px the panel stacks with no page-level horizontal scroll. | NEW tests/browser/sheet_pass.mjs, NEW tests/browser/read_xlsx.php | NORMAL (test target only) | builder | 2, 8 | node tests/browser/sheet_pass.mjs -> flow "downloads" PASS, exit 0 |

Review routing:
- `C:/Users/john-paul.chirwa/OneDrive/MSP/AI-Setup/scripts/risk-route.mjs` on each real diff.
- Tasks 1-7 and 10 (all CRITICAL) go to reviewer-critical; 8, 9 and 11 to the normal reviewer.
- Fable final review after Opus passes on tasks 1 + 6 (the high-risk money diffs).
- The main session updates `STATUS.md` after each wave and claims the files on the board before W1.

## OPEN QUESTIONS FOR THE OWNER
none. D2 (grid entries stay pending until approved in Payments) and D3 (a cell adds money, never overwrites) are the
two behaviours to mention when reporting; both mirror today's single-payment screen.

## Risks / LATER
- The single `payments.record` path takes no group lock. A hand entry racing a bulk save on the same cell could still
  double-claim; this was already true between two hand entries. LATER: the same lock in the core.
- record_payment keys seed money and the service fee by calendar year. The grid locks seed money once it is verified
  in any year (the same as my_obligations), but a hand entry is not stopped. LATER only if the owner sees it.
- The penalty-config work in this repo is uncommitted (see the W1 gate); test counts will move once it lands.
- cPanel zlib is unknown. STORE needs nothing, so the files are just larger.

## LATER (task 10 review, 2026-12-07)
- DONE 2026-12-07: the browser test group now starts 1 January NEXT year (full_pass CYCLE_START, sheet_pass CYCLE_YEAR), so the run date never makes January past due.
- Accepted 2026-12-07: the test saves 6 rows, not row 10's 4 (2 typed + a 2x2 paste into Feb-Mar). Same rule proven: rows reviewed = rows added, one save call.
- DONE 2026-12-07: manage_payments honours ?paymentId= (row marked + focused) and a ?groupId= for another group now reloads that group's rows; browser step proves it. (Links stay in the pending list under the grid.)
- DONE 2026-12-07: browser step: an edit after Review turns Confirm off with a message and saves nothing; Cancel + Review again restores it.
