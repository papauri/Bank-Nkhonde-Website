<?php
/**
 * SIMPLIFY_PLAN C13: activity.list (api/handlers/activity.php) on the TEST DB.
 *
 * Fixture group: chair (senior_admin), Alice and Bob (members), plus an outsider (no membership).
 *   Alice: 10 approved monthly payments of 50.00 (approvedAt 2025-01-11 10:00 .. 2025-01-11 + n days),
 *          one loan request (principal 1111.11).
 *   Bob:   one approved monthly payment of 77.77 (approvedAt 2025-01-12 15:00:00), one pending 33.33,
 *          one unpaid service fee (an obligation, never activity), one pending loan request of 4444.44.
 *   Chair: one rules.update (writes the audit row the feed lists).
 * Expected admin feed: 12 payments (Alice 10, Bob approved + pending) + 2 loan requests + 3 joined + 1 rules change = 18 rows.
 * Expected Alice feed: 10 payments + her loan + 3 joined (group-wide) + 1 rules change = 15 rows.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require_once __DIR__ . '/../lib/scenario.php';

$bnAc = new stdClass();

const BN_AC_MONTHS = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September',
    'October', 'November', 'December'];

function bn_ac_payment(string $groupId, string $uid, array $c): void
{
    bn_assert_test_group($groupId);
    bn_pdo()->prepare(
        'INSERT INTO payments (paymentId, paymentType, groupId, year, uid, totalAmount, amountPaid, arrears, '
        . 'approvalStatus, dueDate, paidAt, approvedAt, approvedBy, paymentMethod, month, createdAt, updatedAt) '
        . 'VALUES (:id, :type, :g, 2025, :u, :total, :paid, \'0.00\', :status, \'2025-01-01 00:00:00\', '
        . ':paidAt, :approvedAt, :approvedBy, \'cash\', :month, NOW(), NOW())'
    )->execute([
        ':id' => bin2hex(random_bytes(16)),
        ':type' => $c['type'] ?? 'monthly_contribution',
        ':g' => $groupId,
        ':u' => $uid,
        ':total' => $c['total'] ?? $c['paid'],
        ':paid' => $c['paid'],
        ':status' => $c['status'],
        ':paidAt' => $c['paidAt'],
        ':approvedAt' => $c['approvedAt'] ?? null,
        ':approvedBy' => $c['approvedBy'] ?? null,
        ':month' => $c['month'] ?? null,
    ]);
}

function bn_ac_ctx(stdClass $c): stdClass
{
    if (isset($c->groupId)) {
        return $c;
    }
    $c->chair = bn_fixture_user('Activity chair');
    $c->groupId = bn_fixture_group($c->chair, 'Activity');
    $c->alice = bn_fixture_member($c->groupId, 'member', 'Alice');
    $c->bob = bn_fixture_member($c->groupId, 'member', 'Bob');
    $c->outsider = bn_fixture_user('Outsider');
    $g = $c->groupId;

    for ($i = 0; $i < 10; $i++) {
        bn_ac_payment($g, $c->alice, ['paid' => '50.00', 'status' => 'approved', 'month' => BN_AC_MONTHS[$i],
            'paidAt' => '2025-01-10 09:00:00', 'approvedBy' => $c->chair,
            'approvedAt' => date('Y-m-d H:i:s', strtotime('2025-01-11 10:00:00') + $i * 86400 * 3)]);
    }
    bn_ac_payment($g, $c->bob, ['paid' => '77.77', 'status' => 'approved', 'month' => 'January',
        'paidAt' => '2025-01-12 09:00:00', 'approvedAt' => '2025-01-12 15:00:00', 'approvedBy' => $c->chair]);
    bn_ac_payment($g, $c->bob, ['paid' => '33.33', 'status' => 'pending', 'month' => 'February',
        'paidAt' => '2025-02-03 09:00:00']);
    bn_ac_payment($g, $c->bob, ['type' => 'service_fee', 'total' => '25.00', 'paid' => '0.00',
        'status' => 'unpaid', 'paidAt' => null]);

    $c->aliceLoan = bn_fixture_loan_row($g, $c->alice, ['principalAmount' => '1111.11', 'approvedAmount' => null,
        'status' => 'pending', 'borrowerName' => '[TEST] Alice']);
    $c->bobLoan = bn_fixture_loan_row($g, $c->bob, ['principalAmount' => '4444.44', 'approvedAmount' => null,
        'status' => 'pending', 'borrowerName' => '[TEST] Bob']);

    bn_call('update_rules', $c->chair, [], ['groupId' => $g, 'seedMoneyAmount' => '1234.00'], 200,
        'rules.update for the activity feed');
    return $c;
}

function bn_ac_list(stdClass $c, string $uid, array $get = [], int $expect = 200, string $label = 'activity.list'): array
{
    return bn_call('activity_list', $uid, array_merge(['groupId' => $c->groupId, 'perPage' => 'all'], $get), [],
        $expect, $label);
}

bn_test('activity_admin_sees_the_whole_group', function () use ($bnAc) {
    $c = bn_ac_ctx($bnAc);
    $d = bn_ac_list($c, $c->chair);
    bn_assert_same(18, $d['total'], 'admin total');
    bn_assert_same(18, count($d['rows']), 'admin rows (perPage all)');
    $amounts = array_column($d['rows'], 'amount');
    bn_assert_true(in_array('77.77', $amounts, true), 'admin sees Bob\'s payment');
    bn_assert_true(in_array('4444.44', $amounts, true), 'admin sees Bob\'s loan request');
    bn_assert_true(!in_array('25.00', $amounts, true) && !in_array('0.00', $amounts, true),
        'an unpaid obligation is not activity');
    $prev = null;
    foreach ($d['rows'] as $r) {
        bn_assert_true(preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $r['at']) === 1, 'at format ' . $r['at']);
        bn_assert_true($prev === null || strcmp($prev, $r['at']) >= 0, 'newest first');
        $prev = $r['at'];
    }
    $bobPay = array_values(array_filter($d['rows'], fn ($r) => $r['amount'] === '77.77'))[0];
    bn_assert_same('payment', $bobPay['type'], 'Bob payment type');
    bn_assert_same('counted', $bobPay['status'], 'approved -> counted');
    bn_assert_same('[TEST] Bob', $bobPay['forName'], 'Bob payment for');
    bn_assert_same('[TEST] Activity chair', $bobPay['byName'], 'Bob payment by (approver)');
    bn_assert_same('Monthly contribution January 2025', $bobPay['what'], 'what');
    $pending = array_values(array_filter($d['rows'], fn ($r) => $r['amount'] === '33.33'))[0];
    bn_assert_same('waiting', $pending['status'], 'pending -> waiting');
});

bn_test('activity_member_sees_own_rows_and_group_wide_only', function () use ($bnAc) {
    $c = bn_ac_ctx($bnAc);
    $d = bn_ac_list($c, $c->alice);
    bn_assert_same(15, $d['total'], 'Alice total');
    foreach ($d['rows'] as $r) {
        if (in_array($r['type'], ['payment', 'repayment', 'loan', 'shareout', 'reversal'], true)) {
            bn_assert_same('[TEST] Alice', $r['forName'], 'individual row is about Alice: ' . $r['what']);
        }
        bn_assert_true(!in_array($r['amount'], ['77.77', '33.33', '4444.44'], true),
            'no amount of Bob\'s appears: ' . $r['what']);
    }
    $types = array_count_values(array_column($d['rows'], 'type'));
    bn_assert_same(10, $types['payment'] ?? 0, 'Alice payments');
    bn_assert_same(1, $types['loan'] ?? 0, 'Alice loan request');
    bn_assert_same(3, $types['member'] ?? 0, 'joined rows are group-wide');
    bn_assert_same(1, $types['rules'] ?? 0, 'rules change is group-wide');

    // Bob sees his own rows, never Alice's 50.00 payments.
    $b = bn_ac_list($c, $c->bob);
    bn_assert_same(7, $b['total'], 'Bob total: 2 payments + loan + 3 joined + rules');
    bn_assert_true(!in_array('50.00', array_column($b['rows'], 'amount'), true), 'Bob never sees Alice\'s payments');
});

bn_test('activity_uid_filter_and_403s', function () use ($bnAc) {
    $c = bn_ac_ctx($bnAc);
    bn_ac_list($c, $c->alice, ['uid' => $c->bob], 403, 'member asks for another uid');
    bn_ac_list($c, $c->outsider, [], 403, 'non-member');
    bn_ac_list($c, $c->chair, ['type' => 'bogus'], 422, 'unknown type');
    bn_ac_list($c, $c->chair, ['from' => '2025-02-30'], 422, 'impossible date');
    bn_ac_list($c, $c->chair, ['perPage' => '7'], 422, 'page size not offered');

    $own = bn_ac_list($c, $c->alice, ['uid' => $c->alice], 200, 'member asks for own uid');
    bn_assert_same(12, $own['total'], 'Alice own rows: 10 payments + loan + her joined row');
    $admin = bn_ac_list($c, $c->chair, ['uid' => $c->bob], 200, 'admin filters Bob');
    bn_assert_same(4, $admin['total'], 'Bob rows: 2 payments + loan + joined');
    foreach ($admin['rows'] as $r) {
        bn_assert_same('[TEST] Bob', $r['forName'], 'uid filter row');
    }
});

bn_test('activity_paging_and_filters', function () use ($bnAc) {
    $c = bn_ac_ctx($bnAc);
    $p1 = bn_ac_list($c, $c->chair, ['perPage' => '10', 'page' => '1']);
    $p2 = bn_ac_list($c, $c->chair, ['perPage' => '10', 'page' => '2']);
    bn_assert_same(18, $p1['total'], 'page 1 total');
    bn_assert_same(18, $p2['total'], 'page 2 total');
    bn_assert_same(10, count($p1['rows']), 'page 1 rows');
    bn_assert_same(8, count($p2['rows']), 'page 2 rows');
    $all = bn_ac_list($c, $c->chair);
    bn_assert_same($all['rows'], array_merge($p1['rows'], $p2['rows']), 'pages = the whole list, no repeats or gaps');

    $loans = bn_ac_list($c, $c->chair, ['type' => 'loan']);
    bn_assert_same(2, $loans['total'], 'type loan');
    foreach ($loans['rows'] as $r) {
        bn_assert_same('loan', $r['type'], 'type filter row');
    }

    // Inclusive end date: Bob's 2025-01-12 15:00 approval is in, Alice's 2025-01-11 10:00 is out.
    $day = bn_ac_list($c, $c->chair, ['type' => 'payment', 'from' => '2025-01-12', 'to' => '2025-01-12']);
    bn_assert_same(1, $day['total'], 'one payment on 12 Jan');
    bn_assert_same('77.77', $day['rows'][0]['amount'], 'it is Bob\'s');
});

bn_test('activity_rules_and_loan_refusal_write_audit_rows', function () use ($bnAc) {
    $c = bn_ac_ctx($bnAc);
    $rules = bn_ac_list($c, $c->alice, ['type' => 'rules']);
    bn_assert_same(1, $rules['total'], 'rules row visible to a member');
    bn_assert_same('[TEST] Activity chair', $rules['rows'][0]['byName'], 'rules changed by the chair');
    bn_assert_same(null, $rules['rows'][0]['amount'], 'rules row has no amount');
    $audit = bn_row(
        "SELECT changesBeforeJson, changesAfterJson FROM audit_logs WHERE groupId = :g AND action = 'rules.update'",
        [':g' => $c->groupId]
    );
    $after = json_decode((string) $audit['changesAfterJson'], true);
    bn_assert_same('1234.00', $after['seedMoneyAmount'] ?? null, 'audit after value');

    bn_call('reject_loan', $c->chair, [], ['loanId' => $c->bobLoan, 'rejectionReason' => '[TEST] no'], 200,
        'reject Bob\'s loan');
    $n = bn_row(
        "SELECT COUNT(*) AS n FROM audit_logs WHERE groupId = :g AND action = 'loans.reject' AND entityId = :l",
        [':g' => $c->groupId, ':l' => $c->bobLoan]
    );
    bn_assert_same(1, (int) $n['n'], 'loans.reject audit row written');
    $refused = bn_ac_list($c, $c->chair, ['uid' => $c->bob, 'type' => 'loan']);
    bn_assert_true(count(array_filter($refused['rows'], fn ($r) => $r['status'] === 'refused')) === 2,
        'request row and refusal row both read refused');
    bn_assert_same(2, $refused['total'], 'loan audit rows are not listed twice');
    $alice = bn_ac_list($c, $c->alice, ['type' => 'loan']);
    bn_assert_same(1, $alice['total'], 'Alice still never sees Bob\'s loan');
});
