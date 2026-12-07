<?php
/**
 * Loan gate "block a new loan while the member owes overdue contributions /
 * unpaid penalties" (group_rules.requireArrearsClearedBeforeLoan and
 * requirePenaltiesClearedBeforeLoan), end to end on the test DB.
 *
 * Owner 2026-12-07: "should overdue contributions block a loan? -> can be set
 * on or off by group admin". The toggles are flipped through rules.update (the
 * same call Manage Loans > Loan settings makes), never by a direct UPDATE.
 *
 * Two groups, both date-robust (no seed money, no service fee, so only the
 * monthly contribution can be owed):
 *   - OVERDUE: cycle from 1 January this year, due on the 1st, 50,000/month,
 *     fixed penalty 1,000/day. Every month whose 1st is before today is late.
 *   - NOT YET DUE: cycle from the 1st of this month, due on the last day, so
 *     this month is owed but never late (late = due date BEFORE today).
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require_once __DIR__ . '/../lib/scenario.php';

$bnGate = new stdClass();

/** Loan rules shared by both groups (LoansTest's block, gates OFF). */
function bn_gate_loan_rules(): array
{
    return [
        'loanInterestRateMonth1' => '15.00',
        'loanInterestRateMonth2' => '15.00',
        'loanInterestRateMonth3' => '15.00',
        'loanInterestCalculationMethod' => 'reduced_balance',
        'loanRulesMaxLoanAmount' => '1000000.00',
        'loanRulesMinRepaymentMonths' => 1,
        'loanRulesMaxRepaymentMonths' => 3,
        'loanRulesMaxActiveLoansByMember' => 5,
        'loanTermBandEnabled' => 0,
        'loanRepaymentDayOfMonth' => null,
        'loanMaxSavingsMultiple' => null,
        'guarantorsRequired' => 0,
        'requireArrearsClearedBeforeLoan' => 0,
        'requirePenaltiesClearedBeforeLoan' => 0,
        'seedMoneyAmount' => '0.00',
        'seedMoneyRequired' => 0,
        'serviceFeeRequired' => 0,
        'monthlyContributionAmount' => '50000.00',
        'monthlyContributionRequired' => 1,
        'cycleDurationEndDate' => null,
        'cycleDurationMonths' => 0,
        'contributionPenaltyEnabled' => 1,
        'contributionPenaltyType' => 'fixed',
        'contributionPenaltyPeriod' => 'day',
        'contributionPenaltyDailyAmount' => '1000.00',
        'contributionPenaltyGracePeriodDays' => 0,
    ];
}

/** How many monthly contributions are late today in the OVERDUE group (due on the 1st). */
function bn_gate_overdue_month_count(): int
{
    $today = new DateTimeImmutable('today');
    $month = (int) $today->format('n');
    // The 1st of this month is only late once today is past it.
    return (int) $today->format('j') > 1 ? $month : $month - 1;
}

function bn_gate_ctx(stdClass $c): stdClass
{
    if (isset($c->groupId)) {
        return $c;
    }
    $c->chair = bn_fixture_user('Gate chair');
    $c->groupId = bn_fixture_group($c->chair, 'Loan gate overdue');
    bn_rules($c->groupId, array_merge(bn_gate_loan_rules(), [
        'cycleDurationStartDate' => (new DateTimeImmutable('first day of january this year'))->format('Y-m-d 00:00:00'),
        'monthlyContributionDayOfMonth' => 1,
    ]));
    $c->late = bn_fixture_member($c->groupId, 'member', 'Gate late member');
    $c->admin = bn_fixture_member($c->groupId, 'admin', 'Gate admin');

    $c->groupN = bn_fixture_group($c->chair, 'Loan gate not yet due');
    bn_rules($c->groupN, array_merge(bn_gate_loan_rules(), [
        'cycleDurationStartDate' => (new DateTimeImmutable('first day of this month'))->format('Y-m-d 00:00:00'),
        'monthlyContributionDayOfMonth' => null,
    ]));
    $c->current = bn_fixture_member($c->groupN, 'member', 'Gate not-yet-due member');
    return $c;
}

function bn_gate_eligibility(string $groupId, string $uid): array
{
    return bn_call('loan_eligibility_endpoint', $uid, ['groupId' => $groupId], [], 200, 'loans.eligibility');
}

function bn_gate_obligations(stdClass $c, string $groupId, string $uid): array
{
    return bn_call('my_obligations', $c->chair, ['groupId' => $groupId, 'uid' => $uid], [], 200, 'obligations');
}

function bn_gate_request(string $groupId, string $uid, int $expect, string $label): array
{
    return bn_call('request_loan', $uid, [], ['groupId' => $groupId, 'principalAmount' => '100000',
        'repaymentPeriod' => 1, 'purpose' => '[TEST] gate'], $expect, $label);
}

function bn_gate_set(stdClass $c, string $groupId, array $toggles, string $who, int $expect): void
{
    bn_call('update_rules', $who, [], array_merge(['groupId' => $groupId], $toggles), $expect, 'rules.update ' . json_encode($toggles));
}

function bn_gate_loan_count(string $groupId, string $uid): int
{
    $row = bn_row('SELECT COUNT(*) AS n FROM loans WHERE groupId = :g AND borrowerId = :u', [':g' => $groupId, ':u' => $uid]);
    return (int) ($row['n'] ?? -1);
}

function bn_gate_rule_flags(string $groupId): array
{
    $row = bn_row('SELECT requireArrearsClearedBeforeLoan AS a, requirePenaltiesClearedBeforeLoan AS p FROM group_rules WHERE groupId = :g', [':g' => $groupId]);
    return [(int) $row['a'], (int) $row['p']];
}

bn_test('gate_arrears_is_overdue_only_and_matches_obligations', function () use ($bnGate) {
    $c = bn_gate_ctx($bnGate);
    $n = bn_gate_overdue_month_count();
    if ($n === 0) {
        bn_skip('1 January: no month of this year is late yet');
    }
    $expected = money_from_minor($n * 5000000);
    $e = bn_gate_eligibility($c->groupId, $c->late);
    $o = bn_gate_obligations($c, $c->groupId, $c->late);
    bn_assert_same($expected, $e['arrears'], 'eligibility arrears = late months x 50,000');
    bn_assert_same($o['summary']['overdue'], $e['arrears'], 'eligibility arrears = obligations summary.overdue');
    bn_assert_same($o['summary']['penaltyAccrued'], $e['penalties'], 'eligibility penalties = obligations summary.penaltyAccrued');
    bn_assert_true(money_to_minor($e['penalties']) > 0, 'late months carry a penalty');
});

bn_test('gate_off_member_with_overdue_contributions_can_borrow', function () use ($bnGate) {
    $c = bn_gate_ctx($bnGate);
    if (bn_gate_overdue_month_count() === 0) {
        bn_skip('1 January: no month of this year is late yet');
    }
    bn_assert_same([0, 0], bn_gate_rule_flags($c->groupId), 'both toggles off');
    $e = bn_gate_eligibility($c->groupId, $c->late);
    bn_assert_same(true, $e['eligible'], 'eligible with the toggles off');
    bn_assert_same([], $e['reasons'], 'no reasons');
    bn_assert_same(false, $e['requireArrearsCleared'], 'preview says the arrears toggle is off');
    $d = bn_gate_request($c->groupId, $c->late, 201, 'request with toggles off');
    $row = bn_row('SELECT status FROM loans WHERE loanId = :l', [':l' => (string) $d['loan']['loanId']]);
    bn_assert_same('pending', $row['status'] ?? null, 'loan row written as pending');
});

bn_test('gate_only_the_senior_admin_can_flip_it', function () use ($bnGate) {
    $c = bn_gate_ctx($bnGate);
    bn_gate_set($c, $c->groupId, ['requireArrearsClearedBeforeLoan' => true], $c->late, 403);
    // A group 'admin' (not senior_admin) is refused too: rules.update is senior_admin only.
    bn_gate_set($c, $c->groupId, ['requireArrearsClearedBeforeLoan' => true], $c->admin, 403);
    bn_assert_same([0, 0], bn_gate_rule_flags($c->groupId), 'refused calls changed nothing');
    // Edge: a non-boolean is refused, not read as on.
    bn_gate_set($c, $c->groupId, ['requireArrearsClearedBeforeLoan' => 'maybe'], $c->chair, 422);
    bn_gate_set($c, $c->groupId, ['requireArrearsClearedBeforeLoan' => true], $c->chair, 200);
    bn_assert_same([1, 0], bn_gate_rule_flags($c->groupId), 'arrears toggle on, penalties untouched');
});

bn_test('gate_on_blocks_overdue_member_with_the_arrears_reason', function () use ($bnGate) {
    $c = bn_gate_ctx($bnGate);
    if (bn_gate_overdue_month_count() === 0) {
        bn_skip('1 January: no month of this year is late yet');
    }
    $before = bn_gate_loan_count($c->groupId, $c->late);
    $e = bn_gate_eligibility($c->groupId, $c->late);
    $reason = 'Outstanding arrears of ' . $e['arrears'] . ' must be cleared before requesting a loan.';
    bn_assert_same(false, $e['eligible'], 'not eligible');
    bn_assert_same([$reason], $e['reasons'], 'only the arrears reason (penalty toggle still off)');
    $err = bn_gate_request($c->groupId, $c->late, 409, 'request refused');
    bn_assert_same($reason, $err['error'] ?? null, 'request_loan 409 carries the same reason');
    bn_assert_same($before, bn_gate_loan_count($c->groupId, $c->late), 'no loan row written');
});

bn_test('gate_penalty_toggle_blocks_on_its_own_and_both_off_unblocks', function () use ($bnGate) {
    $c = bn_gate_ctx($bnGate);
    if (bn_gate_overdue_month_count() === 0) {
        bn_skip('1 January: no month of this year is late yet');
    }
    bn_gate_set($c, $c->groupId, ['requireArrearsClearedBeforeLoan' => false, 'requirePenaltiesClearedBeforeLoan' => true], $c->chair, 200);
    bn_assert_same([0, 1], bn_gate_rule_flags($c->groupId), 'penalties toggle on only');
    $e = bn_gate_eligibility($c->groupId, $c->late);
    $reason = 'Outstanding penalties of ' . $e['penalties'] . ' must be cleared before requesting a loan.';
    bn_assert_same([$reason], $e['reasons'], 'only the penalty reason');
    $err = bn_gate_request($c->groupId, $c->late, 409, 'request refused on penalties');
    bn_assert_same($reason, $err['error'] ?? null, 'request_loan 409 carries the penalty reason');
    bn_gate_set($c, $c->groupId, ['requirePenaltiesClearedBeforeLoan' => false], $c->chair, 200);
    bn_assert_same([0, 0], bn_gate_rule_flags($c->groupId), 'both off again');
    bn_assert_same(true, bn_gate_eligibility($c->groupId, $c->late)['eligible'], 'eligible again once switched off');
});

bn_test('gate_on_does_not_block_amounts_not_yet_due', function () use ($bnGate) {
    $c = bn_gate_ctx($bnGate);
    bn_gate_set($c, $c->groupN, ['requireArrearsClearedBeforeLoan' => true, 'requirePenaltiesClearedBeforeLoan' => true], $c->chair, 200);
    bn_assert_same([1, 1], bn_gate_rule_flags($c->groupN), 'both toggles on');
    $o = bn_gate_obligations($c, $c->groupN, $c->current);
    bn_assert_same('50000.00', $o['summary']['arrears'], 'this month is owed');
    bn_assert_same('0.00', $o['summary']['overdue'], 'but not late');
    bn_assert_same('0.00', $o['summary']['penaltyAccrued'], 'and carries no penalty');
    $e = bn_gate_eligibility($c->groupN, $c->current);
    bn_assert_same('0.00', $e['arrears'], 'gate arrears counts late money only');
    bn_assert_same(true, $e['eligible'], 'eligible with both toggles on');
    bn_gate_request($c->groupN, $c->current, 201, 'request with only not-yet-due money owed');
});

/**
 * One-off obligations (seed money, service fee) on the not-yet-due group with
 * both toggles on: owed always, OVERDUE only once the due DAY is before today
 * (the monthly rows' clock; due today = not late; no due date = due at once).
 * A fresh member per case, rules restored in finally. Returns every figure the
 * rule feeds: obligations, the loan gate, compliance, the Arrears card + drilldown.
 */
function bn_gate_one_off(stdClass $c, string $kind, ?string $dueDate, string $label): array
{
    $uid = bn_fixture_member($c->groupN, 'member', 'Gate ' . $kind . ' ' . $label);
    bn_gate_set($c, $c->groupN, ['requireArrearsClearedBeforeLoan' => true, 'requirePenaltiesClearedBeforeLoan' => true], $c->chair, 200);
    $on = $kind === 'seed'
        ? ['seedMoneyAmount' => '100000.00', 'seedMoneyRequired' => 1, 'seedMoneyDueDate' => $dueDate]
        : ['serviceFeeAmount' => '20000.00', 'serviceFeeRequired' => 1, 'serviceFeeDueDate' => $dueDate];
    $off = $kind === 'seed'
        ? ['seedMoneyAmount' => '0.00', 'seedMoneyRequired' => 0, 'seedMoneyDueDate' => null]
        : ['serviceFeeAmount' => '0.00', 'serviceFeeRequired' => 0, 'serviceFeeDueDate' => null];
    bn_rules($c->groupN, $on);
    try {
        $r = ['uid' => $uid];
        $r['o'] = bn_gate_obligations($c, $c->groupN, $uid);
        $r['e'] = bn_gate_eligibility($c->groupN, $uid);
        $comp = bn_call('group_compliance_summary', $c->chair, ['groupId' => $c->groupN], [], 200, 'compliance');
        $r['comp'] = null;
        foreach ($comp['behind'] ?? [] as $row) {
            if ($row['uid'] === $uid) {
                $r['comp'] = $row;
            }
        }
        $r['card'] = bn_call('group_arrears_summary', $c->chair, ['groupId' => $c->groupN], [], 200, 'arrears card');
        $r['drill'] = bn_call('group_member_breakdown', $c->chair, ['groupId' => $c->groupN, 'figure' => 'arrears'], [], 200, 'arrears drilldown');
        $r['drillMember'] = null;
        foreach ($r['drill']['members'] as $row) {
            if ($row['uid'] === $uid) {
                $r['drillMember'] = $row;
            }
        }
        if (!empty($r['e']['eligible'])) {
            $r['req'] = bn_gate_request($c->groupN, $uid, 201, $kind . ' ' . $label . ' request allowed');
        } else {
            $r['req'] = bn_gate_request($c->groupN, $uid, 409, $kind . ' ' . $label . ' request refused');
        }
    } finally {
        bn_rules($c->groupN, $off);
    }
    // Every figure family agrees with itself whatever the date.
    bn_assert_same($r['o']['summary']['overdue'], $r['e']['arrears'], "{$kind} {$label}: gate arrears = obligations overdue");
    bn_assert_same($r['card']['totalArrears'], $r['drill']['total'], "{$kind} {$label}: Arrears card (with penalties) = drilldown total");
    bn_assert_true($r['comp'] !== null, "{$kind} {$label}: member listed as owing on compliance");
    bn_assert_same($r['comp']['overdue'], $r['o']['summary']['overdue'], "{$kind} {$label}: compliance overdue = obligations overdue");
    bn_assert_same($r['comp']['owed'], $r['o']['summary']['arrears'], "{$kind} {$label}: compliance owed = obligations arrears");
    return $r;
}

/** Not yet late: owed, not overdue, not on the Arrears card, the gate lets the loan through. */
function bn_gate_assert_not_late(array $r, string $kind, string $owed, string $label): void
{
    $total = money_from_minor(money_to_minor($owed) + 5000000); // + this month's 50,000, owed not late
    bn_assert_same($total, $r['o']['summary']['arrears'], "{$label}: {$kind} is owed");
    bn_assert_same('0.00', $r['o']['summary']['overdue'], "{$label}: {$kind} is not overdue");
    bn_assert_same($total, $r['o']['summary']['notYetDue'], "{$label}: {$kind} counts as not yet due");
    bn_assert_same('0.00', $r['e']['arrears'], "{$label}: gate arrears 0");
    bn_assert_same(true, $r['e']['eligible'], "{$label}: gate ON does not block");
    bn_assert_true(isset($r['req']['loan']['loanId']), "{$label}: loan requested");
    bn_assert_same(false, $r['comp']['isOverdue'], "{$label}: compliance not overdue");
    bn_assert_same(null, $r['drillMember'], "{$label}: not on the arrears drilldown");
}

/** Late: overdue, on the Arrears card, the gate blocks with the arrears reason. */
function bn_gate_assert_late(array $r, string $kind, string $owed, string $label): void
{
    bn_assert_same($owed, $r['o']['summary']['overdue'], "{$label}: {$kind} is overdue");
    bn_assert_same($owed, $r['e']['arrears'], "{$label}: gate arrears = {$kind}");
    bn_assert_same(false, $r['e']['eligible'], "{$label}: gate ON blocks");
    $reason = 'Outstanding arrears of ' . $owed . ' must be cleared before requesting a loan.';
    bn_assert_true(in_array($reason, $r['e']['reasons'], true), "{$label}: arrears reason present");
    bn_assert_same(implode(' ', $r['e']['reasons']), $r['req']['error'] ?? null, "{$label}: request_loan 409 carries the gate reasons");
    bn_assert_same(true, $r['comp']['isOverdue'], "{$label}: compliance overdue");
    bn_assert_true($r['drillMember'] !== null, "{$label}: on the arrears drilldown");
    $principal = 0;
    foreach ($r['drillMember']['breakdown'] as $item) {
        if (in_array($item['label'], ['Seed Money', 'Service Fee'], true)) {
            $principal += money_to_minor($item['amount']);
        }
    }
    bn_assert_same($owed, money_from_minor($principal), "{$label}: drilldown principal = {$kind}");
}

bn_test('gate_seed_money_not_yet_due_does_not_block', function () use ($bnGate) {
    $c = bn_gate_ctx($bnGate);
    bn_gate_assert_not_late(bn_gate_one_off($c, 'seed', bn_day(30), 'due +30'), 'seed', '100000.00', 'seed due in 30 days');
});

bn_test('gate_seed_money_due_today_is_not_yet_late', function () use ($bnGate) {
    $c = bn_gate_ctx($bnGate);
    bn_gate_assert_not_late(bn_gate_one_off($c, 'seed', bn_day(0), 'due today'), 'seed', '100000.00', 'seed due today');
});

bn_test('gate_seed_money_past_due_blocks', function () use ($bnGate) {
    $c = bn_gate_ctx($bnGate);
    bn_gate_assert_late(bn_gate_one_off($c, 'seed', bn_day(-10), 'due -10'), 'seed', '100000.00', 'seed due 10 days ago');
});

bn_test('gate_seed_money_without_due_date_is_due_at_once', function () use ($bnGate) {
    $c = bn_gate_ctx($bnGate);
    bn_gate_assert_late(bn_gate_one_off($c, 'seed', null, 'no due date'), 'seed', '100000.00', 'seed with no due date');
});

bn_test('gate_service_fee_not_yet_due_does_not_block', function () use ($bnGate) {
    $c = bn_gate_ctx($bnGate);
    bn_gate_assert_not_late(bn_gate_one_off($c, 'fee', bn_day(30), 'due +30'), 'fee', '20000.00', 'fee due in 30 days');
});

bn_test('gate_service_fee_past_due_blocks', function () use ($bnGate) {
    $c = bn_gate_ctx($bnGate);
    bn_gate_assert_late(bn_gate_one_off($c, 'fee', bn_day(-10), 'due -10'), 'fee', '20000.00', 'fee due 10 days ago');
});
