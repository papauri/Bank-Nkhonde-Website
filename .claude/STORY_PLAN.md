# STORY_PLAN: dashboards tell a simple story (owner 2026-12-10)

Owner, verbatim: "Also in Dashboard for user view show a card with the groups pool and potential individual earnings as
it stands but not a definite until the admin releases and approves final figures. Also make sure tables can be
expanded and columns auto sized per screen. Its important table figures on hover on some of them show breakdown and
also highlight who is lagging behind and also who are top interest payers and loan takers. Remember sections need to
be well aligned like sections tell a simple story and whats important".

Rules that still hold:
- The look is the ledger book.
- Money comes only from the server.
- No client money maths.
- Lists show 10 rows per page.
- A member never sees another member's contribution money. The one exception is the loans transparency the owner
  approved: everyone's borrowed and still-owed amounts in "Loans in the group".

## Decisions taken (main session, recorded so the owner can change them)
1. Pool card (member dashboard):
   - Figures:
     - Group pool from cycle.pool.
     - "Your share if the cycle ended today" from statement.get ifCycleEndedToday.
     - Both use the same share-out helper as cycle.pool and the share-out screen.
   - Labelled "Estimate, as of <time>". Its line reads "Not final until the admin closes the cycle and approves the
     share-out".
   - Once the cycle is settled, it shows the FINAL paid figures instead, marked final.
   - It respects the group's existing "show the pool to members" switch (showDividendPool). When that is off, the card
     is hidden, because that switch is the admin's choice.
2. Highlights:
   - Admin views (dashboard "Members who owe", Sheet view, Reports member table, Manage loans):
     - a red "BEHIND" stamp on members with anything overdue;
     - "TOP BORROWER" on the top 3 by amount borrowed this cycle;
     - "TOP INTEREST" on the top 3 by interest paid this cycle.
   - Member view, "Loans in the group" only (data members already see):
     - "TOP BORROWER" on the top 3;
     - "LATE" on members whose loan has a missed due date.
   - Members do NOT see other members' interest paid or contribution arrears (never shown to members before; the owner
     can widen this).
3. Hover breakdowns (server fields only), shown on hover AND on tap on phones:
   - What I owe rows: amount + late penalty.
   - The Overdue figure.
   - My loans: received, interest, penalties, paid, left.
   - Admin "Members who owe": months behind + penalties.
   - Manage loans "Still to be paid back": principal / interest / penalty.
   - Money by type totals: the 4 types.
4. Tables, via the shared helper scripts/bn_table_grid.js:
   - an "Expand" on every list;
   - columns sized to their content per screen width (no wasted wide columns, no cut-off money);
   - phones keep the card view.
5. Story order:
   - Member dashboard:
     1. What needs doing: Overdue + What I owe with Pay.
     2. My money: saved this cycle, my loans, you can ask for up to.
     3. The group: money in the group, pool and my estimated share.
     4. Loans in the group.
   - Admin dashboard:
     1. Needs attention.
     2. This month: paid, waiting for you.
     3. Who is behind.
     4. Group money: cash left, lent out, pool estimate.
     5. Top borrowers and interest payers.
   - One heading per section, in the same ledger style; aligned grid.

## Tasks
- S1 builder-critical (data + behaviour):
  - read-only server fields;
  - the pool card;
  - highlight flags and hover breakdown data on the rows (data-* attributes or the helper's API);
  - tests.
- S2 ui-builder (after S1):
  - story order and alignment on both dashboards;
  - the shared hover/tap breakdown popover;
  - stamps styling;
  - table auto-size + Expand everywhere.
- Then reviewer-critical, the suite, and a browser run.
