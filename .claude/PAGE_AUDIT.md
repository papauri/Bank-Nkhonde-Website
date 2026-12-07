# PAGE AUDIT: "only what is important" (2026-12-07, audit only, no code changed)

Owner ask: powerfully minimalistic, easy for admins with no financial training; take payments from most places; uniform
design. Sources: tests/out/ui_refresh shots + page HTML headings + scripts/nav_sql.js. Out of scope: Share-Out (rebuilt
now, SHAREOUT_PLAN.md); table row height (other agent).
Tags: SAFE = pure duplicate or wording, nothing lost. CRITICAL = removes/moves a page or the only path to an action; owner
decides. Figure cards keep their "?"; lists stay paginated 10/25/50/All.
Numbers that disagree today (check source or wording; builder-critical, not a UI cut):
- Overdue: Dashboard 1,790,000 (top debtor 1,095,000) vs Payments/Analytics/Sheet view 1,735,000 (1,070,000). The gap
  equals the 55,000 penalties: say "overdue + late fees" vs "overdue" in plain words, once, the same everywhere.
- Payments: "Collected . This month 250,000" card vs "200,000 of 400,000" bar on the same page.
- Interest: Loans "Interest charged . all time 247,500"; Analytics/Dashboard/Reports "Interest earned/received 217,500";
  Interest & Penalties "Total Interest Collected 67,500". Three figures, no plain explanation.
- Analytics Member performance: Status "On target" for everyone, including members who owe 1,070,000.

## WHAT REAL GROUPS USE (benchmark, pattern only; owner's real sheet, no names or figures copied)
A. Monthly meeting sheet: ONE sheet per meeting, ONE row per member. Columns left to right: Monthly contribution paid |
   Seed balance (b/fwd, paid) | Loan balance brought forward | Loan repaid today | New loan taken today | Repayment period |
   Interest charged | Balance now (red when owed). Totals row at the bottom.
B. Under it, box 1: Contributions collected, Loan repayments, Total collected, Loans given out today, Interest on today's
   loans, Balance in credit (cash left). Box 2: bank charges (monthly fee + transfer fees).
C. End of cycle: one row per member: Loan balance | Share (equal) | Take home = share minus loan balance (negative in red
   brackets = member owes the group). Total credit = cash + loans outstanding; share = total credit / members.
Test for every page: does it answer what this sheet answers, as simply?
Comparison (admin pages):
- Dashboard: answers only "who owes"; no cash-left line. Add one line "Cash left" (exists as Cash position). SAFE.
- Payments: shows who paid but not loans; a chair needs two pages (Payments + Manage Loans) for sheet A. Gap.
- Sheet view: closest to A but wrong shape: member x calendar month grid with seed + month columns, no loan columns, no
  interest, no balance now. Proposal below.
- Manage Loans: has loan table (borrower, principal, interest, repaid, remaining) = loan columns of A, but per loan, not per
  member per meeting. Contributions, Seed Money, Interest & Penalties: each shows one column of A on its own page.
- Analytics / Financial Reports: totals of box 1 are spread over 13 cards; box 1 needs six numbers for ONE month.
- Share-Out: C is the benchmark: check the rebuild shows Loan balance | Share | Take home (red brackets when negative) and
  total credit = cash + loans outstanding. Note only, no plan here.
PROPOSAL (CRITICAL, owner decides): make Sheet view THE monthly meeting sheet: month picker (meeting), rows = members,
columns exactly in A's order, totals row, box 1 and box 2 under it. From a row: "Take payment" (contribution/seed/loan
repayment, existing Record payment modal prefilled) and "Give loan" (existing New loan modal prefilled). Contributions and
Seed Money pages fold into it (their member tables are two of its columns). Needs a new read of "per member per meeting"
figures (aggregation of existing contributions, loans, repayments: builder-critical); no new money rule except bank charges.
GAP (CRITICAL, money rule): the app has no bank charges / group expenses at all (grep api/ for expense|bank charge|
transfer fee = none). Box 2 and "Balance in credit" cannot be correct without them (cash left would be overstated). Owner
decides whether to add a simple "Group expense" entry (date, label, amount) that reduces cash and share-out credit.

## ADMIN PAGES

### Dashboard (admin_dashboard.html)
- Job: "Is anything wrong with my group today, and who do I chase?"
- Keep: Needs attention; 4 cards (Collections, Active loans, Pending, Contributions overdue); Members who owe.
- Cut or merge: Group health "Collected by type" + 1-month "December" bar chart (one bar) + "Position" list (Loans
  outstanding = Active loans card; Interest/Cash/Penalties = Analytics) SAFE. Collection trends (6 months) = Analytics
  "Financial trends" SAFE. Needs attention rows restate the Pending and overdue cards: keep rows, drop one set SAFE. Buttons
  "All payments"/"Full accounting" duplicate the sidebar SAFE. Two-line note under the month picker: one line SAFE.
- Plain words: "Collections" > "Money received"; "Contributions overdue" > "Late payments"; "Pending" > "Waiting for you
  to approve"; "obligations" > "payments due"; "Group health" removed.
- Risk: SAFE. Members who owe rows are links (open Payments > Arrears tab for that member, where Record payment is);
  the in-place "Record Payment" exists only in the card > member modal. Precondition for cuts elsewhere: this list must
  also show members who owe loan interest (see Analytics).

### Analytics (analytics.html)
- Job: "How is the group doing overall?" (six numbers, one trend)
- Keep: Financial trends; a short strip (Money in, Loans given out, Cash now); Members to follow up.
- Cut or merge: "Accounting position" 13 cards = Reports "Group accounting" table = Payments summary; keep 5 cards SAFE.
  "Group health" ratios (Loan utilisation, Interest yield, Penalty recovery, Average contribution): cut SAFE. Page h1 +
  subtitle repeat the top bar SAFE.
  "Members to follow up" is NOT a pure duplicate: it lists 6 incl. a member with 30,000 "Interest owed on loans" that
  Dashboard and Payments (5 members) omit; "Member performance" (Interest Owed column) is the only other view of it.
  Cut "Member performance" and move Members to follow up only after the Dashboard list includes loan-interest owers:
  CRITICAL until then (data would be reachable nowhere).
- Plain words: "Accounting position" > "Money summary"; "Outstanding Loan Principal" > "Loans still to be paid back";
  "Net Flow" > "Money kept"; "On target" needs a real rule.
- Risk: SAFE for card cuts; merge with Financial Reports CRITICAL (see NAV).

### Payments (manage_payments.html)
- Job: "Who has paid, who hasn't, and what needs my approval?"
- Keep: Pending approval tab first; Who to follow up on (Remind); tabs; Record payment.
- Cut or merge: yellow banner restates the follow-up total SAFE. "Cycle to date" bar + sentence "Who owes what ... is listed
  under Who to follow up": the same 1,735,000 appears 5 times (banner, bar, "Still owed" card, follow-up total, rows); keep
  month bar + one line SAFE. 4 cards + 3 "By payment category" cards: keep Collected, Still owed, Waiting for approval;
  categories are the tabs SAFE. Header buttons: "Send reminders" x3 (header, section, per row): keep per-row + one "Remind
  all" SAFE. "Payment details" and "Export to Excel": check they match the Reports download first (CRITICAL if not);
  "Rates & penalties": 3 other editors, CRITICAL until a single home exists. Period list Q1-Q4: keep Month/Year/All SAFE.
- Plain words: "Accounting Summary" > "This month"; "Cycle to date" > "Since the group started this year"; "Arrears"
  tab/column > "Overdue"; "POP" > "proof of payment"; "Manage Payments" > "Payments".
- Risk: SAFE except tagged items.

### Sheet view (group_sheet.html)
- Job today: "Type in what everyone paid, like my paper register." Target job: see Proposal (monthly meeting sheet).
- Keep: grid + Review changes (only bulk entry path). Cut: 4 cards: keep Pending + Still owed SAFE; how-to paragraph and
  hidden "View only" checkbox > an "Edit" button SAFE. Native Group/Year selects differ from other pages (UNIFORMITY).
  "Members" tab: not captured, check before touching.
- Plain words: "Due to date" > "Should have paid so far"; "Review changes" > "Save payments"; "Not in cycle" > "Not due yet".
- Risk: CRITICAL to remove or merge (only bulk path); words SAFE. Every entry here waits for approval in Payments.

### Manage Loans (manage_loans.html)
- Job: "Who has a loan, who must pay it back, is anyone asking?"
- Keep: 4 cards; tabs; loan table; New loan; Record repayment.
- Cut or merge: "Accounting Summary" block (period list, "All caught up" banner, Disbursed this month, Loans disbursed this
  month, Interest charged) repeats the 4 cards SAFE. "By loan status" = cards + tabs SAFE. "By loan type: Other 900,000" says
  nothing SAFE. Opens on "Pending requests 0" = empty table while a loan exists: default to Active when none pending SAFE.
  Header "Interest & penalties" (sidebar duplicate), "Send reminders" (per-row Remind exists) SAFE. Forced loans panel is the
  only path to that setting: keep.
- Plain words: "Disbursed" > "Lent out"; "Loan balance owed" > "Still to be paid back"; "Interest charged . all time" >
  "Interest added to loans"; "Principal" > "Loan amount"; "Forced loans" > plain meaning from owner; "Manage Loans" > "Loans".
- Risk: SAFE.

### Contributions (contributions_overview.html)
- Job: "This month, who has paid?"
- Keep: 4 cards; month picker; Members, month by month table with chips.
- Cut or merge: "Contribution history" (month totals) = Payments Monthly tab + Analytics SAFE. "Refresh" button SAFE. "Arrears"
  column = Expected minus Paid SAFE. Page = Payments Monthly tab + Sheet view; fold per Proposal (CRITICAL).
- Plain words: "Arrears" > "Still owed"; "Expected" > "Should be paid"; "4/8" > "4 of 8 have paid".

### Seed Money (seed_money_overview.html)
- Job: "Has everyone paid the one-off start-up money?"
- Keep: 4 cards; Member status (All / Paid / Not paid). Cut: "Progress" bar repeats Paid vs Required SAFE; keep the late-fee
  detail ("Live penalty accrued"). Page = Payments Seed tab + Sheet view seed column; fold per Proposal (CRITICAL).
- Plain words: "Outstanding" > "Still owed"; "Required" > "Amount due"; "Live penalty accrued" > "Late fee so far"; add one line
  saying what seed money is.

### Interest & Penalties (interest_penalties.html)
- Job: "What rates and late fees apply, who is being charged?"
- Keep: Interest rates + Edit rates (four editors today: here, Payments "Rates & penalties", Manage Loans "Loan settings",
  Manage Rules > Governance).
- Cut or merge: "Outstanding arrears" = Payments Arrears tab + Dashboard (page says "Open in Payments"); "Collected interest"
  = Manage Loans ("Open in Manage loans"). Both SAFE. Then the page is one card: fold into one "Rates and late fees" home on
  Rules: CRITICAL (moves editors; delete none before the home exists).
- Plain words: "M1/M2/M3+" > "1st month / 2nd month / after"; "Outstanding arrears" > "Overdue payments"; "Penalty accruing" >
  "Late fee building up".

### Financial Reports (financial_reports.html)
- Job: "Give me the books to show members or the bank."
- Keep: Group accounting table; Accounting download; Account statement per member.
- Cut or merge: 4 cards = first rows of the table SAFE. "Detailed report" (2 tables + second Export to Excel) overlaps Analytics
  Member performance and the download: CRITICAL only if its export differs (check first). "Select a member..." shown 3 times:
  once SAFE. Six "?" under one line in the download: one summary "?" SAFE.
- Plain words: "Group accounting" > "Group money summary"; "Cash Position" > "Cash the group holds"; "Accounting download" > "Download records".
- Risk: SAFE for duplicates; merge with Analytics CRITICAL.

### Members (manage_members.html)
- Job: "Who is in my group, who needs fixing?"
- Keep: search; tabs; table; Add new member; Edit.
- Cut or merge: 4 cards (Total, Active, Admins, Pending) = tab counts SAFE. Phone (all N/A) + Email > one "Contact" column SAFE.
  "Remove" beside "Record exit" confuses (delete vs pay out a leaver): one "Leave / remove" menu, both paths kept CRITICAL.
- Plain words: "Senior Admin" > "Chair" ("Treasure r" is cut off in the pill); "Record exit" > "Member leaves"; "Settle estate" >
  "Pay out for a deceased member"; "Pending" > "Waiting to join".

### Invite Members (approve_registrations.html)
- Job: "Bring a new member in."
- Keep: Group link; Invite by email; Invitations list. Cut: Pending/Accepted/Declined cards = tabs SAFE. Move as an "Invite"
  button on Members CRITICAL. Rename consistently (file says registrations). "Responded" > "Answered".

### Manage Rules (manage_rules.html)
- Job: "Write the group's rules and settings once."
- Keep: Text Rules, Rules Document, Governance. Top bar shows the group name, not a title SAFE. Governance (loan/contribution
  penalty settings, limits) is the right single home for rates: consolidating the other editors into it CRITICAL.
- Plain words: "Governance" > "Group settings"; "Text Rules" > "Written rules"; inline-styled h3s to the shared section class.

### Broadcast Notifications (broadcast_notifications.html)
- Job: "Send one message to everyone."
- Keep: Compose + Recent Broadcasts. Cut: toast "Message templates ... not available yet" on every load SAFE; "Message Type"
  required before Subject: default it SAFE; back arrow + full-width group select for one group SAFE.
- Plain words: "Broadcast Notifications" > "Message everyone"; "Send Broadcast" > "Send". Wording only, no sending logic.

### Messages and Contacts (messages.html, contacts.html; reached from the bell and member nav)
- Messages job: "Did anyone write to me?" Keep list + Unread. Cut: 9 tabs (All, Unread, Read, Loans, Payments, Seed Money, Monthly,
  Loan Booking, Other) > All / Unread SAFE; subtitle "Your notifications and broadcasts" repeats the bell SAFE. Empty text
  "No messages found" fits the empty-state standard.
- Contacts job: "Who do I message?" Keep a name list with Message / Email. Cut: big 2-up cards with avatar, badge and two buttons
  for 8 people > compact rows SAFE; Members page already lists Email (admins: one list). "Administrator" > "Chair";
  "Group Member" > "Member".
- Risk: SAFE.

### Settings (settings.html)
- Job: "Keep my details and password right."
- Keep: Personal, Security, Account; "Show help buttons" toggle. Move Professional (work, guarantor, ID) and Bank account out of
  the first view; Display shown twice (card + Preferences) SAFE. "Danger Zone" > "Close my account"; sentence case.

## MEMBER PAGES

### My dashboard (user_dashboard.html)
- Job: "What do I owe, and has my payment been seen?"
- Keep: What I owe (Pay); Waiting for approval; Upload payment; Request loan.
- Cut or merge: 6 cards: "Total arrears" = What I owe badge; "Awaiting approval" = Waiting for approval; "Group members 8" not
  actionable; "Loans 0" has no caption. Keep Overdue, Paid this month, My loans SAFE. Group lending (3 group cards + every member's
  borrowing table): collapse SAFE (whether members see each other's loans is the owner's call). Empty Notifications: bell covers it SAFE.
- Plain words: "Total arrears" > "Overdue"; "Borrowing power: Available" > "You can ask for a loan"; "Group lending" > "Loans in the group".

### My analytics (user_analytics.html) -> "My statement"
- Job: "How much have I paid in, what is my loan position?"
- Keep: 3 cards (Contributed, Loan balance, Contributions owed); My account statement. Cut: 6 cards > 3 SAFE; Contribution trend
  (six identical bars) SAFE; empty "Recent loan repayments" box: hide SAFE; raw "seed_money" labels SAFE; "Accounting download"
  form (dates, 5 types, 3 statuses, 6 helpers) > one "Download my statement" button + optional dates: CRITICAL (data export).
- Plain words: "Contributions owed" > "Overdue"; "Loan account" > "My loan"; "Running Balance" > "Total so far".

### Loan Payments (loan_payments.html), Rules (view_rules.html)
- Loan Payments: Keep tabs, table, Request a loan, Make loan payment. Cut: 5 tabs for 0-2 loans > Still owing / Pending / History;
  nav "Loan Payments" > "My loans" SAFE.
- Rules: empty "No Rules Available" card is 600px tall; hide when empty, drop "Back to Dashboard" SAFE.

## TAKE PAYMENT (owner add): where money can be recorded today
Money-in actions (all file a PENDING claim an admin then approves in Payments):
- Payments > header "Record payment" > "Record manual payment" modal; a second "Record payment" in the list header on some tabs.
- Payments > Pending approval > "Approve" / "Reject" ("Approve payment & upload POP").
- Dashboard > Contributions overdue card > member > "Record Payment" (own copy of the modal in admin_dashboard.html; 3 clicks).
  Members who owe rows link to Payments > Arrears tab. Needs attention "2 payments waiting" navigates to Payments.
- Sheet view > type amounts > "Review changes" (bulk). Manage Loans > "Record repayment", per-loan "Record Payment", Approve/Reject
  in "Pending loan payments", "New loan" (money out). Members > "Record exit" / "Settle estate" (pays the estate).
- Penalties: settled only by recording the arrears payment. No Settle or Waive button exists: no waive route in api/index.php
  and the word appears in no page except a Rules label (waived is display only).
No "Take payment" where an admin expects one: Dashboard Members who owe rows (link, no button); Payments follow-up rows (Detail,
Remind only); Contributions/Seed rows marked Unpaid; Members rows; Analytics follow-up rows; Interest & Penalties arrears rows;
Sheet view "Waiting for approval" list; Manage Loans header has Record repayment but loans-due rows on Dashboard do not.
Proposal (CRITICAL, writes money): one shared "Take payment" modal (the existing Record payment, member and what-they-owe
preselected), opened from a primary button in every money page's action bar and a "Take payment" text button on every owing row
above; Dashboard's duplicate modal replaced. Second gap (CRITICAL, decision logic): an admin who records a payment must still
approve it afterwards; offer "Record and approve" in one step for an admin recorder (server rule, not UI).

## UNIFORMITY (inconsistencies, one standard each)
1. Header: Analytics, Reports, My analytics repeat an h1 + subtitle under the top bar; Rules shows the group name; top bar says
   "Manage Payments" while nav says "Payments". Standard: top bar = nav label, no second h1.
2. Action bar: Payments/Loans = group select + 5-6 buttons on a second right-aligned row; Members = select + 2 buttons same row;
   Contributions = select + "Refresh"; Seed/Interest/Reports/Analytics = select only; Sheet view = labelled native selects;
   Invite/Broadcast/Messages/Contacts = full-width select (Broadcast adds a back arrow). Standard: [group select, hidden for one
   group] left; [1 primary + More menu] right.
3. Figure cards: Payments (chevron, left value), Loans (value wraps "MWK / 900,000.00", coloured), Analytics (2-line labels),
   Reports (2x2 + caption), Members/Contributions/Seed/Invite (no caption), Sheet view (no chevron, other border), member dashboard
   (value pinned bottom). Standard: 4-up / 2-up phone, label + "?", number never wraps, one caption line, chevron only if clickable.
4. Tabs: underline + count (Payments, Loans, Members, Seed, Invite, Loan Payments), grey pills (Contributions), boxed icon tabs
   (Rules), underline no count (Settings, Sheet view, Messages). Standard: underline + count.
5. Filters: ">1000" column filter boxes on every table, search only on Members, Borrower select only on Loans, chips only on
   Contributions. Standard: tabs + one search box above the table; column filters inside Expand.
6. Empty states: bare text ("No pending loans found", "No messages found"), bold + sentence ("No active loans"), dashed box + icon
   (Text Rules), icon circle (Notifications), "Select a member..." x3, 600px empty card (Rules). Standard: bold line + one sentence
   + next action; hide cards empty by design.
7. Modals: dashboard stat-modal classes vs modal-title vs message-modal-title; Record payment exists as two copies. Standard: one
   shell, Cancel left / primary right, one Record payment modal.
8. Titles and case: bn-/content-/rules-/form-section-title classes + inline h3s; Title Case ("Compose Message", "Send Broadcast",
   "Manage Loans") beside sentence case ("Needs attention"). Standard: sentence case, one section class.
9. Row actions: text links (Members, Payments Detail/Remind) beside solid buttons (Approve/Reject). Standard: text link except
   Approve/Reject/Pay/Take payment.
10. Dates and money: "05/12/2026", "Nov 5, 2026", "6 Dec 2026", "Monday, December 7, 2026"; "MWK 1,790,000.00" with .00 and "(MWK)" in
    headers too. Standard: "5 Dec 2026"; whole kwacha without .00; unit once (display only; utils_financial.js is a money file).
11. Status words: "pending/Pending", "completed/Completed", raw "seed_money". Standard: one capitalised set.
12. Sidebar at 900px high: the "Admin" group (Members, Invite Members, Manage Rules, Broadcast, Settings) is clipped behind the footer in
    every v2_all admin shot. Verify the nav scrolls on a laptop screen. SAFE.

## NAV: too many money pages?
Admin sidebar today = 3 + 7 money + 5 admin = 15 items. Payments, Sheet view, Manage Loans, Contributions, Seed Money, Interest &
Penalties, Financial Reports (+ Analytics, Share-Out). Four (Contributions, Seed Money, Sheet view, Interest & Penalties) are views of
Payments data or settings; a beginner cannot tell which to open. Proposed (CRITICAL: merges pages; every action kept):
- Home: Dashboard. Money: Meeting sheet (= Sheet view per Proposal, with Take payment / Give loan; absorbs Contributions, Seed Money),
  Payments (approvals, overdue, history), Loans (incl. loan rates), Reports (Analytics + Financial Reports), Share-Out.
- Group: Members (Invite as a button), Rules and rates, Messages (Broadcast), Settings (also under the avatar). = 10 items, not 15.
Do it in steps: words + duplicate sections (SAFE) first; merge pages only on the owner's say-so.

## TOP 10 (most simplification first)
1. Take payment from everywhere: one shared modal, button on every owing row and action bar. CRITICAL
2. Plain-words pass on every page (Arrears, Disbursed, Accounting summary, Cycle to date, Senior Admin). SAFE
3. Strip duplicate sections (Dashboard, Payments, Loans, Analytics, Reports, card pairs); keep loan-interest owers listed. SAFE
4. One page shell: top-bar title only, one action bar, sentence case, one tab style, dates "5 Dec 2026". SAFE
5. Sheet view becomes the monthly meeting sheet (real-group column order); fold Contributions and Seed Money into it. CRITICAL
6. Merge Analytics + Financial Reports into one Reports page. CRITICAL
7. One home for rates and late fees on Rules; retire Interest & Penalties and the other editors. CRITICAL
8. Uniform figure cards, empty states, modals; fix disagreeing overdue/interest figures. SAFE
9. Member dashboard = What I owe, Waiting for approval, Upload/Request; collapse Group lending. SAFE
10. Admin records and approves in one step; bank charges / group expenses (none exist) so cash left is true. CRITICAL
