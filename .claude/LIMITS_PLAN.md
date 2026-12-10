# LIMITS_PLAN: loan limits per member (owner 2026-12-10)

Owner: "Admin can also set max loans user/or specific individual can request as an option".

## Owner decisions 2026-12-10 (AskUserQuestion, binding)
1. Per member: BOTH "Max amount per loan" and "Max active loans at once". Blank means "use the group's rule".
2. A member's limit may be HIGHER or LOWER than the group rule. The admin decides per member.
   - It is still capped by the money the group holds (canAskUpTo already takes the smaller of the limit and the cash).
   - Every change goes into Activity: who set it, the old limit and the new limit.

## Shape (to be checked by spec-check before building)
- Storage: two nullable columns on `members` (per group, since limits are per group), e.g. `maxLoanAmount` and
  `maxActiveLoans`. Use the same type and format as the group rules `loanRulesMaxLoanAmount` and
  `loanRulesMaxActiveLoansByMember`. NULL = use the group's rule.
  - Additive DDL through tools/apply_launch_ddl.php.
  - The DB p601229 is the only Bank Nkhonde DB (owner: apply needed changes there).
- Server:
  - One helper, `member_loan_limits($pdo, $groupId, $uid, $rules)`, returns the effective limits and the source of each
    ('member' or 'group').
  - Every place that enforces the limits today uses it: loans.request, loan approval, loans.eligibility
    (maxLoanAmount, maxActiveLoans, canAskUpTo) and any booking path. The server refuses with a plain reason
    ("Your limit is MWK X per loan" / "You may have at most N loans at once").
- Admin write: members.update (or a dedicated members.loanLimits) for admin / senior_admin of the group only. It
  validates a positive amount in minor units and an integer >= 1, or blank to clear. It writes an audit row with old
  and new values (the limits are not secret money).
- Client:
  - Manage members > Edit: a "Loan limits" block with the two fields and the hint "Leave blank to use the group rule
    (MWK X / N loans)".
  - The member's loan request form shows "Your limit: MWK X per loan, N loans at once". It already shows canAskUpTo.
- Tests: tests/db/LoanLimitsTest.php covers:
  - a member override above and below the group rule;
  - a blank override falling back to the group rule;
  - request refused above the limit, and refused at the count limit;
  - approval re-checks the limits;
  - eligibility reports the member limits;
  - a plain member cannot set limits (403);
  - an audit row is written.

## S corrections (spec-check 2026-12-10, BINDING for the builder; file = api/handlers/loans.php unless named)
1. Approve count: loan_member_standing counts the loan being approved (pending counts, L1588). At approval, leave
   this loanId out of the count, then refuse if the remaining count is at or over the limit. Otherwise a member with
   max 1 could never have their own loan approved.
2. Approval re-checks nothing today (only approvedAmount <= principal L1961, savings multiple L1970). Both limit
   checks at approval are NEW behaviour. Use the approved amount (minor units) and the BORROWER's limits, never the
   approver's.
3. Use the helper at:
   - request: amount L1356, count L1376 (via loan_eligibility_check L1706);
   - eligibility: L1793, L1798, L1833, L1855.
   Request (L1410) is the only other insert; there is no separate booking path.
   Client: scripts/user_dashboard_sql.js:1439 "Group limit per loan" -> "Your limit" when the member override applies.
4. force_loan (L2219, L2232) keeps the group rule and has NO count check. Forced loans are an admin override by
   design. cycle.php creates no loans.
5. Group cash is advisory (L1822-1837). Do NOT add a cash refusal to request.
6. Storage: the group fields are DECIMAL(15,2) NOT NULL with 0.00 = no cap (L309-321), and INT NOT NULL DEFAULT 1
   (schema.sql:230,235). Member fields: NULL = group rule. Refuse 0 with 422, so a member value never means "no cap".
7. Write through a NEW route `members.loanLimits`, require_role admin/senior_admin only.
   - Not update_member: treasurers can use it (members.php:479), and its money-column comment is at L462.
   - Write only the `members` row. Never go through member_update_contacts_core or member_users_row_is_shared
     (L410, L534).
   - Not exempt from the write gate.
8. Audit: payment_write_audit with action `members.loanLimitsChanged`; old and new values in changesAfterJson as text.
   Add an 'own'-scope Activity branch after activity.php:137, visible to admins and that member.
9. DDL: in the existing 'members' key of tools/apply_launch_ddl.php (~L165):
   'maxLoanAmount' => 'DECIMAL(15,2) NULL DEFAULT NULL', 'maxActiveLoans' => 'INT NULL DEFAULT NULL'.
