<?php
/**
 * Money golden values (LAUNCH_PLAN P1-3, confirmed by spec-check 1B).
 * Pure: no database. Every amount is compared as an exact string or integer.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

$bnRates15 = ['month1' => '15', 'month2' => '15', 'month3' => '15'];

/** Sum a schedule column in minor units (exact). */
function bn_sum_minor(array $schedule, string $col): int
{
    $sum = 0;
    foreach ($schedule as $row) {
        $sum += money_to_minor($row[$col]);
    }
    return $sum;
}

bn_test('money_to_minor_1000000_is_100000000_minor', function () {
    bn_assert_same(100000000, money_to_minor('1000000'), "money_to_minor('1000000')");
});

bn_test('money_from_minor_100000000_is_1000000_00', function () {
    bn_assert_same('1000000.00', money_from_minor(100000000), 'money_from_minor(100000000)');
});

bn_test('money_round_trip_and_small_fractions', function () {
    bn_assert_same('1000000.00', money_from_minor(money_to_minor('1000000')), 'round trip 1000000');
    bn_assert_same(50, money_to_minor('0.5'), "money_to_minor('0.5')");
    bn_assert_same(1, money_to_minor('0.01'), "money_to_minor('0.01')");
    bn_assert_same('0.05', money_from_minor(5), 'money_from_minor(5)');
    bn_assert_same('-1.50', money_from_minor(-150), 'money_from_minor(-150)');
});

bn_test('money_to_minor_rejects_bad_input', function () {
    foreach (['1.234', '-5', '1e3', '', 'abc', '1,000', '12.'] as $bad) {
        bn_assert_throws(InvalidArgumentException::class, fn () => money_to_minor($bad), "money_to_minor('{$bad}')");
    }
});

bn_test('reduced_balance_400000_over_2_months_at_15_15_15', function () use ($bnRates15) {
    $r = compute_loan_schedule('400000', 2, $bnRates15, 'reduced_balance');
    bn_assert_same('60000.00', $r['schedule'][0]['interestDue'], 'month 1 interest');
    bn_assert_same('30000.00', $r['schedule'][1]['interestDue'], 'month 2 interest');
    bn_assert_same('90000.00', $r['totalInterest'], 'total interest');
    bn_assert_same('490000.00', $r['totalRepayment'], 'total repayment');
    bn_assert_same(40000000, bn_sum_minor($r['schedule'], 'principalDue'), 'principal sums to 400,000');
    bn_assert_same(49000000, bn_sum_minor($r['schedule'], 'totalDue'), 'schedule sums to total repayment');
});

bn_test('reduced_balance_600000_over_3_months_at_15_15_15', function () use ($bnRates15) {
    $r = compute_loan_schedule('600000', 3, $bnRates15, 'reduced_balance');
    bn_assert_same('90000.00', $r['schedule'][0]['interestDue'], 'month 1 interest');
    bn_assert_same('60000.00', $r['schedule'][1]['interestDue'], 'month 2 interest');
    bn_assert_same('30000.00', $r['schedule'][2]['interestDue'], 'month 3 interest');
    bn_assert_same('180000.00', $r['totalInterest'], 'total interest');
    bn_assert_same('780000.00', $r['totalRepayment'], 'total repayment');
    bn_assert_same(78000000, bn_sum_minor($r['schedule'], 'totalDue'), 'schedule sums to total repayment');
});

bn_test('flat_rate_30000_over_3_months_at_10pct_is_9000_interest', function () {
    // Months 2 and 3 carry different rates on purpose: flat rate must use
    // ONLY the month-1 rate (money.php:132, 1B).
    $r = compute_loan_schedule('30000', 3, ['month1' => '10', 'month2' => '7', 'month3' => '5'], 'flat_rate');
    bn_assert_same('9000.00', $r['totalInterest'], 'total interest');
    bn_assert_same('39000.00', $r['totalRepayment'], 'total repayment');
    foreach ($r['schedule'] as $i => $row) {
        bn_assert_same('3000.00', $row['interestDue'], 'month ' . ($i + 1) . ' interest');
        bn_assert_same('10.00', $row['interestRate'], 'month ' . ($i + 1) . ' rate');
    }
    bn_assert_same(3900000, bn_sum_minor($r['schedule'], 'totalDue'), 'schedule sums to total repayment');
});

bn_test('rounding_remainder_goes_to_final_instalment', function () use ($bnRates15) {
    // 1,000 over 3 months: 333.33 + 333.33 + 333.34 = 1,000.00 exactly.
    $r = compute_loan_schedule('1000', 3, $bnRates15, 'reduced_balance');
    bn_assert_same('333.33', $r['schedule'][0]['principalDue'], 'month 1 principal');
    bn_assert_same('333.33', $r['schedule'][1]['principalDue'], 'month 2 principal');
    bn_assert_same('333.34', $r['schedule'][2]['principalDue'], 'month 3 principal (remainder)');
    bn_assert_same(100000, bn_sum_minor($r['schedule'], 'principalDue'), 'principal reconciles');
    bn_assert_same(
        money_to_minor($r['totalRepayment']),
        bn_sum_minor($r['schedule'], 'totalDue'),
        'schedule sums to total repayment'
    );
});

bn_test('compute_loan_schedule_rejects_zero_principal_and_period', function () use ($bnRates15) {
    bn_assert_throws(InvalidArgumentException::class, fn () => compute_loan_schedule('0', 2, $bnRates15), 'zero principal');
    bn_assert_throws(InvalidArgumentException::class, fn () => compute_loan_schedule('1000', 0, $bnRates15), 'zero period');
    bn_assert_throws(InvalidArgumentException::class, fn () => compute_loan_schedule('1000', 2, $bnRates15, 'compound'), 'unknown method');
});
