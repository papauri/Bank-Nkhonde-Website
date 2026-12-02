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

bn_test('loan_penalty_waived_by_senior_admin', function () use ($bnLoan) {
    $c = bn_loan_ctx($bnLoan);
    $before = bn_call('loan_balance', $c->borrower, ['loanId' => $c->loan2], [], 200, 'balance')['penalty']['amountOutstanding'];
    bn_call('waive_penalty', $c->borrower, [], ['loanId' => $c->loan2, 'waivedReason' => 't'], 403, 'member waive');
    $w = bn_call('waive_penalty', $c->chair, [], ['loanId' => $c->loan2, 'waivedReason' => '[TEST] waive'], 200, 'waive');
    bn_assert_same('0.00', $w['penalty']['amountOutstanding'], 'penalty after waiver');
    $s = bn_row("SELECT amountWaived FROM penalty_settlements WHERE loanId = :l AND status = 'waived'", [':l' => $c->loan2]);
    bn_assert_same($before, $s['amountWaived'] ?? null, 'waived = the outstanding penalty');
    bn_assert_same('780000.00', bn_loan_row($c->loan2)['remainingBalance'], 'waiver leaves the loan balance');
    bn_call('waive_penalty', $c->chair, [], ['loanId' => $c->loan2, 'waivedReason' => 't'], 409, 'nothing left to waive');
});

bn_test('loan_rollover_after_term', function () use ($bnLoan) {
    // Current behaviour: past the full term the balance stays on the loan and
    // the daily penalty keeps accruing from the oldest overdue instalment.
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
    bn_skip('gap-3');
});
