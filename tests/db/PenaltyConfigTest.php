<?php
/**
 * Penalty config gate: rules.update refuses (422, nothing written) any
 * RESULTING rule set with a penalty switched on that the engine cannot price,
 * and a new group is born with both penalties off so it is valid by default.
 *
 * The field each type/period needs mirrors compute_loan_penalty() and
 * compute_contribution_penalty():
 *   loan  fixed/day DailyAmount, fixed/month MonthlyAmount, percentage loanPenaltyRate
 *   contribution fixed/day DailyAmount, fixed/month MonthlyAmount,
 *   percentage/day DailyRate, percentage/month MonthlyRate.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require_once __DIR__ . '/../lib/scenario.php';

$bnPc = new stdClass();

function bn_pc_ctx(stdClass $c): stdClass
{
    if (!isset($c->groupId)) {
        $c->chair = bn_fixture_user('Penalty config chair');
        $c->groupId = bn_fixture_group($c->chair, 'Penalty config');
    }
    return $c;
}

function bn_pc_get(stdClass $c): array
{
    return bn_call('get_rules', $c->chair, ['groupId' => $c->groupId], [], 200, 'rules.get');
}

function bn_pc_set(stdClass $c, array $fields, int $expect, string $label): array
{
    return bn_call('update_rules', $c->chair, [], array_merge(['groupId' => $c->groupId], $fields), $expect, $label);
}

/** 422 with the exact sentence, and the whole stored row unchanged. */
function bn_pc_refused(stdClass $c, array $fields, string $message, string $label): void
{
    $before = bn_pc_get($c);
    $env = bn_pc_set($c, $fields, 422, $label);
    bn_assert_same($message, (string) ($env['error'] ?? ''), "{$label}: message");
    bn_assert_same($before, bn_pc_get($c), "{$label}: nothing written");
}

/** Turn both penalties off and clear every figure (direct, scoped). */
function bn_pc_reset(stdClass $c): void
{
    bn_rules($c->groupId, [
        'loanPenaltyEnabled' => 0, 'loanPenaltyType' => 'fixed', 'loanPenaltyPeriod' => 'day',
        'loanPenaltyDailyAmount' => null, 'loanPenaltyMonthlyAmount' => null, 'loanPenaltyRate' => '0.00',
        'contributionPenaltyEnabled' => 0, 'contributionPenaltyType' => 'fixed', 'contributionPenaltyPeriod' => 'day',
        'contributionPenaltyDailyAmount' => null, 'contributionPenaltyMonthlyAmount' => null,
        'contributionPenaltyDailyRate' => '0.00', 'contributionPenaltyMonthlyRate' => '0.00',
    ]);
}

const BN_PC_LOAN_DAY = 'Set the late-loan penalty amount per day, or turn the penalty off.';
const BN_PC_LOAN_MONTH = 'Set the late-loan penalty amount per month, or turn the penalty off.';
const BN_PC_LOAN_RATE_DAY = 'Set the late-loan penalty rate per day, or turn the penalty off.';
const BN_PC_LOAN_RATE_MONTH = 'Set the late-loan penalty rate per month, or turn the penalty off.';
const BN_PC_CON_DAY = 'Set the late-contribution penalty amount per day, or turn the penalty off.';
const BN_PC_CON_MONTH = 'Set the late-contribution penalty amount per month, or turn the penalty off.';
const BN_PC_CON_RATE_DAY = 'Set the late-contribution penalty rate per day, or turn the penalty off.';
const BN_PC_CON_RATE_MONTH = 'Set the late-contribution penalty rate per month, or turn the penalty off.';

bn_test('pc_validator_pure_cases', function () {
    require_once __DIR__ . '/../../api/handlers/rules.php';
    $off = ['loanPenaltyEnabled' => '0', 'contributionPenaltyEnabled' => '0'];
    bn_assert_same(null, rules_penalty_config_error($off), 'both off, no figures: valid');
    // Enabled defaults to 1 exactly as the engines read it.
    bn_assert_true(rules_penalty_config_error(['contributionPenaltyEnabled' => '0']) !== null,
        'loan enabled missing = on, no type: refused');
    $loanOn = $off + ['loanPenaltyType' => 'fixed', 'loanPenaltyPeriod' => 'day'];
    $loanOn['loanPenaltyEnabled'] = '1';
    bn_assert_same(BN_PC_LOAN_DAY, rules_penalty_config_error($loanOn + ['loanPenaltyDailyAmount' => null]), 'null');
    bn_assert_same(BN_PC_LOAN_DAY, rules_penalty_config_error($loanOn + ['loanPenaltyDailyAmount' => '0.00']), '0.00');
    bn_assert_same(BN_PC_LOAN_DAY, rules_penalty_config_error($loanOn + ['loanPenaltyDailyAmount' => 'abc']), 'garbage');
    bn_assert_same(null, rules_penalty_config_error($loanOn + ['loanPenaltyDailyAmount' => '0.01']), 'one tambala');
    // An unknown period falls back to 'day', as the engine does.
    $odd = array_merge($loanOn, ['loanPenaltyPeriod' => 'week', 'loanPenaltyMonthlyAmount' => '10.00']);
    bn_assert_same(BN_PC_LOAN_DAY, rules_penalty_config_error($odd), 'unknown period reads as day');
    $con = $off + ['contributionPenaltyType' => 'percentage', 'contributionPenaltyPeriod' => 'month',
        'contributionPenaltyDailyRate' => '5.00', 'contributionPenaltyMonthlyRate' => '0.00'];
    $con['contributionPenaltyEnabled'] = 1;
    bn_assert_same(BN_PC_CON_RATE_MONTH, rules_penalty_config_error($con), 'percentage/month ignores the day rate');
    $con['contributionPenaltyMonthlyRate'] = '0.01';
    bn_assert_same(null, rules_penalty_config_error($con), 'percentage/month 0.01 valid');
});

bn_test('pc_new_group_defaults_are_valid', function () use ($bnPc) {
    $c = bn_pc_ctx($bnPc);
    require_once __DIR__ . '/../../api/handlers/rules.php';
    $row = rules_select_row(bn_pdo(), $c->groupId);
    bn_assert_true(is_array($row), 'new group has a rules row');
    bn_assert_same('0', (string) $row['loanPenaltyEnabled'], 'loan penalty born off');
    bn_assert_same('0', (string) $row['contributionPenaltyEnabled'], 'contribution penalty born off');
    bn_assert_same(null, rules_penalty_config_error($row), 'new group passes the validator');
    bn_pc_set($c, ['seedMoneyAmount' => '1000.00'], 200, 'unrelated save on a new group');
});

bn_test('pc_invalid_combinations_refused_and_nothing_written', function () use ($bnPc) {
    $c = bn_pc_ctx($bnPc);
    bn_pc_reset($c);
    $loan = ['loanPenaltyEnabled' => true];
    $con = ['contributionPenaltyEnabled' => true];

    // Turning on alone: the stored row has no amount (the merge case).
    bn_pc_refused($c, $loan, BN_PC_LOAN_DAY, 'loan on, no amount');
    bn_pc_refused($c, $loan + ['loanPenaltyDailyAmount' => '0.00'], BN_PC_LOAN_DAY, 'loan fixed/day 0.00');
    bn_pc_refused($c, $loan + ['loanPenaltyPeriod' => 'month', 'loanPenaltyDailyAmount' => '100.00'],
        BN_PC_LOAN_MONTH, 'loan fixed/month with only a daily amount');
    bn_pc_refused($c, $loan + ['loanPenaltyType' => 'percentage', 'loanPenaltyDailyAmount' => '100.00'],
        BN_PC_LOAN_RATE_DAY, 'loan percentage/day no rate');
    bn_pc_refused($c, $loan + ['loanPenaltyType' => 'percentage', 'loanPenaltyPeriod' => 'month',
        'loanPenaltyRate' => '0.00'], BN_PC_LOAN_RATE_MONTH, 'loan percentage/month rate 0');

    bn_pc_refused($c, $con, BN_PC_CON_DAY, 'contribution on, no amount');
    bn_pc_refused($c, $con + ['contributionPenaltyDailyAmount' => '0.00'], BN_PC_CON_DAY, 'contribution fixed/day 0.00');
    bn_pc_refused($c, $con + ['contributionPenaltyPeriod' => 'month', 'contributionPenaltyDailyAmount' => '100.00'],
        BN_PC_CON_MONTH, 'contribution fixed/month with only a daily amount');
    bn_pc_refused($c, $con + ['contributionPenaltyType' => 'percentage', 'contributionPenaltyMonthlyRate' => '2.00'],
        BN_PC_CON_RATE_DAY, 'contribution percentage/day with only the monthly rate');
    bn_pc_refused($c, $con + ['contributionPenaltyType' => 'percentage', 'contributionPenaltyPeriod' => 'month',
        'contributionPenaltyDailyRate' => '2.00'], BN_PC_CON_RATE_MONTH,
        'contribution percentage/month with only the daily rate');

    // One valid penalty in the same body is not written either.
    bn_pc_refused($c, $loan + ['loanPenaltyDailyAmount' => '500.00'] + $con, BN_PC_CON_DAY,
        'valid loan + invalid contribution together');
});

bn_test('pc_merge_with_stored_row_is_validated', function () use ($bnPc) {
    $c = bn_pc_ctx($bnPc);
    bn_pc_reset($c);
    bn_pc_set($c, ['loanPenaltyEnabled' => true, 'loanPenaltyDailyAmount' => '500.00',
        'contributionPenaltyEnabled' => true, 'contributionPenaltyPeriod' => 'month',
        'contributionPenaltyMonthlyAmount' => '2000.00'], 200, 'both valid');
    // Switching only the type leaves no rate.
    bn_pc_refused($c, ['loanPenaltyType' => 'percentage'], BN_PC_LOAN_RATE_DAY, 'type switch with no rate');
    // Switching only the period leaves no monthly amount.
    bn_pc_refused($c, ['loanPenaltyPeriod' => 'month'], BN_PC_LOAN_MONTH, 'period switch with no monthly amount');
    // Clearing the amount the active mode uses.
    bn_pc_refused($c, ['contributionPenaltyMonthlyAmount' => null], BN_PC_CON_MONTH, 'monthly amount cleared');
    // Clearing an amount the active mode does NOT use is fine.
    bn_pc_set($c, ['loanPenaltyMonthlyAmount' => null], 200, 'unused monthly amount cleared');
});

bn_test('pc_valid_combinations_save', function () use ($bnPc) {
    $c = bn_pc_ctx($bnPc);
    bn_pc_reset($c);
    $cases = [
        [['loanPenaltyEnabled' => true, 'loanPenaltyType' => 'fixed', 'loanPenaltyPeriod' => 'day',
            'loanPenaltyDailyAmount' => '500.00'], 'loanPenaltyDailyAmount', '500.00'],
        [['loanPenaltyPeriod' => 'month', 'loanPenaltyMonthlyAmount' => '2000.00'], 'loanPenaltyMonthlyAmount', '2000.00'],
        [['loanPenaltyType' => 'percentage', 'loanPenaltyPeriod' => 'day', 'loanPenaltyRate' => '1.50'],
            'loanPenaltyRate', '1.50'],
        [['loanPenaltyPeriod' => 'month', 'loanPenaltyRate' => '0.01'], 'loanPenaltyPeriod', 'month'],
        [['contributionPenaltyEnabled' => true, 'contributionPenaltyType' => 'fixed',
            'contributionPenaltyPeriod' => 'day', 'contributionPenaltyDailyAmount' => '0.01'],
            'contributionPenaltyDailyAmount', '0.01'],
        [['contributionPenaltyPeriod' => 'month', 'contributionPenaltyMonthlyAmount' => '3000.00'],
            'contributionPenaltyMonthlyAmount', '3000.00'],
        [['contributionPenaltyType' => 'percentage', 'contributionPenaltyPeriod' => 'day',
            'contributionPenaltyDailyRate' => '2.00'], 'contributionPenaltyDailyRate', '2.00'],
        [['contributionPenaltyPeriod' => 'month', 'contributionPenaltyMonthlyRate' => '100.00'],
            'contributionPenaltyMonthlyRate', '100.00'],
    ];
    foreach ($cases as $i => [$fields, $key, $want]) {
        bn_pc_set($c, $fields, 200, "valid case {$i}");
        bn_assert_same($want, (string) bn_pc_get($c)[$key], "valid case {$i}: {$key} stored");
    }
});

bn_test('pc_disabling_without_amount_saves', function () use ($bnPc) {
    $c = bn_pc_ctx($bnPc);
    bn_pc_reset($c);
    // A stored broken row (like the old QA groups): enabled, fixed/day, no amount.
    bn_rules($c->groupId, ['loanPenaltyEnabled' => 1, 'contributionPenaltyEnabled' => 1]);
    // Any save is validated on the RESULT, so an unrelated save is refused.
    bn_pc_refused($c, ['seedMoneyAmount' => '1.00'], BN_PC_LOAN_DAY, 'unrelated save on a broken row');
    bn_pc_refused($c, ['loanPenaltyEnabled' => false], BN_PC_CON_DAY, 'loan off, contribution still broken');
    bn_pc_set($c, ['loanPenaltyEnabled' => false, 'contributionPenaltyEnabled' => '0'], 200, 'both off, no amount');
    $got = bn_pc_get($c);
    bn_assert_same('0', (string) $got['loanPenaltyEnabled'], 'loan off stored');
    bn_assert_same('0', (string) $got['contributionPenaltyEnabled'], 'contribution off stored');
    bn_assert_same(null, $got['contributionPenaltyDailyAmount'], 'no amount invented');
});
