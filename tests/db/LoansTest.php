<?php
/**
 * P1-6: loans scenario, in-process on the test DB (plan P1-6 + 1B).
 *
 * Rules are set to 15/15/15 reduced balance BEFORE loans.request (rates are
 * copied onto the loan at request time). approvedAmount is omitted. Approval
 * always dates instalments in the future, so the late case moves the test
 * loan's schedule dueDate with a scoped UPDATE.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require_once __DIR__ . '/../lib/scenario.php';
require_once __DIR__ . '/../../api/lib/rollover.php';

$bnLoan = new stdClass();

function bn_loan_ctx(stdClass $c): stdClass
{
    if (isset($c->groupId)) {
        return $c;
    }
    $c->chair = bn_fixture_user('Loans chair');
    $c->groupId = bn_fixture_group($c->chair, 'Loans');
    bn_rules($c->groupId, [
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
        'monthlyContributionDayOfMonth' => null,
        'guarantorsRequired' => 0,
        'requireArrearsClearedBeforeLoan' => 0,
        'requirePenaltiesClearedBeforeLoan' => 0,
        'loanPenaltyEnabled' => 1,
        'loanPenaltyType' => 'fixed',
        'loanPenaltyPeriod' => 'day',
        'loanPenaltyDailyAmount' => '5000.00',
        'loanPenaltyGracePeriodDays' => 0,
        'contributionPenaltyEnabled' => 1,
        'contributionPenaltyDailyAmount' => '5000.00',
    ]);
    $c->borrower = bn_fixture_member($c->groupId, 'member', 'Borrower');
    return $c;
}

function bn_loan_row(string $loanId): array
{
    return bn_row('SELECT * FROM loans WHERE loanId = :l', [':l' => $loanId]) ?? [];
}

function bn_loan_schedule(string $loanId): array
{
    return bn_rows('SELECT * FROM loan_repayment_schedule WHERE loanId = :l ORDER BY month', [':l' => $loanId]);
}

/** Borrower records a repayment, chair approves it. Returns the record response. */
function bn_loan_repay(stdClass $c, string $loanId, string $amount): array
{
    $d = bn_call('record_repayment', $c->borrower, [], [
        'loanId' => $loanId, 'amount' => $amount, 'paymentMethod' => 'cash',
    ], 201, "record repayment {$amount}");
    bn_call('approve_repayment', $c->chair, [], ['paymentId' => $d['payment']['paymentId']], 200, "approve repayment {$amount}");
    return $d;
}

bn_test('loan_request_copies_15_15_15_and_is_pending', function () use ($bnLoan) {
    $c = bn_loan_ctx($bnLoan);
    // Edge: over the group's maximum loan, and over the maximum term.
    bn_call('request_loan', $c->borrower, [], ['groupId' => $c->groupId, 'principalAmount' => '1000000.01',
        'repaymentPeriod' => 2, 'purpose' => '[TEST]'], 422, 'over max amount');
    bn_call('request_loan', $c->borrower, [], ['groupId' => $c->groupId, 'principalAmount' => '400000',
        'repaymentPeriod' => 4, 'purpose' => '[TEST]'], 422, 'over max term');
    $d = bn_call('request_loan', $c->borrower, [], ['groupId' => $c->groupId, 'principalAmount' => '400000',
        'repaymentPeriod' => 2, 'purpose' => '[TEST] business'], 201, 'request');
    $c->loan1 = (string) $d['loan']['loanId'];
    $row = bn_loan_row($c->loan1);
    bn_assert_same('pending', $row['status'], 'status');
    bn_assert_same('400000.00', $row['principalAmount'], 'principal');
    bn_assert_same('15.00', $row['interestRateMonth1'], 'rate month 1');
    bn_assert_same('15.00', $row['interestRateMonth2'], 'rate month 2');
    bn_assert_same('0.00', $row['remainingBalance'], 'not priced before approval');
});

bn_test('loan_approve_schedule_equals_compute_loan_schedule', function () use ($bnLoan) {
    $c = bn_loan_ctx($bnLoan);
    bn_call('approve_loan', $c->borrower, [], ['loanId' => $c->loan1], 403, 'member approve');
    bn_call('approve_loan', $c->chair, [], ['loanId' => $c->loan1], 200, 'approve');
    $row = bn_loan_row($c->loan1);
    bn_assert_same('approved', $row['status'], 'status');
    bn_assert_same('400000.00', $row['approvedAmount'], 'approvedAmount (omitted = principal)');
    bn_assert_same('90000.00', $row['totalInterest'], 'total interest 60,000 + 30,000');
    bn_assert_same('490000.00', $row['totalRepayment'], 'total repayment');
    bn_assert_same('490000.00', $row['remainingBalance'], 'remaining');
    $expected = compute_loan_schedule('400000.00', 2, ['month1' => '15', 'month2' => '15', 'month3' => '15']);
    $rows = bn_loan_schedule($c->loan1);
    bn_assert_same(2, count($rows), 'schedule rows');
    foreach ($expected['schedule'] as $i => $e) {
        $m = $i + 1;
        bn_assert_same($e['principalDue'], $rows[$i]['principalDue'], "month {$m} principalDue");
        bn_assert_same($e['interestDue'], $rows[$i]['interestDue'], "month {$m} interestDue");
        bn_assert_same($e['totalDue'], $rows[$i]['totalDue'], "month {$m} totalDue");
        bn_assert_same($e['totalDue'], $rows[$i]['balance'], "month {$m} balance");
        bn_assert_true(substr((string) $rows[$i]['dueDate'], 0, 10) > date('Y-m-d'), "month {$m} due in the future");
    }
    bn_call('approve_loan', $c->chair, [], ['loanId' => $c->loan1], 409, 'second approve');
});

bn_test('loan_repayments_settle_to_zero', function () use ($bnLoan) {
    $c = bn_loan_ctx($bnLoan);
    $d = bn_loan_repay($c, $c->loan1, '260000.00');                 // month 1: 200,000 + 60,000
    bn_assert_same('0.00', $d['allocation']['penaltyPortion'], 'penalty portion');
    bn_assert_same('60000.00', $d['allocation']['interestPortion'], 'interest first');
    bn_assert_same('200000.00', $d['allocation']['principalPortion'], 'then principal');
    $rows = bn_loan_schedule($c->loan1);
    bn_assert_same('paid', $rows[0]['status'], 'month 1 status');
    bn_assert_same('0.00', $rows[0]['balance'], 'month 1 balance');
    $row = bn_loan_row($c->loan1);
    bn_assert_same('260000.00', $row['amountRepaid'], 'amountRepaid');
    bn_assert_same('230000.00', $row['remainingBalance'], 'remaining after month 1');

    // Edge: an overpayment is refused, never credited.
    bn_call('record_repayment', $c->borrower, [], ['loanId' => $c->loan1, 'amount' => '230000.01',
        'paymentMethod' => 'cash'], 422, 'overpayment');

    bn_loan_repay($c, $c->loan1, '230000.00');
    $row = bn_loan_row($c->loan1);
    bn_assert_same('0.00', $row['remainingBalance'], 'remainingBalance after the final repayment');
    bn_assert_same('completed', $row['status'], 'status');
    bn_assert_true($row['completedAt'] !== null, 'completedAt set');
    bn_assert_same(0, bn_sum_rows_minor(bn_loan_schedule($c->loan1), 'balance'), 'schedule balances sum to 0');
    $lp = bn_rows("SELECT amount FROM loan_payments WHERE loanId = :l AND status = 'approved'", [':l' => $c->loan1]);
    bn_assert_same(49000000, bn_sum_rows_minor($lp, 'amount'), 'approved repayments = total repayment');
});

bn_test('loan_late_5000_per_day_10_days_is_50000', function () use ($bnLoan) {
    $c = bn_loan_ctx($bnLoan);
    $d = bn_call('request_loan', $c->borrower, [], ['groupId' => $c->groupId, 'principalAmount' => '600000',
        'repaymentPeriod' => 3, 'purpose' => '[TEST] late'], 201, 'request 600,000');
    $c->loan2 = (string) $d['loan']['loanId'];
    bn_call('approve_loan', $c->chair, [], ['loanId' => $c->loan2], 200, 'approve 600,000');
    bn_assert_same('780000.00', bn_loan_row($c->loan2)['totalRepayment'], 'total repayment 600,000 + 90,000 + 60,000 + 30,000');
    bn_update_schedule($c->loan2, 1, ['dueDate' => bn_day(-10)]);

    $b = bn_call('loan_balance', $c->borrower, ['loanId' => $c->loan2], [], 200, 'balance');
    bn_assert_same(10, $b['penalty']['daysCharged'], 'days late');
    bn_assert_same('50000.00', $b['penalty']['amountOutstanding'], 'penalty 5,000 x 10');
});

bn_test('loan_penalty_paid_through_a_repayment_is_settled', function () use ($bnLoan) {
    // 20,000 goes to the penalty first; the loan balance does not move.
    $c = bn_loan_ctx($bnLoan);
    $d = bn_call('record_repayment', $c->borrower, [], [
        'loanId' => $c->loan2, 'amount' => '20000.00', 'paymentMethod' => 'cash',
    ], 201, 'record 20,000');
    bn_assert_same('20000.00', $d['allocation']['penaltyPortion'], 'penalty portion');
    bn_call('approve_repayment', $c->chair, [], ['paymentId' => $d['payment']['paymentId']], 200, 'approve 20,000 penalty repayment');
    $row = bn_loan_row($c->loan2);
    bn_assert_same('780000.00', $row['remainingBalance'], 'remaining unchanged by a penalty payment');
    bn_assert_same('20000.00', $row['penaltiesCharged'], 'penaltiesCharged');
    $s = bn_row('SELECT amountPaid, status FROM penalty_settlements WHERE loanId = :l AND amountPaid > 0', [':l' => $c->loan2]);
    bn_assert_same('20000.00', $s['amountPaid'] ?? null, 'settlement amountPaid');
    bn_assert_same('partial', $s['status'] ?? null, 'settlement status');
});

bn_test('loan_penalty_waived_by_any_admin_whole_or_part', function () use ($bnLoan) {
    // Owner 2026-12-11: admin, senior_admin and treasurer may waive; part or whole; reason required; logged.
    $c = bn_loan_ctx($bnLoan);
    $treasurer = bn_fixture_member($c->groupId, 'treasurer', 'Loans treasurer');
    $admin = bn_fixture_member($c->groupId, 'admin', 'Loans admin');
    $before = bn_call('loan_balance', $c->borrower, ['loanId' => $c->loan2], [], 200, 'balance')['penalty']['amountOutstanding'];
    $beforeMinor = money_to_minor($before);
    bn_assert_true($beforeMinor > 1000000, 'a late fee over 10,000 is owed before the waiver');
    $body = ['loanId' => $c->loan2, 'waivedReason' => '[TEST] first time late'];
    bn_call('waive_penalty', $c->borrower, [], $body, 403, 'member waive');
    // Refusals write nothing.
    bn_call('waive_penalty', $treasurer, [], $body + ['amount' => money_from_minor($beforeMinor + 1)], 422, 'one tambala over');
    bn_call('waive_penalty', $treasurer, [], $body + ['amount' => '0'], 422, 'zero');
    bn_call('waive_penalty', $treasurer, [], $body + ['amount' => '-1'], 422, 'negative');
    bn_call('waive_penalty', $treasurer, [], $body + ['amount' => '1.234'], 422, 'three decimals');
    bn_call('waive_penalty', $treasurer, [], ['loanId' => $c->loan2, 'waivedReason' => ' ab ', 'amount' => '1.00'], 422, 'short reason');
    bn_assert_same(0, count(bn_rows("SELECT 1 FROM penalty_settlements WHERE loanId = :l AND status = 'waived'", [':l' => $c->loan2])),
        'no waiver row after refusals');

    // Treasurer waives part: the rest stays owed.
    $w = bn_call('waive_penalty', $treasurer, [], $body + ['amount' => '10000.00'], 200, 'treasurer part waive');
    bn_assert_same(money_from_minor($beforeMinor - 1000000), $w['penalty']['amountOutstanding'], 'outstanding = before - 10,000');
    $b = bn_call('loan_balance', $c->borrower, ['loanId' => $c->loan2], [], 200, 'balance after part');
    bn_assert_same(money_from_minor($beforeMinor - 1000000), $b['penalty']['amountOutstanding'], 'engine outstanding after part');
    $a = bn_row("SELECT performedBy, entityId, changesAfterJson FROM audit_logs WHERE groupId = :g AND action = 'penalty.waived' "
        . 'ORDER BY timestamp DESC, logId DESC LIMIT 1', [':g' => $c->groupId]);
    bn_assert_same($treasurer, $a['performedBy'] ?? null, 'audit: who');
    bn_assert_same($c->borrower, $a['entityId'] ?? null, 'audit: whom');
    $j = json_decode((string) ($a['changesAfterJson'] ?? ''), true);
    bn_assert_same(['loan', $c->loan2, '10000.00', $before, '[TEST] first time late'],
        [$j['kind'] ?? null, $j['loanId'] ?? null, $j['amount'] ?? null, $j['outstandingBefore'] ?? null, $j['reason'] ?? null],
        'audit: kind, loan, amount, outstanding before, reason');

    // Admin waives the rest (no amount = all of it).
    $w = bn_call('waive_penalty', $admin, [], ['loanId' => $c->loan2, 'waivedReason' => '[TEST] rest forgiven'], 200, 'admin full waive');
    bn_assert_same('0.00', $w['penalty']['amountOutstanding'], 'penalty after waiver');
    $s = bn_rows("SELECT amountWaived FROM penalty_settlements WHERE loanId = :l AND status = 'waived'", [':l' => $c->loan2]);
    bn_assert_same($before, money_from_minor(bn_sum_rows_minor($s, 'amountWaived')), 'waived in all = the outstanding penalty');
    bn_assert_same(2, (int) bn_row("SELECT COUNT(*) AS n FROM audit_logs WHERE groupId = :g AND action = 'penalty.waived'",
        [':g' => $c->groupId])['n'], 'one audit row per waiver');
    bn_assert_same('780000.00', bn_loan_row($c->loan2)['remainingBalance'], 'waiver leaves the loan balance');
    bn_call('waive_penalty', $c->chair, [], ['loanId' => $c->loan2, 'waivedReason' => '[TEST] again'], 409, 'nothing left to waive');

    // Activity: the borrower sees both waivers on their own feed, with who, amount and reason.
    $feed = bn_call('activity_list', $c->borrower, ['groupId' => $c->groupId, 'perPage' => 'all', 'type' => 'loan'], [], 200, 'activity');
    $lines = [];
    foreach ($feed['rows'] as $r) {
        if (strpos($r['what'], 'Loan late fee waived') === 0) {
            $lines[] = [$r['what'], $r['amount'], $r['byName'], $r['forName']];
        }
    }
    usort($lines, fn ($x, $y) => strcmp($x[0], $y[0]));
    bn_assert_same([
        ['Loan late fee waived: [TEST] first time late', '10000.00', '[TEST] Loans treasurer', '[TEST] Borrower'],
        ['Loan late fee waived: [TEST] rest forgiven', money_from_minor($beforeMinor - 1000000), '[TEST] Loans admin', '[TEST] Borrower'],
    ], $lines, 'activity lines for the two waivers');
});

bn_test('loan_own_late_fee_needs_another_admin_unless_only_admin', function () {
    // ONE-ADMIN GROUPS (owner 2026-12-08) applied to waivers: the only admin may waive their own fee (marked);
    // once another admin exists, their own fee must be waived by someone else.
    $chair = bn_fixture_user('Solo loan chair');
    $g = bn_fixture_group($chair, 'Solo loan waiver');
    bn_rules($g, ['loanPenaltyEnabled' => 1, 'loanPenaltyType' => 'fixed', 'loanPenaltyPeriod' => 'day',
        'loanPenaltyDailyAmount' => '5000.00', 'loanPenaltyGracePeriodDays' => 0]);
    $loan = bn_fixture_loan_row($g, $chair);
    bn_fixture_schedule_row($loan, 1, bn_day(-4), '50000.00');
    bn_fixture_schedule_row($loan, 2, bn_day(26), '50000.00');

    bn_call('waive_penalty', $chair, [], ['loanId' => $loan, 'amount' => '5000.00', 'waivedReason' => '[TEST] only admin'],
        200, 'only admin waives own fee');
    $j = json_decode((string) bn_row("SELECT changesAfterJson FROM audit_logs WHERE groupId = :g AND action = 'penalty.waived'",
        [':g' => $g])['changesAfterJson'], true);
    bn_assert_same([true, '5000.00'], [$j['selfWaived'] ?? null, $j['amount'] ?? null], 'audit marks the own-fee waiver');
    $feed = bn_call('activity_list', $chair, ['groupId' => $g, 'perPage' => 'all', 'type' => 'loan'], [], 200, 'activity');
    $what = array_values(array_filter(array_column($feed['rows'], 'what'), fn ($w) => strpos($w, 'Loan late fee waived') === 0));
    bn_assert_same(['Loan late fee waived: [TEST] only admin (own fee, only admin)'], $what, 'activity marks the own-fee waiver');

    $treasurer = bn_fixture_member($g, 'treasurer', 'Solo loan treasurer');
    [$code, $env] = call_handler('waive_penalty', $chair, [], ['loanId' => $loan, 'amount' => '5000.00', 'waivedReason' => '[TEST] own again']);
    bn_assert_same([403, 'Another admin must waive your own late fee.'], [$code, $env['error'] ?? null], 'own fee refused with another admin');
    bn_assert_same(1, count(bn_rows("SELECT 1 FROM penalty_settlements WHERE loanId = :l AND status = 'waived'", [':l' => $loan])),
        'the refusal wrote no waiver');
    bn_call('waive_penalty', $treasurer, [], ['loanId' => $loan, 'amount' => '5000.00', 'waivedReason' => '[TEST] by treasurer'],
        200, 'another admin waives the chair fee');
    $a = bn_row("SELECT changesAfterJson FROM audit_logs WHERE groupId = :g AND action = 'penalty.waived' AND performedBy = :t",
        [':g' => $g, ':t' => $treasurer]);
    bn_assert_same(false, json_decode((string) $a['changesAfterJson'], true)['selfWaived'] ?? null, 'not marked when another admin waives');
});

/** Anniversary $k of a loan's final due date ('Y-m-d H:i:s' from the schedule), as 'Y-m-d'. */
function bn_rollover_anniv(string $finalDue, int $k): string
{
    return rollover_add_months_clamped(penalty_day($finalDue), $k)->format('Y-m-d');
}

bn_test('loan_rollover_after_term', function () use ($bnLoan) {
    // keep_on_loan (loan2, approved under the default rule): past the full term
    // the balance stays on the loan, the daily penalty keeps accruing from the
    // oldest overdue instalment, and NO rollover interest accrues.
    $c = bn_loan_ctx($bnLoan);
    bn_update_schedule($c->loan2, 1, ['dueDate' => bn_day(-70)]);
    bn_update_schedule($c->loan2, 2, ['dueDate' => bn_day(-40)]);
    bn_update_schedule($c->loan2, 3, ['dueDate' => bn_day(-10)]);
    $b = bn_call('loan_balance', $c->borrower, ['loanId' => $c->loan2], [], 200, 'balance after term');
    $row = bn_loan_row($c->loan2);
    bn_assert_same('approved', $row['status'], 'loan stays open (no rollover)');
    bn_assert_same('780000.00', $row['remainingBalance'], 'balance stays on the loan');
    bn_assert_same(70, $b['penalty']['daysCharged'], 'days from the oldest instalment');
    bn_assert_same('350000.00', $b['penalty']['amountAccrued'], 'accrued 5,000 x 70');
    // Outstanding = accrued minus every settlement (paid + waived) on record.
    $settled = bn_rows('SELECT amountPaid, amountWaived FROM penalty_settlements WHERE loanId = :l', [':l' => $c->loan2]);
    $settledMinor = bn_sum_rows_minor($settled, 'amountPaid') + bn_sum_rows_minor($settled, 'amountWaived');
    bn_assert_same(money_from_minor(35000000 - $settledMinor), $b['penalty']['amountOutstanding'], 'outstanding = 350,000 - settled');
    bn_assert_same(1, (int) bn_row('SELECT COUNT(*) AS n FROM loans WHERE groupId = :g AND borrowerId = :u AND status = \'approved\'',
        [':g' => $c->groupId, ':u' => $c->borrower])['n'], 'no new rollover loan');
    bn_assert_same('keep_on_loan', $b['rollover']['policy'], 'loan2 policy keep_on_loan');
    bn_assert_same('0.00', $b['rollover']['amountOutstanding'], 'keep_on_loan accrues no rollover');

    // The group switches to rollover AFTER loan2 was approved: loan2 keeps the
    // terms it was approved under; no interest is charged backwards.
    bn_rules($c->groupId, ['overdueLoanPolicy' => 'rollover']);
    $b2 = bn_call('loan_balance', $c->borrower, ['loanId' => $c->loan2], [], 200, 'loan2 after rule change');
    bn_assert_same('keep_on_loan', $b2['rollover']['policy'], 'rule change does not re-term loan2');
    bn_assert_same('0.00', $b2['rollover']['amountAccrued'], 'rule change charges loan2 nothing');
    bn_assert_same(0, compute_loan_rollover(bn_pdo(), ['loanId' => $c->loan2], bn_day(400))['periodsCharged'],
        'loan2 accrues nothing even a year on');

    // A rollover loan: 400,000 at 15/15/15 reduced balance over 2 months, by a
    // second borrower (loan2 holds the first borrower's one active slot).
    $c->borrower3 = bn_fixture_member($c->groupId, 'member', 'Rollover borrower');
    $d = bn_call('request_loan', $c->borrower3, [], ['groupId' => $c->groupId, 'principalAmount' => '400000',
        'repaymentPeriod' => 2, 'purpose' => '[TEST] rollover'], 201, 'request rollover loan');
    $c->loan3 = (string) $d['loan']['loanId'];
    bn_call('approve_loan', $c->chair, [], ['loanId' => $c->loan3], 200, 'approve rollover loan');
    $row3 = bn_loan_row($c->loan3);
    bn_assert_same('rollover', $row3['overduePolicy'], 'policy copied at approval');
    bn_assert_same('15.00', $row3['overdueRatePct'], 'rate copied at approval');
    bn_assert_same('490000.00', $row3['totalRepayment'], 'base: 400,000 + 60,000 + 30,000');
    $rows3 = bn_loan_schedule($c->loan3);
    bn_assert_same('60000.00', $rows3[0]['interestDue'], 'month 1 interest from the real schedule');
    bn_assert_same('30000.00', $rows3[1]['interestDue'], 'month 2 interest from the real schedule');

    // Final due date 40 days ago: exactly one full monthly anniversary has passed.
    bn_update_schedule($c->loan3, 1, ['dueDate' => bn_day(-70)]);
    bn_update_schedule($c->loan3, 2, ['dueDate' => bn_day(-40)]);
    $final = bn_day(-40);
    $c->loan3Final = $final;
    $pdo = bn_pdo();
    $ref = ['loanId' => $c->loan3];

    $before = date('Y-m-d', strtotime(bn_rollover_anniv($final, 1) . ' -1 day'));
    $r0 = compute_loan_rollover($pdo, $ref, $before);
    bn_assert_same('0.00', $r0['amountAccrued'], 'the day before the first anniversary: nothing');
    bn_assert_same(0, $r0['periodsCharged'], 'no period before the first anniversary');
    $r1 = compute_loan_rollover($pdo, $ref, bn_rollover_anniv($final, 1));
    bn_assert_same('60000.00', $r1['amountAccrued'], 'one month after the final date: 15% x 400,000');
    bn_assert_same('400000.00', $r1['charges'][0]['principal'], 'charged on the principal still owed');
    $r2 = compute_loan_rollover($pdo, $ref, bn_rollover_anniv($final, 2));
    bn_assert_same('120000.00', $r2['amountAccrued'], 'two months after the final date: 2 x 60,000');
    bn_assert_same('120000.00', $r2['amountOutstanding'], 'nothing paid yet');

    $b3 = bn_call('loan_balance', $c->borrower3, ['loanId' => $c->loan3], [], 200, 'rollover loan balance');
    bn_assert_same(1, $b3['rollover']['periodsCharged'], 'balance endpoint: one anniversary passed');
    bn_assert_same('60000.00', $b3['rollover']['amountOutstanding'], 'balance endpoint: 60,000 rollover');
    // BL-6 unchanged: rollover interest never enters the schedule, so it is not
    // part of the penalty base. Penalty = 5,000/day from the oldest instalment.
    bn_assert_same('350000.00', $b3['penalty']['amountAccrued'], 'penalty unchanged: 5,000 x 70');
    // Every instalment is overdue, so "Everything overdue" and "Pay off in full"
    // are one figure and the presets keep only the first ('overdue').
    $largest = 0;
    foreach ($b3['quickAmounts'] as $q) {
        $largest = max($largest, money_to_minor($q['amount']));
    }
    bn_assert_same(money_from_minor(money_to_minor($b3['penalty']['amountOutstanding']) + 6000000 + 49000000),
        money_from_minor($largest), 'largest preset = penalty + rollover + schedule');

    // The screens' figure: loans.get / loans.list totalOwed = schedule 490,000
    // + rollover 60,000 + penalty, the same amount the server accepts in full.
    $owedMinor = 49000000 + 6000000 + money_to_minor($b3['penalty']['amountOutstanding']);
    $g = bn_call('get_loan', $c->borrower3, ['loanId' => $c->loan3], [], 200, 'loans.get rollover loan');
    bn_assert_same(money_from_minor($owedMinor), $g['loan']['totalOwed'], 'loans.get totalOwed = schedule + rollover + penalty');
    bn_assert_same('60000.00', $g['loan']['rolloverInterestDue'], 'loans.get rolloverInterestDue');
    bn_assert_same('490000.00', $g['loan']['remainingBalance'], 'remainingBalance unchanged (schedule only)');
    $l = bn_call('list_loans', $c->borrower3, ['groupId' => $c->groupId], [], 200, 'loans.list');
    bn_assert_same(1, count($l['loans']), 'member sees only their own loan');
    bn_assert_same(money_from_minor($owedMinor), $l['loans'][0]['totalOwed'], 'loans.list totalOwed');
    bn_assert_same(money_from_minor($owedMinor), $l['summary']['activeOwed'], 'summary activeOwed');
    bn_assert_same('490000.00', $l['summary']['activeBalance'], 'summary activeBalance unchanged');

    // loans.transparency (the member dashboard's "Balance"): the same all-in
    // figure per member, and the summary is the exact sum of the rows.
    $t = bn_call('group_loan_transparency', $c->borrower3, ['groupId' => $c->groupId], [], 200, 'loans.transparency');
    $mine = null;
    $rowsOwedMinor = 0;
    foreach ($t['members'] as $m) {
        $rowsOwedMinor += money_to_minor($m['totalOwed']);
        if ($m['uid'] === $c->borrower3) {
            $mine = $m;
        }
    }
    bn_assert_same($g['loan']['totalOwed'], $mine['totalOwed'] ?? null, 'transparency totalOwed = loans.get totalOwed');
    bn_assert_same('490000.00', $mine['outstanding'] ?? null, 'transparency outstanding stays schedule-only');
    bn_assert_same(1, $mine['activeLoans'] ?? null, 'one active loan');
    bn_assert_same(money_from_minor($rowsOwedMinor), $t['summary']['totalOwed'], 'summary totalOwed = sum of rows');
    // Ranked by the all-in figure, largest first.
    for ($i = 1; $i < count($t['members']); $i++) {
        bn_assert_true(money_to_minor($t['members'][$i - 1]['totalOwed']) >= money_to_minor($t['members'][$i]['totalOwed']),
            'transparency ranked by totalOwed');
    }
});

bn_test('loan_rollover_payment_at_0030_on_anniversary_is_stable', function () use ($bnLoan) {
    // The app is Africa/Blantyre (GMT+2) and so is the DB session clock
    // (config/database.php). A payment at
    // 00:30 on an anniversary day must stay ON that day: the anniversary's
    // charge is the same before the payment (record time) and after (re-read).
    $c = bn_loan_ctx($bnLoan);
    $loanId = bn_fixture_loan_row($c->groupId, $c->borrower3, [
        'overduePolicy' => 'rollover', 'overdueRatePct' => '15.00', 'repaymentPeriod' => 1,
        'monthlyPayment' => '100000.00', 'purpose' => '[TEST] clock',
    ]);
    $final = bn_day(-40);
    bn_fixture_schedule_row($loanId, 1, $final, '100000.00', 'overdue');
    $a1 = bn_rollover_anniv($final, 1);
    $a2 = bn_rollover_anniv($final, 2);
    $pdo = bn_pdo();
    $ref = ['loanId' => $loanId];

    $atRecord = compute_loan_rollover($pdo, $ref, $a1);
    bn_assert_same('15000.00', $atRecord['amountAccrued'], 'anniversary 1: 15% x 100,000');

    // 50,000 of principal paid at 00:30 Blantyre on the anniversary day.
    bn_fixture_loan_payment($loanId, $a1 . ' 00:30:00', '50000.00', '50000.00');
    bn_update_schedule($loanId, 1, ['amountPaid' => '50000.00', 'balance' => '50000.00']);
    $reread = compute_loan_rollover($pdo, $ref, $a1);
    bn_assert_same($atRecord['amountAccrued'], $reread['amountAccrued'], 'same anniversary-1 charge on re-read');
    bn_assert_same('100000.00', $reread['charges'][0]['principal'], 'anniversary 1 principal not reduced by a same-day payment');
    $next = compute_loan_rollover($pdo, $ref, $a2);
    bn_assert_same('7500.00', $next['charges'][1]['interest'], 'anniversary 2: 15% x 50,000');

    // The write path stamps paidAt / approvedAt with NOW(), in the app zone.
    $d = bn_call('record_repayment', $c->borrower3, [], ['loanId' => $loanId, 'amount' => '1.00',
        'paymentMethod' => 'cash'], 201, 'record 1.00');
    bn_call('approve_repayment', $c->chair, [], ['paymentId' => $d['payment']['paymentId']], 200, 'approve 1.00');
    $row = bn_row('SELECT paidAt, approvedAt FROM loan_payments WHERE paymentId = :p', [':p' => $d['payment']['paymentId']]);
    $nowApp = new DateTimeImmutable('now', new DateTimeZone('Africa/Blantyre'));
    foreach (['paidAt', 'approvedAt'] as $col) {
        $stored = new DateTimeImmutable((string) $row[$col], new DateTimeZone('Africa/Blantyre'));
        bn_assert_true(abs($nowApp->getTimestamp() - $stored->getTimestamp()) < 300, "{$col} written in Africa/Blantyre");
    }
});

bn_test('loan_rollover_partial_repayment_reduces_next_charge', function () use ($bnLoan) {
    $c = bn_loan_ctx($bnLoan);
    $b = bn_call('loan_balance', $c->borrower3, ['loanId' => $c->loan3], [], 200, 'balance before partial');
    $penaltyMinor = money_to_minor($b['penalty']['amountOutstanding']);
    // Penalty, then 60,000 rollover, then month 1: 60,000 interest + 100,000 principal.
    $d = bn_call('record_repayment', $c->borrower3, [], ['loanId' => $c->loan3,
        'amount' => money_from_minor($penaltyMinor + 22000000), 'paymentMethod' => 'cash'], 201, 'record partial');
    bn_assert_same(money_from_minor($penaltyMinor), $d['allocation']['penaltyPortion'], 'penalty first');
    bn_assert_same('60000.00', $d['allocation']['rolloverInterestPortion'], 'then rollover interest');
    bn_assert_same('120000.00', $d['allocation']['interestPortion'], 'interest = rollover 60,000 + month 1 60,000');
    bn_assert_same('100000.00', $d['allocation']['principalPortion'], 'then principal');
    bn_call('approve_repayment', $c->chair, [], ['paymentId' => $d['payment']['paymentId']], 200, 'approve partial');

    $row = bn_loan_row($c->loan3);
    bn_assert_same('approved', $row['status'], 'still open');
    bn_assert_same('160000.00', $row['amountRepaid'], 'schedule repaid excludes rollover interest');
    bn_assert_same('330000.00', $row['remainingBalance'], 'remaining = 490,000 - 160,000');
    bn_assert_same(33000000, bn_sum_rows_minor(bn_loan_schedule($c->loan3), 'balance'), 'remainingBalance == SUM(schedule.balance)');

    $pdo = bn_pdo();
    $ref = ['loanId' => $c->loan3];
    $now = compute_loan_rollover($pdo, $ref);
    bn_assert_same('60000.00', $now['amountPaid'], 'rollover paid recorded');
    bn_assert_same('0.00', $now['amountOutstanding'], 'nothing owed until the next anniversary');
    // Edge: a payment made after anniversary 1 does not reduce anniversary 1.
    $a1 = compute_loan_rollover($pdo, $ref, bn_rollover_anniv($c->loan3Final, 1));
    bn_assert_same('60000.00', $a1['amountAccrued'], 'anniversary 1 still on 400,000');
    // The next anniversary is charged on the reduced principal: 15% x 300,000.
    $a2 = compute_loan_rollover($pdo, $ref, bn_rollover_anniv($c->loan3Final, 2));
    bn_assert_same('300000.00', $a2['charges'][1]['principal'], 'anniversary 2 principal after the repayment');
    bn_assert_same('45000.00', $a2['charges'][1]['interest'], 'anniversary 2 charge 45,000');
    bn_assert_same('105000.00', $a2['amountAccrued'], 'accrued 60,000 + 45,000');
    bn_assert_same('45000.00', $a2['amountOutstanding'], 'outstanding 105,000 - 60,000 paid');
});

bn_test('loan_rollover_reread_is_stable', function () use ($bnLoan) {
    $c = bn_loan_ctx($bnLoan);
    // Move the term back so two anniversaries have passed (final 75 days ago).
    bn_update_schedule($c->loan3, 1, ['dueDate' => bn_day(-105)]);
    bn_update_schedule($c->loan3, 2, ['dueDate' => bn_day(-75)]);
    $x = bn_call('loan_balance', $c->borrower3, ['loanId' => $c->loan3], [], 200, 'read 1');
    $y = bn_call('loan_balance', $c->borrower3, ['loanId' => $c->loan3], [], 200, 'read 2');
    bn_assert_same($x['rollover'], $y['rollover'], 'rollover figures identical on re-read');
    bn_assert_same($x['penalty'], $y['penalty'], 'penalty figures identical on re-read');
    // Both anniversaries fell before today's repayment: 2 x 60,000 accrued, 60,000 paid.
    bn_assert_same(2, $x['rollover']['periodsCharged'], 'two anniversaries');
    bn_assert_same('120000.00', $x['rollover']['amountAccrued'], 'accrued 2 x 60,000');
    bn_assert_same('60000.00', $x['rollover']['amountOutstanding'], 'outstanding 60,000, never charged twice');
});

bn_test('loan_rollover_paid_in_full_settles', function () use ($bnLoan) {
    $c = bn_loan_ctx($bnLoan);
    $b = bn_call('loan_balance', $c->borrower3, ['loanId' => $c->loan3], [], 200, 'balance before settle');
    $totalMinor = money_to_minor($b['penalty']['amountOutstanding']) + 6000000 + 33000000;
    // Edge: the cap includes rollover interest; one cent over is refused.
    bn_call('record_repayment', $c->borrower3, [], ['loanId' => $c->loan3, 'amount' => money_from_minor($totalMinor + 1),
        'paymentMethod' => 'cash'], 422, 'overpayment refused');
    $d = bn_call('record_repayment', $c->borrower3, [], ['loanId' => $c->loan3, 'amount' => money_from_minor($totalMinor),
        'paymentMethod' => 'cash'], 201, 'record full settlement');
    bn_assert_same('60000.00', $d['allocation']['rolloverInterestPortion'], 'rollover 60,000 in the settlement');
    bn_assert_same('90000.00', $d['allocation']['interestPortion'], 'interest = rollover 60,000 + month 2 30,000');
    bn_assert_same('300000.00', $d['allocation']['principalPortion'], 'principal 300,000');
    bn_call('approve_repayment', $c->chair, [], ['paymentId' => $d['payment']['paymentId']], 200, 'approve settlement');

    $row = bn_loan_row($c->loan3);
    bn_assert_same('completed', $row['status'], 'loan completed');
    bn_assert_same('0.00', $row['remainingBalance'], 'balance 0');
    bn_assert_true($row['completedAt'] !== null, 'completedAt set');
    $after = bn_call('loan_balance', $c->borrower3, ['loanId' => $c->loan3], [], 200, 'balance after settle');
    bn_assert_same('0.00', $after['rollover']['amountOutstanding'], 'no rollover owed');
    bn_assert_same('0.00', $after['penalty']['amountOutstanding'], 'no penalty owed');
    bn_assert_same([], $after['quickAmounts'], 'nothing left to pay');

    // Reconciliation: every approved repayment's parts sum to its amount;
    // principal = lent, schedule interest = 90,000, rollover = 120,000.
    $lp = bn_rows("SELECT amount, principalPortion, interestPortion, rolloverInterestPortion, penaltyPortion "
        . "FROM loan_payments WHERE loanId = :l AND status = 'approved'", [':l' => $c->loan3]);
    bn_assert_same(40000000, bn_sum_rows_minor($lp, 'principalPortion'), 'principal repaid = 400,000');
    bn_assert_same(21000000, bn_sum_rows_minor($lp, 'interestPortion'), 'interest = 90,000 + 120,000 rollover');
    bn_assert_same(12000000, bn_sum_rows_minor($lp, 'rolloverInterestPortion'), 'rollover paid = 120,000');
    bn_assert_same(bn_sum_rows_minor($lp, 'amount'), bn_sum_rows_minor($lp, 'principalPortion')
        + bn_sum_rows_minor($lp, 'interestPortion') + bn_sum_rows_minor($lp, 'penaltyPortion'), 'parts = amount');
});

bn_test('loan_rollover_money_oracle_matches_accounting_summary', function () use ($bnLoan) {
    $c = bn_loan_ctx($bnLoan);
    $oracle = bn_money_oracle($c->groupId);
    $acc = bn_call('group_accounting_summary', $c->chair, ['groupId' => $c->groupId], [], 200, 'accounting');
    bn_assert_same(money_from_minor($oracle['cash']), $acc['cashPosition'],
        'cash on hand: independent oracle vs payments.accountingSummary');
});

bn_test('loan_reads_survive_a_penalty_setup_fault', function () {
    // Penalty on, fixed per day, but no daily amount: the engine refuses. The
    // READ paths must still answer (totalOwed null + a plain reason, stored
    // balance kept); the WRITE path still refuses loudly.
    $chair = bn_fixture_user('Fault chair');
    $groupId = bn_fixture_group($chair, 'Penalty fault');
    bn_rules($groupId, ['loanPenaltyEnabled' => 1, 'loanPenaltyType' => 'fixed', 'loanPenaltyPeriod' => 'day',
        'loanPenaltyDailyAmount' => null]);
    $borrower = bn_fixture_member($groupId, 'member', 'Fault borrower');
    $loanId = bn_fixture_loan_row($groupId, $borrower, ['repaymentPeriod' => 1, 'monthlyPayment' => '100000.00']);
    bn_fixture_schedule_row($loanId, 1, bn_day(-10), '100000.00', 'overdue');
    $why = 'The group\'s late-payment penalty is not fully set up, so the full amount owed cannot be worked out yet.';

    $l = bn_call('list_loans', $borrower, ['groupId' => $groupId], [], 200, 'loans.list still loads');
    bn_assert_same(null, $l['loans'][0]['totalOwed'], 'list: totalOwed null');
    bn_assert_same($why, $l['loans'][0]['totalOwedError'], 'list: plain reason');
    bn_assert_same('100000.00', $l['loans'][0]['remainingBalance'], 'list: stored balance kept');
    bn_assert_same(true, $l['summary']['activeOwedIncomplete'], 'list summary flags the unknown loan');
    bn_assert_same('0.00', $l['summary']['activeOwed'], 'list summary skips the unknown loan');

    $g = bn_call('get_loan', $borrower, ['loanId' => $loanId], [], 200, 'loans.get still loads');
    bn_assert_same(null, $g['loan']['totalOwed'], 'get: totalOwed null');
    bn_assert_same($why, $g['loan']['totalOwedError'], 'get: plain reason');

    $t = bn_call('group_loan_transparency', $borrower, ['groupId' => $groupId], [], 200, 'transparency still loads');
    $mine = null;
    foreach ($t['members'] as $m) {
        if ($m['uid'] === $borrower) {
            $mine = $m;
        }
    }
    bn_assert_true(is_array($mine) && array_key_exists('totalOwed', $mine) && $mine['totalOwed'] === null,
        'transparency: totalOwed null');
    bn_assert_same($why, $mine['totalOwedError'] ?? null, 'transparency: plain reason');
    bn_assert_same(1, $mine['activeLoans'] ?? null, 'transparency: still one active loan (stored balance)');
    bn_assert_same(true, $t['summary']['totalOwedIncomplete'], 'transparency summary flags it');

    $e = bn_call('loan_eligibility_endpoint', $borrower, ['groupId' => $groupId], [], 200, 'eligibility still loads');
    bn_assert_same(null, $e['activeLoans'][0]['totalOwed'], 'eligibility: totalOwed null');
    bn_assert_same($why, $e['activeLoans'][0]['totalOwedError'], 'eligibility: plain reason');

    // Write path unchanged: recording a repayment still refuses loudly.
    bn_call('record_repayment', $borrower, [], ['loanId' => $loanId, 'amount' => '1.00', 'paymentMethod' => 'cash'],
        501, 'record_repayment refuses on the fault');
});
