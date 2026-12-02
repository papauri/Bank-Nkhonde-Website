<?php
/**
 * P1-4: penalty engines, BL-6 explicit (LAUNCH_PLAN P1-4 + 1B).
 *
 * compute_loan_penalty reads the schedule from the DB, so this lives in --db:
 * each case seeds a test loan + schedule rows in a [TEST] group. Rules are
 * passed in as arrays and every case uses a FIXED $asOf, so no result depends
 * on today's date. compute_contribution_penalty with paymentId=null is pure.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require_once __DIR__ . '/../lib/scenario.php';

$bnPen = new stdClass();

/** Lazily create the shared [TEST] group + borrower for this file. */
function bn_pen_ctx(stdClass $ctx): stdClass
{
    if (!isset($ctx->groupId)) {
        $ctx->chair = bn_fixture_user('Penalty chair');
        $ctx->groupId = bn_fixture_group($ctx->chair, 'Penalty');
        $ctx->borrower = bn_fixture_member($ctx->groupId, 'member', 'Penalty borrower');
    }
    return $ctx;
}

/**
 * A fresh test loan with schedule rows [month => [dueDate, balance]].
 */
function bn_pen_loan(stdClass $ctx, array $rows): array
{
    $loanId = bn_fixture_loan_row($ctx->groupId, $ctx->borrower);
    foreach ($rows as $month => [$due, $balance]) {
        bn_fixture_schedule_row($loanId, $month, $due, $balance);
    }
    return ['loanId' => $loanId, 'status' => 'approved'];
}

function bn_loan_rules(array $over = []): array
{
    return array_merge([
        'loanPenaltyEnabled' => 1,
        'loanPenaltyType' => 'fixed',
        'loanPenaltyPeriod' => 'day',
        'loanPenaltyDailyAmount' => '5000.00',
        'loanPenaltyMonthlyAmount' => null,
        'loanPenaltyRate' => '0.00',
        'loanPenaltyGracePeriodDays' => 0,
    ], $over);
}

function bn_contrib_rules(array $over = []): array
{
    return array_merge([
        'contributionPenaltyEnabled' => 1,
        'contributionPenaltyType' => 'fixed',
        'contributionPenaltyPeriod' => 'day',
        'contributionPenaltyDailyAmount' => '5000.00',
        'contributionPenaltyMonthlyAmount' => null,
        'contributionPenaltyDailyRate' => '0.00',
        'contributionPenaltyMonthlyRate' => '0.00',
        'contributionPenaltyGracePeriodDays' => 0,
    ], $over);
}

const BN_PEN_DUE = '2026-01-15 00:00:00';
const BN_PEN_ASOF = '2026-01-25';          // 10 whole days after BN_PEN_DUE

/* ------------------------------------------------------------- loan engine */

bn_test('loan_fixed_5000_per_day_10_days_overdue_is_50000', function () use ($bnPen) {
    $loan = bn_pen_loan(bn_pen_ctx($bnPen), [1 => [BN_PEN_DUE, '100000.00']]);
    $p = compute_loan_penalty($loan, bn_loan_rules(), BN_PEN_ASOF);
    bn_assert_same(10, $p['daysCharged'], 'days charged');
    bn_assert_same('50000.00', $p['amountAccrued'], 'accrued');
    bn_assert_same('50000.00', $p['amountOutstanding'], 'outstanding');
    bn_assert_same('2026-01-15', $p['oldestOverdueDueDate'], 'oldest overdue');
});

bn_test('loan_fixed_grace_3_days_charges_7_days', function () use ($bnPen) {
    $loan = bn_pen_loan(bn_pen_ctx($bnPen), [1 => [BN_PEN_DUE, '100000.00']]);
    $p = compute_loan_penalty($loan, bn_loan_rules(['loanPenaltyGracePeriodDays' => 3]), BN_PEN_ASOF);
    bn_assert_same(7, $p['daysCharged'], 'days charged');
    bn_assert_same('35000.00', $p['amountAccrued'], 'accrued');
    // Inside the grace period nothing is charged (edge).
    $p = compute_loan_penalty($loan, bn_loan_rules(['loanPenaltyGracePeriodDays' => 10]), BN_PEN_ASOF);
    bn_assert_same(0, $p['daysCharged'], 'days charged on the last grace day');
    bn_assert_same('0.00', $p['amountAccrued'], 'accrued on the last grace day');
});

bn_test('loan_fixed_per_month_counts_whole_elapsed_months', function () use ($bnPen) {
    $loan = bn_pen_loan(bn_pen_ctx($bnPen), [1 => [BN_PEN_DUE, '100000.00']]);
    $rules = bn_loan_rules(['loanPenaltyPeriod' => 'month', 'loanPenaltyMonthlyAmount' => '20000.00']);
    $p = compute_loan_penalty($loan, $rules, BN_PEN_ASOF);           // 10 days: 0 whole months
    bn_assert_same(0, $p['periodsCharged'], 'months after 10 days');
    bn_assert_same('0.00', $p['amountAccrued'], 'accrued after 10 days');
    $p = compute_loan_penalty($loan, $rules, '2026-03-20');          // 2 months 5 days
    bn_assert_same(2, $p['periodsCharged'], 'months after 2m5d');
    bn_assert_same('40000.00', $p['amountAccrued'], 'accrued after 2m5d');
});

bn_test('loan_one_daily_charge_per_loan_not_per_instalment', function () use ($bnPen) {
    // Two overdue instalments still accrue ONE 5,000/day charge, from the oldest.
    $loan = bn_pen_loan(bn_pen_ctx($bnPen), [
        1 => ['2026-01-05 00:00:00', '50000.00'],
        2 => [BN_PEN_DUE, '50000.00'],
    ]);
    $p = compute_loan_penalty($loan, bn_loan_rules(), BN_PEN_ASOF);
    bn_assert_same(20, $p['daysCharged'], 'days from the oldest overdue');
    bn_assert_same('100000.00', $p['amountAccrued'], 'accrued');
});

bn_test('bl6_loan_base_is_overdue', function () use ($bnPen) {
    // 1% per day on the OVERDUE amount (month 1, 100,000), 10 days = 10,000.
    $ctx = bn_pen_ctx($bnPen);
    $loan = bn_pen_loan($ctx, [
        1 => [BN_PEN_DUE, '100000.00'],
        2 => ['2026-02-15 00:00:00', '100000.00'],   // future at asOf
    ]);
    $rules = bn_loan_rules(['loanPenaltyType' => 'percentage', 'loanPenaltyRate' => '1.00']);
    $p = compute_loan_penalty($loan, $rules, BN_PEN_ASOF);
    bn_assert_same('100000.00', $p['overdueAmount'], 'overdue base');
    bn_assert_same('10000.00', $p['amountAccrued'], 'accrued');

    // Vary the FUTURE-dated balance, overdue held fixed: penalty unchanged.
    bn_update_schedule($loan['loanId'], 2, ['balance' => '900000.00', 'totalDue' => '900000.00']);
    $p = compute_loan_penalty($loan, $rules, BN_PEN_ASOF);
    bn_assert_same('10000.00', $p['amountAccrued'], 'accrued after the future balance changed');

    // Change the overdue amount: penalty follows it.
    bn_update_schedule($loan['loanId'], 1, ['balance' => '40000.00']);
    $p = compute_loan_penalty($loan, $rules, BN_PEN_ASOF);
    bn_assert_same('40000.00', $p['overdueAmount'], 'overdue base after a part payment');
    bn_assert_same('4000.00', $p['amountAccrued'], 'accrued after a part payment');
});

bn_test('loan_completed_or_disabled_accrues_nothing', function () use ($bnPen) {
    $loan = bn_pen_loan(bn_pen_ctx($bnPen), [1 => [BN_PEN_DUE, '100000.00']]);
    $p = compute_loan_penalty(['loanId' => $loan['loanId'], 'status' => 'completed'], bn_loan_rules(), BN_PEN_ASOF);
    bn_assert_same('0.00', $p['amountAccrued'], 'completed loan');
    $p = compute_loan_penalty($loan, bn_loan_rules(['loanPenaltyEnabled' => 0]), BN_PEN_ASOF);
    bn_assert_same('0.00', $p['amountAccrued'], 'penalties switched off');
    bn_assert_throws(RuntimeException::class, fn () => compute_loan_penalty(
        $loan, bn_loan_rules(['loanPenaltyDailyAmount' => null]), BN_PEN_ASOF
    ), 'fixed/day with no amount refuses');
});

/* ----------------------------------------------------- contribution engine */

bn_test('contribution_fixed_5000_per_day_10_days_is_50000', function () {
    $p = compute_contribution_penalty(bn_contrib_rules(), BN_PEN_DUE, 100000000, 100000000, null, BN_PEN_ASOF);
    bn_assert_same(10, $p['daysCharged'], 'days charged');
    bn_assert_same('50000.00', $p['amountAccrued'], 'accrued');
    // Grace days (edge).
    $p = compute_contribution_penalty(
        bn_contrib_rules(['contributionPenaltyGracePeriodDays' => 4]), BN_PEN_DUE, 100000000, 100000000, null, BN_PEN_ASOF
    );
    bn_assert_same(6, $p['daysCharged'], 'days charged after 4 grace days');
    bn_assert_same('30000.00', $p['amountAccrued'], 'accrued after 4 grace days');
});

bn_test('contribution_nothing_owed_means_no_penalty', function () {
    $p = compute_contribution_penalty(bn_contrib_rules(), BN_PEN_DUE, 0, 100000000, null, BN_PEN_ASOF);
    bn_assert_same('0.00', $p['amountAccrued'], 'arrears 0');
});

bn_test('contribution_per_month_counts_whole_elapsed_months', function () {
    $rules = bn_contrib_rules(['contributionPenaltyPeriod' => 'month', 'contributionPenaltyMonthlyAmount' => '20000.00']);
    $p = compute_contribution_penalty($rules, BN_PEN_DUE, 100000, 100000, null, '2026-03-20');
    bn_assert_same(2, $p['periodsCharged'], 'months');
    bn_assert_same('40000.00', $p['amountAccrued'], 'accrued');
});

bn_test('bl6_contribution_base_is_full_obligation', function () {
    // 1% per day of the FULL obligation (100,000), 10 days = 10,000.
    $rules = bn_contrib_rules(['contributionPenaltyType' => 'percentage', 'contributionPenaltyDailyRate' => '1.00']);
    $a = compute_contribution_penalty($rules, BN_PEN_DUE, 3000000, 10000000, null, BN_PEN_ASOF);
    $b = compute_contribution_penalty($rules, BN_PEN_DUE, 8000000, 10000000, null, BN_PEN_ASOF);
    bn_assert_same('10000.00', $a['amountAccrued'], 'arrears 30,000 of 100,000');
    bn_assert_same('10000.00', $b['amountAccrued'], 'arrears 80,000 of 100,000 (same obligation, same penalty)');
    $c = compute_contribution_penalty($rules, BN_PEN_DUE, 3000000, 20000000, null, BN_PEN_ASOF);
    bn_assert_same('20000.00', $c['amountAccrued'], 'obligation 200,000 (penalty changes)');
    // Per-month percentage uses the monthly rate, whole months only.
    $m = compute_contribution_penalty(
        bn_contrib_rules(['contributionPenaltyType' => 'percentage', 'contributionPenaltyPeriod' => 'month',
            'contributionPenaltyMonthlyRate' => '10.00']),
        BN_PEN_DUE, 3000000, 10000000, null, '2026-03-20'
    );
    bn_assert_same('20000.00', $m['amountAccrued'], '10% per month x 2 months of 100,000');
});
