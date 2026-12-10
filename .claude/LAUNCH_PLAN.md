# Plan: Bank Nkhonde launch (2026-12-03)

GOAL: Take Bank Nkhonde (PHP + MySQL) to a production launch on cPanel. Order: money test harness, cleanup, group
onboarding with a per-group free trial and read-only lapse, an inert MSP licence client, then the launch kit (schema-only
SQL, env check, docs). Owner decisions: `STATUS.md` (2026-12-03).

TEST TARGET: DB `p601229_bank_nkhonde_website` (QA data only, declared TEST 2026-12-03). There is no mysql CLI: use PHP +
`getDbConnection()` (`config/database.php:12-47`, a static singleton, so there is one PDO per process). Never HTTP-hammer it.
RULED OUT: edits to msp-control-panel or the hotel repos, destructive SQL beyond scoped deletes of test-created ids, paid
API calls, renaming branch master.

DONE WHEN:
(Ticked 2026-12-11 on evidence: php tests/run.php 380/0; full_pass 177 steps 0 fail (wizard, trial, invite, platform page, uploads); no .github/workflows; database/schema.sql + .env.example (EnvExampleTest); licence client api/lib/licence.php (LicenceStatusTest). tools/reset_demo_data.php is the owner-requested TEST-DB reset tool of 2026-12-04, kept on purpose.)
- [x] php tests/run.php exits 0 on the test DB: all unit + static + DB scenario tests PASS. Known rulebook gaps show as
      SKIP(gap-N), never as PASS.
- [x] Repo carries no Firebase workflows, no demo script, no tracked root screenshots. ENVIRONMENT comes from `.env`.
- [x] A new chairperson can sign up through the wizard (preset, edit, invite). The group gets a trial. The owner gets an
      email. A lapsed group refuses every write server-side and still reads and exports.
- [x] A platform-admin page lists groups and sets the trial end date or paidUntil.
- [x] The licence client is present and inert (status `unconfigured`) until a public key + LICENCE_TENANT are set. The
      panel SPEC is written.
- [x] NEW database/schema.sql (schema only) is generated. `.env.example` covers every key the code reads. The docs are
      updated.

## 0. Verified facts (with proof). These were checked: do not re-derive them.
- `json_response`/`json_error` call `exit` (`api/lib/http.php:12-36`). Every helper in `api/lib/http.php`, plus
  `send_mail` (`api/lib/mailer.php:106`), is wrapped in `if (!function_exists(...))`. So the test bootstrap can DEFINE
  test doubles first, with ZERO change to app code (see 1A).
- Identity: `current_user()` reads `$_SESSION['uid']` and confirms the users row (`api/lib/session.php:47-68`). The
  role gate is `require_role()` (`api/lib/session.php:98-119`). Handlers never check REQUEST_METHOD; the router does
  (`api/index.php:164-185`).
- Input: POST handlers use `read_json_body()` (php://input). GET handlers read `$_GET`. NOT callable in-process:
  - export_* and the statement export call `exit` after streaming (`api/handlers/exports.php:189`, `:246`, `:294`,
    `:395`; `api/handlers/statement.php:490`).
  - `upload_proof` uses `$_FILES` (`api/handlers/files.php:28`).
- Handlers open their own transactions (cycle, groups, invitations, lifecycle, loans, members, payments, repayments...),
  so a scenario cannot be wrapped in one transaction. There are 65 `catch (` sites in `api/handlers/` (payments 15,
  loans 9, members 8, invitations 7, repayments 6). Some may catch the test throw: hence the "first response wins" rule
  in 1A.
- Role gates on entity-routed writes are confirmed:
  - approve_loan `api/handlers/loans.php:1388`
  - record/approve repayment `api/handlers/repayments.php:541`, `:691`
  - waive_penalty `api/handlers/repayments.php:1037`
  These read groupId from the loan/payment row, so a central check in the router alone cannot see the group.
- FKs (62) are mostly RESTRICT toward groups/users/loans: payments, loans, loan_payments, penalty_settlements,
  cycle_payouts, audit_logs, transactions, loan_repayment_schedule->loans, groups.createdBy->users. Test cleanup must
  therefore delete child rows first (order in 1A).
- `system_settings` has only settingId, groupId (FK groups CASCADE, nullable), createdAt, updatedAt. There is NO value
  column, so storing the licence token needs additive DDL (P3-2).
- No platform-admin concept exists: grep for system_settings, isSuperAdmin, super_admin, platform found nothing in code.
- `users.rawPassword varchar(255)` holds 16 non-null rows on the test DB. No code reads or writes it (grep `rawPassword`
  matches nothing outside .claude). See owner question Q2.
- `.env.example` lacks APP_BASE_URL (read at `api/handlers/password_reset.php:50`), SMTP_FROM, SMTP_FROM_NAME and
  SMTP_SECURE (read in `api/lib/mailer.php:23-58`).
- `config.php:11` hardcodes `define('ENVIRONMENT','UAT')` and never loads `config/env.php`. get_config() and
  `firebase_project_id` (`config.php:49`) have no callers (grep `get_config(` matches only config.php).

## 0b. Cleanup items that are ALREADY DONE (no task; the proof is recorded)
- BL-2 ten files: `.claude/BUILD_PLAN.md:487` says DONE. The remaining file scripts/mobile-nav-active.js (deleted) is neither
  on disk nor tracked (git ls-files on that path prints nothing).
- `_new` twins: only `scripts/manage_members_new_sql.js` exists. It IS the live file: it is loaded by
  `pages/manage_members.html:950` and `scripts/spa-router.js:43`, and no non-_new twin exists in pages/ or scripts/.
  Nothing to delete. The note at `CLAUDE.md:35` is stale and is fixed in P5-4.
- DB connections: grep `new PDO(` matches only `config/database.php:40`, and grep `mysqli` matches nothing.
- Firebase SDK tags: there are none. The `gstatic` hits are Google Fonts preconnects (for example `index.html:10`). No
  firebase.json, .firebaserc or functions/ is tracked.
- `.mcp.json`: zero hits for token, key, secret, password or bearer. Its keys are command, args, env, type.

## 1A. Harness design (binding for every P1 task)
- Layout. All paths below are NEW:
  - tests/run.php: the runner, with flags --unit, --static, --db (default: all).
  - tests/bootstrap.php
  - tests/lib/assert.php, tests/lib/call.php, tests/lib/fixtures.php
  - tests/unit/*Test.php, tests/static/*Test.php, tests/db/*Test.php
  - tests/cleanup.php
  - tests/.htaccess (`Require all denied`)
  - NEW tests/.ledger.json (add it to `.gitignore`)
  Every entry script refuses unless PHP_SAPI === 'cli'.
- Bootstrap order:
  1. Define BnTestResponse (code, data) and the test doubles `json_response`, `json_error`, `read_json_body` (reads
     `$GLOBALS['__bn_body']`) and `send_mail` (appends to `$GLOBALS['__bn_outbox']`).
  2. Require `config.php`.
  3. Require NEW api/routes.php, which holds the lib/handler list moved there in P1-1.
  Result: no SMTP is ever sent from tests. Test users get `@example.invalid` emails.
- call_handler($fn, $uid, $get, $body):
  1. Reset `$_GET`, `$_SESSION = ['uid' => $uid]` and the body. Set the write flag exactly as the router does (P1-1).
  2. Call the handler and catch BnTestResponse.
  3. FIRST RESPONSE WINS: each double records its first emission in a global before it throws, so a handler that
     catches Throwable and converts the error to a 500 still reports the original code.
  4. Afterwards, if `$pdo->inTransaction()`, roll back. This simulates the connection closing on exit.
  5. Return [code, data].
- DB guard (before ANY query), all three conditions must hold, otherwise exit 2 with a message:
  - getenv('DB_NAME') === 'p601229_bank_nkhonde_website'
  - SELECT DATABASE() returns the same name
  - the name is not listed in `.claude/LIVE_TARGETS` (NEW at launch; if the file exists it is checked).
  --unit runs with no DB connection at all.
- Fixtures: users with uid 'test_' + random hex. Group via `create_group` called in-process as the chair, so the name
  starts '[TEST] ' and group_rules is born. Extra members via scoped INSERT. Every created id goes into the ledger.
- Cleanup: in register_shutdown_function and at the start of every run (it clears an earlier crashed ledger). Deletes are
  scoped by ledger ids ONLY, child first:
  1. penalty_settlements
  2. loan_payments
  3. loan_repayment_schedule (loanId in the test loans)
  4. notifications
  5. audit_logs
  6. transactions
  7. cycle_payouts
  8. payments
  9. loans
  10. invitation_code_uses
  11. invitation_codes
  12. invitations
  13. message_replies
  14. messages
  15. broadcasts
  16. system_settings
  17. group_admins
  18. group_rules
  19. group_statistics
  20. member_financial_summary
  21. monthly_reports
  22. members
  23. groups (AND groupName LIKE '[TEST]%')
  24. password_resets
  25. users (AND uid LIKE 'test\_%')
  Before writing the deletes, confirm the column names with a read-only SHOW COLUMNS. tests/cleanup.php sweeps
  leftovers by the same filters.
- Time: pure tests pass a fixed $asOf. DB scenarios set due dates relative to today (today-10 and so on) and assert
  from the day count, never from fixed calendar dates.
- Money oracle: compute "money in = money out + cash on hand" from INDEPENDENT SQL sums over the test group's rows:
  - in = approved payments + approved loan_payments
  - out = disbursed loans + settled cycle_payouts + exit settlements
  Compare it with `cycle_equity` (`api/handlers/cycle.php:573`) and `group_accounting_summary`
  (`api/handlers/payments.php:2517`). Never compare a handler with itself.
- A golden value that disagrees with the code is a FAIL that gets reported. NEVER edit money code to make a test pass.


## 1B. SC-1 corrections (spec-check 2026-12-03). BINDING; they override 1A/P1-x where they differ
- Golden values P1-3: all CONFIRMED.
  - The term band needs loanTermBandEnabled=1, threshold '500000.00', lower 2 and upper 3.
  - Flat-rate golden: 30,000 at 10% over 3 months = 9,000 interest (only the month-1 rate is used, money.php:132).
- P1-4 moves to --db. compute_loan_penalty reads the DB (penalty.php:263-277, :360), so seed schedule rows.
  - The BL-6 loan test varies the FUTURE-dated balances with the overdue amount held fixed: the penalty is unchanged.
  - Contribution tests need arrears > 0 (payments.php:241) and paymentId=null (:413).
  - 5,000/day × 10 = 50,000.00, CONFIRMED (penalty.php:283-313). BL-6 bases CONFIRMED (penalty.php:326-350,
    payments.php:395-398).
- BnTestResponse extends Error, NOT RuntimeException: cycle.php:925, payments.php:476/2674, repayments.php:111 and
  files.php:56 catch RuntimeException and keep going.
  - call_handler resets the first-response global and the outbox on every call, and maps any other Throwable to 500.
  - password_reset.php:120/147 and reminders.php:186 swallow Throwable: rely on first-response-wins.
- No session_start is needed. Always set a uid: a missing uid makes session_destroy warn (session.php:59-60).
- FK list VERIFIED by a main-session read-only query (2026-12-03). The 1A delete order is valid. Groups CASCADE to
  broadcasts, group_admins, group_rules, group_statistics, invitation_codes, invitations, member_financial_summary,
  members, messages, monthly_reports, notifications and system_settings. RESTRICT holds for audit_logs, cycle_payouts,
  loan_payments, loans, payments, penalty_settlements and transactions. Delete users by LEDGER uid (create_member makes
  random uids, members.php:546-559), not by the test_ prefix. Scope notifications by groupId OR userId in the ledger.
- P1-6 schedule match:
  - set 15/15/15 + reduced_balance in group_rules BEFORE loans.request (the rates are copied at request time,
    loans.php:879, :923)
  - omit approvedAmount
  - satisfy the max-loan / max-term defaults (:845-856) and eligibility (:864-868)
  - due dates are always in the future (:1433-1472), so the late case uses a scoped UPDATE of the test loan's schedule
    dueDate
- P1-5: the seed due date comes from group_rules.seedMoneyDueDate (payments.php:632-639).
- Money oracle:
  - in = payments approved OR completed (payments.php:829, :3222) + loan_payments approved + penalty_settlements.amountPaid
    (:3240)
  - exits = members.exitSettledAmount (lifecycle.php:418-425)

## 1. Phase 1: money test harness (CRITICAL: money, data integrity)
| # | What | Files (exact) | Risk | Owner | Depends | DONE WHEN / Proof |
|---|---|---|---|---|---|---|
| SC-1 | Spec-check 1A plus the golden values in P1-3/P1-4 against `api/lib/money.php:145-333` and `api/lib/penalty.php:106-382` | read-only | CRITICAL money | spec-check | - | Written OK or corrections. Proof: report lists each golden value as confirmed or wrong |
| P1-1 | Move ROUTES out of `api/index.php:51-162` AND the require_once list (`api/index.php:15-43`) into NEW api/routes.php with no behaviour change. index.php and tests/bootstrap.php both require it, so new libs and handlers are added in one place. Also and add the write-flag helpers bn_set_request_write()/bn_request_is_write() to `api/lib/session.php`. The router sets the flag to (method POST). The gate itself comes in P3-4 | `api/index.php:51-181`, `api/lib/session.php`, NEW api/routes.php | CRITICAL security | builder-critical | SC-1 | Behaviour identical. Proof: php -l on all 3 files; php -S, then curl "127.0.0.1:8000/api/index.php?action=session" returns ok:true JSON, and action=nope returns 404 JSON |
| P1-2 | Harness core per 1A: runner, bootstrap, doubles, call_handler, assert, DB guard, ledger, cleanup, tests/.htaccess, .gitignore line | NEW tests/run.php, tests/bootstrap.php, tests/lib/assert.php, tests/lib/call.php, tests/lib/fixtures.php, tests/cleanup.php, tests/.htaccess; `.gitignore` | CRITICAL data | builder-critical | P1-1 | Proof: php tests/run.php --unit exits 0 with "0 failed". php tests/run.php --selftest-guard exits 2 for a wrong DB name. A DB smoke test creates and cleans up a [TEST] group, then the read-only count of [TEST] groups = 0 |
| P1-3 | Unit tests for money:<br>- money_to_minor / money_from_minor: '1000000' = 100000000 minor, back to '1000000.00'; bad input throws<br>- compute_loan_schedule, 15/15/15 reduced balance: 400,000 over 2 months gives interest 60,000 + 30,000 (total 490,000); 600,000 over 3 months gives 90,000 + 60,000 + 30,000 (total 780,000)<br>- flat_rate case<br>- loan_term_bounds_for_principal (`api/handlers/loans.php:236`) with band 500,000: 499,999.99 gives max 2, 500,000 gives max 3 | NEW tests/unit/MoneyTest.php, tests/unit/LoanTermTest.php | CRITICAL money | builder-critical | P1-2 | Proof: php tests/run.php --unit exits 0. Each golden value is asserted by name |
| P1-4 | Unit tests for penalties, BL-6 explicit:<br>- compute_loan_penalty (`api/lib/penalty.php:106`): fixed MWK 5,000/day, grace 0, 10 days overdue = 50,000.00. Percentage base = the OVERDUE amount: change principal, keep overdue, penalty unchanged<br>- compute_contribution_penalty (`api/handlers/payments.php:209`): percentage base = the FULL obligation: change arrears with the same obligation, penalty unchanged; change obligation, penalty changes<br>- per-day vs per-month, grace days | NEW tests/unit/PenaltyTest.php | CRITICAL money | builder-critical | P1-2 | Proof: php tests/run.php --unit exits 0, with a test named bl6_loan_base_is_overdue and one named bl6_contribution_base_is_full_obligation |
| P1-5 | DB scenario, contributions: seed MWK 1,000,000 due today-10, monthly contribution; members paying on time, late, partial and in advance; record, then admin approve (`record_payment` `api/handlers/payments.php:2774`, `approve_payment` `:3124`, `my_obligations` `:1308`); penalty accrual and waive (`:502`) | NEW tests/db/ContributionsTest.php | CRITICAL money | builder-critical | P1-4 | Proof: php tests/run.php --db exits 0. Arrears and penalty per member match the day-count expectation. [TEST] rows = 0 afterwards |
| P1-6 | DB scenario, loans:<br>- request, approve, schedule, repayments, settle (`api/handlers/loans.php:809`, `:1376`; `api/handlers/repayments.php:525`, `:667`, `:447`)<br>- late loan with a 5,000/day penalty and waive (`api/handlers/repayments.php:1021`)<br>- rollover = SKIP(gap-3), plus an assert of current behaviour: the balance stays on the loan and keeps accruing | NEW tests/db/LoansTest.php | CRITICAL money | builder-critical | P1-5 | Proof: php tests/run.php --db exits 0. The schedule rows equal compute_loan_schedule. remainingBalance reaches 0 after the final repayment |
| P1-7 | DB scenario, exits and cycle:<br>- terminated + deceased via `lifecycle_record_exit` / `lifecycle_settle_estate` (`api/handlers/lifecycle.php:270`, `:358`)<br>- resigned = SKIP(gap-1), asserting that it currently pays 0 (`api/handlers/cycle.php:221`)<br>- cycle_equity, payout preview, settle (`api/handlers/cycle.php:573`, `:783`, `:857`)<br>- money oracle invariant | NEW tests/db/ExitCycleTest.php | CRITICAL money | builder-critical | P1-6 | Proof: php tests/run.php --db exits 0. The invariant holds after every step. Deceased: the loan is written off and the estate is paid once (a second settle returns 409) |
| P1-8 | Auth test: a plain member calls every admin POST action (loans.approve/reject/force, repayments.approve/reject/waive, payments.approve/reject/waivePenalty, rules.update, members.*, cycle.settle, lifecycle.*, codes.create/revoke, invitations.create, broadcasts.create, reminders.send, groups.update) with real target ids | NEW tests/db/AuthTest.php | CRITICAL access | builder-critical | P1-7 | Proof: php tests/run.php --db exits 0. Every call returns 403. Table row counts for the group are unchanged |

## 2. Phase 2: cleanup (deletion is owner-approved for these dead files, 2026-12-03)
| # | What | Files (exact) | Risk | Owner | Depends | DONE WHEN / Proof |
|---|---|---|---|---|---|---|
| P2-1 | git rm both legacy Firebase workflows (they trigger on main) and delete `config.php:49` (no callers) | `.github/workflows/firebase-hosting-merge.yml`, `.github/workflows/firebase-hosting-pull-request.yml`, `config.php:49` | NORMAL | builder | - (parallel with P1-2..P1-4) | Proof: git ls-files .github returns nothing. grep -rn firebase_project_id --include=*.php . returns nothing |
| P2-2 | Delete the dead demo script and its tag. Its `.chart-bar` targets live only in `index.html`, which never loads it, and `addSystemAlert`/`systemAlerts` have no other users | `scripts/admin-dashboard-demo.js`, `pages/admin_dashboard.html:2975` | NORMAL | builder | after P2-1 | Proof: grep -rn admin-dashboard-demo --exclude-dir=.git --exclude-dir=.claude . returns nothing. admin_dashboard.html still loads with no console error |
| P2-3 | Untrack + delete the 8 root screenshots, which have zero references (grep of each name across html/js/css/php/md). Delete the local untracked cookies.txt | `hero-mobile.png`, `mp-desktop.png`, `mp-fixed.png`, `mp-top.png`, `shareout-1440.png`, `shareout-1440-viewport.png`, `shareout-320.png`, `spinner-centred.png`, `cookies.txt` | NORMAL | builder | after P2-2 | Proof: git ls-files "*.png" shows no root-level png. `assets/` is untouched |
| P2-4 | ENVIRONMENT from .env: `config.php` requires `config/env.php` first, then reads APP_ENV. Unset or unknown = PROD-safe (debug off). Back up .env, then add APP_ENV=UAT to the local .env | `config.php:1-27`, `.env` (backup first) | CRITICAL security | builder-critical | P1-8 (bootstrap loads config.php) | Proof: php -r "require 'config.php'; echo ENVIRONMENT;" prints UAT locally and PROD with APP_ENV unset. php tests/run.php exits 0 |

## 3. Phase 3: onboarding wizard + per-group trial (CRITICAL: access, money rules, data)
What exists:
- `pages/admin_registration.html:604-633`: a 5-step wizard (Admin, Group, Finances, Rules, Review).
- `scripts/registration_sql.js:387-539` calls register, profile.update, groups.create and rules.update.
- `create_group` (`api/handlers/groups.php:70-176`) makes the creator senior_admin and creates the rules row.
- Invite codes: `api/handlers/invitations.php:225` (create) and `:366` (redeem).
- There is NO subscription state and NO platform admin.

Rulebook support (Money Masters vs the rules engine):
| Rule | State | Where |
|---|---|---|
| Max 30 members | supported | `groups.maxMembers`, `api/lib/membership.php:60` |
| Seed 1,000,000 due 5 Jan | supported | seedMoneyAmount/seedMoneyDueDate in `api/handlers/rules.php:30-56` |
| Repayment due the 5th | supported | loanRepaymentDayOfMonth |
| 15% month 1, then 15% on the reduced balance | supported | month1/2/3 = 15, reduced_balance (`api/lib/money.php:145`) |
| Under 500k in 2 months, 500k and over in 3 months | supported | loanTermBand* (`api/handlers/loans.php:236`) |
| Guarantor required + collateral | supported | guarantorsRequired, loanRulesRequireCollateral |
| A guarantor backs at most 2 people | gap-4 (guarantors are free text, cannot be counted) | `api/handlers/loans.php:997` |
| Late loan MWK 5,000/day | supported | loanPenaltyDailyAmount, period day |
| "...plus interest" after the term / rollover as a new loan at 15% | gap-3 | none |
| 11-month cycle, last loans in Oct | supported | cycleDuration*, lastLoanMonth |
| All loans cleared by 5 Dec, share-out by 10 Dec | partial (forced loans + manual settle) | `api/handlers/cycle.php:681`, `:857` |
| No exit before 6 months | gap-2: minMembershipMonths is stored and its help text says it applies, but nothing enforces it | `pages/manage_rules.html:488-490` |
| Voluntary leaver gets principal only, at cycle end | gap-1: resigned becomes `inactive`, which is excluded from the payout, so they get 0 | `api/handlers/lifecycle.php:315`, `api/handlers/cycle.php:221` |
| Terminated after 3 months of non-payment | manual only (admin records the exit) | `api/handlers/lifecycle.php:270` |
| Death: principal + interest to next of kin, loan forfeited | supported | `api/handlers/lifecycle.php:358` |
Gaps 1-3 change money behaviour, so they wait for owner question Q1. Gap-4 and auto-termination are not launch-relevant;
they are logged here only.

| # | What | Files (exact) | Risk | Owner | Depends | DONE WHEN / Proof |
|---|---|---|---|---|---|---|
| SC-2 | Spec-check P3-2..P3-5: DDL, write gate, exempt list, platform-admin gate | read-only | CRITICAL access/migration | spec-check | P1-8 | OK or corrections |
| P3-2 | Additive DDL on the TEST DB, recorded in `.claude/BUILD_PLAN.md` §5 (line ~493). Guard each column with an INFORMATION_SCHEMA COUNT check:<br>- `groups`: trialEndsAt DATE NULL, paidUntil DATE NULL, subscriptionStatus ENUM('auto','exempt','suspended') NOT NULL DEFAULT 'auto'<br>- `users`: isPlatformAdmin TINYINT(1) NOT NULL DEFAULT 0<br>- `system_settings`: settingValue MEDIUMTEXT NULL<br>NULL dates + 'auto' = unmanaged = writable, so existing groups never lock | NEW tools/apply_launch_ddl.php (CLI only, idempotent), NEW tools/.htaccess (Require all denied); `.claude/BUILD_PLAN.md` | CRITICAL data | db-builder | SC-2 | Proof: run it twice; the second run prints "already present" x5. Read-only SHOW COLUMNS shows all 5 columns |
| P3-3 | Pure subscription logic, group_subscription_state(row, today), returns trial / active / lapsed / exempt / suspended / unmanaged plus daysLeft:<br>- paidUntil >= today = active<br>- trialEndsAt >= today = trial<br>- both NULL = unmanaged<br>- otherwise lapsed<br>Also group_is_writable(PDO, groupId). Unit tests for every boundary day | NEW api/lib/subscription.php, NEW tests/unit/SubscriptionTest.php | CRITICAL access | builder-critical | P3-2 | Proof: php tests/run.php --unit exits 0, covering today = trialEndsAt (writable) and +1 day (lapsed) |
| P3-4 | Central read-only gate:<br>- NEW api/routes.php gets BN_WRITE_GATE_EXEMPT: register, login, logout, password.reset.*, profile.*, notifications.read/readAll/dismiss, groups.create, platform.*<br>- The router sets the write flag = POST and not exempt<br>- `require_role()` refuses with json_error('This group is read-only: its trial or subscription has ended. Data and exports are still available.', 402) when the flag is set and the group is not writable<br>- Add an explicit group_is_writable check in respond_invitation and redeem_invitation_code (they never reach require_role)<br>- groups.get adds a `subscription` block | `api/lib/session.php:98-119`, `api/index.php`, NEW api/routes.php, `api/handlers/invitations.php:138-224`, `api/handlers/invitations.php:366`, `api/handlers/groups.php:37-68` | CRITICAL access | builder-critical | P3-3 | Proof: NEW tests/static/WriteGateTest.php uses ReflectionFunction on every POST route and asserts that the handler body contains require_role( or group_is_writable(, or that the route is exempt. NEW tests/db/ReadOnlyTest.php: on a lapsed [TEST] group, payments.record, loans.approve, rules.update and codes.redeem return 402 and payments.list returns 200. php tests/run.php exits 0 |
| P3-5 | Signup: create_group sets trialEndsAt = today + TRIAL_DAYS (env, default 30). After commit it sends send_mail to OWNER_NOTIFY_EMAIL (env) with the group name, chair name + email and trial end. A failure is logged and never blocks; an empty address means skip | `api/handlers/groups.php:70-176`, `api/lib/mailer.php:106` (call only) | CRITICAL access, outbound messages | builder-critical | P3-4 | Proof: NEW tests/db/SignupTest.php: trialEndsAt = today+30, the outbox holds 1 mail to the configured address, and an empty address sends 0 mails |
| P3-6 | Platform admin API:<br>- require_platform_admin() (users.isPlatformAdmin = 1, re-read from the DB on every call)<br>- platform.groups GET: every group with member count, state, trialEndsAt, paidUntil<br>- platform.setSubscription POST: trialEndsAt / paidUntil / extendDays / subscriptionStatus, validated dates<br>- Routes are added to api/routes.php<br>- CLI to grant the flag by email | NEW api/handlers/platform.php, NEW tools/make_platform_admin.php, `api/lib/session.php`, `api/index.php` (require) | CRITICAL access | builder-critical | P3-5 | Proof: NEW tests/db/PlatformTest.php: a non-flagged user gets 403 on both actions; a flagged user lists the groups and extends a [TEST] group so it becomes writable again |
| P3-7 | Rule presets module: 3 presets keyed by rules.update field names (`api/handlers/rules.php:266`):<br>- Money Masters bank nkhonde: values from the rulebook table above; set minMembershipMonths only after Q1<br>- VSLA-style smaller shares<br>- contributions-only savings club, loans off<br>One function maps a preset onto the wizard field ids used at `scripts/registration_sql.js:440-510` | NEW scripts/rule_presets.js | CRITICAL quantities | builder-critical | P3-5 | Proof: node -e "import('./scripts/rule_presets.js').then(m=>console.log(Object.keys(m.PRESETS).length))" prints 3. The Money Masters preset has month1 = month2 = month3 = 15 and the band threshold 500000 |
| P3-8 | Wizard screens:<br>- preset picker at the top of step 3 (prefills, still editable)<br>- new step after creation: "Invite members" calls codes.create and shows the code + accept link with copy buttons<br>- "Done" shows the trial end date<br>No AI wording, no gradients | `pages/admin_registration.html:604-1234`, `scripts/registration_sql.js:380-560` | NORMAL (screens; the values come from P3-7) | ui-builder | P3-7 | Proof: php -S + browser pass from the main session: sign up a [TEST] chair, pick Money Masters, the rules saved by GET rules.get equal the preset, and an invite code is shown. Clean up with php tests/cleanup.php |
| P3-9 | Platform page + read-only notice:<br>- NEW pages/platform_groups.html + NEW scripts/platform_groups_sql.js: paginated 10/25/50/All, "?" helpers, set / extend actions<br>- nav shows a one-line trial / read-only notice from groups.get `subscription` | NEW pages/platform_groups.html, NEW scripts/platform_groups_sql.js, `scripts/nav_sql.js` | NORMAL (screens; the gate is server-side) | ui-builder | P3-6, P3-8 | Proof: browser pass: the platform-admin page lists groups and Extend 30 days updates paidUntil; a non-admin opening the page gets the 403 message |

## 4. Phase 4: app-side MSP licence client (CRITICAL: integrations, access, security)
Source, read-only, never edit:
- `C:\Users\john-paul.chirwa\OneDrive\MSP\Liwonde_Sun_Hotel_2026\includes\licence-verify.php` (213 lines)
- `C:\Users\john-paul.chirwa\OneDrive\MSP\Liwonde_Sun_Hotel_2026\includes\licence.php`: ranges 60-100 (env/config),
  197-305 (domain, store, evaluate, trial), 382-455 (accept, dates, status)

| # | What | Files (exact) | Risk | Owner | Depends | DONE WHEN / Proof |
|---|---|---|---|---|---|---|
| SC-3 | Spec-check the licence port scope + storage keys + inert rule | read-only | CRITICAL security | spec-check | P3-2 | OK or corrections |
| P4-1 | Verbatim port of the lv_* functions (rename the prefix to bn_lv_). Unit tests with a throwaway openssl keypair generated in-test: good token, tampered signature, wrong tenant, wrong domain, replay (older issued_at), date schedule | NEW api/lib/licence-verify.php, NEW tests/unit/LicenceVerifyTest.php | CRITICAL security | builder-critical | SC-3 (parallel with P3-8) | Proof: php tests/run.php --unit exits 0, with 6 named licence cases |
| P4-2 | Licence client (status + trial + accept only):<br>- env LICENCE_TENANT, LICENCE_URL, LICENCE_KEY, LICENCE_CONTACT; empty public-key constant<br>- storage in system_settings (settingId licence_token / licence_last_issued_at / licence_last_check_at / licence_last_error, groupId NULL, settingValue)<br>- domain from APP_BASE_URL<br>- status 'unconfigured' unless both the key and the tenant are set; any internal fault answers 'active'<br>- NO modules / staff / backups / maintenance / deploy / key override / HTTP check-in (see Assumptions)<br>- platform.licence GET shows the status on the platform page | NEW api/lib/licence.php, NEW api/lib/licence-public-key.php, api/handlers/platform.php from P3-6 (add one action), pages/platform_groups.html from P3-9 (one status line) | CRITICAL integrations | builder-critical | P4-1, P3-9 | Proof: NEW tests/unit/LicenceStatusTest.php: unconfigured gives 'unconfigured'; with the test key, a stored valid token gives active/trial; a tampered stored token gives 'grace'. php tests/run.php exits 0 |
| P4-3 | Panel handover SPEC (no panel edits). Contents:<br>- one business with N groups, a flat monthly fee per group as a recurring invoice line<br>- the signed answer adds groups: [{group_id, paid_until (Y-m-d), trial_until?, status}]<br>- the check-in request/response shape copied from the hotel client<br>- app-side follow-up: verify, then write groups.paidUntil per group id; unknown ids ignored; never shorten a date set by the platform page without a newer issued_at<br>- open panel questions | NEW .claude/SPEC_panel-per-group-subscriptions.md | NORMAL (doc) | docs-keeper | SC-3 (parallel with anything) | Proof: node C:/Users/john-paul.chirwa/OneDrive/MSP/AI-Setup/scripts/check-paths.mjs on the SPEC returns ok |

## 5. Phase 5: launch kit
| # | What | Files (exact) | Risk | Owner | Depends | DONE WHEN / Proof |
|---|---|---|---|---|---|---|
| P5-1 | Schema dump, CLI only, read-only: SHOW CREATE TABLE for every table, wrapped in SET FOREIGN_KEY_CHECKS=0/1, with AUTO_INCREMENT=N stripped and no data. users.rawPassword is handled per Q2. Header comment: owner-approved snapshot (2026-12-03), the exception to the "no .sql files" rule in `CLAUDE.md:20` | NEW tools/dump_schema.php, NEW database/schema.sql | CRITICAL data (prod shape) | db-builder | P3-2 + all DDL done | Proof: php tools/dump_schema.php; grep -c "CREATE TABLE" database/schema.sql = 26; grep -c "INSERT" = 0; grep -c "AUTO_INCREMENT=" = 0. The file loads into a scratch local MySQL if one is available, otherwise state "not load-tested" |
| P5-2 | Env coverage test: scan api/, config/, `config.php` for getenv('X') and the smtp_config / licence key lists, and assert each key is in `.env.example`. Add the missing keys with blank values: APP_ENV, APP_BASE_URL, SMTP_FROM, SMTP_FROM_NAME, SMTP_SECURE, TRIAL_DAYS, OWNER_NOTIFY_EMAIL, LICENCE_URL, LICENCE_TENANT, LICENCE_KEY, LICENCE_CONTACT | NEW tests/static/EnvExampleTest.php, `.env.example` | NORMAL | builder | P4-2 | Proof: php tests/run.php --static exits 0. The guard hook allows the commit (no real values) |
| P5-3 | Final full run + read-only [TEST] leftover count | read-only | - | builder | P5-2 | Proof: php tests/run.php exits 0; php tests/cleanup.php --count prints 0 |
| P5-4 | Docs:<br>- `STATUS.md` (what is live, how to run tests, launch steps: create the prod DB, load schema.sql, set .env, add the prod DB name to NEW .claude/LIVE_TARGETS, grant the platform admin with the CLI)<br>- `README.md`<br>- `.claude/PROJECT.md` (test: php tests/run.php)<br>- `CLAUDE.md:24` (a test harness now exists), `CLAUDE.md:35` (stale `_new` note)<br>- `.claude/BUILD_PLAN.md:447-454` (stale BL-2 lines)<br>- the Bank Nkhonde row in `C:/Users/john-paul.chirwa/OneDrive/MSP/STATUS.md` | the listed files | NORMAL (doc) | docs-keeper | P5-3 | Proof: node C:/Users/john-paul.chirwa/OneDrive/MSP/AI-Setup/scripts/check-paths.mjs STATUS.md .claude/PROJECT.md returns ok |

## Order and parallelism (max 2 at once, disjoint files only)
1. SC-1, then builder-critical P1-1..P1-8 in sequence.
2. Parallel with P1-2..P1-4: builder P2-1, P2-2, P2-3 (disjoint files).
3. P2-4 (builder-critical, after P1-8).
4. SC-2, then db-builder P3-2.
5. builder-critical P3-3..P3-7.
6. ui-builder P3-8, P3-9. Parallel with P3-8: SC-3 + P4-1 (disjoint).
7. P4-2.
8. docs-keeper P4-3: anytime after SC-3.
9. db-builder P5-1, then builder P5-2, P5-3.
10. docs-keeper P5-4.
After each task the lead reviews the diff (risk-route) and commits only that task's files.

## Assumptions (owner may override any line)
- A1: The test seam is test doubles defined before the app's function_exists guards, so there is no test-mode branch in
  production code. The only app change Phase 1 needs is the ROUTES extraction (P1-1).
- A2: Platform admin = DB flag users.isPlatformAdmin, granted by a CLI script. An env email allowlist was rejected:
  emails are user-editable.
- A3: Trial length = TRIAL_DAYS in .env, default 30. Read-only answers HTTP 402 with a plain sentence. Exports are GET
  and stay open.
- A4: Groups with no dates ('unmanaged') stay writable, as the additive-DDL rule requires. Every new group gets a
  trialEndsAt.
- A5: The licence port has no HTTP check-in. A token arrives only once the panel side exists (SPEC P4-3 includes the
  check-in and per-group apply). Until then the client is inert and the platform page is the source of
  trial / paidUntil.
- A6: Presets prefill the form client-side; the server keeps validating through rules.update. The VSLA and savings-club
  values are standard Malawian defaults, editable by the chair.
- A7: database/schema.sql is the owner-requested launch snapshot (STATUS.md 2026-12-03), not a migration file.
- A8: tests/ and tools/ ship with the repo but are web-denied (.htaccess) and CLI-only.


## 3C. SC-2 + SC-4 corrections and main-session decisions (2026-12-03). BINDING; they override Phase 3/3b where they differ
Spec-check corrections:
1. db-builder FIRST runs read-only SHOW COLUMNS on groups, users, members, system_settings, group_rules, loans and
   cycle_payouts. members.status really holds terminated/deceased too (SYSTEM_MAP enum is stale).
2. update_rules (rules.php:294-832) has NO writer for: seedMoneyDueDate, cycleDurationStartDate (forced NOW() at
   rules.php:105), cycleDurationEndDate, loanRulesMin/MaxRepaymentMonths, loanInterestMaxRepaymentMonths,
   seedMoneyAllowPartialPayment. ADD validated writers (P3-10); Money Masters needs seed due 5 Jan + cycle start.
3. group_subscription_state order: suspended (never writable), then exempt (always writable), then the dates. In
   require_role (session.php:136), check membership first (403) and writability second (402).
4. The exempt list is complete. Only invitations.respond (accept only: after invitations.php:176, before :183) and
   codes.redeem (after :404, before :407) need an explicit check, done after the row lock and before any write, with
   rollBack then json_error. rules.get self-heal (rules.php:246-248) stays open.
5. Every new group_rules column is added to RULES_SELECT_COLUMNS (rules.php:22), loan_fetch_group_rules (loans.php:166)
   and cycle_fetch_rules (cycle.php:135).
6. P3-5: bind trialEndsAt into the INSERT at groups.php:100-112. TRIAL_DAYS must be an int >= 1, otherwise 30. The mail
   goes between groups.php:164 and :166, inside try/catch(Throwable), using $userRow. send_mail is at mailer.php:115.
7. P3-11 creates tests/db/ExitCycleTest.php if P1-7 named it differently, and updates LoansTest gap-3.
8. lifecycle.php:298 lets a resignation be recorded twice: refuse when exitReason='resigned' already. Resigned members
   are identified by exitReason='resigned', never by status='inactive' (members.php:628 sets inactive outside exits).
9. loans.php:846 max-loan check also runs in force_loan (:1624), and rules.php:568 cannot clear the cap. Add a null/empty
   = "no cap" branch.
10. SC-4 design (binding):
   - exitPayoutPolicy is applied ONCE in cycle_compute_payout (cycle.php:507-534). Resigned members join the query at
     cycle.php:220 with OR (status='inactive' AND exitReason='resigned').
   - principal_only pays contributedMinor. principal_only and none are excluded from the interest split (:502) and the
     penalty member count (:478). Their orphaned refund_to_payer interest goes to payoutWithheld.
   - minMembershipMonths is enforced in lifecycle_record_exit, for resignations only, after :313, against
     members.joinedAt. NULL joinedAt = no lock. Month arithmetic: exitDate >= joinedAt + N calendar months (PHP
     DateTime::modify, clamped to month end).
   - Rollover is DERIVED at read time with asOf, like compute_loan_penalty (penalty.php:106).
     - Simple monthly interest is charged on the principal outstanding at each monthly anniversary of the final due
       date, rounded with money_div_round_half_up (money.php:94).
     - Payment order: penalty, then rollover interest, then the schedule. Rollover interest is recorded only as paid
       interestPortion.
     - The policy and rate are copied onto the loan at approval: NEW loans.overduePolicy (default keep_on_loan) and
       loans.overdueRatePct.
     - One shared helper is used by every balance reader: repayments.php:166, :447, :667 and lifecycle.php:77.

Main-session decisions (real-world village-banking practice; the owner may override any line):
- D1 loansEnabled per group (DEFAULT 1). 0 = savings-only club: loans.request/force refused with a plain message,
  and loan screens are hidden. Needed for the savings-club preset (owner: "different group scenarios").
- D2 loanMaxSavingsMultiple per group (DECIMAL, DEFAULT NULL = off). A member's loan principal outstanding plus the new
  loan must be <= multiple x their approved savings (seed + contributions). This is the standard VSLA rule ("up to 3x
  savings") and Money Masters' "within the individual share value" (multiple 1). Enforced in loans.request + approve.
  force_loan is exempt (the admin decides).
- D3 Resigned member who still owes: their outstanding loan balance (principal + unpaid interest + penalty as of the
  settle date) is DEDUCTED from their exit payout. Never below 0; any shortfall stays on the loan for the guarantor.
- D4 A lapsed group can still SETTLE money owed to people: cycle.settle, lifecycle.exit and lifecycle.settle are
  exempt from the read-only gate. Members' money is never trapped because the subscription lapsed.
- D5 One free trial per chair account. A second group created by a user who already created a group gets trialEndsAt =
  today (writable today only, lapsed from tomorrow) until the platform admin sets paidUntil. The owner mail says
  "no trial: existing chair".
- D6 cycle_settle race: lock the group row (SELECT ... FOR UPDATE on groups) before the "already settled" check.
- D7 Presets: Money Masters / VSLA / savings club, with the spec-check value sets (report 2026-12-03). VSLA uses
  loanMaxSavingsMultiple 3; Money Masters uses 1, exitPayoutPolicy principal_only, overdueLoanPolicy rollover. Savings club
  uses loansEnabled 0.
- D8 Pending tasks after this: rotating "merry-go-round" (chipereganyu) groups are NOT built. That is a different
  product shape (one member takes the pot each month) and is listed for the owner as a next feature.

## Owner answers (2026-12-03), replacing the open questions
- Q1, owner: "Make it dynamic per group settings". All three rulebook items become per-group rules that the chair picks
  (onboarding wizard + Manage Rules). Each group keeps its own policy:
  - exitPayoutPolicy, for a voluntary leaver:
    - principal_only (Money Masters)
    - principal_plus_share (savings + their share of profit)
    - none
    Paid at cycle end.
  - minMembershipMonths, ENFORCED server-side on resignation (0 = no lock).
  - overdueLoanPolicy, for a balance still owed after the loan term:
    - keep_on_loan (today's behaviour)
    - rollover: the carried balance is charged the group's interest rate each further month, as a new loan
  Existing groups default to today's behaviour wherever it is safe. The exception is resigned = principal_only: paying a
  resigned member 0 is the money error the owner flagged. Tasks P3-10..P3-12 below; spec-check SC-4 first.
- Q2, owner: "Drop from prod, blank on test". database/schema.sql omits users.rawPassword. The test DB gets one scoped
  `UPDATE users SET rawPassword = NULL WHERE rawPassword IS NOT NULL` (db-builder, with P3-2).

## Phase 3b: per-group exit and rollover rules (CRITICAL money; after P3-7, before P3-8)
| # | What | Risk | Owner | DONE WHEN |
|---|---|---|---|---|
| SC-4 | Spec-check P3-10..P3-12 against `api/handlers/lifecycle.php:270-358`, `api/handlers/cycle.php:221`, `api/handlers/rules.php:30-266`, `api/lib/money.php:145-333` | CRITICAL money | spec-check | OK or corrections |
| P3-10 | Additive group_rules columns (exitPayoutPolicy, overdueLoanPolicy), plus validation in rules.update and rules.get | CRITICAL money | db-builder + builder-critical | DDL guarded + recorded; unit/db tests |
| P3-11 | Enforce minMembershipMonths in lifecycle resign. Resigned payout at share-out follows exitPayoutPolicy (cycle.php equity/preview/settle) | CRITICAL money | builder-critical | tests/db/ExitCycleTest gap-1/gap-2 turn from SKIP to PASS; invariant holds |
| P3-12 | overdueLoanPolicy=rollover: interest at the group rate on the carried balance for each month past the term, idempotent per month | CRITICAL money | builder-critical | tests/db/LoansTest gap-3 PASS; a re-run adds no double interest |
Presets (P3-7): Money Masters = principal_only, 6 months, rollover. The wizard and Manage Rules show all three with "?" helpers.


## LATER (from reviews, 2026-12-03)
- L1 tests/run.php: refuse a second concurrent --db run (lock file next to .ledger.json). Concurrent runs clash on the ledger and deadlock.
- L2 cycle_settle: the "already settled" COUNT runs outside the transaction (D6: lock the groups row FOR UPDATE first). Do it with P3-11.
- L3 analytics_sql.js ~1240: the Cash Position tile help still shows the old formula. The accounting summary has no "paid out" row, so the breakdown does not add up to the total.
- L4 approve_payment computes prior arrears without priorVerifiedAmount (no money impact).
- D9 (main session 2026-12-03): group_rules.loanRulesMaxLoanAmount is NOT NULL DEFAULT 0.00. 0.00 or blank now means
  NO CAP (one reader, loan_max_amount_minor in loans.php). Before this, 0.00 refused every loan. "This group does not
  lend" is now the explicit loansEnabled=0 (D1). The prod DB starts fresh, so no live group relies on the old meaning.
- L5 D2 counts all-time savings. Scope it to the current cycle when a "start next cycle" flow ships (none today).
- L6 The loan-settings modal (manage_loans) shows 0.00 with no "0 = no limit" hint and cannot clear the cap. Fix with the P3-8/9 screens pass.
- L7 Moving cycleDurationStartDate could let a settled cycle settle again. Cover it with D6 in P3-11.
- L8 The D2 check has no lock against concurrent requests (same as max-active-loans).
- L9 VSLA preset sets its 3-month term as a band with threshold 0.00 rather than loanRulesMaxRepaymentMonths (works, but less obvious).
- L10 Platform page has no Exempt / "No subscription set" filter tab.
- L11 PresetsTest checks the preset payload, not the merged form + preset body the wizard sends (the browser pass proved the merged save for Money Masters).
- Browser pass 2026-12-03 (headless Chrome over CDP, scratchpad script):
  - Wizard with the Money Masters preset: signup, invite code and trial text all PASS. rules.get matches all 12 preset values.
  - The platform page shows the 403 message to a non-admin.
  - At 375px, scrollWidth is 375.
  - No JS errors.
  - The leftover test rows were removed through the ledger cleanup.
- L12 (P3-11 review): cycle.php:244 `exitDate >= cycleStart` drops in-window money of a resignation backdated before the cycle start.
- L13 cycle.equity and exports.report leave out resigned members.
- L14 Interest and penalty collected through the D3 offset are not in any later share-out pool.
- L15 exitPayoutPolicy `none` forfeits savings without recording them as withheld (accounting visibility).
- L16 Defaulted loans are not offset; the pending-repayment refusal covers resigned members only.
- L17 (rollover review) statement.php shows principal only; payments.php ~:2602, exports.php ~:325 and loans.php ~:1299 leave rollover interest out of totals. Rollover in cycle/lifecycle throws 500, not 501.
- L18 App-wide: the test DB NOW() is GMT and PHP is Africa/Blantyre. Rollover paidAt is fixed narrowly (written from PHP); other NOW()-vs-PHP date comparisons may have the same 2-hour skew. Audit later, or set one clock at launch (the prod DB server's time zone).
- L19 Rows written in GMT before the one-clock fix (test DB only) read 2h early. isLoanDue (user_dashboard ~:2181) and admin remainingBalance uses are still schedule-only.
- L20 mail_format_address leaves ASCII display names unquoted. Every T3 caller must catch bn_email_render's throw on a non-http(s) URL.
- L21 The prod DB is fresh from schema.sql, so all DDL lands there by construction. If any DB other than the test DB is ever used, run tools/apply_launch_ddl.php against it first (it needs an explicit prod flag).
- L22 (penalty-config review) rules.php ~:263 refuses an enabled fixed 0.00 penalty that the engine prices as zero; groups stored like that are locked out of rules saves until fixed.
- L23 The wizard sends no loan penalty amount, and the contribution radio defaults to percentage: ticking either box from scratch gives a 422 (shown). Add the amount inputs, or default the type to fixed + amount.
- L24 registration_sql.js ~:349 PRESET_INPUT_IDS lacks contributionPenaltyEnabled. Partial saves on manage_loans/manage_payments/interest_penalties give 422 on a stored-broken group.
