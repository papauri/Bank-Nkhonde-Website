<?php
/**
 * SIMPLIFY_PLAN C3 GROUP EXPENSES (S2 items 5, 9, 10), on the test DB.
 *
 * expenses.list / expenses.record / expenses.void: admin roles only, write-gated, one transaction under
 * the group lock. Amount ^\d{1,13}(\.\d{1,2})?$ and > 0; no future date (DB clock); not before the cycle
 * start; a date inside a settled share-out window refused (record and void); void keeps the row, twice
 * = 409; an idempotencyKey replay returns the first row. cashPosition, groupMoney, the money oracle and
 * the share-out "held now" all drop by exactly the non-voided expenses; settle refuses a cycle with one.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require_once __DIR__ . '/../lib/scenario.php';

/** chair (senior_admin) + treasurer + a member; cycle started 30 days ago, open-ended. */
function bn_ex_group(string $label): stdClass
{
    $c = new stdClass();
    $c->chair = bn_fixture_user($label . ' chair');
    $c->groupId = bn_fixture_group($c->chair, $label);
    bn_rules($c->groupId, [
        'cycleDurationStartDate' => bn_day(-30),
        'cycleDurationEndDate' => null,
        'serviceFeeRequired' => 0,
        'contributionPenaltyEnabled' => 0,
        'loanPenaltyEnabled' => 0,
    ]);
    $c->treasurer = bn_fixture_member($c->groupId, 'treasurer', $label . ' treasurer');
    $c->m1 = bn_fixture_member($c->groupId, 'member', $label . ' member');
    return $c;
}

/** A date on the DATABASE clock (Malawi time), today + $offset days, as Y-m-d. */
function bn_ex_day(int $offset): string
{
    return (string) bn_row('SELECT DATE(CURDATE() + INTERVAL ' . $offset . ' DAY) AS d')['d'];
}

function bn_ex_body(stdClass $c, array $over = []): array
{
    return array_merge(['groupId' => $c->groupId, 'expenseDate' => bn_ex_day(-1), 'amount' => '1250.50',
        'category' => 'bank_charge', 'note' => 'Monthly bank charge'], $over);
}

/** accountingSummary cash, groupMoney and the raw-row oracle agree; returns [oracle, accountingSummary]. */
function bn_ex_cash(stdClass $c, string $label): array
{
    $o = bn_money_oracle($c->groupId);
    $acc = bn_call('group_accounting_summary', $c->chair, ['groupId' => $c->groupId], [], 200, $label . ': accounting');
    bn_assert_same(money_from_minor($o['cash']), $acc['cashPosition'], $label . ': cashPosition = oracle cash');
    $gm = bn_call('group_money_now', $c->m1, ['groupId' => $c->groupId], [], 200, $label . ': groupMoney');
    bn_assert_same($acc['cashPosition'], $gm['moneyInGroupNow'], $label . ': groupMoney = cashPosition');
    return [$o, $acc];
}

function bn_ex_settled_row(stdClass $c): void
{
    bn_pdo()->prepare(
        'INSERT INTO cycle_payouts (groupId, uid, cycleStartDate, cycleEndDate, status, settledBy, settledAt, '
        . "createdAt, updatedAt) VALUES (:g, :u, NOW() - INTERVAL 30 DAY, NOW() + INTERVAL 1 DAY, 'settled', :u2, "
        . 'NOW(), NOW(), NOW())'
    )->execute([':g' => $c->groupId, ':u' => $c->m1, ':u2' => $c->chair]);
}

bn_test('c3_record_list_void_moves_cash_by_exactly_the_expense', function () {
    $c = bn_ex_group('C3 cash');
    [$o0, $acc0] = bn_ex_cash($c, 'before');
    bn_assert_same('0.00', $acc0['groupExpenses'], 'no expenses yet');
    $held0 = cycle_shareout_cash_held(bn_pdo(), $c->groupId);

    $d = bn_call('expenses_record', $c->treasurer, [], bn_ex_body($c, ['amount' => '1250.5']), 201, 'treasurer records');
    $e = $d['expense'];
    $eid = (string) $e['expenseId'];
    bn_assert_same('1250.50', $e['amount'], 'amount as a money string');
    bn_assert_same(false, $d['duplicate'], 'a new row');
    bn_assert_same($c->treasurer, $e['recordedBy'], 'recordedBy = caller');
    bn_assert_same(null, $e['voidedAt'], 'not voided');

    $list = bn_call('expenses_list', $c->chair, ['groupId' => $c->groupId], [], 200, 'list');
    bn_assert_same(1, count($list['expenses']), 'one row listed');
    bn_assert_same($eid, $list['expenses'][0]['expenseId'], 'the row');
    bn_assert_same(bn_ex_day(-1), $list['expenses'][0]['expenseDate'], 'expenseDate');
    bn_assert_true(is_string($list['expenses'][0]['recordedByName']) && $list['expenses'][0]['recordedByName'] !== '',
        'recorder name');
    bn_assert_same(['total' => '1250.50', 'count' => 1, 'voided' => '0.00'], $list['totals'], 'list totals');

    [$o1, $acc1] = bn_ex_cash($c, 'after record');
    bn_assert_same($o0['cash'] - 125050, $o1['cash'], 'oracle cash dropped by exactly 1,250.50');
    // $acc0 cashPosition = money_from_minor($o0['cash']) (asserted in bn_ex_cash), so this is "drops by exactly".
    bn_assert_same(money_from_minor($o0['cash'] - 125050), $acc1['cashPosition'], 'cashPosition dropped by exactly 1,250.50');
    bn_assert_same('1250.50', $acc1['groupExpenses'], 'groupExpenses');
    bn_assert_same($held0 - 125050, cycle_shareout_cash_held(bn_pdo(), $c->groupId), 'share-out held now dropped');

    // A second, newer expense lists first.
    $d2 = bn_call('expenses_record', $c->chair, [], bn_ex_body($c, ['expenseDate' => bn_ex_day(0), 'amount' => '20',
        'category' => 'transfer_fee', 'note' => null]), 201, 'chair records today');
    $list = bn_call('expenses_list', $c->treasurer, ['groupId' => $c->groupId], [], 200, 'list 2');
    bn_assert_same((string) $d2['expense']['expenseId'], $list['expenses'][0]['expenseId'], 'newest first');
    bn_assert_same(null, $list['expenses'][0]['note'], 'no note');
    bn_assert_same('1270.50', $list['totals']['total'], 'total of both');

    // Void the first: cash back by exactly its amount, the row kept.
    $v = bn_call('expenses_void', $c->chair, [], ['expenseId' => $eid, 'reason' => '  Bank refunded it  '], 200, 'void');
    bn_assert_true(is_string($v['expense']['voidedAt']) && $v['expense']['voidedAt'] !== '', 'voidedAt set');
    bn_assert_same($c->chair, $v['expense']['voidedBy'], 'voidedBy');
    bn_assert_same('Bank refunded it', $v['expense']['voidReason'], 'reason trimmed');
    $row = bn_row('SELECT amount, voidedAt FROM group_expenses WHERE expenseId = :e', [':e' => $eid]);
    bn_assert_true($row !== null && $row['voidedAt'] !== null, 'row kept, marked void');
    [$o2, $acc2] = bn_ex_cash($c, 'after void');
    bn_assert_same($o0['cash'] - 2000, $o2['cash'], 'only the 20.00 remains off the cash');
    bn_assert_same('20.00', $acc2['groupExpenses'], 'groupExpenses after void');
    bn_assert_same($held0 - 2000, cycle_shareout_cash_held(bn_pdo(), $c->groupId), 'held now after void');
    $list = bn_call('expenses_list', $c->chair, ['groupId' => $c->groupId], [], 200, 'list 3');
    bn_assert_same(['total' => '20.00', 'count' => 1, 'voided' => '1250.50'], $list['totals'], 'list totals after void');

    // Twice = 409, nothing changes.
    $env = bn_call('expenses_void', $c->chair, [], ['expenseId' => $eid, 'reason' => 'Again'], 409, 'double void');
    bn_assert_true(str_contains((string) ($env['error'] ?? ''), 'already been voided'), 'already voided message');

    // Audit rows: one record per expense, one void.
    $audit = bn_rows("SELECT action, performedBy FROM audit_logs WHERE groupId = :g AND entityType = 'group_expense' "
        . 'AND entityId = :e ORDER BY timestamp, action', [':g' => $c->groupId, ':e' => $eid]);
    bn_assert_same([['action' => 'expense.recorded', 'performedBy' => $c->treasurer],
        ['action' => 'expense.voided', 'performedBy' => $c->chair]], $audit, 'audit rows for record and void');

    // The Activity reader still reads the table.
    $act = bn_rows("SELECT ge.createdAt, ge.category, ge.recordedBy, ge.amount, ge.voidedAt FROM group_expenses ge "
        . 'WHERE ge.groupId = ?', [$c->groupId]);
    bn_assert_same(2, count($act), 'activity columns readable');
});

bn_test('c3_members_are_refused_on_all_three', function () {
    $c = bn_ex_group('C3 member');
    bn_call('expenses_list', $c->m1, ['groupId' => $c->groupId], [], 403, 'member list');
    bn_call('expenses_record', $c->m1, [], bn_ex_body($c), 403, 'member record');
    $eid = (string) bn_call('expenses_record', $c->chair, [], bn_ex_body($c), 201, 'chair records')['expense']['expenseId'];
    bn_call('expenses_void', $c->m1, [], ['expenseId' => $eid, 'reason' => 'Not ours'], 403, 'member void');
    $outsider = bn_fixture_user('C3 outsider');
    bn_call('expenses_void', $outsider, [], ['expenseId' => $eid, 'reason' => 'Not ours'], 403, 'outsider void');
    bn_assert_same(null, bn_row('SELECT voidedAt FROM group_expenses WHERE expenseId = :e', [':e' => $eid])['voidedAt'],
        'still counted');
    bn_assert_same(1, (int) bn_row('SELECT COUNT(*) AS n FROM group_expenses WHERE groupId = :g',
        [':g' => $c->groupId])['n'], 'the member wrote nothing');
});

bn_test('c3_bad_input_is_422_and_writes_nothing', function () {
    $c = bn_ex_group('C3 422');
    $cases = [
        'zero' => ['amount' => '0'],
        'zero with decimals' => ['amount' => '0.00'],
        'three decimals' => ['amount' => '1.234'],
        'negative' => ['amount' => '-5.00'],
        'commas' => ['amount' => '1,000'],
        'float type' => ['amount' => 12.5],
        'future date' => ['expenseDate' => bn_ex_day(2)],
        'before the cycle start' => ['expenseDate' => bn_ex_day(-40)],
        'not a date' => ['expenseDate' => '2026-02-30'],
        'bad category' => ['category' => 'rent'],
        'long note' => ['note' => str_repeat('x', 256)],
        'long key' => ['idempotencyKey' => str_repeat('k', 65)],
    ];
    foreach ($cases as $label => $over) {
        bn_call('expenses_record', $c->chair, [], bn_ex_body($c, $over), 422, $label);
    }
    bn_assert_same(0, (int) bn_row('SELECT COUNT(*) AS n FROM group_expenses WHERE groupId = :g',
        [':g' => $c->groupId])['n'], 'nothing written');

    // The edges that pass: a 255-character note, the smallest amount, the cycle's first day.
    $start = substr((string) bn_row('SELECT cycleDurationStartDate AS s FROM group_rules WHERE groupId = :g',
        [':g' => $c->groupId])['s'], 0, 10);
    $d = bn_call('expenses_record', $c->chair, [], bn_ex_body($c, ['amount' => '0.01', 'note' => str_repeat('y', 255),
        'expenseDate' => $start, 'category' => 'other']), 201, 'edges pass');
    $eid = (string) $d['expense']['expenseId'];
    bn_assert_same('0.01', $d['expense']['amount'], 'one tambala');

    foreach (['short reason' => 'ab', 'blank reason' => '     ', 'long reason' => str_repeat('r', 256)] as $label => $r) {
        bn_call('expenses_void', $c->chair, [], ['expenseId' => $eid, 'reason' => $r], 422, $label);
    }
    bn_call('expenses_void', $c->chair, [], ['expenseId' => 'no-such-expense', 'reason' => 'Gone'], 404, 'unknown expense');
    bn_assert_same(null, bn_row('SELECT voidedAt FROM group_expenses WHERE expenseId = :e', [':e' => $eid])['voidedAt'],
        'not voided');
});

bn_test('c3_same_idempotency_key_twice_is_one_row', function () {
    $c = bn_ex_group('C3 idem');
    $key = 'c3-' . bin2hex(random_bytes(8));
    $a = bn_call('expenses_record', $c->chair, [], bn_ex_body($c, ['idempotencyKey' => $key]), 201, 'first');
    $b = bn_call('expenses_record', $c->chair, [], bn_ex_body($c, ['idempotencyKey' => $key, 'amount' => '999.00']),
        200, 'replay');
    bn_assert_same($a['expense']['expenseId'], $b['expense']['expenseId'], 'same expenseId');
    bn_assert_same(true, $b['duplicate'], 'marked as the first result');
    bn_assert_same('1250.50', $b['expense']['amount'], 'the first row, not the replayed body');
    bn_assert_same(1, (int) bn_row('SELECT COUNT(*) AS n FROM group_expenses WHERE groupId = :g',
        [':g' => $c->groupId])['n'], 'one row');
    bn_assert_same(1, (int) bn_row("SELECT COUNT(*) AS n FROM audit_logs WHERE groupId = :g AND action = 'expense.recorded'",
        [':g' => $c->groupId])['n'], 'one audit row');
    [$o] = bn_ex_cash($c, 'idem');
    bn_assert_same(-125050, $o['cash'], 'counted once');

    // The same key in another group is a different expense.
    $c2 = bn_ex_group('C3 idem two');
    $x = bn_call('expenses_record', $c2->chair, [], bn_ex_body($c2, ['idempotencyKey' => $key]), 201, 'other group');
    bn_assert_true($x['expense']['expenseId'] !== $a['expense']['expenseId'], 'per group');
});

bn_test('c3_settled_window_refuses_record_and_void', function () {
    $c = bn_ex_group('C3 settled');
    $eid = (string) bn_call('expenses_record', $c->chair, [], bn_ex_body($c), 201, 'recorded before settle')
        ['expense']['expenseId'];
    bn_ex_settled_row($c);

    $env = bn_call('expenses_record', $c->chair, [], bn_ex_body($c, ['expenseDate' => bn_ex_day(0)]), 409,
        'record inside a settled window');
    bn_assert_true(str_contains((string) ($env['error'] ?? ''), 'already been shared out')
        && str_contains((string) ($env['error'] ?? ''), 'tomorrow'), 'settled message says record it tomorrow');
    $env = bn_call('expenses_void', $c->chair, [], ['expenseId' => $eid, 'reason' => 'Wrong amount'], 409,
        'void inside a settled window');
    bn_assert_true(str_contains((string) ($env['error'] ?? ''), 'already been shared out'), 'void settled message');
    bn_assert_same(null, bn_row('SELECT voidedAt FROM group_expenses WHERE expenseId = :e', [':e' => $eid])['voidedAt'],
        'nothing written');
    bn_assert_same(1, (int) bn_row('SELECT COUNT(*) AS n FROM group_expenses WHERE groupId = :g',
        [':g' => $c->groupId])['n'], 'one row only');

    // A replay of the first request still returns the first row (idempotency before the window check).
    $key = 'c3-' . bin2hex(random_bytes(8));
    $c2 = bn_ex_group('C3 settled replay');
    $first = bn_call('expenses_record', $c2->chair, [], bn_ex_body($c2, ['idempotencyKey' => $key]), 201, 'first');
    bn_ex_settled_row($c2);
    $again = bn_call('expenses_record', $c2->chair, [], bn_ex_body($c2, ['idempotencyKey' => $key]), 200, 'replay');
    bn_assert_same($first['expense']['expenseId'], $again['expense']['expenseId'], 'replay after settle');
});

bn_test('c3_lapsed_group_cannot_record', function () {
    $c = bn_ex_group('C3 lapsed');
    bn_pdo()->prepare("UPDATE `groups` SET trialEndsAt = :t, paidUntil = NULL, subscriptionStatus = 'auto' "
        . 'WHERE groupId = :g')->execute([':t' => bn_day(-1), ':g' => $c->groupId]);
    bn_call('expenses_record', $c->chair, [], bn_ex_body($c), 402, 'lapsed group refused');
    bn_call('expenses_list', $c->chair, ['groupId' => $c->groupId], [], 200, 'lapsed group can still read');
    bn_pdo()->prepare('UPDATE `groups` SET trialEndsAt = NULL WHERE groupId = :g')->execute([':g' => $c->groupId]);
});

bn_test('c3_settle_refuses_a_cycle_with_expenses_until_c4', function () {
    $c = bn_ex_group('C3 interlock');
    $eid = (string) bn_call('expenses_record', $c->chair, [], bn_ex_body($c), 201, 'expense in the cycle')
        ['expense']['expenseId'];
    $env = bn_call('cycle_settle', $c->chair, [], ['groupId' => $c->groupId, 'confirm' => true], 409, 'settle refused');
    bn_assert_same('This cycle has group expenses; settling a share-out with expenses is not ready yet.',
        (string) ($env['error'] ?? ''), 'interlock message');
    bn_assert_same(0, (int) bn_row('SELECT COUNT(*) AS n FROM cycle_payouts WHERE groupId = :g',
        [':g' => $c->groupId])['n'], 'no payout rows written');
    bn_assert_same(null, bn_row('SELECT voidedAt FROM group_expenses WHERE expenseId = :e', [':e' => $eid])['voidedAt'],
        'expense untouched');
});
