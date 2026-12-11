<?php
/**
 * DATES_PLAN D2 (owner 2026-12-09: money sections "are missing vital info like
 * dates"). Read-only `asOf` ('Y-m-d H:i:s', server time) added to:
 *   payments.accountingSummary, payments.compliance, payments.memberBreakdown,
 *   payments.byType, payments.groupArrears, payments.obligations, loans.list summary.
 * Each test proves: (a) asOf is a server stamp, (b) the response keys minus asOf
 * are exactly the keys it had before D2 (nothing removed or renamed), (c) the
 * money values are what the fixture says (no figure changed). The per-row dates
 * the screens show (loans.list approvedAt / lastPaymentAt / nextDueDate / requestedAt,
 * payments.list month / year / paidAt / createdAt) already come from the server.
 *
 * Fixture: seed 100,000 x 2 (chair-recorded). Member A: open loan 60,000, month 1
 * paid (30,000 received), month 2 (30,000) due in 25 days. Member B: no loan.
 * Cash = 200,000 - 60,000 + 30,000 = 170,000.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require_once __DIR__ . '/../lib/scenario.php';

$bnD2 = new stdClass();

function bn_d2_ctx(stdClass $c): stdClass
{
    if (isset($c->groupId)) {
        return $c;
    }
    $c->chair = bn_fixture_user('D2 chair');
    $c->groupId = bn_fixture_group($c->chair, 'D2 dates');
    bn_rules($c->groupId, [
        'seedMoneyAmount' => '100000.00',
        'seedMoneyRequired' => 1,
        'seedMoneyDueDate' => bn_day(10),
        'contributionPenaltyEnabled' => 0,
    ]);
    $c->a = bn_fixture_member($c->groupId, 'member', 'D2 borrower');
    $c->b = bn_fixture_member($c->groupId, 'member', 'D2 saver');
    foreach ([$c->a, $c->b] as $uid) {
        bn_call('record_payment', $c->chair, [], [
            'groupId' => $c->groupId, 'targetUid' => $uid, 'paymentType' => 'seed_money',
            'paymentMethod' => 'cash', 'amount' => '100000.00', 'confirmRepeat' => true,
        ], 201, 'record seed');
    }
    $c->approvedAt = substr(bn_day(-35), 0, 10) . ' 09:30:00';
    $c->due2 = bn_day(25);
    $c->paidAt = bn_day(-6);
    $c->loan = bn_fixture_loan_row($c->groupId, $c->a, [
        'principalAmount' => '60000.00', 'approvedAmount' => '60000.00', 'totalRepayment' => '60000.00',
        'monthlyPayment' => '30000.00', 'amountRepaid' => '30000.00', 'remainingBalance' => '30000.00',
        'approvedAt' => $c->approvedAt,
    ]);
    bn_fixture_schedule_row($c->loan, 1, bn_day(-5), '0.00', 'paid');
    bn_fixture_schedule_row($c->loan, 2, $c->due2, '30000.00');
    bn_fixture_loan_payment($c->loan, $c->paidAt, '30000.00', '30000.00');
    return $c;
}

function bn_d2_is_stamp($v): bool
{
    return is_string($v) && (bool) preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $v);
}

/** asOf is a server stamp within a minute of now, and the other keys are exactly $oldKeys. */
function bn_d2_keys_and_stamp(array $r, array $oldKeys, string $what): void
{
    bn_assert_true(bn_d2_is_stamp($r['asOf'] ?? null), "{$what}: asOf is 'Y-m-d H:i:s'");
    $drift = abs(strtotime((string) $r['asOf']) - time());
    bn_assert_true($drift <= 60, "{$what}: asOf is server time now (drift {$drift}s)");
    $keys = array_keys($r);
    $keys = array_values(array_diff($keys, ['asOf']));
    sort($keys);
    sort($oldKeys);
    bn_assert_same($oldKeys, $keys, "{$what}: no key removed or renamed, only asOf added");
}

bn_test('d2_accounting_summary_as_of_and_figures_unchanged', function () use ($bnD2) {
    $c = bn_d2_ctx($bnD2);
    $acc = bn_call('group_accounting_summary', $c->chair, ['groupId' => $c->groupId], [], 200, 'accounting');
    bn_d2_keys_and_stamp($acc, ['totalContributed', 'seedMoneyContributed', 'monthlyContributionContributed',
        'serviceFeeContributed', 'totalDisbursed', 'outstandingLoanPrincipal', 'interestEarned',
        'loanRepaymentsReceived', 'penaltiesCharged', 'penaltiesCollected', 'penaltiesWaived',
        'penaltiesOutstanding', 'cashPosition', 'groupExpenses' /* C3 */], 'accountingSummary');
    bn_assert_same(money_from_minor(bn_money_oracle($c->groupId)['cash']), $acc['cashPosition'], 'cash = raw-row oracle');
    bn_assert_same('170000.00', $acc['cashPosition'], 'cash = 200,000 - 60,000 + 30,000');
    bn_assert_same('200000.00', $acc['totalContributed'], 'contributed 200,000');
    bn_assert_same('60000.00', $acc['totalDisbursed'], 'disbursed 60,000');
});

bn_test('d2_loans_list_summary_as_of_and_row_dates', function () use ($bnD2) {
    $c = bn_d2_ctx($bnD2);
    $l = bn_call('list_loans', $c->chair, ['groupId' => $c->groupId], [], 200, 'loans.list');
    bn_d2_keys_and_stamp($l['summary'], ['totalPrincipal', 'totalOutstanding', 'totalInterest', 'activePrincipal',
        'activeBalance', 'activeOwed', 'activeOwedIncomplete', 'issuedPrincipal'], 'loans.list summary');
    $top = array_keys($l);
    sort($top);
    bn_assert_same(['loans', 'summary'], $top, 'loans.list top level unchanged (loans, summary)');
    bn_assert_same('60000.00', $l['summary']['totalPrincipal'], 'principal 60,000');
    bn_assert_same('30000.00', $l['summary']['activeBalance'], 'balance 30,000');
    bn_assert_same('60000.00', $l['summary']['issuedPrincipal'], 'issued 60,000');
    bn_assert_same(1, count($l['loans']), 'one loan');
    $row = $l['loans'][0];
    bn_assert_same($c->approvedAt, $row['approvedAt'], 'row: borrowed on = approvedAt');
    bn_assert_same($c->paidAt, $row['lastPaymentAt'], 'row: last paid');
    bn_assert_same(substr($c->due2, 0, 10), substr((string) $row['nextDueDate'], 0, 10), 'row: next due = unpaid month 2');
    bn_assert_true(bn_d2_is_stamp($row['requestedAt']), 'row: sent on = requestedAt');

    // Edge: a member's own (member-scoped) list with no loans still stamps, totals 0.00.
    $m = bn_call('list_loans', $c->b, ['groupId' => $c->groupId], [], 200, 'loans.list member');
    bn_assert_same([], $m['loans'], 'B has no loans');
    bn_assert_same('0.00', $m['summary']['activeBalance'], 'B: balance 0.00');
    bn_assert_true(bn_d2_is_stamp($m['summary']['asOf']), 'B: asOf even with no loans');
});

bn_test('d2_compliance_as_of_and_payload_identical_to_before', function () use ($bnD2) {
    $c = bn_d2_ctx($bnD2);
    $comp = bn_call('group_compliance_summary', $c->chair, ['groupId' => $c->groupId], [], 200, 'compliance');
    // Before-snapshot: the unchanged body, worked out the same way the endpoint did before D2.
    $before = payment_compliance_data(bn_pdo(), $c->groupId, (int) date('Y'), (int) date('n') - 1)['payload'];
    bn_assert_true(bn_d2_is_stamp($comp['asOf'] ?? null), 'compliance: asOf stamp');
    $after = $comp;
    unset($after['asOf']);
    // Follow-up table (2026-12-10): lateFees + lastPaidAt are added per behind[] row by the wrapper too.
    foreach ($after['behind'] as &$row) {
        unset($row['lateFees'], $row['lastPaidAt']);
    }
    unset($row);
    bn_assert_same(json_encode($before), json_encode($after), 'compliance: every other key and value unchanged');
    bn_assert_true(!array_key_exists('asOf', $before), 'byType input (payment_compliance_data) has no asOf');
});

bn_test('d2_breakdown_arrears_by_type_obligations_as_of', function () use ($bnD2) {
    $c = bn_d2_ctx($bnD2);
    $g = ['groupId' => $c->groupId];

    $mb = bn_call('group_member_breakdown', $c->chair, $g + ['figure' => 'collections'], [], 200, 'breakdown');
    bn_d2_keys_and_stamp($mb, ['figure', 'total', 'memberCount', 'members'], 'memberBreakdown collections');
    bn_assert_same('200000.00', $mb['total'], 'collections total 200,000');
    $mba = bn_call('group_member_breakdown', $c->chair, $g + ['figure' => 'arrears'], [], 200, 'breakdown arrears');
    bn_d2_keys_and_stamp($mba, ['figure', 'total', 'memberCount', 'members', 'overdue', 'lateFees'], 'memberBreakdown arrears');

    $ga = bn_call('group_arrears_summary', $c->chair, $g, [], 200, 'arrears card');
    bn_d2_keys_and_stamp($ga, ['arrears', 'penaltyAccrued', 'totalArrears', 'memberCount', 'membersInArrears'], 'groupArrears');
    bn_assert_same('0.00', $ga['arrears'], 'seed paid: nothing overdue');
    bn_assert_same($mba['overdue'], $ga['arrears'], 'card = drill-down overdue');

    foreach (['month', 'year', 'cycle'] as $period) {
        $bt = bn_call('group_payments_by_type', $c->chair, $g + ['period' => $period], [], 200, "byType {$period}");
        bn_d2_keys_and_stamp($bt, ['period', 'year', 'month', 'cycleSince', 'serviceFeeRequired', 'rows'], "byType {$period}");
        bn_assert_same($period, $bt['period'], "byType {$period}: period echoed");
        bn_assert_same(['seed_money', 'monthly_contribution', 'service_fee', 'late_fees', 'all'],
            array_column($bt['rows'], 'type'), "byType {$period}: rows unchanged");
    }

    $ob = bn_call('my_obligations', $c->chair, $g + ['uid' => $c->a], [], 200, 'obligations');
    bn_assert_true(bn_d2_is_stamp($ob['asOf'] ?? null), 'obligations: asOf stamp');
    bn_assert_same('100000.00', $ob['summary']['contributed'], 'obligations: A contributed 100,000');
    bn_assert_same('0.00', $ob['summary']['arrears'], 'obligations: A owes nothing');
});

bn_test('d2_payments_list_rows_carry_month_and_paid_dates', function () use ($bnD2) {
    $c = bn_d2_ctx($bnD2);
    $p = bn_call('list_payments', $c->chair, ['groupId' => $c->groupId], [], 200, 'payments.list');
    bn_assert_same(2, count($p['payments']), 'two seed payments');
    foreach ($p['payments'] as $row) {
        foreach (['month', 'year', 'paidAt', 'createdAt', 'approvedAt'] as $k) {
            bn_assert_true(array_key_exists($k, $row), "payments.list row has {$k}");
        }
        bn_assert_true(bn_d2_is_stamp((string) ($row['paidAt'] ?? $row['createdAt'])), 'paid on is a server stamp');
    }
    bn_assert_same('200000.00', $p['summary']['verifiedCollected'], 'collected 200,000 unchanged');
});

bn_test('d2_as_of_fields_keep_their_gates', function () use ($bnD2) {
    $c = bn_d2_ctx($bnD2);
    $g = ['groupId' => $c->groupId];
    foreach (['group_accounting_summary' => [], 'group_compliance_summary' => [], 'group_payments_by_type' => [],
        'group_member_breakdown' => ['figure' => 'arrears']] as $fn => $extra) {
        bn_call($fn, $c->b, $g + $extra, [], 403, "{$fn}: plain member refused");
        bn_call($fn, null, $g + $extra, [], 401, "{$fn}: anonymous refused");
    }
});
