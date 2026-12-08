<?php
/**
 * C1 (SIMPLIFY_PLAN): the same money figure reads the same on every screen.
 *
 * C1a  "Overdue" (no fees) and "Late fees" are two server figures; the
 *      dashboard drill-down, the Arrears card and the Payments compliance
 *      block agree on both, also when money is owed but not yet due.
 * C1b  "Money received this month" (by pay date, any month owed) is a server
 *      figure, distinct from "<Month> contributions paid".
 * C1c  "Interest charged on loans" counts issued loans only; "Interest
 *      received" counts approved repayments only.
 *
 * Date-independent: no monthly month is owed (the cycle starts next month);
 * seed money is 10 days late (fixed late fee 1,000/day = 10,000), the service
 * fee falls due in 10 days (owed, not yet due).
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require_once __DIR__ . '/../lib/scenario.php';

$bnFig = new stdClass();

function bn_fig_ctx(stdClass $c): stdClass
{
    if (isset($c->groupId)) {
        return $c;
    }
    $c->chair = bn_fixture_user('Figures chair');
    $c->groupId = bn_fixture_group($c->chair, 'Figures agree');
    bn_rules($c->groupId, [
        'seedMoneyAmount' => '100000.00',
        'seedMoneyRequired' => 1,
        'seedMoneyDueDate' => bn_day(-10),
        'monthlyContributionAmount' => '50000.00',
        'monthlyContributionRequired' => 1,
        'monthlyContributionDayOfMonth' => null,
        'cycleDurationStartDate' => (new DateTimeImmutable('first day of next month'))->format('Y-m-d 00:00:00'),
        'cycleDurationEndDate' => null,
        'serviceFeeRequired' => 1,
        'serviceFeeAmount' => '20000.00',
        'serviceFeeDueDate' => bn_day(10),
        'contributionPenaltyEnabled' => 1,
        'contributionPenaltyType' => 'fixed',
        'contributionPenaltyPeriod' => 'day',
        'contributionPenaltyDailyAmount' => '1000.00',
        'contributionPenaltyGracePeriodDays' => 0,
    ]);
    foreach (['late' => 'Late', 'paid' => 'Paid now', 'part' => 'Part paid', 'pend' => 'Pending claim', 'old' => 'Paid last month'] as $k => $label) {
        $c->$k = bn_fixture_member($c->groupId, 'member', $label);
    }

    // C2: the chair's record counts at once; a pending claim is the member's own upload.
    $seed = function (string $uid, string $amount, bool $approve) use ($c): string {
        $d = bn_call('record_payment', $approve ? $c->chair : $uid, [], [
            'groupId' => $c->groupId, 'targetUid' => $uid, 'paymentType' => 'seed_money',
            'paymentMethod' => 'cash', 'amount' => $amount, 'confirmRepeat' => true,
        ], 201, "record seed {$amount}");
        $pid = (string) $d['payment']['paymentId'];
        bn_assert_same(!$approve, $d['awaitingApproval'], "seed {$amount} awaitingApproval");
        return $pid;
    };
    $seed($c->paid, '100000.00', true);
    $seed($c->part, '40000.00', true);
    $seed($c->pend, '100000.00', false);
    $oldPid = $seed($c->old, '100000.00', true);
    // Paid 40 days ago: received, but not this month. Scoped to this test row.
    $stmt = bn_pdo()->prepare('UPDATE payments SET paidAt = :d, createdAt = :d2 WHERE paymentId = :p AND groupId = :g');
    $stmt->execute([':d' => bn_day(-40), ':d2' => bn_day(-40), ':p' => $oldPid, ':g' => $c->groupId]);
    if ($stmt->rowCount() !== 1) {
        throw new LogicException('paidAt move matched ' . $stmt->rowCount() . ' rows.');
    }
    return $c;
}

function bn_fig_member(array $rows, string $uid): ?array
{
    foreach ($rows as $row) {
        if ((string) $row['uid'] === $uid) {
            return $row;
        }
    }
    return null;
}

/** A repayment row with its own interest part (the shared helper fixes interest at 0). */
function bn_fig_loan_payment(stdClass $c, string $loanId, string $uid, string $amount, string $principal, string $interest, string $status): void
{
    bn_assert_test_group($c->groupId);
    bn_pdo()->prepare(
        'INSERT INTO loan_payments (paymentId, loanId, groupId, uid, userName, amount, principalPortion, '
        . 'interestPortion, rolloverInterestPortion, penaltyPortion, scheduledAmount, scheduledMonth, status, '
        . "paidAt, approvedAt, createdAt, paymentMethod) VALUES (:p, :l, :g, :u, '[TEST]', :a, :pr, :i, "
        . "'0.00', '0.00', :a2, 1, :s, NOW(), NOW(), NOW(), 'cash')"
    )->execute([':p' => bin2hex(random_bytes(16)), ':l' => $loanId, ':g' => $c->groupId, ':u' => $uid,
        ':a' => $amount, ':pr' => $principal, ':i' => $interest, ':a2' => $amount, ':s' => $status]);
}

bn_test('c1a_overdue_and_late_fees_agree_on_card_drilldown_and_compliance', function () use ($bnFig) {
    $c = bn_fig_ctx($bnFig);
    $g = ['groupId' => $c->groupId];
    $card = bn_call('group_arrears_summary', $c->chair, $g, [], 200, 'arrears card');
    $drill = bn_call('group_member_breakdown', $c->chair, $g + ['figure' => 'arrears'], [], 200, 'drilldown');
    $comp = bn_call('group_compliance_summary', $c->chair, $g, [], 200, 'compliance');

    // The fixture really has money owed but not yet due (the service fee), so
    // "overdue" and "still owed" differ — the case that hid the drift.
    bn_assert_true(money_to_minor($comp['toDate']['notYetDue']) > 0, 'fixture has not-yet-due money');
    bn_assert_true(money_to_minor($card['penaltyAccrued']) > 0, 'fixture has late fees');
    bn_assert_true($comp['toDate']['outstanding'] !== $card['arrears'], 'overdue is not still-owed');

    // ONE meaning of Overdue: card = compliance = drill-down.
    bn_assert_same($comp['toDate']['overdue'], $card['arrears'], 'dashboard overdue = compliance overdue');
    bn_assert_same($card['arrears'], $drill['overdue'], 'dashboard overdue = drill-down overdue');
    bn_assert_same($card['penaltyAccrued'], $drill['lateFees'], 'late fees: card = drill-down');
    bn_assert_same(
        $drill['total'],
        money_from_minor(money_to_minor($drill['overdue']) + money_to_minor($drill['lateFees'])),
        'drill-down total = overdue + late fees'
    );
    bn_assert_same($comp['membersBehind'], $card['membersInArrears'], 'members overdue: card = compliance');
    bn_assert_same($card['membersInArrears'], $drill['memberCount'], 'members overdue: card = drill-down rows');

    // Per member: overdue and late fees apart; amount keeps overdue + fees.
    $late = bn_fig_member($drill['members'], $c->late);
    bn_assert_same('100000.00', $late['overdue'] ?? null, 'late member overdue = seed');
    bn_assert_same('10000.00', $late['lateFees'] ?? null, 'late member late fee 10 days x 1,000');
    bn_assert_same('110000.00', $late['amount'] ?? null, 'late member amount = overdue + late fee');
    $part = bn_fig_member($drill['members'], $c->part);
    bn_assert_same('60000.00', $part['overdue'] ?? null, 'part payer overdue 100,000 - 40,000');
    $compLate = bn_fig_member($comp['behind'], $c->late);
    bn_assert_same('100000.00', $compLate['overdue'] ?? null, 'compliance overdue for the same member');

    // A member who owes only money that is not due yet is NOT in the owing list.
    bn_assert_same(null, bn_fig_member($drill['members'], $c->paid), 'not-yet-due only: not listed as owing');
    $compPaid = bn_fig_member($comp['behind'], $c->paid);
    bn_assert_same('0.00', $compPaid['overdue'] ?? null, 'not-yet-due only: overdue 0 on compliance');

    // Ordered by overdue money, most first.
    $prev = PHP_INT_MAX;
    foreach ($drill['members'] as $m) {
        $o = money_to_minor($m['overdue']);
        bn_assert_true($o <= $prev, 'drill-down sorted by overdue');
        $prev = $o;
    }
});

bn_test('c1b_money_received_this_month_is_by_pay_date_not_month_owed', function () use ($bnFig) {
    $c = bn_fig_ctx($bnFig);
    $comp = bn_call('group_compliance_summary', $c->chair, ['groupId' => $c->groupId], [], 200, 'compliance');
    $r = $comp['receivedInPeriod'] ?? [];
    // Approved now: 100,000 + 40,000. Pending 100,000 is not money. Paid 40
    // days ago: in "all", not in this month.
    bn_assert_same('140000.00', $r['month'] ?? null, 'received this month: approved, paid this month');
    bn_assert_same('240000.00', $r['all'] ?? null, 'received all time: every approved payment');
    // The bar answers another question: this month's contribution paid.
    bn_assert_same('0.00', $comp['collectedThisMonth'], 'month contributions paid: seed money is not a monthly contribution');
    foreach (['all', 'month', 'quarter', 'year', 'q1', 'q2', 'q3', 'q4'] as $k) {
        bn_assert_true(array_key_exists($k, $r), "receivedInPeriod has {$k}");
    }
    $quarters = 0;
    foreach (['q1', 'q2', 'q3', 'q4'] as $k) {
        $quarters += money_to_minor($r[$k]);
    }
    bn_assert_same($r['year'], money_from_minor($quarters), 'four quarters add up to the year');
});

bn_test('c1c_interest_charged_counts_issued_loans_and_received_counts_approved_repayments', function () use ($bnFig) {
    $c = bn_fig_ctx($bnFig);
    $issued = bn_fixture_loan_row($c->groupId, $c->paid, [
        'principalAmount' => '50000.00', 'approvedAmount' => '50000.00', 'totalInterest' => '30000.00',
        'totalRepayment' => '80000.00', 'monthlyPayment' => '40000.00', 'remainingBalance' => '80000.00',
    ]);
    bn_fixture_loan_row($c->groupId, $c->old, [
        'status' => 'pending', 'totalInterest' => '5000.00',
    ]);
    bn_fig_loan_payment($c, $issued, $c->paid, '22000.00', '10000.00', '12000.00', 'approved');
    bn_fig_loan_payment($c, $issued, $c->paid, '13000.00', '10000.00', '3000.00', 'pending');

    $loans = bn_call('list_loans', $c->chair, ['groupId' => $c->groupId], [], 200, 'loans.list');
    bn_assert_same('30000.00', $loans['summary']['totalInterest'], 'interest charged: issued loans only (pending excluded)');
    $acc = bn_call('group_accounting_summary', $c->chair, ['groupId' => $c->groupId], [], 200, 'accounting');
    bn_assert_same('12000.00', $acc['interestEarned'], 'interest received: approved repayments only');
});

/** C15: payments.byType rows keyed by type, money as minor units. */
function bn_fig_bytype(stdClass $c, string $period): array
{
    $d = bn_call('group_payments_by_type', $c->chair, ['groupId' => $c->groupId, 'period' => $period], [], 200, "byType {$period}");
    $rows = [];
    foreach ($d['rows'] as $r) {
        $rows[$r['type']] = $r;
    }
    bn_assert_same(['seed_money', 'monthly_contribution', 'service_fee', 'late_fees', 'all'], array_column($d['rows'], 'type'), "byType {$period}: rows in order, All last");
    return $rows;
}

function bn_fig_sum(array $rows, array $types, string $k): string
{
    $t = 0;
    foreach ($types as $type) {
        $t += money_to_minor($rows[$type][$k]);
    }
    return money_from_minor($t);
}

bn_test('c15_by_type_all_is_the_sum_and_agrees_with_dashboard_drilldown_and_compliance', function () use ($bnFig) {
    $c = bn_fig_ctx($bnFig);
    $g = ['groupId' => $c->groupId];
    $card = bn_call('group_arrears_summary', $c->chair, $g, [], 200, 'arrears card');
    $drill = bn_call('group_member_breakdown', $c->chair, $g + ['figure' => 'arrears'], [], 200, 'drilldown');
    $comp = bn_call('group_compliance_summary', $c->chair, $g, [], 200, 'compliance');
    $contrib = ['seed_money', 'monthly_contribution', 'service_fee'];
    $types = array_merge($contrib, ['late_fees']);
    $fields = ['dueSoFar', 'paid', 'stillOwed', 'overdue', 'receivedInPeriod'];

    foreach (['month', 'year', 'cycle'] as $period) {
        $rows = bn_fig_bytype($c, $period);
        foreach ($fields as $k) {
            bn_assert_same(bn_fig_sum($rows, $types, $k), $rows['all'][$k], "{$period}: All {$k} = sum of the four types");
        }
        // Received by pay date, any month owed: the payments rows match compliance.receivedInPeriod (no late fees paid here).
        bn_assert_same($comp['receivedInPeriod'][$period === 'cycle' ? 'all' : $period], bn_fig_sum($rows, $contrib, 'receivedInPeriod'), "{$period}: received = compliance.receivedInPeriod");
    }

    $rows = bn_fig_bytype($c, 'cycle');
    // Still owed (late or not) = compliance; overdue = dashboard card = drill-down.
    bn_assert_same($comp['toDate']['outstanding'], bn_fig_sum($rows, $contrib, 'stillOwed'), 'contributions still owed = compliance toDate.outstanding');
    $behind = 0;
    foreach ($comp['behind'] as $b) {
        $behind += money_to_minor($b['owed']);
    }
    bn_assert_same(money_from_minor($behind), bn_fig_sum($rows, $contrib, 'stillOwed'), 'contributions still owed = sum of the follow-up list');
    bn_assert_same($card['arrears'], bn_fig_sum($rows, $contrib, 'overdue'), 'contributions overdue = dashboard Overdue');
    bn_assert_same($drill['overdue'], bn_fig_sum($rows, $contrib, 'overdue'), 'contributions overdue = drill-down overdue');
    bn_assert_same($card['penaltyAccrued'], $rows['late_fees']['stillOwed'], 'late fees owed = dashboard late fees');
    bn_assert_same($drill['lateFees'], $rows['late_fees']['overdue'], 'late fees overdue = drill-down late fees');
    bn_assert_same($drill['total'], $rows['all']['overdue'], 'All overdue = drill-down total (sum of memberBreakdown)');
    bn_assert_same($card['totalArrears'], $rows['all']['overdue'], 'All overdue = dashboard overdue + late fees');
    // Edge: money owed but not yet due (the service fee) is still owed, not overdue.
    bn_assert_true(money_to_minor($rows['service_fee']['stillOwed']) > 0, 'fee owed (not yet due)');
    bn_assert_same('0.00', $rows['service_fee']['overdue'], 'fee not yet due: overdue 0');
    bn_assert_same($comp['toDate']['collected'], bn_fig_sum($rows, $contrib, 'paid'), 'paid = compliance toDate.collected');
    bn_assert_same($comp['toDate']['expected'], bn_fig_sum($rows, $contrib, 'dueSoFar'), 'due so far = compliance toDate.expected');
    bn_assert_same($comp['seedCollected'], $rows['seed_money']['paid'], 'seed paid = compliance seedCollected (pending excluded)');
    // Pay date: the seed paid 40 days ago is in the whole cycle, not this month.
    bn_assert_same('240000.00', $rows['seed_money']['receivedInPeriod'], 'cycle (no share-out yet): every approved seed payment');
    bn_assert_same('140000.00', bn_fig_bytype($c, 'month')['seed_money']['receivedInPeriod'], 'this month: only seed paid this month');
    // No monthly contribution is owed yet (the cycle starts next month).
    bn_assert_same('0.00', $rows['monthly_contribution']['dueSoFar'], 'monthly not yet owed');

    bn_call('group_payments_by_type', $c->chair, $g + ['period' => 'week'], [], 422, 'unknown period refused');
    bn_call('group_payments_by_type', $c->late, $g + ['period' => 'cycle'], [], 403, 'a plain member is refused');
});
