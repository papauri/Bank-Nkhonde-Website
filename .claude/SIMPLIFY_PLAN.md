# Plan: simplify (meeting sheet, Take payment, record-and-approve, group expenses) (2026-12-07)
GOAL: "Powerfully minimalistic" admin app benchmarked on the real-group monthly meeting sheet (PAGE_AUDIT "WHAT REAL GROUPS
USE"). Take payment from every owing row. One page shell. Sidebar 15 -> 10. Admin-recorded payments count at once. Group
expenses reduce the cash held and the share-out pool.
Inputs: .claude/PAGE_AUDIT.md (audit + TOP 10), STATUS.md 183-196 (owner decisions 2026-12-07), .claude/SHAREOUT_PLAN.md.
Excluded: table rows (TABLE v3, styles/design-system.css + scripts/bn_table_grid.js, in review) and the share-out build
itself (SHAREOUT_PLAN runs a/b). This plan only plans the share-out touch points.
Label: FEATURE (owner's words 2026-12-07; the CRITICAL items were approved by AskUserQuestion).

## Facts that shape the tasks (grep evidence, 2026-12-07)
- ROUTES is in api/routes.php:50, not api/index.php (CLAUDE.md is out of date). payments.record -> record_payment
  (payments.php:3326). repayments.record -> record_repayment (repayments.php:634). loans.force -> force_loan
  (loans.php:1886) inserts status 'approved' and refuses a loan to yourself (:1908).
- The approve logic lives inline in approve_payment (payments.php:3396-3590): penalty re-price, the
  penalty_settlements row, payment_recompute_member_flags. record_payment hard-codes 'awaitingApproval' => true
  (:3371). The repayments side already has a reusable helper, repayment_apply_approved (repayments.php:798).
- The Sheet view bulk save calls payment_record_core (sheet.php:543; comment :617 "each is a PENDING claim"). A server
  change to record-and-approve therefore reaches bulk saves too. That is intended (decision 5).
- Tests that assert the pending state today: RecordCoreTest.php:221, :257, :279-280; ContributionsTest.php:93;
  SheetSaveTest.php:194. Pending loan requests (LoansTest.php:86) are not affected.
- There are no expenses anywhere: grep "expense|bank charge" in api/ database/ finds nothing. The analytics label
  "totalExpenses" (analytics_sql.js:98) is really loans disbursed. The legacy `transactions` table
  (schema.sql:637) is unused; leave it alone.
- tools/apply_launch_ddl.php only adds columns (the $columns map at ~44). A new table means extending the tool with a
  CREATE TABLE IF NOT EXISTS block. CLAUDE.md allows additive DDL only; the owner's decision (6) is the OK for this table.
- There are two cash definitions:
  - cashPosition, group_accounting_summary (payments.php:2654/2840): contributions + loan repayments + contribution
    penalties - disbursed - payouts.
  - run (a)'s cycle_shareout_cash_held (cycle.php, UNCOMMITTED): the share-out-only "held now", C1.
  - "Cash left" on screens = cashPosition. Expenses come off BOTH.
- Exits use cycle_compute_payout unchanged (SHAREOUT C3; lifecycle.php :155/:442/:459), so a leaver's payout would
  ignore expenses (Q3).
- Rates editors and what each one saves:
  - interest_penalties_sql.js (openEditRatesModal :516, save ~600-667): loanInterestRateMonth1/2/3,
    loanInterestCalculationMethod, contributionPenaltyDailyAmount, contributionPenaltyGracePeriodDays,
    loanPenaltyDailyAmount, loanPenaltyGracePeriodDays.
  - manage_payments_sql.js SETTINGS_FIELD_MAP (:2550): seedMoneyAmount, monthlyContributionAmount,
    monthlyContributionDayOfMonth, contributionPenaltyDailyAmount, contributionPenaltyGracePeriodDays.
  - manage_loans_sql.js LOAN_SETTINGS_FIELD_MAP (:2274): the three interest rates, loanPenaltyDailyAmount,
    loanRulesMinCycleLoanAmount, loanRulesMaxLoanAmount, loanRulesMaxActiveLoansByMember; plus
    requireArrears/PenaltiesClearedBeforeLoan.
  - Rules > Governance (manage_rules_sql.js:395-463) saves only the switches: contributionPenaltyEnabled,
    loanPenaltyEnabled, loan days, minMembershipMonths, the share-out method. It holds NO rates or amounts today.
  - The PAGE_AUDIT NAV note "Loans (incl. loan rates)" is overridden by decision (3).
- The Take payment copies:
  - admin_dashboard_sql.js:2007-2290 (openRecordPaymentModal..closeRecordPaymentOnOverlay)
  - manage_payments_sql.js:1967-2456 (loadRecordModalObligations..handleRecordPayment)
  - manage_loans_sql.js:1903-2280 (openRecordPaymentModal/handleRecordPayment, repayments.record :2254)
  - loan_payments_sql.js:958-1084 is the MEMBER paying their own loan. It stays as it is: member uploads wait for
    approval, and it is not replaced.
- spa-router.js PAGE_CONFIG content-swaps whitelisted pages. A retired page must leave PAGE_CONFIG, or the router
  swaps it in instead of redirecting. `php -S` ignores .htaccess, so the redirects are in-page.
- Links to retired pages: admin_dashboard_sql.js, analytics_sql.js, financial_reports_sql.js, nav_sql.js (73-91),
  spa-router.js, user_dashboard_sql.js, user_analytics_sql.js, pages/user_dashboard.html, tests/browser/full_pass.mjs
  (:287, :483 approve_registrations), tests/browser/sheet_pass.mjs.
- full_pass.mjs never opens a money page. Money-page browser proof = NEW steps in tests/browser/sheet_pass.mjs
  (runSheetFlows, imported by full_pass; it uses full_pass's own [TEST] group, chair and member). BN_SHOT_* logins are
  not available. The sheet_pass fixture year is relative (sheet_pass.mjs:174 getFullYear()+1): no 2027 break.

## Gates (nothing starts before its gate)
- G1: TABLE v3 committed. It frees styles/design-system.css and scripts/bn_table_grid.js.
- G2: SHAREOUT run (a) committed. It frees api/handlers/cycle.php, rules.php, payments.php, lifecycle.php, exports.php,
  tests/db and scripts/rule_presets.js.
- G3: SHAREOUT run (b) committed and through final-review. Same files, plus cycle.pool.
- Claim every task on the board (node C:/Users/john-paul.chirwa/OneDrive/MSP/AI-Setup/scripts/board.mjs set ...).
- Two tasks that share a file never run together; this matches coord.mjs.
- At most 2 specialists at once, and only with disjoint files.
- Suite proof = `php tests/run.php` run ALONE: "0 failed", and passed at or above the count at task start
  (249 today; runs a/b raise it).

## Spec-checks (Fable, before the build; corrections binding)
- S1 before C2 (record-and-approve): the extracted approve core is byte-for-byte the same logic, the self-record rule,
  the pending-claim refusal, the test flips, and the sheet bulk save inheriting it.
- S2 before D1/C3/C4 (expenses): the table, roles, voiding, the settled-cycle lock, the pool rule, the gate term, exits.
- S3 before C5 (meeting sheet): each column's definition (b/fwd = as at the 1st of the month 00:00 +02:00); cash left
  at month end reconciles to cashPosition.

## DONE WHEN
- [x] (C2 shipped b62a2ec; reversals C2b shipped e1289e9 2026-12-11) An admin (admin/senior_admin/treasurer) recording for another member through payments.record,
      repayments.record or the Sheet bulk save writes approved rows with approvedBy = the recorder. Member uploads stay
      pending. Tests prove both.
- [ ] Group expenses can be recorded and voided, never deleted. They reduce cashPosition, the share-out held-now and
      the pool before the split. The exact gate still balances to the tambala (scenario test with an expense).
- [ ] The meeting sheet (group_sheet.html) shows one row per member in the real-group column order, a totals row, box 1
      and box 2, with Take payment / Give loan per row. The bulk grid and the Members tab are still there.
- [ ] One shared Take payment modal is used by the Dashboard, Payments, Loans, the meeting sheet and the owing rows.
      The 3 admin copies are gone.
- [ ] Rates, late fees and amounts are edited only in Rules > Group settings. The other editors are links.
- [ ] One Reports page; Invite on Members; Broadcast in Messages; the admin sidebar has 10 items. Each retired URL
      redirects, keeping ?groupId.
- [ ] TOP 10 #2/#3/#4/#8/#9 done. The "numbers that disagree" are root-caused and fixed at the source.
- [ ] php suite green; full_pass 0 FAIL, including every new step named below; the retired-file list is handed to the
      owner.

## TASKS
Risk: N = NORMAL, C = CRITICAL (risk item). Review: rev = reviewer (sonnet), rc = reviewer-critical (Opus),
fr = final-review (Fable). JS check = `node --input-type=module --check < <file>` -> no output, exit 0.

### Lead 1: builder-critical (server money + money-writing client modules), sequential, reuse via SendMessage
| # | What | Files (exact) | Risk / review | Owner | Depends | Proof (command -> expected) |
|---|------|---------------|---------------|-------|---------|-----------------------------|
| C1a | Overdue + owing list (N1, N5). Root cause FIRST, written into this plan, then fix at the source (no hiding). Dashboard 1,790,000 vs 1,735,000 elsewhere (gap = 55,000 penalties): ONE meaning everywhere, "Overdue" (no fees) + separate "Late fees", from one server field. The Dashboard "Members who owe" list must include members who owe only loan interest (Analytics lists 6, Dashboard 5). | api/handlers/payments.php (group_member_breakdown :1648, group_arrears_summary :2066); scripts/admin_dashboard_sql.js (:871, :1242, :2469); scripts/analytics_sql.js; tests/db/ContributionsTest.php | C money; rc | builder-critical | read-only part now; fix after G2 | php tests/run.php -> 0 failed; new asserts: dashboard overdue = group arrears overdue; an interest-only debtor is in the owing list (PREMISE FALSE 2026-12-07, see "C1 root causes" below: planner rewrites this assert and U7's "C1 N5") |
| C1b | Payments "Collected this month 250,000" card vs the "200,000 of 400,000" bar (N2): root cause, then one definition with a plain caption. | api/handlers/payments.php (group_compliance_summary :2141, group_collections_breakdown :3841); scripts/manage_payments_sql.js (:756-806, :1279) | C money; rc | builder-critical | C1a | php tests/run.php -> 0 failed; new assert: card and bar read the same month total |
| C1c | Interest 247,500 / 217,500 / 67,500 (N3): root cause; label each figure for what it is (charged on loans / received this cycle / received all time) or fix the reader that is wrong. | scripts/manage_loans_sql.js (:1097-1108); scripts/interest_penalties_sql.js (:434); scripts/analytics_sql.js; api/handlers/payments.php (:2654-2860) | C money; rc | builder-critical | C1b | php tests/run.php -> 0 failed; the cause and the chosen labels are written in this plan |
| C2 | RECORD AND APPROVE. (1) Extract approve_payment's in-tx body into payment_approve_core_in_tx(PDO, caller, payment row). approve_payment calls it; no second copy. (2) payment_record_core_in_tx: when the caller role is in PAYMENT_ADMIN_ROLES and onBehalf, call the approve core in the SAME transaction (approvedBy = recorder, penalty settled as on approve). (3) record_repayment: admin role and borrower != caller -> insert approved and run repayment_apply_approved in one transaction. (4) The envelope's awaitingApproval reflects the real status. (5) A claim already pending still refuses with 409 (the admin approves or rejects it first). (6) The caller recording their OWN payment stays pending (Q2). The sheet bulk save inherits all of this: update the sheet.php:617 comment. Flip the tests listed above; NEW test file. | api/handlers/payments.php (:2936, :3292, :3326, :3396); api/handlers/repayments.php (:634, :798, :969); api/handlers/sheet.php (:543, :617); tests/db/RecordCoreTest.php; tests/db/ContributionsTest.php; tests/db/SheetSaveTest.php; tests/db/RecordApproveTest.php (NEW) | C money, decision logic, state; S1 then rc + fr | builder-critical | G3, S1 | php tests/run.php -> 0 failed; RecordApproveTest: admin record -> approved, approvedBy = recorder, penalty_settlements row, standing recomputed; member upload -> pending; own payment -> pending; repayment by admin -> approved, schedule moved |
| C3 | Expenses API. NEW handler with expenses.list (GET, admin roles), expenses.record (POST, PAYMENT_ADMIN_ROLES: expenseDate, amount via money_to_minor > 0, category bank_charge/transfer_fee/other, note) and expenses.void (POST, admin roles, reason required, sets voidedAt/voidedBy; never DELETE). Refuse 409 when expenseDate falls inside an already-settled cycle window. Write an audit_logs row. group_accounting_summary: cashPosition -= non-voided all-time expenses, plus a new field groupExpenses. | api/handlers/expenses.php (NEW); api/routes.php (require list + ROUTES); api/handlers/payments.php (:2654-2860); tests/db/ExpensesTest.php (NEW) | C money, data; S2 then rc + fr | builder-critical | D1 | php -l api/handlers/expenses.php -> No syntax errors; php tests/run.php -> 0 failed; ExpensesTest: record/void/list, member 403, cashPosition drops by exactly the expense, settled-window 409 |
| C4 | Share-out run (c): expenses (RECOMMENDED as a separate run after (b), with its own spec-check, so (b) is not widened mid-round). Changes: (1) cycle_shareout_cash_held -= all-time non-voided expenses. (2) In cycle_shareout_compute, cycle-window expenses come off the profit pool (interest + shared penalties) BEFORE the split; above the pool, Q1 decides. (3) Extend the exact gate (cycle.php ~626/651): paid + withheld = pools + capital - expenses. (4) cycle.pool shows "expenses this cycle" (it inherits the figures from the same function). (5) Preview "kept / spent" lines. Exits are unchanged (Q3). | api/handlers/cycle.php (cycle_shareout_cash_held, cycle_shareout_compute, the gate near cycle_compute_payout :475-651); the share-out test file run (a) adds under tests/db/ | C money, decision logic; S2 then rc + fr | builder-critical | G3, C3, Q1 | php tests/run.php -> 0 failed; NEW scenario F: Scenario A + a 12,000 bank charge -> each equal share falls by 3,000, held-now falls by 12,000, gate equal |
| C5 | Meeting sheet read: NEW GET sheet.meeting (admin roles; groupId, year, month). Per member: contribution paid in the month (approved); seed amount due / paid to date / still owed / late fee so far (existing live engine, as payments.obligations); loan balance b/fwd; loan repaid in the month; new loan in the month (approvedAmount); repayment period; interest charged on that loan; balance now. Plus a totals row. Box 1: contributions collected, loan repayments, total collected, loans given out, interest on those loans, cash left at month end. Box 2: expenses in the month by category. Integer minor units; reuse the existing readers (payment_settled_minor, the repayment balance reader), no new money rule. | api/handlers/sheet.php; api/routes.php; tests/db/MeetingSheetTest.php (NEW) | C money (aggregation); S3 then rc + fr | builder-critical | C2, C3 | php tests/run.php -> 0 failed; MeetingSheetTest: totals = sum of rows; current month's cash left = accountingSummary cashPosition; out-of-cycle month shows no owed |
| C6 | Shared Take payment modal (TOP 10 #1). NEW module openTakePayment({groupId, uid, kind, prefill}): member picker; what they owe from payments.obligations (uid override) and repayments.balance; a contribution/seed/fee calls payments.record (targetUid), a loan calls repayments.record. Amounts are server strings, so no maths in the client. The result reads "Counted now" or "Waiting for approval" from the envelope. Replace the 3 admin copies. Add "Take payment" text buttons on: the Dashboard Members who owe rows, the Payments follow-up rows, Members rows, Loans rows. | scripts/take_payment.js (NEW); scripts/admin_dashboard_sql.js (:2007-2290); scripts/manage_payments_sql.js (:1967-2456); scripts/manage_loans_sql.js (:1903-2280); scripts/manage_members_new_sql.js; pages/admin_dashboard.html; pages/manage_payments.html; pages/manage_loans.html | C money; rc | builder-critical | C2, U3 | JS check on each file -> exit 0; full_pass -> NEW sheet_pass steps "Take payment from Dashboard row -> counted now", "Take loan repayment from Loans row" PASS |
| C7 | Give loan + expense entry modules. Extract openNewLoanModal/loans.force (manage_loans_sql.js:1805-1900) into a NEW shared module (Loans uses it unchanged). NEW expense form: record + void with reason, calls expenses.* only. | scripts/give_loan.js (NEW); scripts/expense_form.js (NEW); scripts/manage_loans_sql.js (:1805-1900) | C money; rc | builder-critical | C3, C6 | JS check -> exit 0; full_pass -> NEW step "New loan from Loans still works" PASS |
| C8 | Rates in ONE place (decision 3). Rules > Governance, renamed "Group settings", gains: loanInterestRateMonth1/2/3, loanInterestCalculationMethod, contribution/loan PenaltyDailyAmount + GracePeriodDays, seedMoneyAmount, monthlyContributionAmount, monthlyContributionDayOfMonth. Each enabled flag and its price go in ONE rules.update (the 95b3283 guard refuses an enabled penalty with no price). senior_admin only, as today. The Payments "Rates & penalties" modal and the Loans interest/penalty fields become links (manage_rules.html?tab=governance). Loans keeps min/max/max-active, the arrears/penalties gates and forced loans (the only path). interest_penalties.html redirects to Rules. | pages/manage_rules.html (:486-760); scripts/manage_rules_sql.js (:213-470); scripts/manage_payments_sql.js (:2550-2623); scripts/manage_loans_sql.js (:2274-2382); pages/interest_penalties.html (redirect tag only); scripts/spa-router.js | C money rules, decision logic, access; rc | builder-critical | G2, B0, U2 | JS check -> exit 0; full_pass -> NEW step "Group settings saves rates -> rules.get shows them; Payments/Loans show the link" PASS |
| C9 | Invite on Members, Broadcast in Messages (decision 4). Move the invite link + email invite + list from approve_registrations_sql.js into a NEW panel that Members opens with an "Invite" button (Members gets an "Invited" tab). Move compose + recent from broadcast_notifications_sql.js into a NEW panel that Messages opens for admins ("Message everyone"). Sending code moves unchanged. The old pages redirect (manage_members.html?tab=invited, messages.html?tab=everyone). Update full_pass :286-299 and :483. | scripts/invite_panel.js (NEW); scripts/broadcast_panel.js (NEW); scripts/manage_members_new_sql.js; pages/manage_members.html; scripts/messages_sql.js; pages/messages.html; pages/approve_registrations.html + pages/broadcast_notifications.html (redirect tag only); scripts/spa-router.js (both leave PAGE_CONFIG); tests/browser/full_pass.mjs | C outbound messages, people's data; rc | builder-critical | B0, U3 | full_pass -> flow 2 "send an email invite" PASS from Members; NEW step "Message everyone from Messages -> broadcasts.list shows it" PASS |

#### C1 root causes (read-only investigation 2026-12-07; figures confirmed on the TEST DB, Demo Savings Group, today 2026-12-07)
**C1a Overdue / owing list.** Cause: two correct server figures under one word. payments.groupArrears (payments.php:2094):
arrears 1,735,000 + penaltyAccrued 55,000 (25,000 + 25,000 seed, 5,000 October) = totalArrears 1,790,000, which the Dashboard
calls "overdue" (admin_dashboard_sql.js:345-350, :811, :2690). No-fee readers: Payments compliance toDate.overdue/outstanding
(manage_payments_sql.js:1209-1211), Sheet "Still owed" (sheet.php:66, group_sheet_sql.js:321), Analytics loadLiveArrears
(analytics_sql.js:311-367, browser sum of payments.obligations over members.list, not active only); equal today only as
notYetDue = 0. Top debtor: memberBreakdown?figure=arrears (payments.php:1648; dashboard :871/:1242) adds fees into the same
member total (:1803/:1819/:1835): 1,070,000 + 25,000 = 1,095,000. List 5 vs 6: Analytics (:1166-1171) adds cycle.equity
interestOwed (cycle.php:1090, committed - paid, NOT date-bound); the 6th (30,000) took a 3-month loan 2026-12-06 and has
repaid 550,000 of 780,000: nothing due, AHEAD. PREMISE FALSE: Dashboard (5) right, Analytics wrong; planner drops "add
interest-only debtor". Also "past due" = membersInArrears (fee-only debtors too, :2021) vs Payments membersBehind.
Fix: "Overdue" = groupArrears.arrears + "Late fees" = penaltyAccrued, apart (dashboard :350/:811/:2690); memberBreakdown
per member overdue + lateFees; Analytics drops interestOwed from the flag, no browser sums. Test (ContributionsTest): arrears
= compliance overdue = sum(breakdown overdue) with notYetDue > 0 + a fee owed; fee-only debtor same on both; early payer not listed.

**C1b Collected this month 250,000 vs bar 200,000.** Cause: two different questions. Card = manage_payments_sql.js:1173-1182:
the BROWSER sums (numberOf, float) every approved/completed payment of ANY type whose paidAt/createdAt falls in the
browser's current month (inAcctPeriod :569) = cash received in December: 4 x 50,000 December + 50,000 September paid
late on 6 Dec = 250,000. Bar = compliance collectedThisMonth (payments.php:2284-2292, payment_settled_minor for
monthly_contribution with month = December, by obligation month not pay date) = December dues paid, 200,000 of
400,000. Both are real; the card breaks the no-client-maths rule and uses the browser clock. The period drill
(payments.php:2461, by obligation month) has no by-pay-date figure to reuse.
Fix: server field (compliance `receivedInPeriod` for every selector value all/month/quarter/year/q1-q4, SUM of settled
amountPaid by COALESCE(paidAt, createdAt) on the server clock, integer minor) replaces the browser sum. Labels: card "Money received in December (any month owed)";
bar "December contributions paid". Test: fixture pays a past month in the current month -> received = bar + that
payment; bar = sum of current-month contribution rows only.

**C1c Interest 247,500 / 217,500 / 67,500.** Cause: 247,500 = loans.list summary.totalInterest (loans.php:701, every
row's scheduled totalInterest: 180,000 active + 67,500 completed) = interest CHARGED, all time; right figure, right
label (manage_loans_sql.js:1097). 217,500 = accountingSummary interestEarned (payments.php:2741-2750, interestPortion
of approved loan_payments, no cycle filter) = interest RECEIVED, all time (150,000 + 67,500), read by Dashboard
(admin_dashboard_sql.js:1720-1725), Reports (financial_reports_sql.js:407), Analytics (:387); Analytics info says "this
cycle" (:1295) - wrong. 247,500 - 217,500 = 30,000 = interest still to be paid. 67,500 = WRONG READER: interest_penalties_sql.js:402 keeps only status
disbursed/completed (the repaying loan here is `approved`, so it is dropped) and :429 sums scheduled
totalInterest (charged, not collected) in the browser, labelled "Total Interest Collected" (:434). It equals the
completed loan's charged interest by coincidence. Fix: Interest & Penalties reads accountingSummary.interestEarned as
"Interest received (all time)"; Analytics :1295 -> "all time"; loans.php:701 totalInterest scoped to issued statuses
like :711. Labels: "Interest charged on loans" / "Interest received" / "Interest still to be paid". Test: part-repaid
`approved` loan -> charged - received = still to pay; Interest & Penalties figure = interestEarned.

### Lead 2: db-builder
| # | What | Files (exact) | Risk / review | Owner | Depends | Proof |
|---|------|---------------|---------------|-------|---------|-------|
| D1 | Table group_expenses (CREATE TABLE IF NOT EXISTS) on the TEST DB p601229_bank_nkhonde_website only. Columns: expenseId VARCHAR(128) PK; groupId FK groups; expenseDate DATE NOT NULL; amount DECIMAL(15,2) NOT NULL; category ENUM('bank_charge','transfer_fee','other') NOT NULL DEFAULT 'other'; note VARCHAR(255) NULL; recordedBy FK users; createdAt DATETIME NOT NULL; voidedAt DATETIME NULL; voidedBy NULL; voidReason VARCHAR(255) NULL; KEY (groupId, expenseDate). Extend the tool with a $tables block. Regenerate the schema and record the DDL in BUILD_PLAN.md. | tools/apply_launch_ddl.php; database/schema.sql (via tools/dump_schema.php); .claude/BUILD_PLAN.md | C data, money; S2 then rc + fr | db-builder | G3, S2 | php tools/apply_launch_ddl.php -> "group_expenses: created" then "exists" on the 2nd run; grep -c "CREATE TABLE .group_expenses" database/schema.sql -> 1 |

### Lead 3: ui-builder (screens, wording, shell). The SAFE items go first and can start at G1, while Lead 1 waits for G2/G3.
| # | What | Files (exact) | Risk / review | Owner | Depends | Proof |
|---|------|---------------|---------------|-------|---------|-------|
| U3 | One page shell (TOP 10 #4, #8): top-bar title = nav label (nav_sql.js titles; "Manage Payments" -> "Payments"; no second h1); action bar = [group select, hidden with one group][1 primary + More]; one tab style (underline + count); one section-title class, sentence case; one modal shell (Cancel left / primary right); empty state = bold line + sentence + next action; dates "5 Dec 2026" (display helper only, no money formatting changed). Shared CSS + nav only in this task. | styles/design-system.css; scripts/nav_sql.js; scripts/spa-router.js (titles); scripts/ui.js | N; rev | ui-builder | G1 | JS check -> exit 0; full_pass -> 0 FAIL; NEW sheet_pass step "top bar title = nav label on Payments/Loans/Members" PASS |
| U1a | Plain words, money pages (TOP 10 #2): PAGE_AUDIT "Plain words" lines for Dashboard, Payments, Sheet view, Loans, Contributions, Seed Money. The overdue/interest labels use C1's wording. The STATUS LATER Title Case JS labels (manage_loans_sql.js ~395/1399-1405, manage_payments_sql.js ~477/519, contributions_overview_sql.js ~159). | pages/admin_dashboard.html; scripts/admin_dashboard_sql.js; pages/manage_payments.html; scripts/manage_payments_sql.js; pages/manage_loans.html; scripts/manage_loans_sql.js; pages/group_sheet.html; scripts/group_sheet_sql.js | N; rev | ui-builder | U3, C1a, C1b, C1c | JS check -> exit 0; full_pass -> NEW sheet_pass step "no Arrears / Disbursed / Accounting Summary / Senior Admin in document.body.innerText on Dashboard, Payments, Loans, Sheet" PASS |
| U1b | Plain words, other admin pages: Analytics ("On target" -> "Borrowing target: met / below", the source is forced-loan logic at analytics_sql.js:1050), Reports, Members ("Senior Admin" -> "Chair", the pill cut off), Rules ("Governance" -> "Group settings", "Text Rules" -> "Written rules"), Broadcast, Messages, Contacts, Settings. | pages/analytics.html; scripts/analytics_sql.js; pages/financial_reports.html; scripts/financial_reports_sql.js; pages/manage_members.html; scripts/manage_members_new_sql.js; pages/manage_rules.html; pages/broadcast_notifications.html; pages/messages.html; scripts/contacts_sql.js; pages/settings.html | N; rev | ui-builder | U3 | JS check -> exit 0; full_pass -> 0 FAIL (flow 4 still finds manage_rules controls) |
| U1c | Plain words, member pages + TOP 10 #9: My dashboard keeps What I owe, Waiting for approval, Upload, Request loan; 6 cards -> 3; collapse Group lending; hide the empty Notifications. My statement: 6 cards -> 3; raw "seed_money" labels go. Loan Payments: 5 tabs -> Still owing / Pending / History. Rules: hide when empty. | pages/user_dashboard.html; scripts/user_dashboard_sql.js; pages/user_analytics.html; scripts/user_analytics_sql.js; pages/loan_payments.html; scripts/loan_payments_sql.js (labels only, not the :958-1084 pay flow); pages/view_rules.html; scripts/view_rules_sql.js | N; rev | ui-builder | U3 | JS check -> exit 0; full_pass flow 2 "member dashboard" PASS; NEW step "member dashboard shows 3 cards" PASS |
| U2 | Strip duplicate sections (TOP 10 #3), PAGE_AUDIT "Cut or merge" SAFE lines only. Dashboard: Group health / Collection trends / Position / duplicate buttons; ADD one "Cash left" line (cashPosition). Payments: banner, the 5x 1,735,000, category cards, Send reminders x3 -> per row + one "Remind all", Q1-Q4. Loans: Accounting Summary block, by status/type, open on Active when nothing is pending. Members: 4 cards, one Contact column. Messages: 9 tabs -> All / Unread. Contacts: compact rows. Settings: Display shown once. Keep Analytics "Members to follow up" until U7. | pages/admin_dashboard.html; scripts/admin_dashboard_sql.js; pages/manage_payments.html; scripts/manage_payments_sql.js; pages/manage_loans.html; scripts/manage_loans_sql.js; pages/manage_members.html; scripts/manage_members_new_sql.js; pages/messages.html; scripts/messages_sql.js; pages/contacts.html; scripts/contacts_sql.js; pages/settings.html; scripts/settings_sql.js | N; rev | ui-builder | U1a, U1b, C1a | JS check -> exit 0; full_pass -> 0 FAIL; NEW sheet_pass step "Dashboard shows Cash left = accountingSummary.cashPosition" PASS |
| U5 | Meeting sheet screen (decision 1). group_sheet.html: tabs "Meeting sheet" (default; month picker; columns in A's order; balance in red when owed; totals row; box 1 + box 2 with "Add expense" via expense_form.js); "Enter many payments" (the existing grid + Review changes, unchanged); "Members" (unchanged). Row actions "Take payment" (take_payment.js) and "Give loan" (give_loan.js). The 4 cards -> Pending + Still owed. RULES.md: a "?" on every column and every box figure; 10/25/50/All paging with the totals row = server totals for ALL members, never reordered (bn_table_grid no-reorder rule); createElement + textContent only; ?col=seed scrolls to and marks the seed columns. | pages/group_sheet.html; scripts/group_sheet_sql.js; scripts/sheet_grid.js (only if the grid tab id moves) | N display (money writes go through the C6/C7 modules); rev + rc on the call sites | ui-builder | C5, C6, C7 | JS check -> exit 0; full_pass -> NEW sheet_pass steps "meeting sheet totals row = sum of rows", "Take payment from a sheet row -> row updates, counted now", "Add expense -> box 2 and cash left change" PASS; the existing sheet steps PASS |
| U7 | One Reports page (decision 2), home financial_reports.html (nav "Reports"): 5-card money strip + Financial trends (renderer moved into a NEW module; analytics_sql.js untouched) + Group money summary (adds a "Group expenses" row) + Download records + Account statement. Before cutting, compare the "Detailed report" export with the Download records file; if they differ, keep it and log LATER. The Analytics follow-up list moves to the Dashboard only once C1 N5 is done. analytics.html redirects. | pages/financial_reports.html; scripts/financial_reports_sql.js; scripts/reports_trends.js (NEW); pages/analytics.html (redirect tag only); scripts/spa-router.js | N; rev | ui-builder | U2, C1a, C3, B0 | JS check -> exit 0; full_pass -> NEW step "Reports shows trends + money summary; analytics.html lands on Reports" PASS |

### Lead 4: builder (non-risk wiring)
| # | What | Files (exact) | Risk / review | Owner | Depends | Proof |
|---|------|---------------|---------------|-------|---------|-------|
| B0 | Redirect helper: a classic script reading a data-to attribute, location.replace() to the new home keeping ?groupId and other params, plus a <noscript> meta refresh. Used by every retirement task. | scripts/legacy_redirect.js (NEW) | N; rev | builder | G1 | node --check scripts/legacy_redirect.js -> exit 0 |
| B1 | Fold Contributions + Seed Money: FIRST confirm every figure they show is reachable elsewhere (seed "late fee so far" = meeting sheet seed column from C5; month chips = meeting sheet; else stop and report). Then add the redirect tags (contributions -> group_sheet.html, seed -> group_sheet.html?col=seed), remove both from spa-router PAGE_CONFIG, re-point the dba57e1 figure-card deep links to the meeting sheet or the Payments tabs. | pages/contributions_overview.html; pages/seed_money_overview.html; scripts/spa-router.js; scripts/admin_dashboard_sql.js; scripts/user_dashboard_sql.js; pages/user_dashboard.html | N; rev | builder | U5, B0 | JS check -> exit 0; full_pass -> NEW step "contributions_overview.html?groupId=X lands on group_sheet.html?groupId=X" PASS |
| B2 | Sidebar 15 -> 10 (PAGE_AUDIT NAV): Dashboard; Meeting sheet, Payments, Loans, Reports, Share-Out; Members, Rules and rates, Messages (now in the admin nav), Settings. Re-point every remaining link to the retired pages (grep list above, incl. sheet_pass.mjs). Last task: a grep for the 7 retired filenames in scripts/ pages/ tests/browser/ may hit only the redirect tags. | scripts/nav_sql.js (:73-91); scripts/spa-router.js; scripts/analytics_sql.js; scripts/user_analytics_sql.js; tests/browser/sheet_pass.mjs; tests/browser/full_pass.mjs | N; rev | builder | U7, C8, C9 | JS check -> exit 0; full_pass -> 0 FAIL + NEW step "admin sidebar has 10 links" PASS |

## ORDER (by lead, respecting the gates and the file overlap)
1. ui-builder: U3 -> U1b -> U1c; builder: B0 (both start at G1; disjoint from Lead 1's api/ files).
2. builder-critical: C1a-c investigation (read-only, now) -> fixes C1a -> C1b -> C1c (G2). Then ui-builder U1a -> U2 (they need C1's wording).
3. SHAREOUT (b) -> G3. Then builder-critical C2 (S1) -> db-builder D1 (S2) -> builder-critical C3 -> C4 (share-out run c,
   before the share-out UI) -> C5 (S3) -> C6 -> C7.
4. ui-builder U5 -> builder B1 -> builder-critical C8 -> C9 -> ui-builder U7 -> builder B2.
Shared-file order (never parallel):
- admin_dashboard_sql.js: C1a -> U1a -> U2 -> C6 -> B1.
- manage_payments_sql.js and manage_loans_sql.js: C1b/C1c -> U1a -> U2 -> C6 -> (C7) -> C8.
- spa-router.js: U3 -> B1 -> C8 -> C9 -> U7 -> B2.
- nav_sql.js: U3 -> B2.
Each task ships as its own commit after its review (and live-verifier for runtime surface).

## Retired files (redirect only; DELETE ONLY WITH THE OWNER'S LATER OK)
pages/contributions_overview.html, scripts/contributions_overview_sql.js, pages/seed_money_overview.html,
scripts/seed_money_overview_sql.js, pages/interest_penalties.html, scripts/interest_penalties_sql.js, pages/analytics.html,
scripts/analytics_sql.js, pages/approve_registrations.html, scripts/approve_registrations_sql.js,
pages/broadcast_notifications.html, scripts/broadcast_notifications_sql.js.

## Assumptions (recorded; the owner may override)
A1 A "meeting" = a calendar month. A2 Members see expense totals (on cycle.pool); only admins see the list.
A3 Expenses are recorded and voided by admin roles (admin, senior_admin, treasurer), always with an audit row.
A4 "Cash left" on every screen = cashPosition minus expenses; the share-out uses its own held-now (C1 of SHAREOUT).

OWNER ANSWERS 2026-12-07 (AskUserQuestion, BINDING; supersede the recommendations below):
- Q1 = SERVICE FEES FIRST: cycle expenses are paid first from the service fees the group keeps, then from the interest +
  penalty pool, then equally from every sharer's savings. (C4 must implement this order; scenario F updated accordingly.)
- Q2 = ANOTHER ADMIN APPROVES: an admin recording their OWN payment stays pending until a different admin approves it.
- Q4 = YES, BUILD "REVERSE ENTRY" WITH C2 (task C2b): senior_admin/treasurer reverse an APPROVED payment or repayment with a
  required reason; history kept (never deleted), the member's balance/standing and loan schedule recomputed, audit row;
  sheet bulk saves reversible the same way. Same spec-check S1, rc + fr.
- Q3 = LEAVE EXITS AS NOW: leavers' payouts ignore expenses.

OPEN QUESTIONS FOR THE OWNER (answered above):
- Q1 (blocks C4): when a cycle's expenses are bigger than its interest + penalties, what happens to the rest?
  - (A, recommended) The rest comes off every member's savings equally. This matches "total credit / members" on the
    real sheet.
  - (B) Pay expenses from the service fees the group keeps first, then from the pool.
  - (C) Hold the share-out.
- Q2 (C2): an admin records THEIR OWN payment. Recommended: it stays pending until another admin approves it.
  There is precedent: a self-loan is refused today (loans.php:1908).
- Q3 (C4): leavers' payouts (exit paths) ignore expenses. Recommended: leave them as they are now (principal_only, the
  default, returns savings only); revisit only for groups using principal_plus_share.
- Q4 (risk from C2, not built unasked): once admin records count at once, payments.reject / repayments.reject only act on
  pending rows, so a typed mistake (also a bulk Sheet save) has NO correction route. Recommended: a "reverse entry" with a
  reason (like expense void) as a follow-up FEATURE; until then the admin corrects with a member-side adjustment only.

## LATER (from reviews, 2026-12-07)
- C3 (2026-12-11, shipped: expenses.list/record/void, cashPosition + cycle_shareout_cash_held + oracle minus non-voided expenses; rc PASS, fr PASS, 387/0).
  INTERLOCK for C4: cycle_settle (cycle.php ~1972, "C3 interlock: C4 replaces this") refuses 409 while a non-voided expense is dated in the cycle;
  C4 removes it. LATER: cycle.payout.preview still says canSettle while settle refuses (C4 fixes); analytics_sql.js 552-558/582/596 tooltips
  leave expenses out of the cash formula (S2 item 10, frontend); expenses.void answers 404 before the role check.
- Phone tables (fed085e, owner 2026-12-11): shared td.cell-stack rule; other multi-line cells can opt in with the class.
- C12: "?" says "minus group costs" but nothing subtracts expenses until C3; negative cash shows green; loan modal group switch does not refresh the can-lend line; loans.php ~996 still returns the old availableToLend (unused); "Lent out now" vs "Still owed to the group" tile can differ for an inactive member who owes.
- C14: statement.get runs the whole share-out each load (slow DB); chart groups by paid date but filters by payments.year; loan balance card vs "loan to clear" differ once penalties exist; catch(Exception) misses Error; activity.php:76 also reads the never-written disbursedAmount; legend shows over empty chart; stale comment statement.php:132.
- C13 (86a939c): nothing writes loans.disbursedAt, so "Loan paid out" rows come only from old data; payment types other than seed/monthly are labelled "Service fee"; a huge page number returns 500; every member sees "Passed away" / "Removed" rows (owner to confirm).
- Bookings (a3af1d6): a form opened just before midnight on a month's last day and sent after it gets a 422 (pick again).
- C1 (2c41080): c1b test uses only seed money (bar 0): add a past-month contribution paid this month, assert received = bar + it.
- C1: a top-up rewrites paidAt (payments.php ~3317), so the whole row counts in the top-up month.
- C1: browser money sums remain at manage_payments_sql.js ~971 (category cards) and analytics_sql.js ~324/342/457 -> fold into U2/U7.
- C1: stale comment manage_payments_sql.js ~1066-1073; Analytics follow-up list sorted by total owed but shows overdue.
- U3 (34af40f): Close-only payment-details modal button now sits left; Rules top bar lost the group name (manage_rules_sql.js ~148);
  Dashboard long en-US date (admin_dashboard_sql.js ~2817/~3006); messages_sql.js ~539/547 "Go to Manage Loans/Payments".
- Share-out (b): cycle.payout.adjust amount > 13 digits -> 500 not 422; cycle.payouts.list lacks payoutComputed/adjustmentReason;
  in 2-3 member groups the open-loan totals on cycle.pool reveal another member's loan; early settle leaves payments with no window.

## S1 corrections (spec-check 2026-12-08, BINDING for C2 + C2b; pasted by the main session — spec-check is read-only)
1. approve_payment's in-tx body cannot be lifted as is: penalty re-pricing (payments.php 3519-3579) runs BEFORE beginTransaction
   with unlocked reads and exiting helpers (payment_penalty_or_501 3550, json_error 3604) - fatal mid sheet batch. Build
   payment_approve_core_in_tx(PDO, caller, paymentRow) = 3519-3645 moved inside the tx, throwing BnRefusal, using
   payment_penalty_or_refuse, row via SELECT ... FOR UPDATE. approve_payment keeps lookup + require_role + 409 + tx, and locks
   `groups` FOR UPDATE first, then the payment row (order as 3397; today no group lock -> races cycle_settle 1912).
2. Top-up penalty pricing is wrong today (3537-3545: payment_settled_minor excludes the pending row -> penalty on full arrears).
   Merged record+approve reuses record's priorPaidMinor (3119-3136): quoted penalty == settled penalty. Standalone approve uses
   priorVerifiedAmount ?? settled.
3. Q2 enforced nowhere today: 403 "Another admin must approve your own payment" in approve_payment (caller uid = payment.uid)
   and approve_repayment (caller uid = loan.borrowerId). "Own" = $onBehalf === false (3066-3076) incl. targetUid = caller; in
   the sheet the admin's own row stays pending. SINGLE-ADMIN GROUPS: see owner answer below.
4. Instant approval removes the double-click guard: payments.record and repayments.record take an optional idempotencyKey
   (UUID; replay via audit_logs logId + duplicate-key 1062 as sheet.php 418-470). Without a key, refuse 409 an identical
   approved record (same recorder, member, obligation/loan, amount) within 120 s unless confirmRepeat=true.
5. record_repayment has NO transaction (676 pending check, schedule read, 716 allocation unlocked). Admin-for-other path:
   begin; groups FOR UPDATE; loans FOR UPDATE; re-read loan; pending check; schedule; allocate; INSERT approved
   (approvedBy = recorder); repayment_apply_approved with the loan row read in-tx (876); commit.
6. Every admin approval (standalone or merged) writes ONE audit_logs row: entityType payment|loan_payment, id, after =
   {added, penaltySettled, recordedBy, approvedBy, paidAt}; payments added = amountPaid - (priorVerifiedAmount ?? 0) computed
   before that column is cleared. This row is the "entry" a reversal targets, and keeps "who recorded it" across top-ups.
7. Envelope: awaitingApproval = (status === 'pending'); sheet result rows gain status + paymentId and store the core's own
   verifiedBefore (seed effect overwritten at 558-565); keep key newPendingTotal; fix comments sheet.php 617, payments.php 3368/3416.
8. Tests that flip (record by chair then approve -> 409): ShareOutTest 80-87 (bn_so_pay), ContributionsTest 61/106-141/190-204,
   ExitCycleTest 115/339/450/565, FiguresAgreeTest 57-63, SheetGridTest 27-40, SheetSaveTest 85-91/176/194/213/406,
   RulesEngineTest 219, RecordCoreTest 168-191/216-268/279-280. Fixtures needing a PENDING row create it via the member's own
   upload: ShareOutTest 350/981, SheetGridTest 281-296, SheetSaveTest 283. Suite count same or higher.
C2b REVERSE ENTRY (own task row; payments.reverse / repayments.reverse are POST -> the 402 lapsed gate session.php 171 applies)
9. REVERSE_ROLES = ['senior_admin','treasurer']; reason required 3-255 chars; nobody reverses their own payment or an entry
   they recorded or approved themselves.
10. payments: NO 'reversed' status, NO negative row (one row per obligation; record re-bases at 3119-3136). Reverse only the
    latest approval entry (rule 6): amountPaid -= added; recompute arrears/status (0 -> 'unpaid' + paymentStatus 'Pending';
    < total -> 'approved'; = total -> 'completed'); payment_recompute_member_flags. The 18 readers stay unchanged.
11. loan_payments: status 'reversed' (every reader filters status='approved': cycle 320/825/1088; loans 131/133/404/632/634/967;
    payments 2664/2685/2839/4063; statement 177; rollover 192). Only the LATEST approved repayment of a loan, only with nothing
    pending on it, else 409 "reverse the later one first". Unwind newest-first across the schedule; amountRepaid -= interest -
    rollover + principal; penaltiesCharged -= penaltyPortion; assert remainingBalance = SUM(schedule.balance); a completed loan
    reopens (status = disbursedAt ? 'disbursed' : 'approved', completedAt NULL).
12. penalty_settlements (7 readers, none filter status: penalty 361; payments 431/2853; cycle 826/981; exports 925; statement
    273): write a counter-row amountPaid = -settled, status 'reversed', same paymentId/loanId, settledAt NOW(); exports label map
    (940) gains 'reversed'. Add loanPaymentId link written from now on; refuse reversing an older repayment with penaltyPortion > 0
    and no linked settlement.
13. 409, nothing written, when: entry paidAt or linked settledAt < MAX(cycle_payouts.cycleEndDate WHERE status='settled');
    an older payments row with no entry audit and createdAt < that end; members.exitSettledAt IS NOT NULL; row pending/rejected;
    entry already reversed (conditional UPDATE + rowCount guard + UNIQUE on the target). Locks: groups, then the row. Sheet
    batch reversal (by logId) all-or-nothing, refused if any of its rows changed after the batch.
14. DDL via db-builder on the TEST DB first (tools/apply_launch_ddl.php); code never ships before it (strict mode):
    CREATE TABLE IF NOT EXISTS money_reversals (reversalId PK, groupId FK, kind ENUM('payment','repayment'), paymentId NULL,
    loanPaymentId NULL, entryLogId, uid, amount DECIMAL(15,2), penaltyAmount DECIMAL(15,2) DEFAULT 0, reason, reversedBy FK,
    reversedAt, batchLogId NULL, beforeJson JSON, UNIQUE(entryLogId));
    ALTER TABLE loan_payments MODIFY status ENUM('pending','approved','rejected','reversed') NOT NULL DEFAULT 'pending';
    ALTER TABLE penalty_settlements MODIFY status ENUM('paid','waived','partial','reversed') NOT NULL;
    ALTER TABLE penalty_settlements ADD COLUMN loanPaymentId VARCHAR(128) NULL.
Spec-check risks: single-admin groups deadlock under Q2 (their own pending rows block share-out settle and estate settle);
pre-existing: a top-up rewrites paidAt so money verified in an earlier settled cycle can be counted again (instant approval
makes it worse) -> include a fix in C2 (keep the original verified paidAt for the verified part, or refuse top-ups across a
settled window).
OWNER ANSWER 2026-12-08 (AskUserQuestion, BINDING): ONE-ADMIN GROUPS -> "Allow, mark it": when no OTHER active admin,
senior_admin or treasurer exists in the group, the admin's own payment/repayment counts at once and is flagged
selfApproved (shown in history + audit row); as soon as a second admin exists the different-admin rule applies.

## S2 corrections (spec-check 2026-12-08, BINDING for D1 + C3 + C4; pasted by the main session)
1. Old scenario F is void (under Q1, A's 20,000 fees absorb a 12,000 charge). Use F1-F3 (item 13).
2. Expenses NEVER go through cycle_payout_from_figures / poolAdjust (refund_to_payer throws at cycle.php 554-560; it also
   serves exits/estates, unchanged per Q3). The formula + its gate (671) + pool gate (1119-1126) stay byte-for-byte. NEW pure
   cycle_shareout_apply_expenses, called by cycle_shareout_compute after the formula and BEFORE cycle_shareout_net; D8 adjusts
   the post-expense gross; payoutComputed = formula gross after expenses.
3. Q1 order, integer minor. E = SUM non-voided group_expenses with CAST(expenseDate AS DATETIME) >= cycleStart (and < cycleEnd
   if set). T1 = min(E, serviceFeesKeptMinor of this cycle (1129-1149)); R = E - T1. T2a = min(R, penaltiesNotShared +
   policyWithheld) (no member effect); R -= T2a. T2b: bearers = figure members with isResigned false (resigned, incl.
   principal_plus_share, bear 0 per Q3); W_i = interestRefund_i + penaltyShare_i, W = sum; T2b = min(R, W);
   d_i = floor(T2b*W_i/W), leftover by largest remainder, ties to the earliest joiner (figure order); R -= T2b.
   T3 (returnsCapital=1): equal split over bearers' capitalReturn_i, capped: slice = intdiv(R,k), first (R mod k) bearers by
   joinedAt pay +1; a bearer below the slice pays all, rest re-split (repeat). T3 (returnsCapital=0): min(R, capitalNotReturned)
   from kept savings, no member effect. R -= T3. If R > 0: summary.expensesUncovered, canSettle false, settle 409 nothing
   written, preview stays 200 (never throw). Assert T1+T2a+T2b+T3+R = E. payoutMinor_i -= expenseShare_i; payoutSumMinor =
   post-expense sum (1286, 1388 compare against it).
4. Every gate site adds the expense term: paid + withheld + SUM(expenseShare) = pool + distributed + capital (preview 1756/1781,
   settle 2021-2024, 2100). summary.expensesThisCycle {total, fromFees, fromKept, fromProfit, fromSavings, uncovered}; keptByGroup
   lines shown after T1/T2a/T3.
5. cycle_shareout_cash_held subtracts ALL non-voided expenses all time; cash checks (1404, 2130) keep their form; exact gate and
   cash check stay independent.
6. D1 DDL (money_reversals pattern; proof text "CREATED" then "already present", apply_launch_ddl.php 285/311):
   CREATE TABLE IF NOT EXISTS `group_expenses` (`expenseId` varchar(128) PK; `groupId` varchar(128) NOT NULL; `expenseDate` date
   NOT NULL; `amount` decimal(15,2) NOT NULL; `category` enum('bank_charge','transfer_fee','other') NOT NULL DEFAULT 'other';
   `note` varchar(255) NULL; `recordedBy` varchar(128) NOT NULL; `createdAt` datetime NOT NULL; `idempotencyKey` varchar(64) NULL;
   `voidedAt` datetime NULL; `voidedBy` varchar(128) NULL; `voidReason` varchar(255) NULL; all strings utf8mb4 /
   utf8mb4_unicode_ci; UNIQUE uq_group_expenses_idem (groupId, idempotencyKey); KEY idx_group_expenses_group_date (groupId,
   expenseDate); KEY (recordedBy); KEY (voidedBy); FKs groupId -> groups, recordedBy/voidedBy -> users(uid) ON DELETE RESTRICT
   ON UPDATE CASCADE; InnoDB). ALTER TABLE cycle_payouts ADD `expenseShare` decimal(15,2) NOT NULL DEFAULT '0.00', ADD
   `groupExpenses` decimal(15,2) NOT NULL DEFAULT '0.00' (old rows 0 -> still balance). TEST DB only; no code ships before it.
7. Settle writes interestRefund/penaltyShare/capitalReturn = formula figures (pre-expense); payoutAmount = post-expense; each row
   also expenseShare + groupExpenses (E). cycle_payouts_list (2670) and cycle.pool's settled branch (2390-2445) read them with
   the item-4 identity.
8. cycle.pool (unsettled): interestPool/penaltyPool/penaltiesCollected stay gross; add expense totals + me.expenseShare;
   dividendPool = pool + distributed - T2b; equalShare (2502) = that / bearers.
9. C3 expenses.record / expenses.void: POST, NOT write-gate exempt; require_role on the group (void: group from the expense row,
   never the body); one tx: groups FOR UPDATE first (as 1912), check, write. 422: amount !~ ^\d{1,13}(\.\d{1,2})?$ or 0; date in
   the future; date before the current cycleDurationStartDate. 409: CAST(expenseDate AS DATETIME) < MAX(settled cycleEndDate)
   (same for void). Void = UPDATE ... WHERE voidedAt IS NULL, rowCount 0 -> 409; reason 3-255. idempotencyKey duplicate (1062)
   returns the first result. Audit row on record and void.
10. Cash readers: cashPosition (payments.php 2937) subtracts expenses row by row, response gains groupExpenses; screens NEVER
    subtract again (A4 reworded: "cashPosition already excludes expenses"); analytics_sql.js 582/596 tooltip formulas add
    "- group expenses"; bn_money_oracle (tests/lib/scenario.php 191) subtracts non-voided expenses; C5 box 1 subtracts expenses
    with expenseDate <= month end.
11. Estates: priced by cycle_compute_payout, bear NO expenses (Q3); survivors bear every expense of the cycle incl. those dated
    before the death (recorded assumption).
12. cycle.php 248 -> ORDER BY joinedAt ASC, uid ASC (ties break D6 today).
13. Tests: ExpensesTest + ShareOutTest scenario F on a fresh Scenario A, distinct joinedAt (chair < M1 < M2 < M3):
    F1 12,000.00 (+ a voided 1,000.00): gross 136,875.00 each, fromFees 12,000.00, held now 498,000.00, to pay out 490,000.00,
    left after 8,000.00; after settle cashPosition = oracle = 8,000.00, settled record balances.
    F2 40,000.00: fromFees 20,000.00, fromProfit 20,000.00 (5,000.00 each), gross 131,875.00 each, M2 net 74,375.00, total net
    470,000.00 = held now, left after 0.00.
    F3 57,500.03: fees 20,000.00, profit 27,500.00, savings 10,000.03 (chair, M1, M2 2,500.01; M3 2,500.00), gross 127,499.99 x3
    and 127,500.00 (M3), M2 net 69,999.99, total net 452,499.97 = held now, left after 0.00.
    Also: 567,500.01 -> 0.01 uncovered, settle 409, snapshot unchanged; expense dated in a settled window and a void after settle
    -> 409; member 403; a pure refund_to_payer T2b split test.
ASSUMPTIONS (main session, recorded; owner may override): T2a — penalties the group keeps and withheld interest absorb expenses
before members' profit; returnsCapital=0 — expenses come from the savings the group keeps. Risk: after a share-out settled with no
end date, an expense dated that same day is refused (and future dates are refused) -> record it the next day; the 409 says so.

## Owner FEATURE 2026-12-08: amount typing (verbatim: "when typing in cell add things like comma separation and showing in advance how that amount affects the cell money wise")
- U8 (ui-builder, NORMAL): NEW shared scripts/amount_input.js — thousands separators AS YOU TYPE (string operations only, never Number();
  caret kept in place; paste of "50000" or "50,000.5" normalised; parseAmountText in sheet_grid.js already accepts commas).
  Money inputs become type="text" inputmode="decimal" (type=number cannot show commas). Applied to: Sheet grid amount cells,
  then every money form (record payment / repayment, new loan, rates in Group settings, set payout, expenses) as each is free.
- C10 (builder-critical, after C2; money): server DRY-RUN previews, no writes, same code path as the real write so the preview
  can never disagree with what saving does: POST payments.preview {groupId, targetUid, paymentType, month?, year?, amount} ->
  {due, paidBefore, thisAmount, after: {stillOwed, overBy, status}, lateFee: {owed, settledByThis}} and POST repayments.preview
  {loanId, amount} -> {principal, interest, penalty, remainingAfter, clearsLoan}. Read-only => write-gate exempt. Client calls
  it debounced (~300 ms) and shows ONE plain line under the cell/field, e.g. "Pays December in full", "20,000 still owed after
  this", "5,000 more than owed - will be refused", "Clears the loan", "Includes a 5,000 late fee". No client money maths.
- Tests: PreviewTest (preview == the write's result for full / part / over / late-fee / loan cases); full_pass step: type 30000
  in a sheet cell -> shows "30,000" and the server line.

## Owner FEATURE 2026-12-08: discard + bulk payments with different methods (verbatim: "also have a discard option and bulk payment options for example if users used different pay methods")
Today (grep): sheet bulk save takes ONE paymentMethod for the whole batch (sheet.php ~624/659; group_sheet_sql.js ~431); the grid has
Undo (last edit) but no "discard all"; PAYMENT_METHODS = cash, bank_transfer, mobile_money (payments.php ~38).
Interpretation (main session, recorded; owner may correct): (1) DISCARD = one "Discard changes" button that drops every unsaved
edit (Sheet grid, the meeting sheet, Take payment, Set payout), with a one-line "Discard N unsaved changes?" confirm; nothing is
sent. (2) BULK + MIXED METHODS = record several payments in ONE go where each line has its own method: in the Sheet/meeting sheet
each changed cell carries a method (default = the batch method, changeable per cell/row); in Take payment a member's visit can hold
several lines (this month's contribution by mobile money, a loan repayment in cash, the seed balance by bank transfer), and ONE
obligation may be split across methods (e.g. 30,000 cash + 20,000 mobile money = two entries on the same obligation; each entry's
method kept in its rule-6 audit entry row; the payment row shows the method of a single entry or "Mixed").
- U9 (ui-builder, NORMAL, when sheet_grid.js / group_sheet_sql.js are free): "Discard changes" in the grid + forms.
- C11 (builder-critical, after C2, together with C6): server — sheet.saveContributions accepts changes[].paymentMethod (falls
  back to the batch method; validated against PAYMENT_METHODS); NEW POST payments.recordBatch {groupId, targetUid,
  idempotencyKey, lines[{kind: payment|repayment, paymentType?, month?, year?, loanId?, amount, paymentMethod}]} — ALL lines in ONE
  transaction through the same record cores (C2 rules: admin-for-other counts at once, own waits, one-admin flag), all-or-nothing,
  one audit entry per line; client — the Take payment modal (C6) builds the lines, each with amount (U8 formatting) + method + the
  C10 preview line, and a total "Taking 120,000 in 3 lines: 70,000 cash, 50,000 mobile money".
- Tests: BatchRecordTest (mixed methods saved per line; one bad line -> nothing written; replay by key -> same result; split of one
  obligation across two methods = two entries, sums right); SheetSaveTest per-cell method.

## OWNER DECISION 2026-12-08 (AskUserQuestion, BINDING): unpaid contributions of a shared-out cycle are CLOSED
Context: C2 refuses a top-up whose earlier verified part was paid in an already-shared-out cycle (else money already shared
would be counted again). Final review found the consequence: payments.php ~3628 + payment_recompute_member_flags ~1062-1074 keep
the rest "owed" forever -> eligibleForLoan stays 0 for the year. Owner: "Close it at share-out": once a cycle is shared out, its
unpaid / part-paid contributions (seed, monthly, fee obligations of that window) are no longer owed, accrue no more late fees and
never block a loan; history shows them as "Not paid - cycle closed". The share-out already paid each member from what they saved.
- C2c (builder-critical, after C2 ships): ONE definition of "owed" = obligations inside the current (not settled) cycle window,
  used by payment_recompute_member_flags, payments.obligations / groupArrears / memberBreakdown, the penalty engine, the loan gate,
  sheet cells and the meeting sheet. First grep how inCycle (e2f57ce, scripts/obligation_months.js) already excludes out-of-cycle
  months and reuse it; list every reader changed. Tests: part-paid June + share-out settled 30 June -> not owed, no late fee,
  eligibleForLoan follows the real gate, history status "Not paid - cycle closed"; unpaid obligations of the CURRENT cycle
  unchanged. rc + fr.

## Owner FEATURE 2026-12-08: money available in the group, visible to ALL members (verbatim: "money available in the group should be transparent to all members. It helps when they want to request a loan")
Decision (main session, recorded; owner may override): always shown to every member of the group (no hide switch - the owner
asked for transparency); group totals only, never another member's figures.
- C12 (builder-critical, after the C2c fix lands in payments.php): NEW GET payments.groupMoney (all four roles via require_role;
  non-member 403) returning, from the SAME function the admin "Cash left" card / accountingSummary.cashPosition uses (so the
  figures can never disagree; once C3 lands it already excludes expenses): moneyInGroupNow (cash held), lentOutNow (loan balances
  outstanding), availableToLend (= cash held; label "Money the group can lend now"), asOf. Read-only -> write-gate exempt.
- Screens: member dashboard card "Money in the group" (with "?": "Cash the group holds now: everything paid in, minus loans given
  out, payouts and group costs"); the loan request form shows "The group can lend up to MWK X right now" above the amount, and an
  amount above it shows a plain warning (the server's own loan rules still decide). Admin dashboard already has Cash left.
- Tests: GroupMoneyTest (member sees totals = admin cashPosition; no other member's uid/figures in the response; non-member 403);
  full_pass step: member dashboard shows the card = server figure; loan request form shows the line.

## Owner FEATURES 2026-12-08 (verbatim): "just add the activity screen, really important" + "for account statement be able to also show loans as a comparison to contributions and things like how much you would be entitled to at any point even before cycle end"
Facts (grep 2026-12-08): audit_logs is written only by cycle.php (1), payments.php (1 helper: record/approve entries), sheet.php (2);
loans, repayments approvals, rules, members, invitations, exits write NO audit row. statement.get (api/handlers/statement.php) already
builds contributions (statement_build_contributions), a loan account (statement_build_loan_account) and penalties. cycle.pool
already computes "if the cycle ended today you would receive N" with the same function as the share-out preview.
Decisions (main session, recorded; owner may override):
- ACTIVITY: one page pages/activity.html ("Activity" in the sidebar for everyone). Admins (admin/senior_admin/treasurer) see the
  whole group's activity; a member sees everything on THEIR OWN account plus group-wide events (rules changed, share-out
  settled, group expenses, member joined/left) - never another member's individual payments. Each line: when, who did it, what,
  for whom, amount (server string), status (counted / waiting / reversed / refused). Filters: member, type, date range;
  10/25/50/All paging; newest first.
- STATEMENT: My statement gains (1) a side-by-side "Saved vs borrowed" summary: total contributed (seed + monthly), total
  borrowed, repaid, still owed on loans, late fees paid - and the same per month in one compact table; (2) "If the cycle ended
  today": savings back + share of profit so far - loan to clear = what you would take home, from cycle.pool's own figures (one
  formula). If the chair has hidden the dividend pool (showDividendPool = 0) this line shows "Hidden by your group admin"
  (respects the owner's earlier switch).
- C13 (builder-critical; access + people's data): NEW GET activity.list {groupId, uid?, type?, from?, to?, page, perPage}
  built as a server-side UNION over the source tables (payments recordedBy/approvedBy/approvedAt/createdAt, loan_payments,
  loans requested/approved/disbursed, members joined/exit/estate, cycle_payouts settle, group_expenses + voids once C3 exists,
  money_reversals once C2b exists, rules changes via audit_logs) + audit_logs entries; role scoping enforced in SQL (a member's
  query can never return another member's individual rows); integer minor -> money_from_minor strings. Plus ADD audit rows for
  rules.update and loans approve/disburse/reject so "who changed what" is complete going forward. Tests ActivityTest: admin sees
  all; member sees own + group-wide only (assert no other uid's payment rows); non-member 403; paging; filters.
- C14 (builder-critical; money display): statement.get gains summary {contributed, borrowed, repaid, loanOwed, lateFeesPaid}
  + monthly rows {month, contributed, borrowed, repaid} (server sums, integer minor) and includes the cycle.pool "would receive"
  block (or hidden:true). Client My statement (scripts/user_analytics_sql.js, pages/user_analytics.html): the comparison card +
  table and the "If the cycle ended today" line. Tests StatementTest additions: sums equal the existing statement lines; would-
  receive equals cycle.pool for that member; hidden when the switch is off.
OWNER 2026-12-08 (verbatim): "Simplicity is key. For example user analytics can be more compact tables or charts for recent
activity." -> binding for C13/C14 screens: My statement (user_analytics) = 3 figure cards + ONE compact chart (saved vs borrowed per
month, two series, plain colours from the design tokens, labelled axes, "?" helper; numbers from the server only) + ONE compact
"Recent activity" table (last 10 lines: date | what | amount | status, "See all" -> Activity page) + the "If the cycle ended today"
line + the existing download. No long lists, no duplicate sections; the full month-by-month table sits behind one "Show by month"
toggle. Activity page = one compact table with the filters in one row. Builders read the dataviz skill before drawing the chart.

## Owner 2026-12-08 (verbatim): "Loan payments for example don't show dates and times why" + "Rules html complete compact redesign"
- U10 (ui-builder, NORMAL): cause found by the main session (grep): payment history lists build dates with
  `new Date(p.paidAt).toLocaleDateString()` - date only, never the time, in each browser's own format, from the server's
  "YYYY-MM-DD HH:MM:SS" string (loan_payments_sql.js ~540 and ~718; 17 such sites in 13 scripts). Fix: ONE shared
  formatDateTime(value) in scripts/ui.js ("8 Dec 2026, 10:15", local +02:00, parses "YYYY-MM-DD HH:MM:SS" safely by replacing the
  space with "T"; "-" when empty) next to formatDate; every payment / repayment / approval / history list shows when it was paid
  AND when it was counted (approvedAt) where the server returns it; bump ./ui.js?v= in EVERY importer at once (one module
  instance). Proof: full_pass step "Loan payments history shows date and time".
- U11 (ui-builder, NORMAL; money fields unchanged): Rules page compact redesign (pages/manage_rules.html + scripts/
  manage_rules_sql.js; member view pages/view_rules.html + scripts/view_rules_sql.js). Admin page = 3 tabs only: "Group settings",
  "Written rules", "Rules document". Group settings = short labelled groups in a 2-column grid (Contributions; Loans & interest;
  Late fees; Share-out; Members & role titles), each field one line with its "?", one sticky Save bar showing "N unsaved changes"
  + Discard (U9 pattern), no long explanations (one-line help, details behind "?"). Member view = the same rules as a compact
  read-only summary in plain words ("Monthly contribution: MWK 50,000 by the 5th", "Late fee: MWK 500 a day after 3 days"...),
  then written rules, then the PDF link. Keep every field, every role gate (C8: chair = rates/rules; admin/treasurer = max
  members + role titles), the 95b3283 guard and the server field names exactly; amounts keep amount_input.js formatting.
  Proof: full_pass flow 4 + [rates] steps still PASS; 1280 + 375 shots read.
- U12 (ui-builder, BROKEN EXISTING FEATURE - do first): owner 2026-12-08 "in user view when I click Settings it takes me to admin
  view". Cause (main session, grep): pages/settings.html is hard-coded `data-nav-variant="admin"`, while Settings is in BOTH the
  admin nav and the member nav (scripts/nav_sql.js ~91 and ~121) and the top-bar avatar links to it (~600). So everyone - a
  plain member too - gets the admin sidebar on Settings. Fix: Settings (a page shared by both shells) renders the shell the
  person came from: nav_sql.js remembers the current view (sessionStorage viewMode = "user" on every user-sidebar page,
  "admin" on every admin page; cleared on logout as today) and settings.html uses a new variant "auto" = that view, defaulting to
  "user", and NEVER "admin" for someone who administers no group. Check spa-router.js PAGE_CONFIG "settings.html" (~107) does not
  pull admin chrome into the user shell. Proof: full_pass steps "member clicks Settings -> member sidebar", "admin in User View
  clicks Settings -> member sidebar", "admin in Admin View clicks Settings -> admin sidebar".
- U13 (ui-builder, NORMAL): owner 2026-12-08 "Who to follow up on can easily also be a table". Payments page "Who to follow up
  on" (scripts/manage_payments_sql.js, the follow-up rows ~1128-1300) becomes ONE compact table on the shared grid
  (bn_table_grid.js, 40px rows): Member | Still owed | Overdue | Late fees | What is missing (one line, full text on hover) |
  Status (Overdue / Not due yet) | Actions (Remind, Detail; "Take payment" once C6 exists). Server figures only (memberBreakdown
  as today); keep "Remind all"; 10/25/50/All paging; same sort (most owed first). Same treatment for the Dashboard "Members who
  owe" list if it is still a card list. Proof: full_pass step "follow-up table rows = memberBreakdown rows".
- U14 (ui-builder, NORMAL): owner 2026-12-08 "Table columns can be expandable and sortable by clicking any column, and as I said
  dates and times are key. We need to make things powerful but simpler to follow." Today (grep scripts/bn_table_grid.js): click-
  to-sort exists (asc / desc / page order; numbers and dates sorted as such, ~18) but is OFF for tables with detail/totals rows
  ("mixed", ~487) and for plain tables never passed to the grid; no column resizing (TABLE v3 caps text at 200px + ellipsis).
  Build in the shared grid only: (a) every data table in the app goes through the grid, so EVERY column header sorts on click
  (arrow shows the direction, aria-sort set); tables with detail rows sort by parent row and keep each detail row glued under its
  parent (never separated - the earlier Manage Loans bug); totals rows stay last; (b) resizable columns: drag the header edge,
  double-click the edge = fit to content, a cut cell still shows the full text on hover; widths remembered per table in
  localStorage; 375px card view unchanged; (c) date columns sort by the exact date-time: each date cell carries data-sort =
  ISO "YYYY-MM-DDTHH:MM:SS" written by U10's formatDateTime helper, and the default sort of every history table is newest first.
  Do U10 (date + time everywhere) BEFORE U14. Proof: grid unit test + full_pass steps "sort by date column, newest first, detail
  rows stay under their loan", "drag a column wider -> full text shown, width kept after reload".

## Owner 2026-12-08 (verbatim, with a screenshot of the Payments "Summary" block): "This whole thing has to go, it's very confusing. Condense payments down and make sure money is right. And remember break it down into different types of payments or all."
- C15 (builder-critical; money display; after the C2c fix and the U8 test fix land - same files): REMOVE the Payments page
  "Summary" block entirely (the "December contributions paid" bar, the "X% collected / still to come in" line, the "Since the group
  started this year ..." sentence, and the 3 cards "Money received in <month>", "Waiting for approval - now", "Still owed - today").
  REPLACE with ONE compact table "Money by type" + a period picker (This month / This year / Whole cycle):
    Type | Due so far | Paid | Still owed | Overdue | Received in period
    rows: Seed money, Monthly contributions, Service fee, Late fees, and a bold "All types" row.
  Every figure from ONE new server read (payments.byType {groupId, period}; integer minor; money_from_minor strings), built from the
  SAME readers the C1 fix aligned (compliance / memberBreakdown / receivedInPeriod; closed obligations per C2c excluded), so: All
  row = sum of the type rows exactly; All "Still owed" = the sum of memberBreakdown = Dashboard figure; "Received in period" counts
  money by pay date (any month owed) and says so in its "?". Clicking a type row filters the payments list below to that type (the
  existing tabs). Waiting-for-approval stays only as the Pending tab count. Plain words; each column has a "?" saying what it
  counts, from where, for which period (owner rule).
  MONEY CHECK (part of the task): reconcile the demo group ("Demo Savings Group") and a fixture by direct read-only SQL on the
  payments rows vs the table for each type and period, and report the numbers; FiguresAgreeTest gains "byType All = sum of types =
  memberBreakdown / compliance totals". full_pass step: the table renders, All row = sum, clicking "Seed money" filters the list.

## OWNER DECISION 2026-12-08 (AskUserQuestion, BINDING): leftover service fees at share-out = THE ADMIN DECIDES
Owner verbatim: "Seed money is also shared out and service fees are ideally used up by that time but still account for them
if not" + answer "Let admin decide". Facts (main session, read api/handlers/cycle.php): paid seed money IS already returned
in the share-out (savings = seed_money + monthly_contribution, cycle.php ~287); service fees are today "kept by the group,
reported, never shared" (serviceFeesKeptMinor, ~1128-1149).
- C16 (builder-critical, money; build WITH C4 - same share-out code; spec-check first): the share-out screen shows
  "Service fees left: MWK X" (fees paid this cycle minus expenses charged to fees, once C3/C4 exist; until then all fees
  paid this cycle) and the senior admin picks ONE of three, saved with the settle (cycle_payouts / audit):
  (a) share equally - added to the profit pool and split equally like interest and late fees;
  (b) carry over - kept by the group, shown as "carried into the next cycle", counted in the next cycle's fee balance;
  (c) back to who paid - each member gets back the unused part of the fees they paid, in proportion to what they paid
      (integer minor units; the remainder rule matches the existing pool split).
  Default shown = (b) carry over (today's behaviour, so nothing changes until the admin picks). The preview, settle,
  member statement "if the cycle ended today" line and the cash-held gate all use the same choice. Proof: ShareOutTest
  cases for a/b/c with golden values, sum of payouts + carried = cash held.