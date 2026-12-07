<?php
/**
 * P3-10: the per-group rules engine, in-process on the test DB.
 *
 *  - Every new rules.update writer round-trips through rules.get and rejects
 *    bad values with 422 (and a 422 changes nothing).
 *  - loanRulesMaxLoanAmount null/'' = no cap (stored 0.00, read as no cap).
 *  - D1 loansEnabled = 0: loans.request and loans.force refuse 422; an existing
 *    loan is untouched.
 *  - D2 loanMaxSavingsMultiple: request passes at exactly the limit and refuses
 *    at limit + 0.01; approve re-checks; repaid principal frees the limit;
 *    the service fee is not savings; force_loan is exempt.
 *  - Approval copies overdueLoanPolicy + the group's month-1 rate onto the loan.
 *
 * Borrower B: seed 10,000.00 + service fee 5,000.00 (not savings) -> savings
 * 10,000.00; multiple 3 -> limit 30,000.00.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require_once __DIR__ . '/../lib/scenario.php';

$bnRe = new stdClass();

function bn_re_ctx(stdClass $c): stdClass
{
    if (isset($c->groupId)) {
        return $c;
    }
    $c->chair = bn_fixture_user('Rules chair');
    $c->groupId = bn_fixture_group($c->chair, 'Rules engine');
    bn_rules($c->groupId, [
        'seedMoneyAmount' => '10000.00',
        'seedMoneyRequired' => 1,
        'seedMoneyDueDate' => bn_day(30),
        'monthlyContributionAmount' => '0.00',
        'monthlyContributionRequired' => 0,
        'serviceFeeAmount' => '5000.00',
        'serviceFeeRequired' => 1,
        'cycleDurationEndDate' => null,
        'loanInterestRateMonth1' => '10.00',
        'loanInterestRateMonth2' => '10.00',
        'loanInterestRateMonth3' => '10.00',
        'loanInterestCalculationMethod' => 'reduced_balance',
        'loanRulesMaxLoanAmount' => '1000000.00',
        'loanRulesMinRepaymentMonths' => 1,
        'loanRulesMaxRepaymentMonths' => 3,
        'loanRulesMaxActiveLoansByMember' => 3,
        'loanTermBandEnabled' => 0,
        'loanRepaymentDayOfMonth' => null,
        'guarantorsRequired' => 0,
        'requireArrearsClearedBeforeLoan' => 0,
        'requirePenaltiesClearedBeforeLoan' => 0,
        'loanPenaltyDailyAmount' => '5000.00',
        'loanPenaltyEnabled' => 1,
        'contributionPenaltyEnabled' => 1,
        'contributionPenaltyDailyAmount' => '5000.00',
    ]);
    $c->b = bn_fixture_member($c->groupId, 'member', 'B saver');
    $c->x = bn_fixture_member($c->groupId, 'member', 'X no savings');
    return $c;
}

function bn_re_get(stdClass $c): array
{
    return bn_call('get_rules', $c->chair, ['groupId' => $c->groupId], [], 200, 'rules.get');
}

function bn_re_set(stdClass $c, array $fields, int $expect, string $label): array
{
    return bn_call('update_rules', $c->chair, [], array_merge(['groupId' => $c->groupId], $fields), $expect, $label);
}

function bn_re_request(stdClass $c, string $uid, string $amount, int $months, int $expect, string $label): array
{
    return bn_call('request_loan', $uid, [], ['groupId' => $c->groupId, 'principalAmount' => $amount,
        'repaymentPeriod' => $months, 'purpose' => '[TEST] rules engine'], $expect, $label);
}

/** Assert a 422 envelope's error text contains $needle. */
function bn_re_error_has(array $env, string $needle, string $label): void
{
    $msg = (string) ($env['error'] ?? '');
    bn_assert_true(strpos($msg, $needle) !== false, "{$label}: message has '{$needle}' (got '{$msg}')");
}

bn_test('re_new_writers_round_trip_via_rules_get', function () use ($bnRe) {
    $c = bn_re_ctx($bnRe);
    bn_re_set($c, [
        'seedMoneyDueDate' => '2027-01-05',
        'cycleDurationStartDate' => '2027-01-01',
        'cycleDurationEndDate' => '2027-12-01',
        'loanRulesMinRepaymentMonths' => 1,
        'loanRulesMaxRepaymentMonths' => 36,
        'loanInterestMaxRepaymentMonths' => 36,
        'seedMoneyAllowPartialPayment' => true,
        'exitPayoutPolicy' => 'principal_plus_share',
        'overdueLoanPolicy' => 'rollover',
        'loansEnabled' => false,
        'loanMaxSavingsMultiple' => '0.5',
        'loanRulesMaxLoanAmount' => null,
    ], 200, 'set all new fields');
    $r = bn_re_get($c);
    bn_assert_same('2027-01-05 00:00:00', (string) $r['seedMoneyDueDate'], 'seedMoneyDueDate');
    bn_assert_same('2027-01-01 00:00:00', (string) $r['cycleDurationStartDate'], 'cycleDurationStartDate (not NOW())');
    bn_assert_same('2027-12-01 00:00:00', (string) $r['cycleDurationEndDate'], 'cycleDurationEndDate');
    bn_assert_same('1', (string) $r['loanRulesMinRepaymentMonths'], 'min months (edge 1)');
    bn_assert_same('36', (string) $r['loanRulesMaxRepaymentMonths'], 'max months (edge 36)');
    bn_assert_same('36', (string) $r['loanInterestMaxRepaymentMonths'], 'interest max months');
    bn_assert_same('1', (string) $r['seedMoneyAllowPartialPayment'], 'seed partial');
    bn_assert_same('principal_plus_share', $r['exitPayoutPolicy'], 'exitPayoutPolicy');
    bn_assert_same('rollover', $r['overdueLoanPolicy'], 'overdueLoanPolicy');
    bn_assert_same('0', (string) $r['loansEnabled'], 'loansEnabled off');
    bn_assert_same('0.50', $r['loanMaxSavingsMultiple'], 'multiple edge 0.5');
    bn_assert_same('0.00', $r['loanRulesMaxLoanAmount'], 'max loan null = no cap (stored 0.00)');

    bn_re_set($c, [
        'seedMoneyDueDate' => null,
        'cycleDurationEndDate' => '',
        'loanRulesMinRepaymentMonths' => '2',
        'loanRulesMaxRepaymentMonths' => 6,
        'loanInterestMaxRepaymentMonths' => 3,
        'seedMoneyAllowPartialPayment' => 'false',
        'exitPayoutPolicy' => 'none',
        'overdueLoanPolicy' => 'keep_on_loan',
        'loansEnabled' => 1,
        'loanMaxSavingsMultiple' => 20,
        'loanRulesMaxLoanAmount' => '',
    ], 200, 'second values');
    $r = bn_re_get($c);
    bn_assert_same(null, $r['seedMoneyDueDate'], 'seed due cleared');
    bn_assert_same(null, $r['cycleDurationEndDate'], 'cycle end cleared');
    bn_assert_same('2027-01-01 00:00:00', (string) $r['cycleDurationStartDate'], 'start kept');
    bn_assert_same('2', (string) $r['loanRulesMinRepaymentMonths'], 'min months');
    bn_assert_same('6', (string) $r['loanRulesMaxRepaymentMonths'], 'max months');
    bn_assert_same('3', (string) $r['loanInterestMaxRepaymentMonths'], 'interest max months');
    bn_assert_same('0', (string) $r['seedMoneyAllowPartialPayment'], 'seed partial off');
    bn_assert_same('none', $r['exitPayoutPolicy'], 'exit none');
    bn_assert_same('keep_on_loan', $r['overdueLoanPolicy'], 'keep_on_loan');
    bn_assert_same('1', (string) $r['loansEnabled'], 'loansEnabled on');
    bn_assert_same('20.00', $r['loanMaxSavingsMultiple'], 'multiple edge 20');
    bn_assert_same('0.00', $r['loanRulesMaxLoanAmount'], "max loan '' = no cap");

    bn_re_set($c, ['loanMaxSavingsMultiple' => null, 'exitPayoutPolicy' => 'principal_only',
        'cycleDurationEndDate' => '2027-12-01'], 200, 'clear multiple');
    $r = bn_re_get($c);
    bn_assert_same(null, $r['loanMaxSavingsMultiple'], 'multiple null = off');
    bn_assert_same('principal_only', $r['exitPayoutPolicy'], 'principal_only');
});

bn_test('re_new_writers_reject_bad_values_and_change_nothing', function () use ($bnRe) {
    $c = bn_re_ctx($bnRe);
    // Stored now: start 2027-01-01, end 2027-12-01, min 2, max 6.
    $before = bn_re_get($c);
    $bad = [
        ['seedMoneyDueDate', '2027-02-30'],
        ['seedMoneyDueDate', '05/01/2027'],
        ['seedMoneyDueDate', 20270105],
        ['seedMoneyDueDate', '2027-01-05 10:00:00'],
        ['cycleDurationStartDate', ''],
        ['cycleDurationStartDate', null],
        ['cycleDurationStartDate', '2027-12-01'],      // equal to the stored end
        ['cycleDurationStartDate', '2028-01-01'],      // past the stored end
        ['cycleDurationEndDate', '2027-01-01'],        // equal to the stored start
        ['cycleDurationEndDate', '2026-12-31'],        // before the stored start
        ['loanRulesMinRepaymentMonths', 0],
        ['loanRulesMinRepaymentMonths', 2.5],
        ['loanRulesMinRepaymentMonths', 'abc'],
        ['loanRulesMinRepaymentMonths', true],
        ['loanRulesMinRepaymentMonths', 7],            // > stored max 6
        ['loanRulesMaxRepaymentMonths', 37],
        ['loanRulesMaxRepaymentMonths', 1],            // < stored min 2
        ['loanInterestMaxRepaymentMonths', 0],
        ['loanInterestMaxRepaymentMonths', 37],
        ['seedMoneyAllowPartialPayment', 'maybe'],
        ['loansEnabled', 'maybe'],
        ['exitPayoutPolicy', 'all'],
        ['exitPayoutPolicy', null],
        ['overdueLoanPolicy', 'ROLLOVER'],
        ['loanMaxSavingsMultiple', '0.49'],
        ['loanMaxSavingsMultiple', '20.01'],
        ['loanMaxSavingsMultiple', 0],
        ['loanMaxSavingsMultiple', '3.001'],
        ['loanMaxSavingsMultiple', '-1'],
        ['loanMaxSavingsMultiple', 'abc'],
        ['loanRulesMaxLoanAmount', '-5'],
        ['loanRulesMaxLoanAmount', '1.234'],
    ];
    foreach ($bad as [$field, $value]) {
        bn_re_set($c, [$field => $value], 422, "bad {$field}=" . var_export($value, true));
    }
    // Both sides sent together: min > max refused even though each is in range.
    bn_re_set($c, ['loanRulesMinRepaymentMonths' => 5, 'loanRulesMaxRepaymentMonths' => 4], 422, 'min > max together');
    // A good field in the same body as a bad one is not written either.
    bn_re_set($c, ['exitPayoutPolicy' => 'none', 'loanMaxSavingsMultiple' => '50'], 422, 'mixed body');
    bn_assert_same($before, bn_re_get($c), 'a refused update changes nothing');
});

bn_test('re_max_loan_cleared_is_no_cap_and_a_cap_still_applies', function () use ($bnRe) {
    $c = bn_re_ctx($bnRe);
    bn_re_set($c, ['loanRulesMinRepaymentMonths' => 1, 'loanRulesMaxRepaymentMonths' => 3,
        'loanRulesMaxLoanAmount' => '1000.00'], 200, 'cap 1,000');
    bn_re_request($c, $c->x, '1000.01', 1, 422, 'over the cap');
    bn_re_set($c, ['loanRulesMaxLoanAmount' => null], 200, 'clear cap');
    $d = bn_re_request($c, $c->x, '5000000.00', 1, 201, 'no cap: large request accepted');
    $c->xPending = (string) $d['loan']['loanId'];
    $e = bn_call('loan_eligibility_endpoint', $c->x, ['groupId' => $c->groupId], [], 200, 'eligibility');
    bn_assert_same(null, $e['maxLoanAmount'], 'eligibility shows no cap as null, not 0.00');
    bn_call('reject_loan', $c->chair, [], ['loanId' => $c->xPending, 'rejectionReason' => '[TEST] done'], 200, 'reject the probe loan');
});

bn_test('re_d2_request_passes_at_exact_limit_refuses_at_limit_plus_cent', function () use ($bnRe) {
    $c = bn_re_ctx($bnRe);
    // Savings: seed 10,000 approved; service fee 5,000 approved is NOT savings.
    foreach ([['seed_money', '10000.00'], ['service_fee', '5000.00']] as [$type, $amount]) {
        $d = bn_call('record_payment', $c->chair, [], ['groupId' => $c->groupId, 'targetUid' => $c->b,
            'paymentType' => $type, 'paymentMethod' => 'cash', 'amount' => $amount], 201, "record {$type}");
        // C2: the chair's record for a member counts at once (no approve step).
        bn_assert_same(false, $d['awaitingApproval'], "{$type} counted at once");
    }
    bn_re_set($c, ['loanMaxSavingsMultiple' => '3'], 200, 'multiple 3');

    $env = bn_re_request($c, $c->b, '30000.01', 2, 422, 'limit + 0.01');
    bn_re_error_has($env, 'Your limit is MWK 30,000.00 (3 x your savings of MWK 10,000.00).', 'D2 request');
    bn_assert_same(0, count(bn_rows('SELECT loanId FROM loans WHERE groupId = :g AND borrowerId = :u',
        [':g' => $c->groupId, ':u' => $c->b])), 'no loan row written on refusal');

    $d = bn_re_request($c, $c->b, '30000.00', 2, 201, 'exactly the limit');
    $c->bLoan = (string) $d['loan']['loanId'];
    // A pending request already uses the limit: one more cent is refused.
    $env = bn_re_request($c, $c->b, '0.01', 1, 422, 'pending counts');
    bn_re_error_has($env, 'MWK 30,000.00', 'pending counts');
});

bn_test('re_d2_approve_rechecks_and_copies_overdue_policy_and_rate', function () use ($bnRe) {
    $c = bn_re_ctx($bnRe);
    bn_re_set($c, ['loanMaxSavingsMultiple' => '2'], 200, 'multiple 2');
    $env = bn_call('approve_loan', $c->chair, [], ['loanId' => $c->bLoan], 422, 'approve over limit');
    bn_re_error_has($env, "This member's limit is MWK 20,000.00 (2 x their savings of MWK 10,000.00).", 'D2 approve');
    bn_assert_same('pending', bn_row('SELECT status FROM loans WHERE loanId = :l', [':l' => $c->bLoan])['status'],
        'still pending after refusal');

    bn_re_set($c, ['loanMaxSavingsMultiple' => '3', 'overdueLoanPolicy' => 'rollover',
        'loanInterestRateMonth1' => '12.50'], 200, 'multiple 3, rollover, rate 12.50');
    bn_call('approve_loan', $c->chair, [], ['loanId' => $c->bLoan], 200, 'approve at exactly the limit');
    $row = bn_row('SELECT status, overduePolicy, overdueRatePct, interestRateMonth1 FROM loans WHERE loanId = :l',
        [':l' => $c->bLoan]);
    bn_assert_same('approved', $row['status'], 'approved');
    bn_assert_same('rollover', $row['overduePolicy'], 'overduePolicy copied');
    bn_assert_same('12.50', $row['overdueRatePct'], "group's month-1 rate copied");
    bn_assert_same('10.00', $row['interestRateMonth1'], 'loan keeps its own priced rate');

    // A later rules change does not touch the approved loan.
    bn_re_set($c, ['overdueLoanPolicy' => 'keep_on_loan', 'loanInterestRateMonth1' => '10.00'], 200, 'rules back');
    $row = bn_row('SELECT overduePolicy, overdueRatePct FROM loans WHERE loanId = :l', [':l' => $c->bLoan]);
    bn_assert_same('rollover', $row['overduePolicy'], 'policy fixed at approval');
    bn_assert_same('12.50', $row['overdueRatePct'], 'rate fixed at approval');

    // Principal repaid frees the limit; interest paid does not.
    // Month 1 of 30,000 / 2 at 10%: interest 3,000 + principal 15,000.
    $r = bn_call('record_repayment', $c->b, [], ['loanId' => $c->bLoan, 'amount' => '18000.00',
        'paymentMethod' => 'cash'], 201, 'repay month 1');
    bn_assert_same('15000.00', $r['allocation']['principalPortion'], 'principal portion');
    bn_call('approve_repayment', $c->chair, [], ['paymentId' => $r['payment']['paymentId']], 200, 'approve repay');
    bn_re_request($c, $c->b, '15000.01', 1, 422, 'owed 15,000 + 15,000.01 > 30,000');
    bn_re_request($c, $c->b, '15000.00', 1, 201, 'owed 15,000 + 15,000.00 = 30,000');
});

bn_test('re_d2_force_loan_is_exempt', function () use ($bnRe) {
    $c = bn_re_ctx($bnRe);
    // X has no savings: a request is refused, a forced loan is not.
    bn_re_request($c, $c->x, '100.00', 1, 422, 'no savings: request refused');
    // A forced loan is born approved, so it carries the group's overdue terms too.
    bn_re_set($c, ['overdueLoanPolicy' => 'rollover', 'loanInterestRateMonth1' => '12.50'], 200, 'rollover group');
    $d = bn_call('force_loan', $c->chair, [], ['groupId' => $c->groupId, 'borrowerId' => $c->x,
        'principalAmount' => '100.00', 'repaymentPeriod' => 1, 'forcedReason' => '[TEST] exempt'], 201, 'force exempt from D2');
    $row = bn_row('SELECT status, overduePolicy, overdueRatePct FROM loans WHERE loanId = :l',
        [':l' => (string) $d['loan']['loanId']]);
    bn_assert_same('approved', $row['status'], 'forced loan approved');
    bn_assert_same('rollover', $row['overduePolicy'], 'forced loan: overduePolicy copied');
    bn_assert_same('12.50', $row['overdueRatePct'], "forced loan: group's month-1 rate copied");
    bn_re_set($c, ['overdueLoanPolicy' => 'keep_on_loan', 'loanInterestRateMonth1' => '10.00'], 200, 'rules back');
});

bn_test('re_d1_loans_disabled_refuses_request_and_force_only', function () use ($bnRe) {
    $c = bn_re_ctx($bnRe);
    $before = bn_row('SELECT status, remainingBalance, amountRepaid FROM loans WHERE loanId = :l', [':l' => $c->bLoan]);
    bn_re_set($c, ['loansEnabled' => false], 200, 'savings-only club');

    $env = bn_re_request($c, $c->b, '100.00', 1, 422, 'request refused');
    bn_assert_same('This group does not give loans.', $env['error'] ?? null, 'plain request message');
    $env = bn_call('force_loan', $c->chair, [], ['groupId' => $c->groupId, 'borrowerId' => $c->x,
        'principalAmount' => '100.00', 'repaymentPeriod' => 1, 'forcedReason' => '[TEST]'], 422, 'force refused');
    bn_assert_same('This group does not give loans.', $env['error'] ?? null, 'plain force message');

    $after = bn_row('SELECT status, remainingBalance, amountRepaid FROM loans WHERE loanId = :l', [':l' => $c->bLoan]);
    bn_assert_same($before, $after, 'existing loan unaffected');
    bn_re_set($c, ['loansEnabled' => true], 200, 'lending back on');
});
