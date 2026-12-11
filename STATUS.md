# STATUS: Bank Nkhonde Website

**Read this first.** Any agent should be able to continue from this file alone. Last updated: **2026-12-03 (end of session 1)**.

## What this is
- A web platform for Malawian village-banking groups (bank nkhonde / savings clubs). It covers groups, members, seed
  money, monthly contributions, loans with interest and penalties, arrears, analytics, the end-of-cycle share-out, and
  PDF / Excel reports.
- It is the owner's **3rd product under the MSP control panel** (after the two hotel PMS installs).
- **Stack:** PHP front-controller API (`api/index.php?action=x.y` → `api/handlers/*.php`) + MySQL over PDO
  (`config/database.php`, creds from `.env`). Plain HTML pages in `pages/`, vanilla ES modules in `scripts/*_sql.js`.
  Firebase is **retired**: any Firebase file is legacy, so do not build on it.
- **GitHub:** `papauri/Bank-Nkhonde-Website`, branch **`master`**. Do NOT rename it to `main`: the legacy Firebase
  workflow triggers on `main`, at least until that workflow is removed.

## Owner decisions
- **2026-12-03.** Owner: "finally complete… prod and launch and showcase". The owner gave autonomy for a multi-lead build.
- **2026-12-03, test DB.** The current DB `p601229_bank_nkhonde_website` holds only QA data. It is the **declared TEST
  target**: automated tests may create and clean up their own `[TEST]` groups there.
  - At launch the owner creates a **fresh empty prod DB** in cPanel and loads a schema-only file that we supply.
  - The prod DB name then goes into `.claude/LIVE_TARGETS`, and tests never touch it.
- **2026-12-03, billing.** All groups sit under **ONE business** in the MSP control panel. Each group pays a **flat
  monthly fee per group**, as a recurring invoice line per group under that business.
- **2026-12-03, signup.** **Self-signup + free trial.** A chairperson registers the group through an onboarding wizard:
  - The wizard covers group details, rules from a preset, and inviting members.
  - The group gets a free trial of N days, and the owner is notified to put it on monthly billing.
  - When the trial or payment lapses, the group goes **read-only**: data is kept and exports still work.
- **2026-12-03, hosting.** **cPanel, like the hotels.** The dead Firebase Hosting workflows go, and the PROD/UAT switch
  reads from `.env`. The owner deploys; we stop at push.
- **Constraint:** no edits to `msp-control-panel` or the hotel repos from this project's sessions. Panel-side work
  (per-group subscriptions in the signed licence answer) is written as a SPEC/handover for a panel session.
- **2026-12-10, data validation.** Owner: "Make sure there is data validation ... numbers, phone numbers, emails, when
  editing even in cells." Assumption made: a phone is 9 to 15 digits, optional leading `+`, spaces/dashes/dots/brackets
  allowed when typing, stored compact (`+265991234567`); blank stays allowed where the field is optional. One rule:
  `api/lib/validate.php` (server gate: profile, members.update, Sheet member cells, members.create, loan guarantors)
  and `scripts/field_check.js` (live message under every tel/email/number field, loaded by page-bootstrap; Sheet phone
  cells use it too). Emails and money/number fields were already refused server-side; unchanged.
- **2026-12-11, waive fees + adjust finances.** Owner: "have admins be able to easily waive fees etc and adjusting
  finances and logs accordingly". Answers (AskUserQuestion): WHO waives = ALL admins (admin, senior_admin, treasurer);
  AMOUNT = full or part (reason required, rest stays owed); ADJUSTMENTS = reverse wrong entries only (SIMPLIFY_PLAN C2b,
  no free-form balance edits). Every waiver and reversal shows in Activity with who, amount and reason.
  SHIPPED 2026-12-11: waivers 13847ec, reversals e1289e9 (380/0 PHP, full_pass 177/0). Not clicked by hand yet:
  the Waive and Reverse modals. Remaining owner scope = SIMPLIFY_PLAN unticked boxes (expenses C3/C4, meeting
  sheet, one Take payment modal, one Reports page, sidebar 10, TOP 10 items).
- **2026-12-11, SIMPLIFY_PLAN C3 shipped:** group expenses API (record / list / void with reason, never deleted, audited);
  Cash left, can-lend and the share-out cash check subtract them. Settling a cycle with expenses is refused until C4
  (share-out run c). No screen records expenses yet (C7). NEXT: C4 (spec S2 items 1-4, 7, 8, 11-13; rc + fr).
  Phone fix fed085e: opened Detail / Details cells use the full card width.

## How to test safely
- Local: `php -S 127.0.0.1:8000` in this folder. It talks to the TEST DB above.
- The cPanel MySQL throttles rapid connects, and `php -S` is single-threaded, so tests should use one in-process PDO
  connection, not hammer HTTP.
- The test harness must refuse to run unless `DB_NAME` is the declared test DB.

## In progress (2026-12-03, ClaudeWorkOne): launch-readiness build
**Phases, in order:**
1. **Money test harness.** Pure PHP tests of money/penalty/loan-schedule logic, plus DB scenario tests on the test DB
   (contributions, penalties, loans, repayments, share-out, member exit, Money Masters rules as golden values).
   - Owner BL-6 split: loan penalty is charged on the OVERDUE amount; contribution penalty is charged on the FULL
     obligation.
2. **Cleanup:**
   - legacy Firebase files and workflows
   - dead/demo scripts
   - `_new` twins
   - the BL-2 ten files (owner-approved 2026-07-25)
   - DB connections all through `getDbConnection()`
   - ENVIRONMENT from `.env`
3. **Group onboarding wizard + per-group free trial / subscription state, with presets:**
   - the Money Masters rules
   - common Malawian bank nkhonde / VSLA variants
4. **App-side MSP licence client.** Verify/status/trial only, inert until configured, plus a SPEC for the panel side.
5. **Launch kit.** A schema-only SQL file for prod, env checklist, docs.

Plan detail and progress live in `.claude/LAUNCH_PLAN.md` (created by the planner).

**Owner, 2026-12-03:** the rulebook gaps become **per-group settings**:
- what a resigned member is paid
- the minimum months before exit (enforced)
- loan rollover after the term

`users.rawPassword` is dropped from the prod schema and blanked on the test DB.

**Main-session decisions D1-D8**, in LAUNCH_PLAN §3C (the owner may override any of them):
- per-group "loans on/off" switch
- loan cap as a multiple of savings
- a resigned member's loan is deducted from their payout
- a lapsed group can still settle money owed
- one free trial per chair
- rotating merry-go-round groups not built

**Progress 2026-12-03:**
- Cleanup committed (4e6473b).
- Test harness + money unit tests committed (a5957bc), reviewer-critical PASS.
- DB scenario tests + launch DDL tool committed (07fc33f). The DDL is applied on the TEST DB only:
  `php tools/apply_launch_ddl.php` (idempotent). rawPassword blanked.
- 4 money bugs fixed (a2f1355): a loan penalty repayment crashed; a rejected top-up wiped the verified part-payment;
  settle crashed with no end date; cash position ignored payouts.
  - Needs the new column payments.priorVerifiedAmount, which is in apply_launch_ddl.
- Trial + read-only gate + platform-admin API committed (c5b3e05), reviewer-critical PASS.
- Full suite: `php tests/run.php` gives 74 passed, 0 failed, 2 skipped (gap-1/gap-3). Run it ALONE: concurrent runs
  clash on tests/.ledger.json.
- Rules engine committed (00cab16).
- Licence client (inert) committed (d478049).
- Wizard + presets + platform page committed (24c5850): reviewer-critical PASS after 1 fix; headless browser pass PASS.
- Committed 2026-12-03:
  - exit payouts + D3 offset + settle lock + APP_ENV (877798e)
  - rollover + ONE CLOCK (DB session time_zone +02:00) + totalOwed on screens + email foundation (1ebaa86)
  - full suite 129 passed, 0 failed, 0 skipped
- **Owner 2026-12-03:** "remove legacy confirmation codes, add email confirmation with a proper logo / the group's logo,
  users' avatar if they want". Plan: .claude/EMAIL_PLAN.md (spec-checked; corrections binding).
- **Owner 2026-12-03:** real test emails go to the owner's own address (CLI argument only, never committed). Automated
  tests never send (sink / test double).
- **Owner 2026-12-03:** "continue to completion if the limit runs out". Session wake-ups are scheduled after each reset.
- Committed 2026-12-03 (later):
  - email confirm/invites/reset page (fb0f6a2)
  - uploads + email screens (f592872)
  - nav avatar/logo + upload UI (40032e6)
  - launch kit: database/schema.sql + README (75f4216)
  - email proof tools (930b0fa)
  - tests/browser/full_pass.mjs (1faac65)
- Proven:
  - php tests/run.php: 170 passed, 0 failed, 0 skipped
  - node tests/browser/full_pass.mjs: 34/34 PASS on the mail sink
  - 6 real sample emails were sent to the owner (all OK)
- **Owner 2026-12-03 (new):**
  - "groups admins can export excel spreadsheets and can edit several updates through a table looking view ...
    like a spreadsheet ... with guardrails"
  - "Users can also download different filtered versions of the accounting"
  - Plan: .claude/SHEETS_PLAN.md (planner running): .xlsx exports (dependency-free writer), filtered accounting
    downloads (members only their own rows), and an admin Sheet view (contributions grid + member contacts) with
    review-before-save, server validation per row, idempotency and an audit row.
- Penalty-config guard committed (95b3283): rules.update refuses an enabled penalty with no price; new groups
  start with penalties off; the wizard boxes start unticked. 176 passed, 0 failed, 0 skipped.
- Plan for the owner's spreadsheet/export request committed: .claude/SHEETS_PLAN.md (139d7bf). NOT started.
- **NEXT SESSION (start here):** SHEETS_PLAN build IN PROGRESS (ClaudeWorkOne, 2026-12-03).
  - Spec-check done; corrections SC1-SC9 are in .claude/SHEETS_PLAN.md (binding). Baseline was 176.
  - Shipped:
    - task 9 grid engine 805263c
    - task 2 xlsx writer 52e54ab
    - task 1 payment_record_core 3aeb268 (reviewer-critical + final-review after 1 fix)
    - Suite 197 passed.
  - Shipped 2026-12-04: tasks 5 (1d393ae), 3 (9193f43), 4 (2472e86), 6 (8c96c64), 8 (5124487), 11 (23b8b2d),
    7 (68570a1); login redesign + light loader (93426e3).
  - **2026-12-07 (Claude profile, session after ClaudeWorkOne died mid-work 2026-12-04):** three UNCOMMITTED,
    UNPROVEN pieces were found in the tree, kept as separate commits:
    1. Task 10 Sheet view: SHIPPED 2026-12-07 (reviewer-critical PASS; php suite 237/0; full_pass 58 PASS 0 FAIL;
       demo workbook opened in real Excel). SHEETS_PLAN COMPLETE. LATER lines at the bottom of .claude/SHEETS_PLAN.md
       (one is date-bound: sheet_pass fails from 2027-01-01 until its fixture year moves).
    2. UI refresh (.claude/UI_REFRESH_PLAN.md). Owner 2026-12-07 "Finish Still open": SHIPPED 2026-12-07 (see plan Status + §5). Two ui-builders
       in parallel: (a)+(b) shared styles/card_info/nav + both dashboards; (c)+(d) every other page's inline css.
       Screenshot tool tests/browser/ui_shots.mjs (logins from env vars BN_SHOT_*; demo admin + demo.thokozani).
       Baseline shots on the demo data: tests/out/ui_refresh/step_a_demo/. After: after_b/, after_cd/. Then review,
       full_pass, commit. If a session dies: the uncommitted styles/ + pages/ diff is this work.
    3. **UI v2 (owner 2026-12-07: "not compelling enough... not interactive... complete shake down... change colors
       and fonts autonomously")**: spec .claude/UI_V2_PLAN.md (petrol teal + stone, IBM Plex Sans, white sidebar,
       every figure card clickable to its rows, decided removals). SHIPPED 2026-12-07 as one commit (see git log): reviewer-critical found the members page buttons unwired; fixed + click-checked. ui_shots every page clean; full_pass 61/0. LATER lines at the bottom of .claude/UI_V2_PLAN.md.
    - **Owner answers 2026-12-07:** (1) overdue contributions blocking a loan = a per-group admin switch (it exists:
      requireArrearsClearedBeforeLoan, Manage Loans > Loan settings; its switch never showed on/off: fixed with
      .bn-switch; builder-critical adding an on/off DB test). (2) keep out-of-cycle months off admin forms. (3) yes:
      member "Recent activity" shows contributions + loan repayments (builder-critical building).
    - **Owner 2026-12-07:** figure cards "too big, not uniform, ? not uniform": fixed in shared CSS (one card size,
      equal heights per grid, 20px figure, "?" right after the label; page overrides removed; analytics labels
      sentence case). UNCOMMITTED, ships with the table view.
    - **Owner FEATURE 2026-12-07:** "an amazing excel table view like our HMS" on most pages: spec
      .claude/TABLE_VIEW_PLAN.md; ui-builder building scripts/bn_table_grid.js + wiring (manage_loans and
      user_analytics wired after the builder-critical above finishes).
    - **Owner FEATURE 2026-12-07: share-out "to perfection" + live dividend pool (admin can hide it).** Owner
      answers: own savings back + EQUAL share of interest and penalties; unpaid loans deducted from the payout
      (share-out held if not enough); service fees kept by the group. Spec .claude/SHAREOUT_PLAN.md; spec-check
      RUNNING; then builder-critical -> reviewer-critical -> final-review -> UI.
    - Seed/fee "overdue before due date" fix built (payments.php payment_one_off_is_late, 249/0/0): in review.
      Table view built (scripts/bn_table_grid.js, Expand full screen): round 1 review PASS; round 2 wired manage_loans
      + user_analytics.
    - **Resumed 2026-12-07 evening (Claude, after the session died):** suite 249/0/0. Two reviewer-critical passes
      on the uncommitted tree, each found one blocker, both fixed + re-checked, then committed as ONE commit:
      (a) the loan-block switch hint still said seed/fee "always count" (now: once their due date has passed);
      (b) the grid moved loan rows away from their "Borrower standing" detail rows on Manage Loans (wrong borrower's
      standing shown next to Approve): a table with detail/totals rows is now never reordered (browser-proven).
      LATER: Title Case labels still written by JS (manage_loans_sql.js ~395/1399-1405, manage_payments_sql.js
      ~477/519, contributions_overview_sql.js ~159); payment_recompute_member_flags (payments.php ~1039) sets
      eligibleForLoan=0 for any unpaid seed, not matching the gate; stale comments user_dashboard_sql.js ~1371,
      analytics_sql.js ~305; a failed statement.get shows "No payments yet"; CLAUDE.md's --bn-gray hole note is
      out of date (the tokens now exist).
    - **NEXT:** the share-out build (SHAREOUT_PLAN.md: spec-check corrections C1-C12 + D8 owner override done;
      builder-critical NOT started) -> reviewer-critical -> final-review -> UI -> browser proof.
      **STARTED 2026-12-07 late (Claude, session 44f2e365), baseline suite 249/0/0.** Split into two sequential
      builder-critical runs: (a) D1/D2+C7/D3 clearing layer/C1/C2/C5/C6/C8/C9 settle + tests A/B/C/E; (b) D4 cycle.pool
      + showDividendPool DDL + D8 adjustments + tests D/D8. Server + tests only; UI after reviewer-critical + final-review.
      If the session dies: the uncommitted api/ + tests/ diff is run (a) or (b); check the suite and resume from the plan.
    - **Owner FEATURE 2026-12-07 late:** "Tables need to be more uniform and not stretch out just because one has more
      buttons... as compact as possible" -> ui-builder RUNNING (shared fix in styles/design-system.css table blocks +
      scripts/bn_table_grid.js: one 40px row height, single-line cells + title tooltip, 28px action buttons, >2 actions
      -> "More" menu in the cell). Uncommitted styles/ + bn_table_grid.js diff = this work.
      Same message: "go through page by page to make sure we are only showing what's important... powerfully minimalistic
      ... easiest experience for any admin even without financial experience" -> NEXT: a page-by-page audit (from the
      v2_all/table_v screenshots) giving a keep/cut/merge list per page, shown to the owner for OK before anything is
      removed. Note: BN_SHOT_* demo logins are not in this session's env (needed for fresh screenshots).
      AUDIT DONE: .claude/PAGE_AUDIT.md (TOP 10 at the bottom; SAFE = duplicates/wording, CRITICAL = owner decides).
    - **Owner FEATURE 2026-12-07:** "be able to take payments from most places without trying to figure out next page to
      go to. We want uniformity in design" = PAGE_AUDIT TOP 10 #1 (one shared Take payment modal) + UNIFORMITY section.
    - **Owner 2026-12-07:** shared real groups' ledgers "as an example of simplicity" (private, NOT in the repo): monthly
      meeting sheet, one row per member; share-out sheet Loan balance | Share | Take home. Pattern in PAGE_AUDIT.md.
    - **Owner decision 2026-12-07: ADD GROUP EXPENSES** (bank charges etc.: date, amount, note; reduce the cash held and
      the share-out pool before it is split; a line on the monthly summary). Money rule: builder-critical; ties into
      SHAREOUT_PLAN C1 cash check (expenses must come off "held now").
    - **Owner decisions 2026-12-07 (AskUserQuestion) on PAGE_AUDIT CRITICAL items — ALL APPROVED:** (1) Meeting sheet
      (Sheet view becomes the monthly meeting sheet in the real-group column order, Take payment / Give loan from a row;
      Contributions + Seed Money fold into it); (2) one Reports page (Analytics + Financial Reports merged); (3) rates and
      late fees in one place (Rules > Group settings; Interest & Penalties page retired); (4) Invite = button on Members,
      Broadcast moves into Messages (sidebar 15 -> 10). (5) RECORD AND APPROVE: a payment an admin records counts at once;
      member uploads still wait for approval; the record keeps who recorded it (server rule, builder-critical).
      Plan for all of it: .claude/SIMPLIFY_PLAN.md (22 tasks + C2b; gates G1-G3; order at its bottom).
      Owner answers 2026-12-07 on its Q1-Q4 (recorded in the plan): expenses come from SERVICE FEES first, then profits,
      then savings equally; an admin's OWN payment waits for another admin; BUILD "Reverse entry" with record-and-approve;
      leavers' payouts ignore expenses.
    - Share-out run (a) BUILT 2026-12-07 (uncommitted: api/handlers/cycle.php, rules.php, scripts/rule_presets.js,
      tests/db/ShareOutTest.php): suite 254/0/0. reviewer-critical PASS; COMMITTED 44a7247 (G2 open). Table fix
      committed 3378ec7 (G1 open). Run (b) RUNNING (cycle.pool + showDividendPool DDL + D8 adjustments + cash-refusal
      test + resigned member's cleared interest into the pool per owner "equal share of ALL interest"). Also running:
      U3 page shell (ui-builder), C1a-c root-cause investigation (read-only, writes into SIMPLIFY_PLAN.md).
      Share-out page LATER (UI phase): negative net on shortfall rows, raw server text on settle refusals.
    - Run (b) BUILT 2026-12-07 (uncommitted: cycle.php, rules.php, routes.php, tools/apply_launch_ddl.php,
      database/schema.sql, BUILD_PLAN.md s5, ShareOutTest.php): suite 261/0/0. DDL APPLIED on p601229 (the DB the .env
      points at): group_rules.showDividendPool TINYINT(1) NOT NULL DEFAULT 1; cycle_payouts.payoutComputed DECIMAL(15,2)
      NULL; cycle_payouts.adjustmentReason VARCHAR(255) NULL. Any OTHER DB running this code needs these 3 ALTERs first
      (php tools/apply_launch_ddl.php) or rules.get / cycle.* return 500. New: GET cycle.pool, POST cycle.payout.adjust.
      Resigned members' cleared interest is NOT pooled (C9 keeps ExitCycleTest green): shown as
      keptByGroup.exitOffsetCharges. reviewer-critical RUNNING; then final-review (Fable) on (a)+(b), then the UI.
    - Share-out (a)+(b) FINAL REVIEW (Fable) FAILED 2026-12-07 on 2 blockers, fix round RUNNING (builder-critical):
      (1) a deceased member's estate / principal_plus_share leaver is paid 1/N of profit mid-cycle, then survivors split the
      whole pool again (double pay). DECISION (main session, preserves the existing leaver rule): the profit share already
      paid to a leaver comes off the cycle-end pools before the split. (2) cycle.pool after settle recomputed a fresh
      "wouldReceive"; must return settled:true; equalShare null unless split_equally. Run (b) still uncommitted.
    - U3 page shell COMMITTED 34af40f. C1 figure fixes COMMITTED 2c41080.
    - 2026-12-08 (after a usage-limit stop, resumed): U1c member pages BUILT (uncommitted: pages/user_dashboard,
      user_analytics, loan_payments, view_rules + their *_sql.js + sheet_pass.mjs; full_pass 67/0) -> review RUNNING.
      U1a+U2 cuts for Dashboard/Payments/Loans/Sheet RUNNING. Share-out fix round RUNNING (adds: settle refused while
      a deceased member's estate in the cycle is unsettled; estate settle refused after the cycle's share-out; two-estate
      total test). DDL applied on p601229: members.exitInterestShare / exitPenaltyShare DECIMAL(15,2) NULL.
      Owner 2026-12-08: "Be clear. Remove unnecessary UI and cards, be compact, be thorough."
    - U1c COMMITTED 029fa8b. Share-out fix round done (270/0/0); final-review re-check: both blockers FIXED, one NEW gap:
      estate settle ignored the deceased's pending payments/repayments -> fixed inline by the main session
      (lifecycle.php estate settle 409 while anything of theirs is pending; test
      lifecycle_estate_refused_while_the_deceased_has_a_pending_payment). Suite run queued behind the browser runs;
      then a narrow final-review re-check, then commit run (b) + fixes. LATER: estate settle takes no groups lock; an
      estate with no exitDate does not block settle; approve_payment/approve_repayment don't refuse a settled deceased.
      U1a (dashboard/payments/loans/sheet) and U1b (other admin pages) RUNNING.
    - SHARE-OUT SERVER COMPLETE: run (b) + all final-review fixes COMMITTED 38cc998 (271/0/0; final-review PASS).
      G3 open. NOW: share-out SCREEN (builder-critical: pages/cycle_shareout.html + cycle_shareout_sql.js + NEW
      tests/browser/shareout_pass.mjs); spec-check S1 for record-and-approve + reverse entry (writes "S1 corrections"
      into SIMPLIFY_PLAN). U1b BUILT (uncommitted: analytics, financial_reports, manage_members, manage_rules,
      broadcast, messages, contacts, settings, approve_registrations, accounting_download.js) — needs one clean
      full_pass + review (its run clashed with U1a's on port 8040). LATER: payments.record does not refuse a deceased
      member (a contribution recorded after the estate is kept unreported).
    - 2026-12-08 (3rd usage-limit stop, resumed): share-out SCREEN BUILT (uncommitted: pages/cycle_shareout.html,
      scripts/cycle_shareout_sql.js, tests/browser/shareout_pass.mjs NEW, full_pass.mjs imports it; full_pass 80/1, the
      1 fail is U1a's Payments step) -> reviewer-critical RUNNING. Spec-check S1 DONE: 14 binding corrections + owner
      answer (one-admin groups: own payment counts at once, flagged selfApproved) appended to SIMPLIFY_PLAN.md.
      db-builder applying the reverse-entry DDL on the TEST DB (money_reversals table; loan_payments + penalty_settlements
      status 'reversed'; penalty_settlements.loanPaymentId). U1a resumed. U1b BUILT, awaiting full_pass + review.
      NEXT: C2 record-and-approve (builder-critical, S1 corrections) -> rc + fr; then C2b reverse entry.
    - 2026-12-08 COMMITTED: share-out screen 0b21da9; other admin pages f31c178; reverse-entry DDL c689a98 (TEST DB);
      money pages 5543352 (Payments tab "Still owed" fix). Tree clean after these.
      RUNNING: C2 record-and-approve (builder-critical: payments.php, repayments.php, sheet.php, tests/db incl. NEW
      RecordApproveTest.php; also the top-up paidAt fix); spec-check S2 for group expenses (returns corrections to paste).
      LATER: full_pass.mjs ~489 flow 6 avatar check reads naturalWidth with no wait (flaky); broadcast "Message Type"
      select shown but never sent; Sheet "Due to date" grand total no longer shown; Loans opens on an empty Active tab
      when every loan is repaid; share-out Gross "?" wrong after an adjustment.
    - Owner FEATURES 2026-12-08 (planned in SIMPLIFY_PLAN, bottom): (1) amount typing: commas as you type + a server
      dry-run line showing how the amount affects the cell (U8 + C10); (2) "Discard changes" + bulk payments with a
      different payment method per line / split of one obligation across methods (U9 + C11, with C6 Take payment).
      Owner 2026-12-08 granted permission to run the DDL tool: ran on p601229, everything present.
      Owner 2026-12-08: review/reporting guardrails added to CLAUDE.md (ba3cef2).
    - 2026-12-08 COMMITTED: rates in one place 24bae7a; RECORD AND APPROVE b62a2ec (suite 282/0/0 + full_pass 88/0, both
      checked by the main session; rc FAIL->fixed, fr PASS, client rc PASS). Owner decision 2026-12-08: unpaid
      contributions of a shared-out cycle are CLOSED (SIMPLIFY_PLAN). RUNNING: C2c close-at-share-out (builder-critical,
      server readers + CycleClosedTest); U8 amount typing with commas + U9 Discard (ui-builder: NEW scripts/amount_input.js,
      sheet_grid.js, money modals). QUEUE: C2b reverse entry -> C3 expenses API -> C4 share-out expenses -> S3 + C5
      meeting sheet read -> C10 preview line -> C11 batch/mixed methods + C6 Take payment -> U5 meeting sheet screen ->
      B1 fold Contributions/Seed -> C9 Invite/Broadcast -> U7 Reports merge -> B2 sidebar 10.
    - 2026-12-08 COMMITTED: C2c closed cycles 89eacf6; U8/U9 commas + Discard 4f3679a; C15 Payments "Money by type"
      + U12 Settings keeps your layout 7b55a69 (suite 294/0/0, full_pass 97/0, 0 test users; rc PASS both). Tree clean.
      C15 LATER: Due so far leaves out seed/fee closed by a settled share-out (compliance expected keeps them);
      quick period switching can let an older reply overwrite the table.
      QUEUE NOW: U10 dates+times -> U14 sortable/resizable columns -> C13 Activity -> C14 statement -> U11 Rules
      redesign -> U13 follow-up table -> then the C2b..B2 queue above.
    - 2026-12-08 later: U10 dates+times 0cb774e; retired interest_penalties_sql.js deleted 09f1ee3 (owner OK + owner git rm);
      U14 sortable/resizable columns + Payments period-race fix: reviewer PASS + grid_unit ALL PASS (builder full_pass 103/0),
      UNCOMMITTED: the main-session full_pass was killed for low memory (test rows cleaned, demo group intact). Next session:
      run `node tests/browser/full_pass.mjs` alone FIRST (the C13 server half is in the tree too), then commit ONLY the U14
      files (bn_table_grid.js, design-system.css, the 13 *_sql.js + their pages, manage_payments_sql.js, user_dashboard_sql.js,
      sheet_pass.mjs, NEW tests/browser/grid_unit.mjs; commit message ready in the scratchpad msg_u14.txt or rewrite it).
      dob-validation.js / modal-utils.js / view_rules_sql.js show as modified with NO content change: do not stage.
      OWNER DECISION 2026-12-08: leftover service fees at share-out = the ADMIN decides (share equally / carry over / back to
      who paid) -> task C16 in SIMPLIFY_PLAN (build with C4, spec-check first). Paid seed money is already returned at share-out.
      HANDOVER (owner asked for a new session): C13 Activity builder was STOPPED mid-run. Its UNREVIEWED, UNTESTED server half
      sits uncommitted: NEW api/handlers/activity.php, NEW tests/db/ActivityTest.php, edits in api/routes.php, api/handlers/
      loans.php, api/handlers/rules.php (audit rows). Next session: a fresh builder-critical reads SIMPLIFY_PLAN lines 415-448,
      reviews/finishes that half (php tests/run.php alone), builds the client (pages/activity.html, scripts/activity_sql.js,
      sidebar link in nav_sql.js), then reviewer-critical + final-review, main-session full_pass, commit. Then C14 statement.
    - 2026-12-09: U14 COMMITTED + pushed 068e5a7 (main-session full_pass: ~70 steps all PASS, then its Chrome died for
      low memory at the Loans screenshot; test rows cleaned with cleanup_rows.php).
      OWNER 2026-12-09: "members can also book loans in advance and all members can see other members' loan bookings".
      Owner answers (AskUserQuestion): booking deadline + last loan month = SHOW ONLY (never refused); a booking for a
      later month is REFUSED at approval until that month starts. Built: loans.targetMonth (DDL on TEST DB + schema.sql),
      loans.request stores the month (list = this month + 11, capped at the cycle end), loans.eligibility returns the list,
      loans.approve 409 before the month, loans.transparency `bookings` (no purpose/loanId/guarantors) shown to every member
      on the dashboard "Loans in the group" card (+ count chip), admin loans list shows "Month needed". tests/db/
      LoanBookingTest.php 4/4 PASS. NOTE: a pending booking counts as an active loan (max active loans, savings multiple),
      as pending requests always did. C13's two ActivityTest failures ("expected 17, got 18") are C13's own, not this.
      reviewer-critical PASS; browser check as a plain member + admin 11/11 PASS (fixture cleaned). COMMITTED + pushed without
      the two C13 hunks in loans.php (they stay uncommitted for C13). LIVE DB needs `loans.targetMonth CHAR(7) NULL DEFAULT NULL`
      before this code is deployed. LATER: a form opened just before midnight on the last day of a month and sent after it gets
      a 422 (pick again).
    - 2026-12-09: C13 ACTIVITY finished: ActivityTest expected counts were wrong (Bob has 2 payment rows: 18 not 17), code
      unchanged; client built (NEW pages/activity.html + scripts/activity_sql.js, "Activity" in both sidebars: admin under
      Admin, member after Contacts so the 4-link phone bars are unchanged; page-bootstrap/nav cache keys -> 20261219).
      Proof: DB suite 226/0; unit+static 77/0; browser check member + admin 11/11 PASS (member never sees another
      member's loan; filters; 375px). The page starts itself on DOMContentLoaded (the router sets window.__bnSpa).
    - 2026-12-09: C14 MY STATEMENT committed: statement.get summary (saved/borrowed/repaid/still owed/late fees), monthly rows,
      "if the cycle ended today" from the ONE cycle.pool helper (hidden for members when the pool switch is off; never errors);
      chart saved vs borrowed + Show by month table + Recent activity from activity.list. Also fixed: My loan ledger/export showed
      loan payouts as 0.00 (loans.disbursedAmount is never written) -> falls back to approved/principal. Proof: suite 310/0,
      reviewer-critical PASS. NOT browser-verified (Playwright MCP down, no BN_SHOT_* logins in env): run
      `node tests/browser/ui_shots.mjs c14 user_analytics` with BN_SHOT_* set and look at My statement.
    - 2026-12-09: C12 MONEY IN THE GROUP committed: payments.groupMoney (all roles, group totals only) from the SAME helper as
      accountingSummary.cashPosition (admin Cash left; response unchanged, 20/20 test groups identical). Member dashboard: the old
      "Available to lend" tile (different formula, 9,292,500 vs 9,302,500 on Demo) is REPLACED by "Money in the group" + "Lent out
      now"; loan request shows "The group can lend up to MWK X right now" + a non-blocking warning. Suite 314/0, reviewer-critical
      PASS. NOT browser-verified (same reason as C14).
    - 2026-12-09 later (main session, profile Claude):
      - Browser pass: C14 statement PROVEN (chart, table, cycle line = server takeHome, 375px).
        The select fix df51b55 is also PROVEN.
      - SECURITY_PLAN A (admin "Send reset email") COMMITTED 5381b89. Proven: suite 320/0, rc PASS, and in the browser:
        button -> toast -> one new mail to the member.
      - C12 money tile + loan line are still NOT browser-proven. The checks are fixed in tests/browser/statement_pass.mjs:
        the card starts folded behind "Show"; the test member is at max loans, so the check uses ?open=loan-request.
      - Three later full_pass runs did not finish (one hung at the wizard, one hit its 45-minute cap at 83/0, one was
        killed for low memory). Test rows were cleaned after each, 0 test_bp_ users left.
      - OWNER 2026-12-09:
        - Cards and fonts "are not modern", "look very AI". Chosen: "Clean finance app" (Inter, white cards, colour only
          for status).
        - Money sections lack dates and "how much someone can avail".
        - Plan: .claude/DATES_PLAN.md. D0 look + D1 "Loans in the group" BUILT: Inter; .bn-stat cards; loans.transparency
          lastLoanOn/nextDueOn/asOf; loans.eligibility canAskUpTo/groupCanLend/asOf; dashboard As-of lines, a
          "You can ask for up to" tile, "Last loan on" / "Next due" columns, 10 rows.
        - Stylesheet links now carry ?v=20261222 on all 30 pages.
        - Proof: suite 325/0, reviewer-critical PASS. NOT browser-proven.
      - NEXT:
        1. The owner starts the browser check: `node tests/browser/full_pass.mjs`, about 15-45 minutes. It also runs the
           360px phone sweep (tests/browser/mobile_pass.mjs). Low memory kills long runs.
        2. The UI lead fixes the sweep findings.
        3. DATES_PLAN D2 (the other ~20 cards and tables).
        4. SECURITY_PLAN B (bank details: password + email code + alert).
      - COMMITTED 99790f4 (D0 look + D1 dates).
      - Owner full_pass run: 124 PASS. The real finds were the phone layout of the landing page and Manage members, and
        the deep link opening before the group loaded. Fixed in d1b95ce (landing page: bank strip and invented claims
        removed, plain wording).
      - 6a99bf3 MEMBER_EDIT_PLAN E1-E4: admin edits all details + email, member changes own email by link. Suite 332/0;
        rc FAIL (cross-group users write) -> fixed -> PASS.
        LIVE DB needs the email_change_requests CREATE TABLE in .claude/MEMBER_EDIT_PLAN.md (plus loans.targetMonth)
        before deploy.
      - 41d8d5c: no unstyled flash between pages (router order, one module copy, Inter link, cache keys 20261223). rc PASS.
      - 2026-12-10: cb18c14 "The ledger book" (owner: no generic AI look). Paper and ink, ruled rows, Source Serif 4
        figures, stamps; whole shell + landing; spec in DATES_PLAN L1, memory clean-finance-look. Also DATES_PLAN D2
        (asOf + date columns on every money screen). 2545e66 SECURITY_PLAN B: bank details with password + emailed code +
        masked alert to all; Rules-page toasts fixed. Suite 346/0, rc PASS on each.
        The DB p601229 is the ONLY Bank Nkhonde DB (checked 2026-12-10). The owner said apply needed changes there; all
        tables and columns are present.
      - NOT browser-verified since d1b95ce. NEXT:
        1. The owner runs `! node tests/browser/full_pass.mjs`.
        2. DATES_PLAN D2.
        3. SECURITY_PLAN B (bank details).
      - LATER:
        - The badge/chip success and info colours are now neutral app-wide (by design; check the look).
        - asOf has no timezone.
        - canAskUpTo does not subtract loans already booked.
        - 30 pages still load an unused IBM Plex link.
      REMAINING QUEUE (SIMPLIFY_PLAN, in order):
      C2b reverse entry API -> C3 expenses API -> C4 + C16 share-out expenses and
      leftover service fees (spec-check first) -> S3 + C5 meeting sheet read -> C6 + C11 Take payment + mixed methods ->
      C7 Give loan / expense modules -> C10 preview line -> U5 meeting sheet screen -> B1 fold Contributions/Seed ->
      C9 Invite/Broadcast move -> U7 one Reports page -> B2 sidebar 10 -> U11 Rules compact redesign -> U13 follow-up
      table. One task per session, /clear between.
    - C1a-c root causes found (SIMPLIFY_PLAN "C1 root causes"); fixes BUILT, reviewer-critical RUNNING (builder-critical; payments.php,
      loans.php, dashboard/analytics/payments/interest pages, ContributionsTest).
    - Table fix BUILT (uncommitted: styles/design-system.css "TABLE v3" block at the end, scripts/bn_table_grid.js):
      40px rows, 28px buttons, More menu for >2 actions; fixture-proven only (no demo login). Needs: review, the
      ?v= cache string bumped in every importer, full_pass on real pages.
    - Money-figure fixes SHIPPED e2f57ce (reviewer-critical PASS, 237/0). Owner questions from it: should overdue
      contributions block a loan (demo group requireArrearsClearedBeforeLoan = 0)? Admin record forms now hide
      out-of-cycle months (server still accepts them) - keep? Add contributions to the member's recent-activity card?
    - FOUND 2026-12-07 on the demo data (fix queued after the UI builders, builder-critical):
      (1) payments.obligations returns all 12 months with `counts`/`overdue` flags; the member dashboard (and maybe
      other readers: analytics, financial_reports, interest_penalties, manage_payments, user_analytics,
      contributions_overview, admin_dashboard) ignore `counts`, so a June-start group shows Jan-May as overdue
      (Thokozani: list totals 320,000 while the server's owed is 70,000).
      (2) member dashboard: "Borrowing power: Available" (loans.eligibility, the real gate) vs "My standing: Not
      eligible" (obligations.standing.eligibleForLoan): two server answers disagree.
      (3) FIXED in tree: sidebar labelled every member "Administrator" (nav_sql.js fallback).
    - Also shipped 2026-12-07: c5ec0f1 (test cycle = next year, so no 2027-01-01 break; Payments ?paymentId= deep
      link; stale-review browser step). full_pass 61 PASS 0 FAIL.
    3. tools/reset_demo_data.php (wipe the TEST DB, seed one demo group, admin@banknkhonde.promanaged-it.com).
       Owner 2026-12-07 "Yes reset everything for real": rehearsed, then EXECUTED 2026-12-07 (153 rows removed,
       backup MSP/_env-backups/bank-nkhonde-db-backup-20261206-170722.json; committed 1065592). The TEST DB now holds
       one "Demo Savings Group" (8 people, Jun-Dec 2026 contributions, 2 loans, a late fine, paid to 2027-12-06).
       Admin admin@banknkhonde.promanaged-it.com; members demo.<name>@example.invalid. Passwords were shown once to
       the owner, never stored. Automated tests still create and clean up their own [TEST]/test_bp_ rows beside it.
  - Browser proof goes into tests/browser/full_pass.mjs (it imports the sheet_pass.mjs flows).
  - Sample xlsx opened in real Excel via COM: no repair, frozen bold header, filters, #,##0.00, dates OK.
  - If agents stop for a usage limit: resume them with SendMessage. An uncommitted task in the tree = rebuild or
    review it from the plan row.
- How to test:
  - `php tests/run.php`: all suites; the test DB only (guarded); one DB run at a time (file lock)
  - `node tests/browser/quick_pass.mjs [--only=chair,member,visitor] [--pages=a,b]`: QUICK pass (~2.5 min, 32 checks:
    fixture group built straight in the test DB, 13 pages x 1280/360, no console/5xx errors, no sideways scroll, no
    cut-off, screenshots in %TEMP%\bn-quick-pass, plus a TARGETED list at the top of the file); self-cleans. Use it
    for every UI change; keep full_pass.mjs for sign-up/invite/reset/upload flows and before a release.
  - `node tests/browser/full_pass.mjs`: 34 headless steps on the mail sink; self-cleans
  - `php tests/render_emails.php && node tests/browser/email_shots.mjs`: email screenshots
  - `php tests/send_sample_emails.php <address> --yes-send-real-mail`: real samples to the owner only
  - NEVER start a plain php -S and trigger mail: .env has real SMTP. Use
    `php -d auto_prepend_file=<abs>/tests/browser/mail_sink.php -S ...`
- Launch (owner deploys): database/README.md (fresh prod DB from schema.sql; re-run `php tools/dump_schema.php` if any
  DDL is added later).
- LATER list: bottom of `.claude/LAUNCH_PLAN.md`.

## Key files
- `api/index.php` (routes), `api/handlers/*.php`, `api/lib/money.php`, `api/lib/penalty.php`, `api/lib/session.php`
- `.claude/PROJECT.md` (map card), `.claude/BUILD_PLAN.md` + `.claude/SYSTEM_MAP.md`: large, so grep them, never
  read them whole.
- `Money Masters Saving Rules and Regulations.pdf`: the reference group's real rulebook.

## Known issues / risks
- `.mcp.json` is committed: check it holds no tokens.
- `BUILD_PLAN.md` is over its 400-line cap.
