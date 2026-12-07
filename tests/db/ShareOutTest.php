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

/** Chair records (and, unless $approve is false, approves) a payment. */
function bn_so_pay(stdClass $c, string $uid, string $type, string $amount, array $extra = [], bool $approve = true): string
{
    $d = bn_call('record_payment', $c->chair, [], array_merge(['groupId' => $c->groupId, 'targetUid' => $uid,
        'paymentType' => $type, 'paymentMethod' => 'cash', 'amount' => $amount], $extra), 201, "record {$type} {$amount}");
    $pid = (string) $d['payment']['paymentId'];
    if ($approve) {
        bn_call('approve_payment', $c->chair, [], ['paymentId' => $pid], 200, "approve {$type} {$amount}");
    }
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
    bn_so_pay($c, $c->a, 'seed_money', '100000.00');
    // The chair's seed is recorded but NOT approved.
    $pending = bn_so_pay($c, $c->chair, 'seed_money', '100000.00', [], false);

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
