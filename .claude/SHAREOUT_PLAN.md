# Share-out / dividends "to perfection" (owner FEATURE 2026-12-07)

Owner, 2026-12-07: "add logic for sharing dividends at the end of the cycle to perfection. Most groups share all the
money they have accumulated, or rather interest and seed money combined, equally, but have to make sure members' loan
balances are cleared." Then: "At any point in time know how much the dividend pool has, but group admin can switch
that off too."
Owner answers (AskUserQuestion, 2026-12-07): (1) each member gets their OWN savings back + an EQUAL share of all
interest and penalties; (2) unpaid loans are DEDUCTED from that member's payout (interest joins the profit pool
first); if the payout is not enough the share-out is held until the member or guarantor pays the rest; (3) service
fees are KEPT by the group, not shared.
Rulebook: Money Masters rule (g) "Contributions plus dividends will be shared ... all outstanding loans will have been
paid by the borrower or else covered by her surety/Guarantor. The committee will be able to share the dividends as
soon as all loans are cleared."

## What exists (do not rebuild)
api/handlers/cycle.php: cycle_compute_payout (~471-645: capital return switch shareOutReturnsCapital, interest split
shareOutInterestMethod refund_to_payer|split_equally|split_by_contribution, penalty pot shareOutPenalties split 1/N,
exit policy, reconciliation gate ~626), cycle_resigned_loan_offsets (~648-750, D3: resigned members' loans offset from
their payout via repayment_allocate, pending repayment blocks), cycle_payout_preview (~965), cycle_settle (~1077,
senior_admin, groups row FOR UPDATE, settle-once check, INSERT loan_payments + cycle_payouts), cycle_payouts_list.
Rules saved by rules.update (api/handlers/rules.php ~741-800). Presets scripts/rule_presets.js. Page
pages/cycle_shareout.html + scripts/cycle_shareout_sql.js.

## Decisions (binding)
D1 Default method. New groups (create_group and every preset in scripts/rule_presets.js) start with
   shareOutReturnsCapital=1, shareOutInterestMethod='split_equally', shareOutPenalties=1. EXISTING groups keep their
   stored settings (a payout rule is never changed silently). All three stay editable per group as today.
D2 Capital = the member's own SEED + MONTHLY contributions (approved/completed) in the cycle window. SERVICE FEES are
   never capital and never in a pool: they are "kept by the group" and shown as such. Verify what
   cycle_collect_member_figures puts in contributedMinor today; if fees are inside, take them out (and say which
   screens move).
D3 Loans cleared at share-out, for EVERY member (not only resigned): balance = the same reader a normal repayment uses
   (principal + interest + loan penalties + rollover, exactly as cycle_resigned_loan_offsets does). Order:
   (a) read every sharer's outstanding balance and split it with repayment_allocate into principal / interest /
   penalty parts; (b) add those interest parts to the interest pool and penalty parts to the penalty pool (the group
   earns them as the loan is cleared); (c) split the pools; (d) gross = capital + interest share + penalty share;
   (e) loanCleared = balance; net = gross - balance. If any member's gross < balance: preview shows a SHORTFALL list
   (member, owes, payout, short by) and settle is refused 409 "Loans not cleared: ... must be paid by the member or
   guarantor first"; nothing is written. A pending (unapproved) loan repayment also blocks, as in D3 today. On settle
   each offset is written as approved loan_payments rows through the same allocator/ledger helper as the exit offset,
   the loan becomes completed with remainingBalance 0, and cycle_payouts stores gross, loanOffsetAmount and net.
   Resigned members keep their exit policy (principal_only / principal_plus_share / none) on top of this.
D4 Live dividend pool. NEW GET cycle.pool (all four roles; require_role; a member sees only group totals + their own
   line): interest received so far this cycle, penalties collected so far (only if shareOutPenalties), the pool,
   number of sharers, equal share per member, the caller's own savings, own outstanding loan, and "if the cycle
   ended today: you would receive N" (computed by the SAME function as the preview, no second formula). Service fees
   kept shown separately. Per-group switch NEW group_rules.showDividendPool TINYINT(1) NOT NULL DEFAULT 1 (additive
   live DDL, recorded in BUILD_PLAN.md + tools/apply_launch_ddl.php + database/schema.sql via tools/dump_schema.php);
   saved by rules.update (senior_admin, as other rules); when 0 members get 403 "hidden by your group admin" and the
   member card is not shown; admins always see it. Screens: a "Dividend pool so far" figure card (with "?") on the
   admin dashboard and the member dashboard, linking to cycle_shareout.html (admins) / a small panel (members); the
   switch in Manage Rules next to the other share-out settings.
D5 Reconciliation to the tambala, preview AND settle, integer minor units:
   cash the group holds now (independent formula: all approved contributions incl. fees + all approved loan
   repayments + penalty settlements - loans disbursed - payouts already made to leavers) + loan balances being
   cleared at share-out (D3) MUST EQUAL sum(net payouts) + sum(loanCleared) + service fees kept + withheld.
   Wait: loanCleared is internal (no cash moves), so the check is: cash now + sum(balances cleared) =
   sum(gross payouts) + fees kept + withheld. Any difference -> refuse with "does not balance by X" and show it on
   the preview. Use the analytics accounting position (cashPosition) source as the independent side if it is the
   same definition; say which.
D6 Rounding: equal splits give the 1-tambala remainder to the earliest joiners (existing rule), so pools are paid in
   full.
D7 Settle is still senior_admin only, once per cycle, groups row locked, everything in one transaction.

## Tests (golden values, tests/db, test DB only)
Scenario A: 4 members, seed 100,000 each, monthly 10,000 x 3, fees 5,000 each; member 1 borrowed 100,000 and repaid
with 15,000 interest; member 2 has an open loan 50,000 + interest; member 3 paid a 5,000 late penalty; member 4
clean. Assert each member's capital, interest share, penalty share, gross, loanCleared, net exactly; pools include
member 2's interest; loans completed; fees kept 20,000; reconciliation equal. Scenario B: a borrower whose balance
exceeds gross -> preview shortfall, settle 409, nothing written. Scenario C: settle twice -> 409. Scenario D:
cycle.pool equals the preview's figures; showDividendPool=0 -> member 403, admin 200. Scenario E: resigned
principal_only member with a loan. Existing suite stays green.

## Order
spec-check (this file vs the real code) -> builder-critical (server + tests) -> reviewer-critical -> final-review
(Fable, money) -> UI (share-out page columns: Savings back | Interest share | Penalty share | Gross | Loan cleared |
Net to pay; pool banner; shortfall list; dashboard cards; rules switch) -> browser proof -> commit.

## Spec-check corrections (2026-12-07, BINDING; supersede D1-D7 where they differ)
C1 D5 rewritten: two checks. (a) the existing exact gate (cycle.php ~626) is EXTENDED for the offsets, overrides and
   the new pool terms, still integer-exact; (b) cash sufficiency: "money the group holds now" (all-time, loans
   counted as COALESCE(approvedAmount, principalAmount), defaulted/written-off excluded as the code defines them)
   minus sum(net payouts) must be >= 0; refuse otherwise. The preview shows: held now, to pay out (net), kept by the
   group (service fees, penalties not shared, capital not returned, withheld) and left after the share-out.
   cashPosition (payments.php:2840) is NOT the same definition: write a share-out-specific function and say how it
   differs.
C2 Offset loan_payments rows get paidAt inside the cycle window: min(NOW(), cycleEnd minus 1 second) so cleared
   interest can never fall into the next window and be paid twice.
C3 D3 (clear every sharer's loan) lives in a NEW layer used ONLY by preview, settle and cycle.pool. cycle_compute_payout
   stays as it is for lifecycle.php (estate/exit paths at :155/:442/:459 unchanged).
C4 The penalty pool also counts CONTRIBUTION penalties actually paid (penalty_settlements, payments.php:3516), not only
   loan_payments.penaltyPortion (cycle.php:314). List which existing figures move.
C5 Under refund_to_payer, interest cleared at share-out is credited to the borrower's interestPaidMinor so the gate
   holds.
C6 Lock all the group's open loans (and their schedules) FOR UPDATE before computing in settle.
C7 Service fees come OUT of contributedMinor (cycle.php ~281 add a paymentType filter: seed_money +
   monthly_contribution only). Moves: preview, cycle_payouts, split_by_contribution weights, estate capital
   (lifecycle.php:178), exports.php:710, equity screen (:769), forced loans (:885). All intended (owner: fees are kept).
C8 Settle refuses 409 while any payment or loan repayment in the group is pending approval (a pending top-up hides
   verified savings, payments.php:3204).
C9 Full-clear + shortfall refusal applies to NON-resigned sharers. Resigned members keep today's partial offset
   (ExitCycleTest:409 stays green). Documented, unchanged: clearing a loan at share-out charges the remaining
   scheduled interest in full (repayments allocator :705); suspended members are not in the share-out (:228).
C10 cycle_payouts.payoutAmount stays GROSS; loanOffsetAmount holds the cleared balance; net = gross - offset is shown,
   not stored as a new column.
C11 DDL showDividendPool: live ALTER (additive, DEFAULT 1) + tools/apply_launch_ddl.php (~57) + database/schema.sql
   via tools/dump_schema.php; add to cycle.php:142 select, rules.php:34 select and the boolean switch list (~760). D1
   defaults go in rules_ensure_row's INSERT (rules.php:115) and in BOTH presets (rule_presets.js) for all three
   share-out switches.
C12 Golden values: give member 2's loan terms and interest explicitly; every due date in tests in the FUTURE (penalty
   clock is live, penalty.php:108). Risk noted: penalty date uses PHP time vs window DB NOW() (+02:00).

## D8 Manual payout adjustment by the group owner (owner 2026-12-07)
Owner: "The group owner is also able to manually override the group payments at the end of the cycle but not the
total amount. Total pool money remains as is and figures auto adjust according to it when manually editing."
- Who: senior_admin (the group owner/chair) only, on the preview, before settle.
- What: set a member's GROSS payout to an amount. The group total of gross payouts never changes: the difference
  (old - new) is spread over the members NOT manually set, equally (1-tambala remainder to the earliest joiners),
  and the screen shows every member's new figure live (server-computed: POST cycle.payout.preview with
  adjustments[{uid, amount, reason}], mode preview; the same function settle uses).
- Each adjustment needs a reason; settle stores adjustedAmount, the computed figure before adjustment and the reason
  per member in cycle_payouts (additive columns: payoutComputed DECIMAL, adjustmentReason VARCHAR(255) NULL; or reuse
  existing override columns if they fit: check), and an audit_logs row with who/when/all adjustments.
- Refuse (422, nothing changed) when: the total would change (impossible by construction, assert it); any member's
  gross would fall below their own loan balance being cleared (net < 0) or below 0; every member is pinned so the
  difference has nowhere to go; an amount has more than 2 decimals or is negative.
- The existing terminated-member override (withheld kept by the group) stays as it is, separately.
- Tests: adjust one member up -> others down equally, total unchanged to the tambala; adjust two members; a change that
  would push someone below their loan balance -> 422; settle with adjustments writes exactly the previewed figures.
