<?php
/**
 * Loan term band golden values (LAUNCH_PLAN P1-3, 1B): band 500,000, lower 2,
 * upper 3. Below the threshold gets the lower band; AT the threshold gets the
 * upper band (inclusive). Pure: no database; amounts in minor units.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

function bn_band_rules(array $override = []): array
{
    return array_merge([
        'loanRulesMinRepaymentMonths' => 1,
        'loanRulesMaxRepaymentMonths' => 6,
        'loanTermBandEnabled' => 1,
        'loanTermBandThreshold' => '500000.00',
        'loanTermBandLowerMaxMonths' => 2,
        'loanTermBandUpperMaxMonths' => 3,
    ], $override);
}

bn_test('term_band_499999_99_gives_max_2', function () {
    $b = loan_term_bounds_for_principal(bn_band_rules(), 49999999);
    bn_assert_same(2, $b['max'], 'max months');
    bn_assert_same('lower', $b['appliedBand'], 'applied band');
    bn_assert_same(true, $b['banded'], 'banded');
    bn_assert_same(50000000, $b['thresholdMinor'], 'threshold minor');
});

bn_test('term_band_500000_gives_max_3', function () {
    $b = loan_term_bounds_for_principal(bn_band_rules(), 50000000);
    bn_assert_same(3, $b['max'], 'max months');
    bn_assert_same('upper', $b['appliedBand'], 'applied band');
});

bn_test('term_band_disabled_uses_group_max', function () {
    $b = loan_term_bounds_for_principal(bn_band_rules(['loanTermBandEnabled' => 0]), 49999999);
    bn_assert_same(6, $b['max'], 'max months');
    bn_assert_same(false, $b['banded'], 'banded');
    bn_assert_same(null, $b['appliedBand'], 'applied band');
});

bn_test('term_band_enabled_but_threshold_missing_is_unbanded', function () {
    $b = loan_term_bounds_for_principal(bn_band_rules(['loanTermBandThreshold' => null]), 50000000);
    bn_assert_same(6, $b['max'], 'max months');
    bn_assert_same(false, $b['banded'], 'banded');
});
