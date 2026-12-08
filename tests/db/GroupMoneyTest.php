<?php
/**
 * C12 (SIMPLIFY_PLAN, owner 2026-12-08): "money available in the group should
 * be transparent to all members". payments.groupMoney is read by ANY member and
 * comes from the same helper as the admin payments.accountingSummary, so:
 *   - moneyInGroupNow = accountingSummary.cashPosition (and the raw-row oracle)
 *   - lentOutNow      = accountingSummary.outstandingLoanPrincipal
 *   - availableToLend = max(0, cash): a short group shows its real negative
 *     cash, but can lend 0.00
 *   - group totals only: exactly four keys, no uid, no name
 *   - a non-member is refused (403), an anonymous caller 401.
 *
 * Fixture: seed 100,000 x 2 (recorded by the chair, counted at once), a
 * contribution late fee of 2,000 paid, a loan of 50,000 with 20,000 repaid
 * (30,000 still owed). Cash = 200,000 + 2,000 + 20,000 - 50,000 = 172,000.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require_once __DIR__ . '/../lib/scenario.php';

$bnGm = new stdClass();

function bn_gm_ctx(stdClass $c): stdClass
{
    if (isset($c->groupId)) {
        return $c;
    }
    $c->chair = bn_fixture_user('Money chair');
    $c->groupId = bn_fixture_group($c->chair, 'Group money');
    bn_rules($c->groupId, [
        'seedMoneyAmount' => '100000.00',
        'seedMoneyRequired' => 1,
        'seedMoneyDueDate' => bn_day(10),
        'contributionPenaltyEnabled' => 0,
    ]);
    $c->a = bn_fixture_member($c->groupId, 'member', 'Money borrower');
    $c->b = bn_fixture_member($c->groupId, 'member', 'Money saver');
    $c->outsider = bn_fixture_user('Money outsider');

    foreach ([$c->a, $c->b] as $uid) {
        $d = bn_call('record_payment', $c->chair, [], [
            'groupId' => $c->groupId, 'targetUid' => $uid, 'paymentType' => 'seed_money',
            'paymentMethod' => 'cash', 'amount' => '100000.00', 'confirmRepeat' => true,
        ], 201, 'record seed');
        bn_assert_same(false, $d['awaitingApproval'], 'chair record counts at once');
        $c->seedPid[$uid] = (string) $d['payment']['paymentId'];
    }
    // A paid contribution late fee: part of cash (paymentId-scoped settlement).
    bn_assert_test_group($c->groupId);
    bn_pdo()->prepare(
        'INSERT INTO penalty_settlements (groupId, uid, loanId, paymentId, accruedFrom, accruedTo, daysCharged, '
        . 'dailyAmount, amountAccrued, amountPaid, amountWaived, status, settledBy, settledAt, createdAt) '
        . "VALUES (:g, :u, NULL, :p, NOW(), NOW(), 1, '2000.00', '2000.00', '2000.00', '0.00', 'paid', :by, NOW(), NOW())"
    )->execute([':g' => $c->groupId, ':u' => $c->a, ':p' => $c->seedPid[$c->a], ':by' => $c->chair]);

    $c->loan = bn_fixture_loan_row($c->groupId, $c->a, [
        'principalAmount' => '50000.00', 'approvedAmount' => '50000.00', 'totalRepayment' => '50000.00',
        'monthlyPayment' => '25000.00', 'amountRepaid' => '20000.00', 'remainingBalance' => '30000.00',
    ]);
    bn_fixture_loan_payment($c->loan, bn_day(-1), '20000.00', '20000.00');
    return $c;
}

function bn_gm_get(stdClass $c, string $uid): array
{
    return bn_call('group_money_now', $uid, ['groupId' => $c->groupId], [], 200, 'groupMoney');
}

bn_test('c12_member_group_money_equals_admin_cash_position', function () use ($bnGm) {
    $c = bn_gm_ctx($bnGm);
    $acc = bn_call('group_accounting_summary', $c->chair, ['groupId' => $c->groupId], [], 200, 'accounting');
    $gm = bn_gm_get($c, $c->b);

    bn_assert_same('172000.00', $acc['cashPosition'], 'admin cash = 200,000 + 2,000 fee + 20,000 repaid - 50,000 lent');
    bn_assert_same($acc['cashPosition'], $gm['moneyInGroupNow'], 'member money in group = admin cash position');
    bn_assert_same(money_from_minor(bn_money_oracle($c->groupId)['cash']), $gm['moneyInGroupNow'],
        'member money in group = independent raw-row oracle');
    bn_assert_same('30000.00', $acc['outstandingLoanPrincipal'], 'admin outstanding loan principal');
    bn_assert_same($acc['outstandingLoanPrincipal'], $gm['lentOutNow'], 'lent out now = outstanding loan principal');
    bn_assert_same('172000.00', $gm['availableToLend'], 'positive cash: available to lend = cash');
    bn_assert_true((bool) preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', (string) $gm['asOf']), 'asOf is server time');

    // Every role reads the same figure.
    foreach ([$c->a, $c->chair] as $uid) {
        $other = bn_gm_get($c, $uid);
        bn_assert_same($gm['moneyInGroupNow'], $other['moneyInGroupNow'], 'same figure for every member');
        bn_assert_same($gm['lentOutNow'], $other['lentOutNow'], 'same lent-out for every member');
    }
});

bn_test('c12_group_money_carries_group_totals_only', function () use ($bnGm) {
    $c = bn_gm_ctx($bnGm);
    $gm = bn_gm_get($c, $c->b);
    $keys = array_keys($gm);
    sort($keys);
    bn_assert_same(['asOf', 'availableToLend', 'lentOutNow', 'moneyInGroupNow'], $keys, 'exactly four keys');
    $json = json_encode($gm);
    foreach ([$c->a, $c->b, $c->chair, $c->loan] as $id) {
        bn_assert_true(strpos($json, $id) === false, 'no uid / loanId in the response');
    }
    bn_assert_true(strpos($json, '[TEST]') === false, 'no member name in the response');
});

bn_test('c12_group_money_refuses_non_members', function () use ($bnGm) {
    $c = bn_gm_ctx($bnGm);
    bn_call('group_money_now', $c->outsider, ['groupId' => $c->groupId], [], 403, 'non-member refused');
    bn_call('group_money_now', null, ['groupId' => $c->groupId], [], 401, 'anonymous refused');
    bn_call('group_money_now', $c->b, [], [], 422, 'groupId required');
});

bn_test('c12_short_group_shows_real_cash_but_lends_zero', function () use ($bnGm) {
    $c = bn_gm_ctx($bnGm);
    // Edge: a loan bigger than the cash held. Cash 172,000 - 500,000 = -328,000.
    bn_fixture_loan_row($c->groupId, $c->b, [
        'principalAmount' => '500000.00', 'approvedAmount' => '500000.00', 'totalRepayment' => '500000.00',
        'monthlyPayment' => '250000.00', 'remainingBalance' => '500000.00',
    ]);
    $acc = bn_call('group_accounting_summary', $c->chair, ['groupId' => $c->groupId], [], 200, 'accounting');
    $gm = bn_gm_get($c, $c->a);
    bn_assert_same('-328000.00', $acc['cashPosition'], 'admin cash goes negative');
    bn_assert_same($acc['cashPosition'], $gm['moneyInGroupNow'], 'member sees the real (negative) cash');
    bn_assert_same('0.00', $gm['availableToLend'], 'available to lend never below 0');
    bn_assert_same('530000.00', $gm['lentOutNow'], 'lent out 30,000 + 500,000');
    bn_assert_same($acc['outstandingLoanPrincipal'], $gm['lentOutNow'], 'lent out = admin outstanding principal');
});
