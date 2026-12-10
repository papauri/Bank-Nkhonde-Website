<?php
/**
 * LIMITS_PLAN (owner 2026-12-10): an admin sets one member's own loan limits (max amount per loan, max loans at
 * once), higher or lower than the group rule; blank = the group rule. Request, approval and loans.eligibility read
 * the same helper; force_loan keeps the group rule (S4). Writes go through members.loanLimits (admin/chair only,
 * write-gated), each with an audit row shown in Activity to admins and that member only (S8).
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require_once __DIR__ . '/../lib/scenario.php';

$bnLim = new stdClass();

function bn_lim_ctx(stdClass $c): stdClass
{
    if (isset($c->groupId)) {
        return $c;
    }
    $c->chair = bn_fixture_user('Limits chair');
    $c->groupId = bn_fixture_group($c->chair, 'Limits');
    bn_rules($c->groupId, [
        'loanInterestRateMonth1' => '10.00',
        'loanInterestRateMonth2' => '10.00',
        'loanInterestRateMonth3' => '10.00',
        'loanInterestCalculationMethod' => 'reduced_balance',
        'loanRulesMaxLoanAmount' => '100000.00',
        'loanRulesMinRepaymentMonths' => 1,
        'loanRulesMaxRepaymentMonths' => 3,
        'loanRulesMaxActiveLoansByMember' => 3,
        'loanTermBandEnabled' => 0,
        'guarantorsRequired' => 0,
        'requireArrearsClearedBeforeLoan' => 0,
        'requirePenaltiesClearedBeforeLoan' => 0,
    ]);
    $c->admin = bn_fixture_member($c->groupId, 'admin', 'Limits admin');
    $c->treasurer = bn_fixture_member($c->groupId, 'treasurer', 'Limits treasurer');
    $c->alice = bn_fixture_member($c->groupId, 'member', 'Alice');
    $c->bob = bn_fixture_member($c->groupId, 'member', 'Bob');
    $c->carol = bn_fixture_member($c->groupId, 'member', 'Carol');
    $c->dave = bn_fixture_member($c->groupId, 'member', 'Dave');
    return $c;
}

function bn_lim_set(stdClass $c, string $by, string $uid, array $limits, int $expect, string $label): array
{
    return bn_call('set_member_loan_limits', $by, [], array_merge(['groupId' => $c->groupId, 'uid' => $uid], $limits),
        $expect, $label);
}

function bn_lim_request(stdClass $c, string $uid, string $amount, int $expect, string $label): array
{
    return bn_call('request_loan', $uid, [], ['groupId' => $c->groupId, 'principalAmount' => $amount,
        'repaymentPeriod' => 2, 'purpose' => '[TEST] limits'], $expect, $label);
}

function bn_lim_row(string $groupId, string $uid): array
{
    $r = bn_row('SELECT maxLoanAmount, maxActiveLoans FROM members WHERE groupId = :g AND uid = :u',
        [':g' => $groupId, ':u' => $uid]);
    return [
        'maxLoanAmount' => $r['maxLoanAmount'] === null ? null : (string) $r['maxLoanAmount'],
        'maxActiveLoans' => $r['maxActiveLoans'] === null ? null : (int) $r['maxActiveLoans'],
    ];
}

bn_test('limits_write_access_and_validation', function () use ($bnLim) {
    $c = bn_lim_ctx($bnLim);

    // S7: write-gated, never exempt.
    bn_assert_same(true, bn_route_is_write('members.loanLimits', 'POST'), 'members.loanLimits is a gated write');
    bn_assert_same(false, bn_route_is_exempt('members.loanLimits'), 'not on the write-gate exempt list');

    // S7: a treasurer and a plain member get 403; nothing written.
    bn_lim_set($c, $c->treasurer, $c->alice, ['maxLoanAmount' => '250000'], 403, 'treasurer refused');
    bn_lim_set($c, $c->carol, $c->alice, ['maxLoanAmount' => '250000'], 403, 'member refused');
    bn_lim_set($c, $c->alice, $c->alice, ['maxActiveLoans' => 9], 403, 'member cannot raise their own');
    // Governance: no admin sets their own limits; a plain admin never acts on the chair.
    $r = bn_lim_set($c, $c->admin, $c->admin, ['maxLoanAmount' => '900000'], 403, 'admin cannot set their own');
    bn_assert_same('Another admin must change your own loan limits.', $r['error'] ?? null, 'own-limits reason');
    bn_lim_set($c, $c->chair, $c->chair, ['maxActiveLoans' => 9], 403, 'chair cannot set their own');
    bn_lim_set($c, $c->admin, $c->chair, ['maxLoanAmount' => '900000'], 403, "admin cannot set the chair's");
    foreach ([$c->admin, $c->chair] as $who) {
        bn_assert_same(['maxLoanAmount' => null, 'maxActiveLoans' => null], bn_lim_row($c->groupId, $who),
            'admin/chair row untouched');
    }
    bn_assert_same(['maxLoanAmount' => null, 'maxActiveLoans' => null], bn_lim_row($c->groupId, $c->alice),
        'row untouched after refusals');
    bn_assert_same(0, (int) bn_row("SELECT COUNT(*) AS n FROM audit_logs WHERE groupId = :g "
        . "AND action = 'members.loanLimitsChanged'", [':g' => $c->groupId])['n'], 'no audit row after refusals');

    // S6: 0 refused (a member value never means "no cap"), and other bad values.
    bn_lim_set($c, $c->chair, $c->alice, ['maxLoanAmount' => '0'], 422, 'amount 0 refused');
    bn_lim_set($c, $c->chair, $c->alice, ['maxLoanAmount' => '0.00'], 422, 'amount 0.00 refused');
    bn_lim_set($c, $c->chair, $c->alice, ['maxLoanAmount' => '-5'], 422, 'negative amount refused');
    bn_lim_set($c, $c->chair, $c->alice, ['maxLoanAmount' => '10.555'], 422, '3 decimals refused');
    bn_lim_set($c, $c->chair, $c->alice, ['maxActiveLoans' => 0], 422, 'count 0 refused');
    bn_lim_set($c, $c->chair, $c->alice, ['maxActiveLoans' => '1.5'], 422, 'count 1.5 refused');
    bn_lim_set($c, $c->chair, $c->alice, ['maxActiveLoans' => 'abc'], 422, 'count text refused');
    bn_lim_set($c, $c->chair, $c->alice, [], 422, 'no limit given');
    $stranger = bn_fixture_user('Not in group');
    bn_lim_set($c, $c->chair, $stranger, ['maxActiveLoans' => 2], 404, 'not a member of this group');
    bn_assert_same(['maxLoanAmount' => null, 'maxActiveLoans' => null], bn_lim_row($c->groupId, $c->alice),
        'row untouched after bad values');

    // An admin (not only the chair) may set limits.
    $d = bn_lim_set($c, $c->admin, $c->alice, ['maxLoanAmount' => '250000', 'maxActiveLoans' => 1], 200, 'admin sets');
    bn_assert_same('250000.00', $d['maxLoanAmount'], 'amount stored as decimal');
    bn_assert_same(1, $d['maxActiveLoans'], 'count stored');
    bn_assert_same(['maxLoanAmount' => '250000.00', 'maxActiveLoans' => 1], bn_lim_row($c->groupId, $c->alice),
        'DB row');
});

bn_test('limits_eligibility_reports_member_and_group_rule', function () use ($bnLim) {
    $c = bn_lim_ctx($bnLim);
    // Blank override: the group's rule.
    $e = bn_call('loan_eligibility_endpoint', $c->bob, ['groupId' => $c->groupId], [], 200, 'bob eligibility');
    bn_assert_same('100000.00', $e['maxLoanAmount'], 'bob: group amount');
    bn_assert_same('group', $e['maxLoanAmountSource'], 'bob: amount source group');
    bn_assert_same(3, $e['maxActiveLoans'], 'bob: group count');
    bn_assert_same('group', $e['maxActiveLoansSource'], 'bob: count source group');

    // Override ABOVE the group amount, BELOW the group count.
    $e = bn_call('loan_eligibility_endpoint', $c->alice, ['groupId' => $c->groupId], [], 200, 'alice eligibility');
    bn_assert_same('250000.00', $e['maxLoanAmount'], 'alice: her own amount');
    bn_assert_same('member', $e['maxLoanAmountSource'], 'alice: amount source member');
    bn_assert_same(1, $e['maxActiveLoans'], 'alice: her own count');
    bn_assert_same('member', $e['maxActiveLoansSource'], 'alice: count source member');

    // The admin uid-override reads ALICE's limits, not the chair's.
    $e = bn_call('loan_eligibility_endpoint', $c->chair, ['groupId' => $c->groupId, 'uid' => $c->alice], [], 200,
        'chair reads alice');
    bn_assert_same('250000.00', $e['maxLoanAmount'], 'uid-override: the target member limit');
});

bn_test('limits_request_above_below_and_count', function () use ($bnLim) {
    $c = bn_lim_ctx($bnLim);
    // Above the group cap, within her own: accepted.
    $d = bn_lim_request($c, $c->alice, '200000', 201, 'alice asks above the group cap');
    $c->aliceA = (string) $d['loan']['loanId'];
    $over = bn_lim_request($c, $c->alice, '1000', 409, 'second request refused at the count');  // 1 pending
    bn_assert_true(strpos((string) ($over['error'] ?? ''), 'at most 1 loan at once') !== false,
        'count reason is plain: ' . ($over['error'] ?? ''));

    // Below the group cap: refused above her own limit, with the limit in the message.
    bn_lim_set($c, $c->chair, $c->bob, ['maxLoanAmount' => '50000'], 200, 'bob lower');
    $r = bn_lim_request($c, $c->bob, '60000', 422, 'bob above his own limit');
    bn_assert_same('Your limit is MWK 50,000.00 per loan.', $r['error'] ?? null, 'amount reason');
    bn_lim_request($c, $c->bob, '50000', 201, 'bob at his limit');

    // Cleared ("" = group rule): the group cap applies again.
    bn_lim_set($c, $c->chair, $c->bob, ['maxLoanAmount' => ''], 200, 'bob cleared');
    bn_assert_same(null, bn_lim_row($c->groupId, $c->bob)['maxLoanAmount'], 'cleared to NULL');
    bn_lim_request($c, $c->bob, '60000', 201, 'bob back on the group rule');
    bn_lim_request($c, $c->bob, '100000.01', 422, 'group cap still applies');
});

bn_test('limits_approval_own_pending_loan_and_count_S1', function () use ($bnLim) {
    $c = bn_lim_ctx($bnLim);
    // Max 1: her own pending loan is not counted against itself.
    bn_call('approve_loan', $c->chair, [], ['loanId' => $c->aliceA], 200, 'alice A approved with max 1');

    // A second loan: raise to 2, request, lower to 1, then approval refuses (A is approved and owed).
    bn_lim_set($c, $c->chair, $c->alice, ['maxActiveLoans' => 2], 200, 'alice raised to 2');
    $d = bn_lim_request($c, $c->alice, '10000', 201, 'alice B');
    $aliceB = (string) $d['loan']['loanId'];
    bn_lim_set($c, $c->chair, $c->alice, ['maxActiveLoans' => 1], 200, 'alice lowered to 1');
    $r = bn_call('approve_loan', $c->chair, [], ['loanId' => $aliceB], 409, 'second loan refused at approval');
    bn_assert_true(strpos((string) ($r['error'] ?? ''), 'at most 1 loan') !== false, 'approval count reason');
    bn_assert_same('pending', bn_row('SELECT status FROM loans WHERE loanId = :l', [':l' => $aliceB])['status'],
        'B still pending');
    bn_assert_same(0, (int) bn_row('SELECT COUNT(*) AS n FROM loan_repayment_schedule WHERE loanId = :l',
        [':l' => $aliceB])['n'], 'no schedule written');
});

bn_test('limits_approval_uses_approved_amount_and_borrower_limit_S2', function () use ($bnLim) {
    $c = bn_lim_ctx($bnLim);
    bn_lim_set($c, $c->chair, $c->dave, ['maxLoanAmount' => '200000'], 200, 'dave 200k');
    $d = bn_lim_request($c, $c->dave, '100000', 201, 'dave asks 100k');
    $daveLoan = (string) $d['loan']['loanId'];
    bn_lim_set($c, $c->chair, $c->dave, ['maxLoanAmount' => '50000'], 200, 'dave lowered to 50k');
    // The approver's own high limit must not be the one used (the chair sets the approving admin's).
    bn_lim_set($c, $c->chair, $c->admin, ['maxLoanAmount' => '500000'], 200, 'approving admin has a high limit');

    $r = bn_call('approve_loan', $c->admin, [], ['loanId' => $daveLoan], 422, 'full amount over the borrower limit');
    bn_assert_true(strpos((string) ($r['error'] ?? ''), 'MWK 50,000.00') !== false, 'approval amount reason');
    bn_call('approve_loan', $c->admin, [], ['loanId' => $daveLoan, 'approvedAmount' => '50000.01'], 422,
        'one tambala over refused');
    bn_call('approve_loan', $c->admin, [], ['loanId' => $daveLoan, 'approvedAmount' => '50000'], 200,
        'approved at the limit');
    bn_assert_same('50000.00', bn_row('SELECT approvedAmount FROM loans WHERE loanId = :l',
        [':l' => $daveLoan])['approvedAmount'], 'approved amount stored');
});

bn_test('limits_force_loan_keeps_group_rule_S4', function () use ($bnLim) {
    $c = bn_lim_ctx($bnLim);
    // Carol: own limit 10k and 1 loan, with a pending loan already (count full).
    bn_lim_set($c, $c->chair, $c->carol, ['maxLoanAmount' => '10000', 'maxActiveLoans' => 1], 200, 'carol low');
    bn_lim_request($c, $c->carol, '10000', 201, 'carol pending loan');
    $body = ['groupId' => $c->groupId, 'borrowerId' => $c->carol, 'repaymentPeriod' => 1,
        'forcedReason' => '[TEST] limits force'];
    bn_call('force_loan', $c->chair, [], $body + ['principalAmount' => '50000'], 201,
        'force above her own limit and with her count full');
    bn_call('force_loan', $c->chair, [], $body + ['principalAmount' => '100000.01'], 422,
        'force still held to the group cap');
});

bn_test('limits_audit_and_activity_S8', function () use ($bnLim) {
    $c = bn_lim_ctx($bnLim);
    $rows = bn_rows("SELECT performedBy, changesBeforeJson, changesAfterJson FROM audit_logs WHERE groupId = :g "
        . "AND action = 'members.loanLimitsChanged' AND entityId = :u ORDER BY timestamp ASC, logId ASC",
        [':g' => $c->groupId, ':u' => $c->alice]);
    bn_assert_same(3, count($rows), 'one audit row per change of alice');
    $first = null;
    foreach ($rows as $r) {
        $after = json_decode((string) $r['changesAfterJson'], true);
        if (($after['maxLoanAmount'] ?? null) === '250000.00' && ($after['maxActiveLoans'] ?? null) === 1
            && $first === null && $r['performedBy'] === $c->admin) {
            $first = [$r, $after];
        }
    }
    bn_assert_true($first !== null, 'the admin first change is recorded');
    bn_assert_same('Per loan: group rule -> MWK 250,000.00; Loans at once: group rule -> 1', $first[1]['limitsText'],
        'old and new as text');
    bn_assert_same(['maxLoanAmount' => null, 'maxActiveLoans' => null],
        json_decode((string) $first[0]['changesBeforeJson'], true), 'old values');

    // Saving the same values writes nothing.
    $d = bn_lim_set($c, $c->chair, $c->alice, ['maxLoanAmount' => '250000.00', 'maxActiveLoans' => 1], 200, 'no-op');
    bn_assert_same(false, $d['changed'], 'reported as unchanged');
    bn_assert_same(3, (int) bn_row("SELECT COUNT(*) AS n FROM audit_logs WHERE groupId = :g "
        . "AND action = 'members.loanLimitsChanged' AND entityId = :u", [':g' => $c->groupId, ':u' => $c->alice])['n'],
        'no audit row for a no-op');

    $aliceRows = static function (string $viewer) use ($c): array {
        $a = bn_call('activity_list', $viewer, ['groupId' => $c->groupId, 'perPage' => 'all', 'type' => 'member'], [],
            200, 'activity');
        return array_values(array_filter($a['rows'], static fn ($r) => $r['forName'] === '[TEST] Alice'
            && strpos($r['what'], 'Loan limits changed: ') === 0));
    };
    $chairSees = $aliceRows($c->chair);
    bn_assert_same(3, count($chairSees), 'the chair sees every limit change of alice');
    bn_assert_true(in_array('Loan limits changed: Per loan: group rule -> MWK 250,000.00; Loans at once: group rule -> 1',
        array_column($chairSees, 'what'), true), 'activity text carries old and new');
    bn_assert_same(null, $chairSees[0]['amount'], 'no amount on a limit change');
    bn_assert_same(3, count($aliceRows($c->alice)), 'alice sees her own');
    bn_assert_same(0, count($aliceRows($c->bob)), 'another member does not see alice limits');
});
