<?php
/**
 * Share-out "to perfection" (owner 2026-12-07, .claude/SHAREOUT_PLAN.md D1-D7,
 * C1-C12), in-process on the test DB. Every due date is in the FUTURE (C12):
 * no penalty accrues on the live clock; the one paid contribution penalty is a
 * scoped penalty_settlements fixture row.
 *
 * Scenario A (golden values). Chair + M1, M2, M3, created with the NEW-group
 * defaults (D1: capital back, split_equally, penalties shared). Each of the 4
 * pays seed 100,000 + monthly 10,000 x 3 (advance, future months) + service
 * fee 5,000. Loans 15%/month reduced balance, 1 month:
 *   M1 borrows 100,000 and repays 115,000 (interest 15,000 paid);
 *   M2 borrows  50,000, open: balance 57,500 (interest 7,500, due in a month);
 *   M3 paid a 5,000 contribution late penalty (C4).
 *   capital 130,000 each (fees are NOT capital, C7)
 *   interest pool 15,000 + 7,500 cleared = 22,500 -> 5,625 each
 *   penalty pool 5,000 -> 1,250 each;  gross 136,875 each
 *   M2: loan cleared 57,500, net 79,375;  others net 136,875
 *   held now 510,000; to pay out 490,000; left after 20,000 = fees kept.
 * Scenario B: borrower's gross below their balance -> shortfall, settle 409,
 *   nothing written; then C8: a pending payment blocks the settle.
 * Scenario C: settling A twice -> 409, nothing more written.
 * Scenario E: resigned principal_only member with a loan keeps today's partial
 *   offset (not pooled); the non-resigned borrower is cleared; a 1,000.01
 *   penalty pool split over 2 sharers gives the odd tambala to the earliest
 *   joiner (D6).
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require_once __DIR__ . '/../lib/scenario.php';

$bnSoA = new stdClass();

function bn_so_group(string $label, array $rules): stdClass
{
    $c = new stdClass();
    $c->chair = bn_fixture_user($label . ' chair');
    $c->groupId = bn_fixture_group($c->chair, $label);
    // The new-group defaults, read BEFORE any test override (D1).
    $c->createdRules = bn_row('SELECT shareOutReturnsCapital, shareOutInterestMethod, shareOutPenalties '
        . 'FROM group_rules WHERE groupId = :g', [':g' => $c->groupId]);
    bn_rules($c->groupId, array_merge([
        'seedMoneyAmount' => '100000.00',
        'seedMoneyRequired' => 1,
        'seedMoneyDueDate' => bn_day(30),
        'monthlyContributionAmount' => '0.00',
        'monthlyContributionRequired' => 0,
        'serviceFeeRequired' => 0,
        'cycleDurationStartDate' => bn_day(-30),
        'cycleDurationEndDate' => null,
        'loanInterestRateMonth1' => '15.00',
        'loanInterestRateMonth2' => '15.00',
        'loanInterestRateMonth3' => '15.00',
        'loanInterestCalculationMethod' => 'reduced_balance',
        'loanRulesMaxLoanAmount' => '1000000.00',
        'loanRulesMinRepaymentMonths' => 1,
        'loanRulesMaxRepaymentMonths' => 3,
        'loanRulesMaxActiveLoansByMember' => 1,
        'loanTermBandEnabled' => 0,
        'loanRepaymentDayOfMonth' => null,
        'loanPenaltyType' => 'fixed',
        'loanPenaltyPeriod' => 'day',
        'loanPenaltyDailyAmount' => '5000.00',
        'loanPenaltyEnabled' => 1,
        'contributionPenaltyEnabled' => 0,
        'guarantorsRequired' => 0,
        'requireArrearsClearedBeforeLoan' => 0,
        'requirePenaltiesClearedBeforeLoan' => 0,
        'exitPayoutPolicy' => 'principal_only',
        'minMembershipMonths' => 0,
    ], $rules));
    return $c;
}

/**
 * A payment that counts (the chair records it: C2 approves at once), or, when
 * $approve is false, a PENDING one (the member's own upload, the only kind that
 * still waits).
 */
function bn_so_pay(stdClass $c, string $uid, string $type, string $amount, array $extra = [], bool $approve = true): string
{
    $d = bn_call('record_payment', $approve ? $c->chair : $uid, [], array_merge(['groupId' => $c->groupId, 'targetUid' => $uid,
        'paymentType' => $type, 'paymentMethod' => 'cash', 'amount' => $amount, 'confirmRepeat' => true], $extra), 201,
        "record {$type} {$amount}");
    $pid = (string) $d['payment']['paymentId'];
    if ($approve && $d['awaitingApproval'] && $uid === $c->chair) {
        // Q2: the chair's own payment, in a group with another admin, waits for that admin.
        $other = bn_row("SELECT uid FROM members WHERE groupId = :g AND uid <> :u AND status = 'active' "
            . "AND role IN ('admin', 'senior_admin', 'treasurer') LIMIT 1", [':g' => $c->groupId, ':u' => $c->chair]);
        $d = bn_call('approve_payment', (string) $other['uid'], [], ['paymentId' => $pid], 200, "approve {$type} {$amount}");
        $d['awaitingApproval'] = false;
    }
    bn_assert_same(!$approve, $d['awaitingApproval'], "record {$type} {$amount}: awaitingApproval");
    return $pid;
}

/** Three monthly contributions paid in advance for the next three (future) months. */
function bn_so_three_months(stdClass $c, string $uid, string $amount): void
{
    $first = new DateTimeImmutable('first day of next month');
    for ($k = 0; $k < 3; $k++) {
        $m = $first->modify("+{$k} month");
        bn_so_pay($c, $uid, 'monthly_contribution', $amount, ['month' => PAYMENT_MONTHS[(int) $m->format('n') - 1],
            'year' => (int) $m->format('Y'), 'isAdvancedPayment' => true]);
    }
}

/** A 1-month loan, approved; each amount in $repayments recorded and approved. */
function bn_so_loan(stdClass $c, string $uid, string $principal, array $repayments): string
{
    $d = bn_call('request_loan', $uid, [], ['groupId' => $c->groupId, 'principalAmount' => $principal,
        'repaymentPeriod' => 1, 'purpose' => '[TEST] share-out'], 201, "request {$principal}");
    $loanId = (string) $d['loan']['loanId'];
    bn_call('approve_loan', $c->chair, [], ['loanId' => $loanId], 200, "approve {$principal}");
    foreach ($repayments as $amount) {
        $r = bn_call('record_repayment', $uid, [], ['loanId' => $loanId, 'amount' => $amount,
            'paymentMethod' => 'cash'], 201, "repay {$amount}");
        bn_call('approve_repayment', $c->chair, [], ['paymentId' => $r['payment']['paymentId']], 200, "approve repay {$amount}");
    }
    return $loanId;
}

/** A PAID contribution penalty (C4), scoped to a test group and a real payment of that member. */
function bn_so_contribution_penalty(stdClass $c, string $uid, string $paymentId, string $amount): void
{
    bn_assert_test_group($c->groupId);
    bn_pdo()->prepare(
        'INSERT INTO penalty_settlements (groupId, uid, loanId, paymentId, accruedFrom, accruedTo, daysCharged, '
        . 'dailyAmount, amountAccrued, amountPaid, amountWaived, status, settledBy, settledAt, createdAt) '
        . "VALUES (:g, :u, NULL, :p, NOW(), NOW(), 1, :a1, :a2, :a3, '0.00', 'paid', :by, NOW(), NOW())"
    )->execute([':g' => $c->groupId, ':u' => $uid, ':p' => $paymentId, ':a1' => $amount, ':a2' => $amount,
        ':a3' => $amount, ':by' => $c->chair]);
}

function bn_so_row(array $preview, string $uid): array
{
    foreach ($preview['members'] as $m) {
        if ($m['uid'] === $uid) {
            return $m;
        }
    }
    throw new BnAssertFail("member {$uid} missing from the preview");
}

/** Everything a refused settle must leave untouched. */
function bn_so_snapshot(stdClass $c): array
{
    $g = [':g' => $c->groupId];
    return [
        'cycle_payouts' => bn_rows('SELECT payoutId FROM cycle_payouts WHERE groupId = :g ORDER BY payoutId', $g),
        'loan_payments' => bn_rows('SELECT paymentId, status FROM loan_payments WHERE groupId = :g ORDER BY paymentId', $g),
        'penalty_settlements' => bn_rows('SELECT settlementId FROM penalty_settlements WHERE groupId = :g ORDER BY settlementId', $g),
        'loans' => bn_rows('SELECT loanId, status, amountRepaid, remainingBalance, penaltiesCharged FROM loans '
            . 'WHERE groupId = :g ORDER BY loanId', $g),
        'schedule' => bn_rows('SELECT s.scheduleId, s.amountPaid, s.balance, s.status FROM loan_repayment_schedule s '
            . 'JOIN loans l ON l.loanId = s.loanId WHERE l.groupId = :g ORDER BY s.scheduleId', $g),
    ];
}

function bn_so_cash(stdClass $c, int $expectedMinor, string $when): void
{
    $o = bn_money_oracle($c->groupId);
    bn_assert_same(money_from_minor($expectedMinor), money_from_minor($o['cash']), "oracle cash {$when}");
}

function bn_so_ctx_a(stdClass $c): stdClass
{
    if (isset($c->groupId)) {
        return $c;
    }
    $g = bn_so_group('Share-out A', [
        'monthlyContributionAmount' => '10000.00',
        'monthlyContributionRequired' => 1,
        'monthlyContributionDayOfMonth' => null,
        'serviceFeeAmount' => '5000.00',
        'serviceFeeRequired' => 1,
        'serviceFeeDueDate' => bn_day(30),
    ]);
    foreach (get_object_vars($g) as $k => $v) {
        $c->$k = $v;
    }
    $c->m1 = bn_fixture_member($c->groupId, 'member', 'M1 repaid');
    $c->m2 = bn_fixture_member($c->groupId, 'member', 'M2 open loan');
    $c->m3 = bn_fixture_member($c->groupId, 'member', 'M3 late penalty');
    foreach ([$c->chair, $c->m1, $c->m2, $c->m3] as $uid) {
        $seed = bn_so_pay($c, $uid, 'seed_money', '100000.00');
        if ($uid === $c->m3) {
            $c->m3Seed = $seed;
        }
        bn_so_three_months($c, $uid, '10000.00');
        bn_so_pay($c, $uid, 'service_fee', '5000.00');
    }
    $c->loan1 = bn_so_loan($c, $c->m1, '100000', ['115000.00']);
    // M2's loan terms, explicitly: 50,000 for 1 month at 15% reduced balance =
    // 7,500 interest, one instalment of 57,500 due in a month (future).
    $c->loan2 = bn_so_loan($c, $c->m2, '50000', []);
    bn_so_contribution_penalty($c, $c->m3, $c->m3Seed, '5000.00');
    return $c;
}

bn_test('shareout_a_golden_values_loans_cleared_fees_kept', function () use ($bnSoA) {
    $c = bn_so_ctx_a($bnSoA);
    // D1: a NEW group starts with capital back + equal shares.
    bn_assert_same(1, (int) $c->createdRules['shareOutReturnsCapital'], 'D1 new group returns capital');
    bn_assert_same('split_equally', $c->createdRules['shareOutInterestMethod'], 'D1 new group splits interest equally');
    bn_assert_same(1, (int) $c->createdRules['shareOutPenalties'], 'D1 new group shares penalties');

    $l2 = bn_row('SELECT totalInterest, totalRepayment, remainingBalance FROM loans WHERE loanId = :l', [':l' => $c->loan2]);
    bn_assert_same('7500.00', $l2['totalInterest'], 'M2 loan interest 15% of 50,000');
    bn_assert_same('57500.00', $l2['remainingBalance'], 'M2 loan balance');
    bn_assert_same('completed', bn_row('SELECT status FROM loans WHERE loanId = :l', [':l' => $c->loan1])['status'], 'M1 loan repaid');
    bn_so_cash($c, 51000000, 'before the share-out');

    $p = bn_call('cycle_payout_preview', $c->chair, ['groupId' => $c->groupId], [], 200, 'preview');
    foreach ([$c->chair, $c->m1, $c->m2, $c->m3] as $uid) {
        $r = bn_so_row($p, $uid);
        bn_assert_same('130000.00', $r['capitalReturn'], 'capital = seed + monthly, fees excluded (C7)');
        bn_assert_same('130000.00', $r['totalContributed'], 'savings exclude the service fee');
        bn_assert_same('5625.00', $r['interestRefund'], 'interest share 22,500 / 4');
        bn_assert_same('1250.00', $r['penaltyShare'], 'penalty share 5,000 / 4');
        bn_assert_same('136875.00', $r['payoutAmount'], 'gross');
    }
    $r2 = bn_so_row($p, $c->m2);
    bn_assert_same('57500.00', $r2['loanBalance'], 'M2 balance read');
    bn_assert_same('57500.00', $r2['loanOffset'], 'M2 loan cleared in full');
    bn_assert_same('79375.00', $r2['netPayout'], 'M2 net = 136,875 - 57,500');
    bn_assert_same('7500.00', $r2['interestClearedAtShareOut'], 'M2 interest joins the pool');
    bn_assert_same(null, bn_so_row($p, $c->m1)['loanBalance'], 'M1 owes nothing: no balance');
    bn_assert_same('136875.00', bn_so_row($p, $c->m1)['netPayout'], 'M1 net');
    bn_assert_same('5000.00', bn_so_row($p, $c->m3)['contributionPenaltiesPaid'], 'M3 contribution penalty in the pool');

    $s = $p['summary'];
    bn_assert_same('22500.00', $s['groupInterestPool'], 'interest pool includes M2 interest');
    bn_assert_same('15000.00', $s['interestPaidInCycle'], 'interest paid in the cycle');
    bn_assert_same('7500.00', $s['interestClearedAtShareOut'], 'interest cleared at share-out');
    bn_assert_same('5000.00', $s['groupPenaltyPool'], 'penalty pool = contribution penalty');
    bn_assert_same('547500.00', $s['totalPayout'], 'total gross');
    bn_assert_same('57500.00', $s['totalLoanOffset'], 'loans cleared');
    bn_assert_same('490000.00', $s['totalNetPayout'], 'total net');
    $oracle = bn_money_oracle($c->groupId);
    bn_assert_same(money_from_minor($oracle['cash']), $s['heldNow'], 'held now = independent oracle cash');
    bn_assert_same('510000.00', $s['heldNow'], 'held now');
    bn_assert_same('490000.00', $s['toPayOut'], 'to pay out');
    bn_assert_same('20000.00', $s['keptByGroup']['serviceFees'], 'fees kept 20,000');
    bn_assert_same('0.00', $s['keptByGroup']['penaltiesNotShared'], 'all penalties shared');
    bn_assert_same('0.00', $s['keptByGroup']['capitalNotReturned'], 'all capital returned');
    bn_assert_same('0.00', $s['keptByGroup']['withheld'], 'nothing withheld');
    bn_assert_same('20000.00', $s['leftAfter'], 'left after = fees kept');
    bn_assert_same(true, $s['cashSufficient'], 'cash sufficient');
    bn_assert_same([], $s['shortfalls'], 'no shortfall');
    bn_assert_same(true, $s['canSettle'], 'can settle');
    bn_assert_same(true, $s['balances'], 'balances');

    $res = bn_call('cycle_settle', $c->chair, [], ['groupId' => $c->groupId, 'confirm' => true], 201, 'settle');
    bn_assert_same('547500.00', $res['totalPayout'], 'settled gross');
    bn_assert_same('57500.00', $res['totalLoanOffset'], 'settled loans cleared');
    bn_assert_same('490000.00', $res['totalNetPayout'], 'settled net');

    $rows = bn_rows("SELECT uid, payoutAmount, loanOffsetAmount, capitalReturn, groupInterestPool, groupPenaltyPool, "
        . "cycleStartDate, cycleEndDate FROM cycle_payouts WHERE groupId = :g AND status = 'settled'", [':g' => $c->groupId]);
    bn_assert_same(4, count($rows), 'four payout rows');
    $byUid = array_column($rows, null, 'uid');
    bn_assert_same('136875.00', $byUid[$c->m2]['payoutAmount'], 'C10: payoutAmount stays gross');
    bn_assert_same('57500.00', $byUid[$c->m2]['loanOffsetAmount'], 'C10: loanOffsetAmount = cleared balance');
    bn_assert_same(null, $byUid[$c->m1]['loanOffsetAmount'], 'no offset for M1');
    bn_assert_same('22500.00', $byUid[$c->m1]['groupInterestPool'], 'stored interest pool after clearing');
    bn_assert_same('5000.00', $byUid[$c->m1]['groupPenaltyPool'], 'stored penalty pool');

    $loan = bn_row('SELECT status, remainingBalance, amountRepaid FROM loans WHERE loanId = :l', [':l' => $c->loan2]);
    bn_assert_same('completed', $loan['status'], 'M2 loan completed');
    bn_assert_same('0.00', $loan['remainingBalance'], 'M2 loan balance 0');
    bn_assert_same('57500.00', $loan['amountRepaid'], 'M2 repaid by the clear');
    $off = bn_rows("SELECT amount, principalPortion, interestPortion, penaltyPortion, paidAt, notes FROM loan_payments "
        . "WHERE loanId = :l AND status = 'approved'", [':l' => $c->loan2]);
    bn_assert_same(1, count($off), 'one clearing repayment');
    bn_assert_same('57500.00', $off[0]['amount'], 'clearing amount');
    bn_assert_same('7500.00', $off[0]['interestPortion'], 'interest part');
    bn_assert_same('50000.00', $off[0]['principalPortion'], 'principal part');
    bn_assert_same('0.00', $off[0]['penaltyPortion'], 'no penalty (due date in the future)');
    bn_assert_true(strpos((string) $off[0]['notes'], 'Cleared from share-out payout') === 0, 'clearing note');
    $end = (string) $byUid[$c->m2]['cycleEndDate'];
    bn_assert_true((string) $off[0]['paidAt'] < $end && (string) $off[0]['paidAt'] >= (string) $byUid[$c->m2]['cycleStartDate'],
        "C2: clearing paidAt {$off[0]['paidAt']} inside the settled window (end {$end})");

    $list = bn_call('cycle_payouts_list', $c->chair, ['groupId' => $c->groupId], [], 200, 'settled record');
    bn_assert_same(true, $list['summary']['balances'], 'settled record balances');
    bn_assert_same('490000.00', $list['summary']['totalNetPayout'], 'settled record net');

    // Cash after = held now - net = the fees kept; accounting agrees.
    bn_so_cash($c, 2000000, 'after the share-out');
    $acc = bn_call('group_accounting_summary', $c->chair, ['groupId' => $c->groupId], [], 200, 'accounting');
    bn_assert_same('20000.00', $acc['cashPosition'], 'cashPosition after the share-out');
});

bn_test('shareout_c_settle_twice_refused', function () use ($bnSoA) {
    $c = bn_so_ctx_a($bnSoA);
    if (bn_rows('SELECT payoutId FROM cycle_payouts WHERE groupId = :g', [':g' => $c->groupId]) === []) {
        bn_call('cycle_settle', $c->chair, [], ['groupId' => $c->groupId, 'confirm' => true], 201, 'first settle');
    }
    $before = bn_so_snapshot($c);
    $env = bn_call('cycle_settle', $c->chair, [], ['groupId' => $c->groupId, 'confirm' => true], 409, 'second settle');
    bn_assert_same('This cycle has already been settled.', $env['error'] ?? null, 'second settle message');
    bn_assert_same($before, bn_so_snapshot($c), 'second settle wrote nothing');
    bn_so_cash($c, 2000000, 'after the refused second settle');
});

bn_test('shareout_b_shortfall_listed_and_settle_refused_with_nothing_written', function () {
    // Capital is not returned here, so B's gross is only a 1/3 interest share.
    $c = bn_so_group('Share-out B', ['shareOutReturnsCapital' => 0]);
    $c->a = bn_fixture_member($c->groupId, 'member', 'A saver');
    $c->b = bn_fixture_member($c->groupId, 'member', 'B borrower');
    bn_so_pay($c, $c->a, 'seed_money', '100000.00');
    bn_so_pay($c, $c->b, 'seed_money', '100000.00');
    $c->loan = bn_so_loan($c, $c->b, '50000', []);

    $p = bn_call('cycle_payout_preview', $c->chair, ['groupId' => $c->groupId], [], 200, 'preview');
    $rb = bn_so_row($p, $c->b);
    bn_assert_same('2500.00', $rb['payoutAmount'], 'B gross = 7,500 / 3');
    bn_assert_same('57500.00', $rb['loanBalance'], 'B owes');
    bn_assert_same('-55000.00', $rb['netPayout'], 'B net is short');
    $sf = $p['summary']['shortfalls'];
    bn_assert_same(1, count($sf), 'one shortfall');
    bn_assert_same($c->b, $sf[0]['uid'], 'shortfall member');
    bn_assert_same('57500.00', $sf[0]['owes'], 'owes');
    bn_assert_same('2500.00', $sf[0]['payout'], 'payout');
    bn_assert_same('55000.00', $sf[0]['shortBy'], 'short by');
    bn_assert_same(false, $p['summary']['canSettle'], 'cannot settle');

    $before = bn_so_snapshot($c);
    $env = bn_call('cycle_settle', $c->chair, [], ['groupId' => $c->groupId, 'confirm' => true], 409, 'settle refused');
    $msg = (string) ($env['error'] ?? '');
    bn_assert_true(strpos($msg, 'Loans not cleared: ') === 0 && strpos($msg, 'owes 57500.00, payout 2500.00, short by 55000.00') !== false
        && strpos($msg, 'must be paid by the member or guarantor first') !== false, "shortfall message ({$msg})");
    bn_assert_same($before, bn_so_snapshot($c), 'nothing written: payouts, repayments, settlements, loans, schedule');
    bn_assert_same(0, count($before['cycle_payouts']), 'no payout rows');
    $loan = bn_row('SELECT status, remainingBalance FROM loans WHERE loanId = :l', [':l' => $c->loan]);
    bn_assert_same('approved', $loan['status'], 'B loan still open');
    bn_assert_same('57500.00', $loan['remainingBalance'], 'B loan untouched');
});

bn_test('shareout_c8_pending_payment_blocks_settle', function () {
    $c = bn_so_group('Share-out C8', []);
    $c->a = bn_fixture_member($c->groupId, 'member', 'A saver');
    // C2: the chair's own seed counts at once (the only admin: selfApproved);
    // A's seed is A's own upload, recorded but NOT approved.
    bn_so_pay($c, $c->chair, 'seed_money', '100000.00');
    $pending = bn_so_pay($c, $c->a, 'seed_money', '100000.00', [], false);

    $p = bn_call('cycle_payout_preview', $c->chair, ['groupId' => $c->groupId], [], 200, 'preview');
    bn_assert_same(1, $p['summary']['pendingPayments'], 'preview counts the pending payment');
    bn_assert_same(false, $p['summary']['canSettle'], 'cannot settle while pending');
    $before = bn_so_snapshot($c);
    $env = bn_call('cycle_settle', $c->chair, [], ['groupId' => $c->groupId, 'confirm' => true], 409, 'settle while pending');
    bn_assert_true(strpos((string) ($env['error'] ?? ''), 'awaiting approval') !== false, 'pending message');
    bn_assert_same($before, bn_so_snapshot($c), 'nothing written while pending');

    bn_call('approve_payment', $c->chair, [], ['paymentId' => $pending], 200, 'approve the pending seed');
    bn_call('cycle_settle', $c->chair, [], ['groupId' => $c->groupId, 'confirm' => true], 201, 'settle once approved');
    bn_assert_same(2, count(bn_rows('SELECT payoutId FROM cycle_payouts WHERE groupId = :g', [':g' => $c->groupId])),
        'two payout rows');
    bn_so_cash($c, 0, 'after all savings went back');
});

bn_test('shareout_e_resigned_principal_only_with_loan_and_d6_rounding', function () {
    $c = bn_so_group('Share-out E', ['exitPayoutPolicy' => 'principal_only']);
    $c->a = bn_fixture_member($c->groupId, 'member', 'A borrower');
    $c->r = bn_fixture_member($c->groupId, 'member', 'R resigns owing');
    // Join order fixed: chair, then A, then R (D6: earliest joiner takes the odd tambala).
    bn_set_member_joined($c->groupId, $c->chair, date('Y-m-d H:i:s', strtotime('-3 days')));
    bn_set_member_joined($c->groupId, $c->a, date('Y-m-d H:i:s', strtotime('-2 days')));
    bn_set_member_joined($c->groupId, $c->r, date('Y-m-d H:i:s', strtotime('-1 day')));
    $aSeed = bn_so_pay($c, $c->a, 'seed_money', '100000.00');
    bn_so_pay($c, $c->r, 'seed_money', '100000.00');
    $c->loanA = bn_so_loan($c, $c->a, '50000', []);
    $c->loanR = bn_so_loan($c, $c->r, '20000', []);
    bn_so_contribution_penalty($c, $c->a, $aSeed, '1000.01');
    bn_call('lifecycle_record_exit', $c->chair, [], ['groupId' => $c->groupId, 'uid' => $c->r,
        'reason' => 'resigned'], 200, 'resign R owing');
    bn_so_cash($c, 13100001, 'before');

    $p = bn_call('cycle_payout_preview', $c->chair, ['groupId' => $c->groupId], [], 200, 'preview');
    $r = bn_so_row($p, $c->r);
    bn_assert_same('principal_only', $r['exitPayoutPolicy'], 'R policy');
    bn_assert_same('100000.00', $r['payoutAmount'], 'R gross = savings only');
    bn_assert_same('23000.00', $r['loanBalance'], 'R owes 20,000 + 3,000');
    bn_assert_same('23000.00', $r['loanOffset'], 'R partial offset (covers it here)');
    bn_assert_same('77000.00', $r['netPayout'], 'R net');
    bn_assert_same('0.00', $r['interestClearedAtShareOut'], 'R interest is not pooled (C9)');
    $a = bn_so_row($p, $c->a);
    bn_assert_same('3750.00', $a['interestRefund'], 'A: 7,500 cleared interest / 2 sharers');
    bn_assert_same('500.00', $a['penaltyShare'], 'A: penalty share');
    bn_assert_same('104250.00', $a['payoutAmount'], 'A gross');
    bn_assert_same('57500.00', $a['loanOffset'], 'A cleared in full');
    bn_assert_same('46750.00', $a['netPayout'], 'A net');
    $ch = bn_so_row($p, $c->chair);
    bn_assert_same('500.01', $ch['penaltyShare'], 'D6: earliest joiner takes the odd tambala');
    bn_assert_same('4250.01', $ch['payoutAmount'], 'chair gross');
    $s = $p['summary'];
    bn_assert_same('7500.00', $s['groupInterestPool'], 'pool = A cleared interest only');
    bn_assert_same('1000.01', $s['groupPenaltyPool'], 'penalty pool');
    bn_assert_same('1000.01', $s['distributedPenalties'], 'penalty pool paid in full');
    bn_assert_same('131000.01', $s['heldNow'], 'held now');
    bn_assert_same('128000.01', $s['toPayOut'], 'to pay out');
    bn_assert_same('3000.00', $s['leftAfter'], 'left after = R interest kept by the group');
    // Reviewer LATER (run b): R's exit-offset interest is not pooled (C9 keeps
    // ExitCycleTest's resigned offsets unchanged) but is now REPORTED as kept.
    bn_assert_same('3000.00', $s['keptByGroup']['exitOffsetCharges'], 'R offset interest reported as kept');
    $keptMinor = 0;
    foreach ($s['keptByGroup'] as $v) {
        $keptMinor += money_to_minor($v);
    }
    bn_assert_same('3000.00', money_from_minor($keptMinor), 'here every kept line adds up to left after');
    bn_assert_same(true, $s['canSettle'], 'can settle');

    bn_call('cycle_settle', $c->chair, [], ['groupId' => $c->groupId, 'confirm' => true], 201, 'settle');
    foreach ([$c->loanA, $c->loanR] as $loanId) {
        $l = bn_row('SELECT status, remainingBalance FROM loans WHERE loanId = :l', [':l' => $loanId]);
        bn_assert_same('completed', $l['status'], 'loan completed');
        bn_assert_same('0.00', $l['remainingBalance'], 'loan balance 0');
    }
    $ro = bn_rows("SELECT amount, interestPortion, notes FROM loan_payments WHERE loanId = :l AND status = 'approved'",
        [':l' => $c->loanR]);
    bn_assert_same(1, count($ro), 'one R offset row');
    bn_assert_same('23000.00', $ro[0]['amount'], 'R offset amount');
    bn_assert_true(strpos((string) $ro[0]['notes'], 'Offset from exit payout') === 0, 'R keeps the exit-offset note');
    $rowR = bn_row('SELECT payoutAmount, loanOffsetAmount, memberStatus FROM cycle_payouts WHERE groupId = :g AND uid = :u',
        [':g' => $c->groupId, ':u' => $c->r]);
    bn_assert_same('resigned', $rowR['memberStatus'], 'R memberStatus');
    bn_assert_same('100000.00', $rowR['payoutAmount'], 'R gross stored');
    bn_assert_same('23000.00', $rowR['loanOffsetAmount'], 'R offset stored');
    $list = bn_call('cycle_payouts_list', $c->chair, ['groupId' => $c->groupId], [], 200, 'settled record');
    bn_assert_same(true, $list['summary']['balances'], 'settled record balances');
    bn_so_cash($c, 300000, 'after');
});

/* ---- Cash sufficiency (C1 b): a written-off loan's money is gone ----
   A saves 100,000 (capital back); a DEFAULTED 50,000 loan (money lent, never
   repaid, not cleared at share-out) leaves 50,000 in hand against a 100,000
   payout. Preview: not sufficient; settle 409, nothing written. */
bn_test('shareout_cash_refused_when_the_group_holds_too_little', function () {
    $c = bn_so_group('Share-out cash', []);
    $c->a = bn_fixture_member($c->groupId, 'member', 'A saver');
    bn_so_pay($c, $c->a, 'seed_money', '100000.00');
    bn_fixture_loan_row($c->groupId, $c->a, ['status' => 'defaulted', 'principalAmount' => '50000.00',
        'approvedAmount' => '50000.00', 'totalRepayment' => '50000.00', 'remainingBalance' => '0.00']);
    bn_so_cash($c, 5000000, 'with the written-off loan');

    $p = bn_call('cycle_payout_preview', $c->chair, ['groupId' => $c->groupId], [], 200, 'preview');
    $s = $p['summary'];
    bn_assert_same('50000.00', $s['heldNow'], 'held now');
    bn_assert_same('100000.00', $s['toPayOut'], 'to pay out');
    bn_assert_same('-50000.00', $s['leftAfter'], 'left after is negative');
    bn_assert_same(false, $s['cashSufficient'], 'not sufficient');
    bn_assert_same(false, $s['canSettle'], 'cannot settle');
    bn_assert_same(null, bn_so_row($p, $c->a)['loanBalance'], 'a defaulted loan is not cleared');

    $before = bn_so_snapshot($c);
    $env = bn_call('cycle_settle', $c->chair, [], ['groupId' => $c->groupId, 'confirm' => true], 409, 'settle refused');
    bn_assert_same('The group holds 50000.00 but the share-out would pay out 100000.00; the cycle cannot be settled.',
        $env['error'] ?? null, 'cash refusal message');
    bn_assert_same($before, bn_so_snapshot($c), 'nothing written');
    bn_so_cash($c, 5000000, 'after the refused settle');
});

/* ---- Scenario D: cycle.pool (D4) ----
   Chair, an admin, M1 (open loan 50,000 -> 7,500 interest), M2. Seeds
   100,000 for admin, M1, M2. Pool 7,500 over 4 sharers = 1,875 each. */
$bnSoD = new stdClass();

function bn_so_ctx_d(stdClass $c): stdClass
{
    if (isset($c->groupId)) {
        return $c;
    }
    $g = bn_so_group('Share-out D', []);
    foreach (get_object_vars($g) as $k => $v) {
        $c->$k = $v;
    }
    $c->admin = bn_fixture_member($c->groupId, 'admin', 'D admin');
    $c->m1 = bn_fixture_member($c->groupId, 'member', 'D M1 borrower');
    $c->m2 = bn_fixture_member($c->groupId, 'member', 'D M2 saver');
    foreach ([$c->admin, $c->m1, $c->m2] as $uid) {
        bn_so_pay($c, $uid, 'seed_money', '100000.00');
    }
    $c->loan = bn_so_loan($c, $c->m1, '50000', []);
    return $c;
}

bn_test('shareout_d_pool_matches_the_preview_and_shows_only_my_line', function () use ($bnSoD) {
    $c = bn_so_ctx_d($bnSoD);
    $p = bn_call('cycle_payout_preview', $c->chair, ['groupId' => $c->groupId], [], 200, 'preview');
    $s = $p['summary'];
    foreach ([$c->chair, $c->admin, $c->m1, $c->m2] as $uid) {
        $pool = bn_call('cycle_pool', $uid, ['groupId' => $c->groupId], [], 200, 'pool');
        $row = bn_so_row($p, $uid);
        $me = $pool['me'];
        bn_assert_same($row['totalContributed'], $me['savings'], 'own savings = preview');
        bn_assert_same($row['capitalReturn'], $me['savingsBack'], 'savings back = preview');
        bn_assert_same($row['interestRefund'], $me['interestShare'], 'interest share = preview');
        bn_assert_same($row['penaltyShare'], $me['penaltyShare'], 'penalty share = preview');
        bn_assert_same($row['payoutAmount'], $me['grossPayout'], 'gross = preview');
        bn_assert_same($row['loanBalance'] ?? '0.00', $me['outstandingLoan'], 'own loan = preview');
        bn_assert_same($row['netPayout'], $me['wouldReceive'], 'would receive = preview net');
        bn_assert_same($s['groupInterestPool'], $pool['pool']['interestPool'], 'interest pool = preview');
        bn_assert_same($s['interestPaidInCycle'], $pool['pool']['interestReceived'], 'interest received = preview');
        bn_assert_same($s['interestClearedAtShareOut'], $pool['pool']['interestOnOpenLoans'], 'open-loan interest = preview');
        bn_assert_same($s['groupPenaltyPool'], $pool['pool']['penaltyPool'], 'penalty pool = preview');
        bn_assert_same($s['keptByGroup']['serviceFees'], $pool['pool']['serviceFeesKept'], 'fees kept = preview');
        bn_assert_same(money_from_minor(money_to_minor($s['groupInterestPool']) + money_to_minor($s['distributedPenalties'])),
            $pool['pool']['dividendPool'], 'dividend pool = interest + shared penalties');
        // Nobody else's uid in the response.
        $json = json_encode($pool);
        foreach ([$c->chair, $c->admin, $c->m1, $c->m2] as $other) {
            if ($other !== $uid) {
                bn_assert_true(strpos($json, $other) === false, 'no other member uid in the pool response');
            }
        }
    }
    $pool = bn_call('cycle_pool', $c->m1, ['groupId' => $c->groupId], [], 200, 'pool M1');
    bn_assert_same('7500.00', $pool['pool']['interestPool'], 'pool counts M1 open-loan interest');
    bn_assert_same('0.00', $pool['pool']['interestReceived'], 'nothing received yet');
    bn_assert_same(4, $pool['pool']['sharers'], 'four sharers');
    bn_assert_same('1875.00', $pool['pool']['equalShare'], 'equal share');
    bn_assert_same('57500.00', $pool['me']['outstandingLoan'], 'M1 own loan');
    bn_assert_same('44375.00', $pool['me']['wouldReceive'], 'M1: 100,000 + 1,875 - 57,500');

    $stranger = bn_fixture_user('D stranger');
    bn_call('cycle_pool', $stranger, ['groupId' => $c->groupId], [], 403, 'non-member');
});

bn_test('shareout_d_switch_off_hides_the_pool_from_members_only', function () use ($bnSoD) {
    $c = bn_so_ctx_d($bnSoD);
    bn_assert_same(1, (int) bn_row('SELECT showDividendPool FROM group_rules WHERE groupId = :g',
        [':g' => $c->groupId])['showDividendPool'], 'shown by default');
    bn_call('update_rules', $c->admin, [], ['groupId' => $c->groupId, 'showDividendPool' => false], 403,
        'an admin cannot flip the switch');
    bn_call('update_rules', $c->m2, [], ['groupId' => $c->groupId, 'showDividendPool' => false], 403,
        'a member cannot flip the switch');
    bn_call('update_rules', $c->chair, [], ['groupId' => $c->groupId, 'showDividendPool' => 'maybe'], 422, 'not a boolean');
    bn_call('update_rules', $c->chair, [], ['groupId' => $c->groupId, 'showDividendPool' => false], 200, 'senior admin hides it');
    $r = bn_call('get_rules', $c->chair, ['groupId' => $c->groupId], [], 200, 'rules.get');
    bn_assert_same(0, (int) $r['showDividendPool'], 'stored 0');

    $env = bn_call('cycle_pool', $c->m2, ['groupId' => $c->groupId], [], 403, 'member while hidden');
    bn_assert_same('The dividend pool is hidden by your group admin.', $env['error'] ?? null, 'hidden message');
    foreach ([$c->chair, $c->admin] as $uid) {
        $pool = bn_call('cycle_pool', $uid, ['groupId' => $c->groupId], [], 200, 'admin while hidden');
        bn_assert_same(false, $pool['showDividendPool'], 'admin sees the switch is off');
    }
    bn_call('update_rules', $c->chair, [], ['groupId' => $c->groupId, 'showDividendPool' => true], 200, 'shown again');
    bn_call('cycle_pool', $c->m2, ['groupId' => $c->groupId], [], 200, 'member once shown');
});

/* ---- D8: manual payout adjustments ----
   Chair, A, B, C, an admin (joined in that order), seeds 100,000 each; C has
   an open 50,000 loan (57,500 cleared). Pool 7,500 / 5 sharers = 1,500:
   gross 101,500 each, total 507,500; held 450,000 = total net. */
$bnSoE8 = new stdClass();

function bn_so_ctx_d8(stdClass $c): stdClass
{
    if (isset($c->groupId)) {
        return $c;
    }
    $g = bn_so_group('Share-out D8', []);
    foreach (get_object_vars($g) as $k => $v) {
        $c->$k = $v;
    }
    $c->a = bn_fixture_member($c->groupId, 'member', 'D8 A');
    $c->b = bn_fixture_member($c->groupId, 'member', 'D8 B');
    $c->c = bn_fixture_member($c->groupId, 'member', 'D8 C borrower');
    $c->admin = bn_fixture_member($c->groupId, 'admin', 'D8 admin');
    foreach ([$c->chair => 6, $c->a => 5, $c->b => 4, $c->c => 3, $c->admin => 2] as $uid => $days) {
        bn_set_member_joined($c->groupId, $uid, date('Y-m-d H:i:s', strtotime("-{$days} days")));
        bn_so_pay($c, $uid, 'seed_money', '100000.00');
    }
    $c->loan = bn_so_loan($c, $c->c, '50000', []);
    return $c;
}

function bn_so_adjust(stdClass $c, array $adjustments, int $expect, string $label, ?string $uid = null): array
{
    return bn_call('cycle_payout_adjust_preview', $uid ?? $c->chair, [],
        ['groupId' => $c->groupId, 'adjustments' => $adjustments], $expect, $label);
}

/** Sum of the gross column, in minor units. */
function bn_so_gross_sum(array $preview): int
{
    $sum = 0;
    foreach ($preview['members'] as $m) {
        $sum += money_to_minor($m['payoutAmount']);
    }
    return $sum;
}

bn_test('shareout_d8_one_member_up_others_down_equally_total_unchanged', function () use ($bnSoE8) {
    $c = bn_so_ctx_d8($bnSoE8);
    $base = bn_call('cycle_payout_preview', $c->chair, ['groupId' => $c->groupId], [], 200, 'plain preview');
    bn_assert_same('101500.00', bn_so_row($base, $c->a)['payoutAmount'], 'A gross: 100,000 + 7,500 / 5');
    bn_assert_same('507500.00', $base['summary']['totalPayout'], 'total gross');
    bn_assert_same(null, bn_so_row($base, $c->a)['payoutComputed'], 'no adjustment: payoutComputed null');

    // A up to 110,000.01: difference -8,500.01 over chair, B, C, admin (4).
    // floor(-850001 / 4) = -212501, remainder 3 -> chair, B, C (earliest) +1.
    $p = bn_so_adjust($c, [['uid' => $c->a, 'amount' => '110000.01', 'reason' => '[TEST] committee bonus']], 200, 'adjust A');
    $a = bn_so_row($p, $c->a);
    bn_assert_same('110000.01', $a['payoutAmount'], 'A pinned');
    bn_assert_same(true, $a['adjusted'], 'A adjusted');
    bn_assert_same('[TEST] committee bonus', $a['adjustmentReason'], 'A reason');
    bn_assert_same('99375.00', bn_so_row($p, $c->chair)['payoutAmount'], 'chair: -2,125.00');
    bn_assert_same('99375.00', bn_so_row($p, $c->b)['payoutAmount'], 'B: -2,125.00');
    bn_assert_same('99375.00', bn_so_row($p, $c->c)['payoutAmount'], 'C: -2,125.00');
    bn_assert_same('41875.00', bn_so_row($p, $c->c)['netPayout'], 'C net = 99,375 - 57,500');
    bn_assert_same('99374.99', bn_so_row($p, $c->admin)['payoutAmount'], 'admin (latest joiner): -2,125.01');
    bn_assert_same(null, bn_so_row($p, $c->b)['adjustmentReason'], 'no reason on an unpinned row');
    foreach ($p['members'] as $m) {
        bn_assert_same(bn_so_row($base, $m['uid'])['payoutAmount'], $m['payoutComputed'], 'computed gross on every row');
    }
    bn_assert_same(50750000, bn_so_gross_sum($p), 'group total unchanged to the tambala');
    bn_assert_same('507500.00', $p['summary']['totalPayout'], 'summary total unchanged');
    bn_assert_same('450000.00', $p['summary']['totalNetPayout'], 'net total unchanged');
    bn_assert_same(true, $p['summary']['adjusted'], 'adjusted flag');
    bn_assert_same(true, $p['summary']['balances'], 'balances');
    bn_assert_same(0, count(bn_rows('SELECT payoutId FROM cycle_payouts WHERE groupId = :g', [':g' => $c->groupId])),
        'a preview writes nothing');
});

bn_test('shareout_d8_two_members_adjusted', function () use ($bnSoE8) {
    $c = bn_so_ctx_d8($bnSoE8);
    // A 100,000.00 (-1,500), B 105,000.00 (+3,500): difference -2,000 over
    // chair, C, admin = -666.67 / -666.67 / -666.66 (floor -66667, remainder 1).
    $p = bn_so_adjust($c, [
        ['uid' => $c->a, 'amount' => '100000', 'reason' => '[TEST] left early'],
        ['uid' => $c->b, 'amount' => '105000.00', 'reason' => '[TEST] extra duty'],
    ], 200, 'adjust A and B');
    bn_assert_same('100000.00', bn_so_row($p, $c->a)['payoutAmount'], 'A');
    bn_assert_same('105000.00', bn_so_row($p, $c->b)['payoutAmount'], 'B');
    bn_assert_same('100833.34', bn_so_row($p, $c->chair)['payoutAmount'], 'chair takes the odd tambala');
    bn_assert_same('100833.33', bn_so_row($p, $c->c)['payoutAmount'], 'C');
    bn_assert_same('100833.33', bn_so_row($p, $c->admin)['payoutAmount'], 'admin');
    bn_assert_same(50750000, bn_so_gross_sum($p), 'total unchanged');
});

bn_test('shareout_d8_refusals_change_nothing', function () use ($bnSoE8) {
    $c = bn_so_ctx_d8($bnSoE8);
    $before = bn_so_snapshot($c);
    $env = bn_so_adjust($c, [['uid' => $c->c, 'amount' => '57499.99', 'reason' => '[TEST] x']], 422, 'C below own loan');
    bn_assert_true(strpos((string) ($env['error'] ?? ''), 'below the loan balance cleared from it') !== false,
        'below-balance message (' . ($env['error'] ?? '') . ')');
    // A at 280,000 pushes the others down by 44,625 each: C 56,875 < 57,500.
    bn_so_adjust($c, [['uid' => $c->a, 'amount' => '280000.00', 'reason' => '[TEST] x']], 422, 'spread pushes C below its loan');
    bn_so_adjust($c, [['uid' => $c->a, 'amount' => '-5.00', 'reason' => '[TEST] x']], 422, 'negative amount');
    bn_so_adjust($c, [['uid' => $c->a, 'amount' => '1.234', 'reason' => '[TEST] x']], 422, 'three decimals');
    bn_so_adjust($c, [['uid' => $c->a, 'amount' => '100.00', 'reason' => '  ']], 422, 'missing reason');
    bn_so_adjust($c, [['uid' => $c->a, 'amount' => '100.00', 'reason' => 'a'],
        ['uid' => $c->a, 'amount' => '101.00', 'reason' => 'b']], 422, 'same member twice');
    $all = [];
    foreach ([$c->chair, $c->a, $c->b, $c->c, $c->admin] as $uid) {
        $all[] = ['uid' => $uid, 'amount' => '101500.00', 'reason' => '[TEST] all'];
    }
    bn_so_adjust($c, $all, 422, 'every member pinned');
    bn_so_adjust($c, [['uid' => bn_fixture_user('D8 stranger'), 'amount' => '1.00', 'reason' => 'x']], 422, 'not in the share-out');
    bn_so_adjust($c, [['uid' => $c->a, 'amount' => '100.00', 'reason' => 'x']], 403, 'an admin cannot adjust', $c->admin);
    bn_call('cycle_settle', $c->chair, [], ['groupId' => $c->groupId, 'confirm' => true,
        'adjustments' => [['uid' => $c->c, 'amount' => '1.00', 'reason' => '[TEST] x']]], 422, 'settle refuses the same');
    bn_assert_same($before, bn_so_snapshot($c), 'nothing written by any refusal');
});

bn_test('shareout_d8_settle_writes_exactly_the_previewed_figures_and_an_audit_row', function () use ($bnSoE8) {
    $c = bn_so_ctx_d8($bnSoE8);
    $adj = [['uid' => $c->a, 'amount' => '110000.01', 'reason' => '[TEST] committee bonus']];
    $p = bn_so_adjust($c, $adj, 200, 'preview');
    bn_call('cycle_settle', $c->chair, [], ['groupId' => $c->groupId, 'confirm' => true, 'adjustments' => $adj], 201, 'settle');

    $rows = bn_rows("SELECT uid, payoutAmount, loanOffsetAmount, payoutComputed, adjustmentReason, payoutWithheld "
        . "FROM cycle_payouts WHERE groupId = :g AND status = 'settled'", [':g' => $c->groupId]);
    bn_assert_same(5, count($rows), 'five payout rows');
    foreach ($rows as $row) {
        $pr = bn_so_row($p, $row['uid']);
        bn_assert_same($pr['payoutAmount'], $row['payoutAmount'], 'stored gross = previewed');
        bn_assert_same($pr['netPayout'], money_from_minor(money_to_minor($row['payoutAmount'])
            - ($row['loanOffsetAmount'] === null ? 0 : money_to_minor($row['loanOffsetAmount']))), 'stored net = previewed');
        bn_assert_same($pr['payoutComputed'], $row['payoutComputed'], 'payoutComputed stored');
        bn_assert_same($pr['adjustmentReason'], $row['adjustmentReason'], 'reason stored');
        bn_assert_same('0.00', $row['payoutWithheld'], 'an adjustment withholds nothing');
    }
    $audit = bn_rows("SELECT performedBy, performedByRole, changesAfterJson FROM audit_logs WHERE groupId = :g "
        . "AND action = 'cycle.payout.adjust'", [':g' => $c->groupId]);
    bn_assert_same(1, count($audit), 'one audit row');
    bn_assert_same($c->chair, $audit[0]['performedBy'], 'audit: who');
    bn_assert_same('senior_admin', $audit[0]['performedByRole'], 'audit: role');
    // MySQL's JSON type reorders object keys: compare key-sorted.
    $lines = json_decode((string) $audit[0]['changesAfterJson'], true)['adjustments'] ?? [];
    foreach ($lines as $i => $line) {
        ksort($line);
        $lines[$i] = $line;
    }
    bn_assert_same([['adjusted' => '110000.01', 'computed' => '101500.00', 'reason' => '[TEST] committee bonus',
        'uid' => $c->a]], $lines, 'audit: every adjustment');

    $list = bn_call('cycle_payouts_list', $c->chair, ['groupId' => $c->groupId], [], 200, 'settled record');
    bn_assert_same(true, $list['summary']['balances'], 'settled record balances');
    bn_assert_same('450000.00', $list['summary']['totalNetPayout'], 'settled net');
    bn_so_cash($c, 0, 'after the adjusted share-out');
    bn_assert_same('completed', bn_row('SELECT status FROM loans WHERE loanId = :l', [':l' => $c->loan])['status'],
        'C loan cleared');
});

/* ---- Final review fix 1: an estate paid this cycle is never paid twice ----
   split_equally, penalties shared, capital back. Chair, A, B, D seed 100,000
   each. A and D each borrow 100,000 for 1 month and repay 115,000 (15,000
   interest each); B's 40,000 loan is open (46,000: 6,000 interest cleared at
   share-out). Contribution penalties paid: A 2,000, D 4,000. D dies; the
   estate is priced on the pools as they stand (lifecycle path: paid interest
   30,000 / 4 = 7,500; contribution penalties are not in that path, so 0):
   107,500 = 100,000 + 7,500.
   Cycle end, survivors chair/A/B:
     interest pool = 15,000 (A) + 6,000 (B cleared) + 15,000 (D paid) - 7,500
                   = 28,500 -> 9,500 each  (old code: 21,000; subtract-only: 13,500)
     penalty pool  = 2,000 (A) + 4,000 (D) - 0 = 6,000 -> 2,000 each
     gross 111,500 each; B net 65,500; total net 288,500
   Profit received 30,000 + 6,000 + 6,000 = 42,000 = paid 7,500 + 28,500 + 6,000.
   Cash held 636,000 in - 240,000 lent - 107,500 estate = 288,500 = net: left 0. */
bn_test('shareout_estate_profit_share_comes_off_the_cycle_end_pools', function () {
    $c = bn_so_group('Share-out estate', ['shareOutInterestMethod' => 'split_equally', 'shareOutPenalties' => 1,
        'shareOutReturnsCapital' => 1]);
    $c->a = bn_fixture_member($c->groupId, 'member', 'A repaid');
    $c->b = bn_fixture_member($c->groupId, 'member', 'B open loan');
    $c->d = bn_fixture_member($c->groupId, 'member', 'D deceased');
    $seeds = [];
    foreach ([$c->chair, $c->a, $c->b, $c->d] as $uid) {
        $seeds[$uid] = bn_so_pay($c, $uid, 'seed_money', '100000.00');
    }
    bn_so_loan($c, $c->a, '100000', ['115000.00']);
    bn_so_loan($c, $c->d, '100000', ['115000.00']);
    $loanB = bn_so_loan($c, $c->b, '40000', []);
    bn_so_contribution_penalty($c, $c->a, $seeds[$c->a], '2000.00');
    bn_so_contribution_penalty($c, $c->d, $seeds[$c->d], '4000.00');

    bn_call('lifecycle_record_exit', $c->chair, [], ['groupId' => $c->groupId, 'uid' => $c->d,
        'reason' => 'deceased', 'paidTo' => '[TEST] next of kin'], 200, 'record death');
    $s = bn_call('lifecycle_settle_estate', $c->chair, [], ['groupId' => $c->groupId, 'uid' => $c->d,
        'confirmAmount' => '107500.00'], 200, 'estate: 100,000 savings + 7,500 interest share (unchanged)');
    bn_assert_same('107500.00', $s['paidOut'], 'estate payout unchanged');
    $m = bn_row('SELECT exitSettledAmount, exitInterestShare, exitPenaltyShare FROM members WHERE groupId = :g AND uid = :u',
        [':g' => $c->groupId, ':u' => $c->d]);
    bn_assert_same('107500.00', $m['exitSettledAmount'], 'estate stored');
    bn_assert_same('7500.00', $m['exitInterestShare'], 'estate interest share stored');
    bn_assert_same('0.00', $m['exitPenaltyShare'], 'estate penalty share stored');
    bn_so_cash($c, 28850000, 'after the estate');

    $p = bn_call('cycle_payout_preview', $c->chair, ['groupId' => $c->groupId], [], 200, 'preview');
    bn_assert_same(3, count($p['members']), 'survivors only');
    foreach ([$c->chair, $c->a, $c->b] as $uid) {
        $r = bn_so_row($p, $uid);
        bn_assert_same('9500.00', $r['interestRefund'], 'interest share (36,000 received - 7,500 already paid) / 3');
        bn_assert_same('2000.00', $r['penaltyShare'], 'penalty share 6,000 / 3 (D\'s 4,000 included)');
        bn_assert_same('111500.00', $r['payoutAmount'], 'gross');
    }
    bn_assert_same('65500.00', bn_so_row($p, $c->b)['netPayout'], 'B net = 111,500 - 46,000');
    $sum = $p['summary'];
    bn_assert_same('28500.00', $sum['groupInterestPool'], 'pool reduced by exactly the estate share');
    bn_assert_same('6000.00', $sum['groupPenaltyPool'], 'penalty pool');
    bn_assert_same('15000.00', $sum['estatesPaidThisCycle']['interestTheyPaid'], 'D interest joins the pool');
    bn_assert_same('4000.00', $sum['estatesPaidThisCycle']['penaltiesTheyPaid'], 'D penalties join the pool');
    bn_assert_same('7500.00', $sum['estatesPaidThisCycle']['interestShareAlreadyPaid'], 'estate share leaves the pool');
    bn_assert_same('0.00', $sum['estatesPaidThisCycle']['penaltyShareAlreadyPaid'], 'no penalty share was paid');
    // Every tambala of profit received is paid exactly once.
    $profitPaid = money_to_minor($sum['groupInterestPool']) + money_to_minor($sum['distributedPenalties'])
        + money_to_minor($m['exitInterestShare']) + money_to_minor($m['exitPenaltyShare']);
    bn_assert_same('42000.00', money_from_minor($profitPaid), 'profit paid = profit received 42,000');
    bn_assert_same('288500.00', $sum['heldNow'], 'held now');
    bn_assert_same('288500.00', $sum['toPayOut'], 'to pay out');
    bn_assert_same('0.00', $sum['leftAfter'], 'left after');
    $keptMinor = 0;
    foreach ($sum['keptByGroup'] as $v) {
        $keptMinor += money_to_minor($v);
    }
    bn_assert_same($sum['leftAfter'], money_from_minor($keptMinor), 'kept lines add up to left after');
    bn_assert_same(true, $sum['balances'], 'balances');
    bn_assert_same(true, $sum['canSettle'], 'can settle');

    // An estate settled without its stored split is refused, never guessed.
    $set = bn_pdo()->prepare('UPDATE members SET exitInterestShare = :v WHERE groupId = :g AND uid = :u');
    $set->execute([':v' => null, ':g' => $c->groupId, ':u' => $c->d]);
    try {
        $env = bn_call('cycle_payout_preview', $c->chair, ['groupId' => $c->groupId], [], 501, 'unrecorded estate split');
        bn_assert_true(strpos((string) ($env['error'] ?? ''), 'before its interest and penalty shares were recorded') !== false,
            'refusal names the estate (' . ($env['error'] ?? '') . ')');
    } finally {
        $set->execute([':v' => '7500.00', ':g' => $c->groupId, ':u' => $c->d]);
    }

    bn_call('cycle_settle', $c->chair, [], ['groupId' => $c->groupId, 'confirm' => true], 201, 'settle');
    $rows = bn_rows("SELECT uid, payoutAmount, groupInterestPool FROM cycle_payouts WHERE groupId = :g AND status = 'settled'",
        [':g' => $c->groupId]);
    bn_assert_same(3, count($rows), 'three payout rows, none for the estate');
    foreach ($rows as $row) {
        bn_assert_same('111500.00', $row['payoutAmount'], 'stored gross');
        bn_assert_same('28500.00', $row['groupInterestPool'], 'stored pool');
    }
    bn_assert_same('completed', bn_row('SELECT status FROM loans WHERE loanId = :l', [':l' => $loanB])['status'], 'B cleared');
    $list = bn_call('cycle_payouts_list', $c->chair, ['groupId' => $c->groupId], [], 200, 'settled record');
    bn_assert_same(true, $list['summary']['balances'], 'settled record balances');
    bn_so_cash($c, 0, 'after the share-out');
});

/* A resigned principal_plus_share member is NOT paid mid-cycle (lifecycle.exit
   moves no money): they share once, at cycle end, and nothing is deducted.
   Chair, A, R seed 100,000; R borrows 100,000 and repays 115,000; split
   equally: 15,000 / 3 = 5,000 each; profit paid 15,000 = received. */
bn_test('shareout_resigned_principal_plus_share_shares_once_no_deduction', function () {
    $c = bn_so_group('Share-out plus share', ['shareOutInterestMethod' => 'split_equally',
        'exitPayoutPolicy' => 'principal_plus_share']);
    $c->a = bn_fixture_member($c->groupId, 'member', 'A saver');
    $c->r = bn_fixture_member($c->groupId, 'member', 'R resigns');
    foreach ([$c->chair, $c->a, $c->r] as $uid) {
        bn_so_pay($c, $uid, 'seed_money', '100000.00');
    }
    bn_so_loan($c, $c->r, '100000', ['115000.00']);
    bn_call('lifecycle_record_exit', $c->chair, [], ['groupId' => $c->groupId, 'uid' => $c->r,
        'reason' => 'resigned'], 200, 'resign R');
    $p = bn_call('cycle_payout_preview', $c->chair, ['groupId' => $c->groupId], [], 200, 'preview');
    foreach ([$c->chair, $c->a, $c->r] as $uid) {
        bn_assert_same('5000.00', bn_so_row($p, $uid)['interestRefund'], 'one equal share each');
        bn_assert_same('105000.00', bn_so_row($p, $uid)['payoutAmount'], 'gross');
    }
    bn_assert_same('15000.00', $p['summary']['groupInterestPool'], 'pool = interest received');
    bn_assert_same('0.00', $p['summary']['estatesPaidThisCycle']['interestShareAlreadyPaid'], 'nothing paid mid-cycle');
    bn_call('cycle_settle', $c->chair, [], ['groupId' => $c->groupId, 'confirm' => true], 201, 'settle');
    bn_so_cash($c, 0, 'after');
});

/* ---- Final review fix 2: cycle.pool after settle; equalShare by method ----
   refund_to_payer, capital back. Chair, M1 (open 50,000 -> 57,500), M2; seeds
   100,000 for M1 and M2. M1 gross 107,500 (own interest back, C5), net 50,000. */
bn_test('shareout_pool_after_settle_shows_the_settled_figures', function () {
    $c = bn_so_group('Share-out pool settled', ['shareOutInterestMethod' => 'refund_to_payer']);
    $c->m1 = bn_fixture_member($c->groupId, 'member', 'P M1 borrower');
    $c->m2 = bn_fixture_member($c->groupId, 'member', 'P M2 saver');
    foreach ([$c->m1, $c->m2] as $uid) {
        bn_so_pay($c, $uid, 'seed_money', '100000.00');
    }
    bn_so_loan($c, $c->m1, '50000', []);

    $pool = bn_call('cycle_pool', $c->m1, ['groupId' => $c->groupId], [], 200, 'pool before settle');
    bn_assert_same(false, $pool['settled'], 'not settled yet');
    bn_assert_same(null, $pool['pool']['equalShare'], 'no equal share under refund_to_payer');
    bn_assert_same('50000.00', $pool['me']['wouldReceive'], 'M1 would receive 107,500 - 57,500');

    bn_call('cycle_settle', $c->chair, [], ['groupId' => $c->groupId, 'confirm' => true], 201, 'settle');

    $pool = bn_call('cycle_pool', $c->m1, ['groupId' => $c->groupId], [], 200, 'pool after settle');
    bn_assert_same(true, $pool['settled'], 'settled');
    bn_assert_true(!array_key_exists('wouldReceive', $pool['me']), 'no fresh "would receive" after settle');
    bn_assert_same('107500.00', $pool['me']['grossPayout'], 'settled gross');
    bn_assert_same('57500.00', $pool['me']['loanCleared'], 'settled loan cleared');
    bn_assert_same('50000.00', $pool['me']['netPaid'], 'settled net, not the full gross');
    bn_assert_same('7500.00', $pool['pool']['interestPool'], 'settled interest pool');
    bn_assert_same('207500.00', $pool['pool']['totalPayout'], 'settled total gross');
    bn_assert_same('150000.00', $pool['pool']['totalNetPaid'], 'settled total net');
    bn_assert_same(null, $pool['pool']['equalShare'], 'no equal share after settle');
    $json = json_encode($pool);
    bn_assert_true(strpos($json, $c->m2) === false, 'no other member uid after settle');
});

/* ---- Two estates in one cycle; the estate-first refusals (decision 2026-12-07) ----
   split_equally, capital back, penalties shared. Chair, A, D1, D2 seed 100,000.
   A and D1 each borrow 100,000 and repay 115,000 (15,000 interest each); D2
   paid a 2,000 contribution penalty. Deaths dated yesterday (inside the cycle);
   D1's estate is settled before D2's death is recorded.
   D1's estate: 30,000 / 4 = 7,500 -> 107,500. D2's estate is priced with D1
   already out: 15,000 / 3 = 5,000 -> 105,000 (payouts NOT changed).
   Survivors chair, A: interest 15,000 + 15,000 (D1) + 0 (D2) - 12,500 = 17,500
   -> 8,750 each; penalties 2,000 -> 1,000 each; gross 109,750 each.
   Profit received 32,000 = paid 7,500 + 5,000 + 17,500 + 2,000.
   Cash 632,000 - 200,000 lent - 212,500 estates = 219,500 = net: left 0. */
$bnSoTwo = new stdClass();

function bn_so_ctx_two(stdClass $c): stdClass
{
    if (isset($c->groupId)) {
        return $c;
    }
    $g = bn_so_group('Share-out two estates', ['shareOutInterestMethod' => 'split_equally', 'shareOutPenalties' => 1,
        'shareOutReturnsCapital' => 1]);
    foreach (get_object_vars($g) as $k => $v) {
        $c->$k = $v;
    }
    $c->a = bn_fixture_member($c->groupId, 'member', 'A survivor');
    $c->d1 = bn_fixture_member($c->groupId, 'member', 'D1 first estate');
    $c->d2 = bn_fixture_member($c->groupId, 'member', 'D2 second estate');
    $seeds = [];
    foreach ([$c->chair, $c->a, $c->d1, $c->d2] as $uid) {
        $seeds[$uid] = bn_so_pay($c, $uid, 'seed_money', '100000.00');
    }
    bn_so_loan($c, $c->a, '100000', ['115000.00']);
    bn_so_loan($c, $c->d1, '100000', ['115000.00']);
    bn_so_contribution_penalty($c, $c->d2, $seeds[$c->d2], '2000.00');
    // D1 dies and is settled first; D2 dies after (D2 still in D1's pricing).
    bn_call('lifecycle_record_exit', $c->chair, [], ['groupId' => $c->groupId, 'uid' => $c->d1,
        'reason' => 'deceased', 'exitDate' => bn_day(-1)], 200, 'record D1 death');
    bn_call('lifecycle_settle_estate', $c->chair, [], ['groupId' => $c->groupId, 'uid' => $c->d1,
        'confirmAmount' => '107500.00'], 200, 'D1 estate 100,000 + 7,500');
    bn_call('lifecycle_record_exit', $c->chair, [], ['groupId' => $c->groupId, 'uid' => $c->d2,
        'reason' => 'deceased', 'exitDate' => bn_day(-1)], 200, 'record D2 death');
    $c->d2Name = (string) bn_row('SELECT fullName FROM members WHERE groupId = :g AND uid = :u',
        [':g' => $c->groupId, ':u' => $c->d2])['fullName'];
    return $c;
}

bn_test('shareout_settle_refused_while_an_estate_of_this_cycle_is_unsettled', function () use ($bnSoTwo) {
    $c = bn_so_ctx_two($bnSoTwo);
    $p = bn_call('cycle_payout_preview', $c->chair, ['groupId' => $c->groupId], [], 200, 'preview');
    bn_assert_same([['uid' => $c->d2, 'fullName' => $c->d2Name]], $p['summary']['unsettledEstates'], 'D2 listed as blocking');
    bn_assert_same(false, $p['summary']['canSettle'], 'cannot settle');
    $pool = bn_call('cycle_pool', $c->a, ['groupId' => $c->groupId], [], 200, 'pool');
    bn_assert_same([$c->d2Name], $pool['pool']['unsettledEstates'], 'pool shows the blocking estate by name');
    $before = bn_so_snapshot($c);
    $env = bn_call('cycle_settle', $c->chair, [], ['groupId' => $c->groupId, 'confirm' => true], 409, 'settle refused');
    bn_assert_same('Settle ' . $c->d2Name . '\'s estate first.', $env['error'] ?? null, 'refusal message');
    bn_assert_same($before, bn_so_snapshot($c), 'nothing written');
});

bn_test('shareout_two_estates_in_one_cycle_profit_paid_equals_profit_received', function () use ($bnSoTwo) {
    $c = bn_so_ctx_two($bnSoTwo);
    bn_call('lifecycle_settle_estate', $c->chair, [], ['groupId' => $c->groupId, 'uid' => $c->d2,
        'confirmAmount' => '105000.00'], 200, 'D2 estate 100,000 + 5,000 (priced with D1 out)');
    $p = bn_call('cycle_payout_preview', $c->chair, ['groupId' => $c->groupId], [], 200, 'preview');
    foreach ([$c->chair, $c->a] as $uid) {
        bn_assert_same('8750.00', bn_so_row($p, $uid)['interestRefund'], 'interest share');
        bn_assert_same('1000.00', bn_so_row($p, $uid)['penaltyShare'], 'penalty share');
        bn_assert_same('109750.00', bn_so_row($p, $uid)['payoutAmount'], 'gross');
    }
    $s = $p['summary'];
    bn_assert_same([], $s['unsettledEstates'], 'no blocking estate');
    bn_assert_same('17500.00', $s['groupInterestPool'], 'pool');
    $shares = bn_row('SELECT SUM(exitInterestShare) AS i, SUM(exitPenaltyShare) AS p FROM members WHERE groupId = :g',
        [':g' => $c->groupId]);
    $profitPaid = money_to_minor($s['groupInterestPool']) + money_to_minor($s['distributedPenalties'])
        + money_to_minor($shares['i']) + money_to_minor($shares['p']);
    bn_assert_same('32000.00', money_from_minor($profitPaid), 'profit paid (estates + survivors) = received 32,000');
    bn_assert_same(true, $s['balances'], 'gate balances');
    bn_assert_same('0.00', $s['leftAfter'], 'left after');
    bn_call('cycle_settle', $c->chair, [], ['groupId' => $c->groupId, 'confirm' => true], 201, 'settle');
    bn_so_cash($c, 0, 'after the share-out');
});

bn_test('lifecycle_estate_refused_once_its_cycle_is_shared_out', function () use ($bnSoTwo) {
    $c = bn_so_ctx_two($bnSoTwo);
    bn_assert_true(bn_rows("SELECT payoutId FROM cycle_payouts WHERE groupId = :g AND status = 'settled'",
        [':g' => $c->groupId]) !== [], 'cycle settled by the previous test');
    bn_call('lifecycle_record_exit', $c->chair, [], ['groupId' => $c->groupId, 'uid' => $c->a,
        'reason' => 'deceased', 'exitDate' => bn_day(-1)], 200, 'death recorded after the share-out');
    $before = bn_so_snapshot($c);
    $env = bn_call('lifecycle_settle_estate', $c->chair, [], ['groupId' => $c->groupId, 'uid' => $c->a,
        'confirmAmount' => '0.00'], 409, 'estate refused');
    bn_assert_true(strpos((string) ($env['error'] ?? ''), 'already been shared out') !== false,
        'refusal message (' . ($env['error'] ?? '') . ')');
    $m = bn_row('SELECT exitSettledAt, exitSettledAmount FROM members WHERE groupId = :g AND uid = :u',
        [':g' => $c->groupId, ':u' => $c->a]);
    bn_assert_same(null, $m['exitSettledAt'], 'estate not settled');
    bn_assert_same(null, $m['exitSettledAmount'], 'nothing paid');
    bn_assert_same($before, bn_so_snapshot($c), 'nothing written');
    bn_so_cash($c, 0, 'after the refused estate');
});

// Final review 2026-12-08: an estate is never paid while the deceased has a payment
// waiting for approval (it would sit in no one's capital, or change the stored share).
bn_test('lifecycle_estate_refused_while_the_deceased_has_a_pending_payment', function () {
    $c = bn_so_group('Share-out estate pending', []);
    $c->a = bn_fixture_member($c->groupId, 'member', 'A dies');
    // The deceased's seed money is recorded but NOT approved yet.
    $pending = bn_so_pay($c, $c->a, 'seed_money', '100000.00', [], false);
    bn_call('lifecycle_record_exit', $c->chair, [], ['groupId' => $c->groupId, 'uid' => $c->a,
        'reason' => 'deceased', 'exitDate' => bn_day(-1)], 200, 'death recorded');
    $before = bn_so_snapshot($c);
    $env = bn_call('lifecycle_settle_estate', $c->chair, [], ['groupId' => $c->groupId, 'uid' => $c->a,
        'confirmAmount' => '0.00'], 409, 'estate refused while pending');
    bn_assert_true(strpos((string) ($env['error'] ?? ''), 'waiting for approval') !== false,
        'refusal message (' . ($env['error'] ?? '') . ')');
    $m = bn_row('SELECT exitSettledAt FROM members WHERE groupId = :g AND uid = :u',
        [':g' => $c->groupId, ':u' => $c->a]);
    bn_assert_same(null, $m['exitSettledAt'], 'estate not settled');
    bn_assert_same($before, bn_so_snapshot($c), 'nothing written');

    bn_call('approve_payment', $c->chair, [], ['paymentId' => $pending], 200, 'approve the pending seed');
    $p = bn_call('lifecycle_settle_estate', $c->chair, [], ['groupId' => $c->groupId, 'uid' => $c->a,
        'confirmAmount' => '100000.00'], 200, 'estate after approval');
    bn_assert_same('100000.00', $p['paidOut'], 'paid out once nothing is pending');
    $m = bn_row('SELECT exitSettledAt, exitSettledAmount FROM members WHERE groupId = :g AND uid = :u',
        [':g' => $c->groupId, ':u' => $c->a]);
    bn_assert_true($m['exitSettledAt'] !== null, 'estate settled after approval');
    bn_assert_same('100000.00', (string) $m['exitSettledAmount'], 'family gets the approved seed');
});
