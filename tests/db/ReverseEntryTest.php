<?php
/**
 * SIMPLIFY_PLAN C2b REVERSE ENTRY (S1 items 9-14, owner Q4 2026-12-07, owner 2026-12-11 "reverse wrong
 * entries"), on the test DB.
 *
 * payments.reverse / repayments.reverse / sheet.reverse: chair (senior_admin) or treasurer only, reason
 * 3-255, never an entry you paid / recorded / approved (one-admin group: allowed, marked),
 * latest entry only, settled share-out or settled exit refused, pending / rejected / already reversed
 * refused, the lapsed-group 402 kept. A reversal puts the row, the member's standing, the loan schedule
 * and the late fee back, and the money oracle balances again.
 *
 * Seed money 1,000.00 due today-10, contribution late fee 5.00/day (grace 0): an unpaid member owes 50.00.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require_once __DIR__ . '/../lib/scenario.php';

/** chair (senior_admin) + treasurer + plain admin + two members; seed 1,000.00 with a 50.00 late fee owed. */
function bn_rv_group(string $label, bool $treasurer = true, bool $plainAdmin = true): stdClass
{
    $c = new stdClass();
    $c->chair = bn_fixture_user($label . ' chair');
    $c->groupId = bn_fixture_group($c->chair, $label);
    bn_rules($c->groupId, [
        'seedMoneyAmount' => '1000.00',
        'seedMoneyRequired' => 1,
        'seedMoneyDueDate' => bn_day(-10),
        'monthlyContributionAmount' => '50.00',
        'monthlyContributionRequired' => 1,
        'monthlyContributionDayOfMonth' => null,
        'cycleDurationStartDate' => (new DateTimeImmutable('first day of next month'))->format('Y-m-d 00:00:00'),
        'cycleDurationEndDate' => null,
        'serviceFeeRequired' => 0,
        'serviceFeeAmount' => null,
        'contributionPenaltyEnabled' => 1,
        'contributionPenaltyType' => 'fixed',
        'contributionPenaltyPeriod' => 'day',
        'contributionPenaltyDailyAmount' => '5.00',
        'contributionPenaltyGracePeriodDays' => 0,
        'loanPenaltyEnabled' => 1,
        'loanPenaltyType' => 'fixed',
        'loanPenaltyPeriod' => 'day',
        'loanPenaltyDailyAmount' => '5.00',
        'loanPenaltyMonthlyAmount' => null,
        'loanPenaltyRate' => '0.00',
        'loanPenaltyGracePeriodDays' => 0,
    ]);
    $c->treasurer = $treasurer ? bn_fixture_member($c->groupId, 'treasurer', $label . ' treasurer') : null;
    $c->admin = $plainAdmin ? bn_fixture_member($c->groupId, 'admin', $label . ' admin') : null;
    $c->m1 = bn_fixture_member($c->groupId, 'member', $label . ' member one');
    $c->m2 = bn_fixture_member($c->groupId, 'member', $label . ' member two');
    return $c;
}

function bn_rv_seed(stdClass $c, ?string $target, string $amount, array $extra = []): array
{
    $body = ['groupId' => $c->groupId, 'paymentType' => 'seed_money', 'paymentMethod' => 'cash', 'amount' => $amount];
    if ($target !== null) {
        $body['targetUid'] = $target;
    }
    return array_merge($body, $extra);
}

function bn_rv_pay(string $pid): array
{
    return bn_row('SELECT * FROM payments WHERE paymentId = :p', [':p' => $pid]);
}

function bn_rv_flags(stdClass $c, string $uid): array
{
    return bn_row('SELECT seedMoneyPaid, monthlyContributionsCurrent, eligibleForLoan FROM members '
        . 'WHERE groupId = :g AND uid = :u', [':g' => $c->groupId, ':u' => $uid]);
}

/** Reverse a payment; $extra may carry entryLogId / preview. */
function bn_rv_reverse(string $who, string $pid, int $expect, string $label, array $extra = []): array
{
    return bn_call('reverse_payment', $who, [], array_merge(['paymentId' => $pid, 'reason' => 'Typed the wrong member'],
        $extra), $expect, $label);
}

/** The latest entry logIds of a payments / loan_payments row, oldest first. */
function bn_rv_entries(string $groupId, string $entityId): array
{
    return array_column(bn_rows('SELECT logId FROM audit_logs WHERE groupId = :g AND entityId = :e AND action IN '
        . "('payment.entry', 'repayment.entry') ORDER BY timestamp, logId", [':g' => $groupId, ':e' => $entityId]), 'logId');
}

/** Cash agrees: the raw-row oracle, the members' "money in the group now" and the admin accounting summary. */
function bn_rv_reconciles(stdClass $c, string $label): array
{
    $o = bn_money_oracle($c->groupId);
    $gm = bn_call('group_money_now', $c->chair, ['groupId' => $c->groupId], [], 200, $label . ': groupMoney');
    bn_assert_same(money_from_minor($o['cash']), $gm['moneyInGroupNow'], $label . ': groupMoney = oracle cash');
    $acc = bn_call('group_accounting_summary', $c->chair, ['groupId' => $c->groupId], [], 200, $label . ': accounting');
    bn_assert_same(money_from_minor($o['cash']), $acc['cashPosition'], $label . ': accounting cash = oracle cash');
    return $o;
}

bn_test('c2b_payment_reversal_puts_the_row_standing_late_fee_and_cash_back', function () {
    $c = bn_rv_group('C2b pay');
    $o0 = bn_rv_reconciles($c, 'before');
    // The standing as the ledger derives it with no payment (the fixture row was never derived).
    payment_recompute_member_flags(bn_pdo(), $c->groupId, $c->m1, payment_fetch_rules(bn_pdo(), $c->groupId));
    $flags0 = bn_rv_flags($c, $c->m1);

    $d = bn_call('record_payment', $c->admin, [], bn_rv_seed($c, $c->m1, '1000.00', ['penaltyAmount' => '50.00']),
        201, 'plain admin records seed + late fee for m1');
    $pid = (string) $d['payment']['paymentId'];
    bn_assert_same('completed', bn_rv_pay($pid)['approvalStatus'], 'counted at once');
    bn_assert_same(1, (int) bn_rv_flags($c, $c->m1)['seedMoneyPaid'], 'standing moved');

    // Who may reverse.
    bn_rv_reverse($c->admin, $pid, 403, 'plain admin refused');
    bn_rv_reverse($c->m1, $pid, 403, 'member (the payer) refused');
    bn_rv_reverse($c->m2, $pid, 403, 'another member refused');
    $env = bn_call('reverse_payment', $c->chair, [], ['paymentId' => $pid, 'reason' => ' x '], 422, 'reason too short');
    bn_assert_true(str_contains((string) ($env['error'] ?? ''), '3 to 255'), 'reason message');
    bn_call('reverse_payment', $c->chair, [], ['paymentId' => $pid, 'reason' => str_repeat('r', 256)], 422,
        'reason too long');

    // Preview: the figures, nothing kept.
    $p = bn_rv_reverse($c->chair, $pid, 200, 'preview', ['preview' => true]);
    bn_assert_same([true, '1000.00', '50.00', $c->m1, null], [$p['preview'], $p['reversal']['amount'],
        $p['reversal']['penaltyAmount'], $p['reversal']['uid'], $p['reversal']['reversalId']], 'preview figures');
    bn_assert_same('completed', bn_rv_pay($pid)['approvalStatus'], 'preview kept nothing');
    bn_assert_same(0, (int) bn_row('SELECT COUNT(*) AS n FROM money_reversals WHERE groupId = :g',
        [':g' => $c->groupId])['n'], 'no reversal row after preview');

    $r = bn_rv_reverse($c->chair, $pid, 200, 'chair reverses');
    bn_assert_same(false, $r['reversal']['selfReversed'], 'not self-reversed');
    $row = bn_rv_pay($pid);
    bn_assert_same(['0.00', '1000.00', 'unpaid', 'Pending'], [$row['amountPaid'], $row['arrears'],
        $row['approvalStatus'], $row['paymentStatus']], 'row back to unpaid (no negative row, no new row)');
    bn_assert_same($flags0, bn_rv_flags($c, $c->m1), 'member flags back to before');

    $ps = bn_rows('SELECT amountPaid, status FROM penalty_settlements WHERE paymentId = :p', [':p' => $pid]);
    bn_assert_same([['amountPaid' => '0.00', 'status' => 'reversed']], $ps, 'late fee settlement undone in place');

    $mr = bn_row('SELECT * FROM money_reversals WHERE groupId = :g', [':g' => $c->groupId]);
    bn_assert_same(['payment', $pid, $c->m1, '1000.00', '50.00', 'Typed the wrong member', $c->chair],
        [$mr['kind'], $mr['paymentId'], $mr['uid'], $mr['amount'], $mr['penaltyAmount'], $mr['reason'], $mr['reversedBy']],
        'money_reversals row');
    $before = json_decode((string) $mr['beforeJson'], true);
    bn_assert_same(['1000.00', 'completed', '50.00'], [$before['amountPaid'], $before['approvalStatus'],
        $before['lateFee']['amountPaid']], 'what the row and the fee held is kept');
    bn_assert_same(1, count(bn_rows("SELECT logId FROM audit_logs WHERE groupId = :g AND action = 'payment.reversed'",
        [':g' => $c->groupId])), 'one audit row');

    $o1 = bn_rv_reconciles($c, 'after reversal');
    bn_assert_same($o0, $o1, 'money oracle back to before the entry');
    bn_call('get_statement', $c->chair, ['groupId' => $c->groupId, 'uid' => $c->m1], [], 200, 'statement still reads');

    // Activity: who, whom, amount, reason.
    $a = bn_call('activity_list', $c->chair, ['groupId' => $c->groupId, 'type' => 'reversal'], [], 200, 'activity');
    $rev = array_values(array_filter($a['rows'], fn ($x) => $x['type'] === 'reversal'));
    bn_assert_same(1, count($rev), 'one reversal line');
    bn_assert_same('Payment reversed: Typed the wrong member (late fee 50.00 also undone)', $rev[0]['what'],
        'plain words with the reason');
    bn_assert_same(['1000.00', 'reversed'], [$rev[0]['amount'], $rev[0]['status']], 'amount + status');

    bn_rv_reverse($c->chair, $pid, 409, 'second reversal refused');
    // The late fee is owed again: it can be collected again.
    bn_call('record_payment', $c->admin, [], bn_rv_seed($c, $c->m1, '1000.00', ['penaltyAmount' => '50.00']),
        201, 'fee collectable again');
});

bn_test('c2b_top_up_latest_only_and_paid_date_restored', function () {
    $c = bn_rv_group('C2b topup');
    $d = bn_call('record_payment', $c->admin, [], bn_rv_seed($c, $c->m2, '400.00'), 201, 'entry A 400');
    $pid = (string) $d['payment']['paymentId'];
    [$a] = bn_rv_entries($c->groupId, $pid);
    // A was paid two days ago, and logged an hour before B (no same-second tie).
    $paidA = (new DateTimeImmutable('-2 days'))->format('Y-m-d H:i:s');
    bn_pdo()->prepare('UPDATE payments SET paidAt = :t WHERE paymentId = :p AND groupId = :g')
        ->execute([':t' => $paidA, ':p' => $pid, ':g' => $c->groupId]);
    bn_pdo()->prepare("UPDATE audit_logs SET timestamp = NOW() - INTERVAL 1 HOUR, "
        . "changesAfterJson = JSON_SET(changesAfterJson, '$.paidAt', :t) WHERE logId = :l AND groupId = :g")
        ->execute([':t' => $paidA, ':l' => $a, ':g' => $c->groupId]);

    bn_call('record_payment', $c->admin, [], bn_rv_seed($c, $c->m2, '250.00'), 201, 'entry B top-up 250');
    $entries = bn_rv_entries($c->groupId, $pid);
    bn_assert_same(2, count($entries), 'two entries');
    $b = $entries[1];
    bn_assert_true(bn_rv_pay($pid)['paidAt'] > $paidA, 'the top-up moved paidAt');

    $env = bn_rv_reverse($c->chair, $pid, 409, 'older entry A refused', ['entryLogId' => $a]);
    bn_assert_true(str_contains((string) ($env['error'] ?? ''), 'latest'), 'reverse the later one first');

    $o = bn_money_oracle($c->groupId);
    $r = bn_rv_reverse($c->treasurer, $pid, 200, 'treasurer reverses B', ['entryLogId' => $b]);
    bn_assert_same('250.00', $r['reversal']['amount'], 'only B undone');
    $row = bn_rv_pay($pid);
    bn_assert_same(['400.00', '600.00', 'approved', $paidA], [$row['amountPaid'], $row['arrears'],
        $row['approvalStatus'], $row['paidAt']], 'row back to A, paid date restored');
    bn_assert_same($o['cash'] - 25000, bn_money_oracle($c->groupId)['cash'], 'cash down by 250.00 exactly');

    bn_rv_reverse($c->treasurer, $pid, 409, 'B again refused', ['entryLogId' => $b]);
    bn_rv_reverse($c->treasurer, $pid, 200, 'then A (now the latest)');
    bn_assert_same(['0.00', 'unpaid'], [bn_rv_pay($pid)['amountPaid'], bn_rv_pay($pid)['approvalStatus']], 'unpaid');
    bn_rv_reconciles($c, 'after both');
});

bn_test('c2b_own_entry_refused_unless_no_other_chair_or_treasurer', function () {
    $c = bn_rv_group('C2b own');
    $d = bn_call('record_payment', $c->treasurer, [], bn_rv_seed($c, $c->m1, '300.00'), 201, 'treasurer records');
    $pid = (string) $d['payment']['paymentId'];
    $env = bn_rv_reverse($c->treasurer, $pid, 403, 'the recorder cannot reverse it');
    bn_assert_true(str_contains((string) ($env['error'] ?? ''), 'Another chair or treasurer'), 'own message');
    bn_rv_reverse($c->chair, $pid, 200, 'the chair can');

    // The payer: the treasurer's own payment, approved by the chair -> the treasurer cannot reverse it.
    $d = bn_call('record_payment', $c->treasurer, [], bn_rv_seed($c, null, '200.00'), 201, 'treasurer own payment');
    $own = (string) $d['payment']['paymentId'];
    bn_call('approve_payment', $c->chair, [], ['paymentId' => $own], 200, 'chair approves it');
    bn_rv_reverse($c->treasurer, $own, 403, 'payer cannot reverse');
    bn_rv_reverse($c->chair, $own, 403, 'approver cannot reverse');

    // A chair, a plain admin and members: another admin exists, so the chair's own entry is refused
    // (owner 2026-12-08: the exception is only for a group with no OTHER admin, senior_admin or treasurer).
    $two = bn_rv_group('C2b two', false, true);
    $d = bn_call('record_payment', $two->chair, [], bn_rv_seed($two, $two->m1, '300.00'), 201, 'chair records');
    bn_rv_reverse($two->chair, (string) $d['payment']['paymentId'], 403, 'chair + plain admin: own entry refused');

    // A true one-admin group (the chair and members only): allowed, marked.
    $one = bn_rv_group('C2b one', false, false);
    $d = bn_call('record_payment', $one->chair, [], bn_rv_seed($one, $one->m1, '300.00'), 201, 'chair records');
    $pid = (string) $d['payment']['paymentId'];
    $r = bn_rv_reverse($one->chair, $pid, 200, 'only chair reverses own entry');
    bn_assert_same(true, $r['reversal']['selfReversed'], 'marked selfReversed');
    $a = bn_call('activity_list', $one->chair, ['groupId' => $one->groupId, 'type' => 'reversal'], [], 200, 'activity');
    bn_assert_true(str_contains((string) $a['rows'][0]['what'], '(own entry, only admin)'),
        'activity shows the mark');
    $audit = bn_row("SELECT changesAfterJson FROM audit_logs WHERE groupId = :g AND action = 'payment.reversed'",
        [':g' => $one->groupId]);
    bn_assert_same(true, json_decode((string) $audit['changesAfterJson'], true)['selfReversed'], 'audit marks it');
});

bn_test('c2b_pending_rejected_settled_exit_and_lapsed_refused', function () {
    $c = bn_rv_group('C2b refuse');
    $d = bn_call('record_payment', $c->m1, [], bn_rv_seed($c, null, '300.00'), 201, 'member upload (pending)');
    $pid = (string) $d['payment']['paymentId'];
    bn_rv_reverse($c->chair, $pid, 409, 'pending refused');
    bn_call('reject_payment', $c->chair, [], ['paymentId' => $pid, 'rejectionReason' => 'No such cash'], 200, 'rejected');
    bn_rv_reverse($c->chair, $pid, 409, 'rejected refused');

    // A settled exit payout.
    $d = bn_call('record_payment', $c->admin, [], bn_rv_seed($c, $c->m2, '300.00'), 201, 'admin records for m2');
    $pid2 = (string) $d['payment']['paymentId'];
    bn_pdo()->prepare('UPDATE members SET exitSettledAt = NOW() WHERE groupId = :g AND uid = :u')
        ->execute([':g' => $c->groupId, ':u' => $c->m2]);
    bn_rv_reverse($c->chair, $pid2, 409, 'settled exit refused');
    bn_pdo()->prepare('UPDATE members SET exitSettledAt = NULL WHERE groupId = :g AND uid = :u')
        ->execute([':g' => $c->groupId, ':u' => $c->m2]);

    // The lapsed-group gate (402) stays.
    bn_pdo()->prepare("UPDATE `groups` SET trialEndsAt = :t, paidUntil = NULL, subscriptionStatus = 'auto' "
        . 'WHERE groupId = :g')->execute([':t' => bn_day(-1), ':g' => $c->groupId]);
    bn_rv_reverse($c->chair, $pid2, 402, 'lapsed group refused');
    bn_pdo()->prepare('UPDATE `groups` SET trialEndsAt = NULL WHERE groupId = :g')->execute([':g' => $c->groupId]);

    // A share-out settled after the entry was paid.
    bn_pdo()->prepare(
        'INSERT INTO cycle_payouts (groupId, uid, cycleStartDate, cycleEndDate, status, settledBy, settledAt, '
        . "createdAt, updatedAt) VALUES (:g, :u, NOW() - INTERVAL 30 DAY, NOW() + INTERVAL 1 DAY, 'settled', :u2, "
        . 'NOW(), NOW(), NOW())'
    )->execute([':g' => $c->groupId, ':u' => $c->m2, ':u2' => $c->chair]);
    $env = bn_rv_reverse($c->chair, $pid2, 409, 'settled share-out refused');
    bn_assert_true(str_contains((string) ($env['error'] ?? ''), 'shared out'), 'shared-out message');
    bn_assert_same('300.00', bn_rv_pay($pid2)['amountPaid'], 'nothing written');
});

bn_test('c2b_repayment_reversal_unwinds_schedule_and_reopens_the_loan', function () {
    $c = bn_rv_group('C2b loan');
    $loanId = bn_fixture_loan_row($c->groupId, $c->m1);
    bn_fixture_schedule_row($loanId, 1, bn_day(20), '50000.00');
    bn_fixture_schedule_row($loanId, 2, bn_day(50), '50000.00');
    $o0 = bn_money_oracle($c->groupId);

    $first = bn_call('record_repayment', $c->chair, [], ['loanId' => $loanId, 'amount' => '60000.00',
        'paymentMethod' => 'cash'], 201, 'first repayment 60,000')['payment']['paymentId'];
    bn_pdo()->prepare('UPDATE loan_payments SET approvedAt = NOW() - INTERVAL 1 HOUR, createdAt = NOW() - INTERVAL 1 HOUR '
        . 'WHERE paymentId = :p AND groupId = :g')->execute([':p' => $first, ':g' => $c->groupId]);
    $o1 = bn_money_oracle($c->groupId);
    $sched1 = bn_rows('SELECT month, amountPaid, balance, status, paidAt FROM loan_repayment_schedule '
        . 'WHERE loanId = :l ORDER BY month', [':l' => $loanId]);
    $loan1 = bn_row('SELECT amountRepaid, remainingBalance, penaltiesCharged, status, completedAt FROM loans '
        . 'WHERE loanId = :l', [':l' => $loanId]);

    $second = bn_call('record_repayment', $c->chair, [], ['loanId' => $loanId, 'amount' => '40000.00',
        'paymentMethod' => 'cash'], 201, 'second repayment clears it')['payment']['paymentId'];
    bn_assert_same('completed', bn_row('SELECT status FROM loans WHERE loanId = :l', [':l' => $loanId])['status'],
        'loan completed');

    bn_call('reverse_repayment', $c->treasurer, [], ['paymentId' => $first, 'reason' => 'Wrong loan'], 409,
        'older repayment refused');
    bn_call('reverse_repayment', $c->chair, [], ['paymentId' => $second, 'reason' => 'Wrong loan'], 403,
        'the recorder cannot reverse it');
    bn_call('reverse_repayment', $c->admin, [], ['paymentId' => $second, 'reason' => 'Wrong loan'], 403,
        'plain admin refused');
    bn_call('reverse_repayment', $c->m1, [], ['paymentId' => $second, 'reason' => 'Wrong loan'], 403, 'borrower refused');

    $r = bn_call('reverse_repayment', $c->treasurer, [], ['paymentId' => $second, 'reason' => 'Wrong loan'], 200,
        'treasurer reverses the latest');
    bn_assert_same([true, '40000.00'], [$r['reversal']['reopened'], $r['reversal']['amount']], 'reopened');
    bn_assert_same($loan1, bn_row('SELECT amountRepaid, remainingBalance, penaltiesCharged, status, completedAt FROM loans '
        . 'WHERE loanId = :l', [':l' => $loanId]), 'loan back to after the first repayment (reopened, completedAt NULL)');
    bn_assert_same($sched1, bn_rows('SELECT month, amountPaid, balance, status, paidAt FROM loan_repayment_schedule '
        . 'WHERE loanId = :l ORDER BY month', [':l' => $loanId]), 'schedule back to after the first repayment');
    bn_assert_same('reversed', bn_row('SELECT status FROM loan_payments WHERE paymentId = :p', [':p' => $second])['status'],
        'row kept as reversed');
    bn_assert_same($o1, bn_money_oracle($c->groupId), 'oracle back to after the first repayment');
    bn_rv_reconciles($c, 'after repayment reversal');
    bn_call('reverse_repayment', $c->treasurer, [], ['paymentId' => $second, 'reason' => 'Wrong loan'], 409,
        'already reversed');

    // A pending repayment on the loan blocks reversing the counted one; the pending one itself is refused.
    $pending = bn_call('record_repayment', $c->m1, [], ['loanId' => $loanId, 'amount' => '1000.00',
        'paymentMethod' => 'cash'], 201, 'borrower upload (pending)')['payment']['paymentId'];
    bn_call('reverse_repayment', $c->treasurer, [], ['paymentId' => $first, 'reason' => 'Wrong loan'], 409,
        'pending on the loan blocks');
    bn_call('reverse_repayment', $c->treasurer, [], ['paymentId' => $pending, 'reason' => 'Wrong loan'], 409,
        'pending refused');
    bn_call('reject_repayment', $c->chair, [], ['paymentId' => $pending, 'rejectionReason' => 'No cash'], 200, 'reject');
    bn_call('reverse_repayment', $c->treasurer, [], ['paymentId' => $pending, 'reason' => 'Wrong loan'], 409,
        'rejected refused');

    bn_call('reverse_repayment', $c->treasurer, [], ['paymentId' => $first, 'reason' => 'Wrong loan'], 200,
        'then the first');
    bn_assert_same(['0.00', '100000.00', 'approved'], array_values(bn_row('SELECT amountRepaid, remainingBalance, status '
        . 'FROM loans WHERE loanId = :l', [':l' => $loanId])), 'loan back to unpaid');
    bn_assert_same($o0, bn_money_oracle($c->groupId), 'oracle back to before both');
});

bn_test('c2b_repayment_with_late_fee_reversal_owes_the_fee_again', function () {
    $c = bn_rv_group('C2b loan fee');
    $loanId = bn_fixture_loan_row($c->groupId, $c->m2);
    bn_fixture_schedule_row($loanId, 1, bn_day(-10), '50000.00', 'overdue');
    bn_fixture_schedule_row($loanId, 2, bn_day(20), '50000.00');
    $bal0 = bn_call('loan_balance', $c->chair, ['loanId' => $loanId], [], 200, 'balance before');
    $fee0 = $bal0['penalty']['amountOutstanding'];
    bn_assert_true(money_to_minor($fee0) > 0, 'a late fee is owed');
    $o0 = bn_money_oracle($c->groupId);

    $amount = money_from_minor(money_to_minor($fee0) + 1000000);
    $pid = bn_call('record_repayment', $c->admin, [], ['loanId' => $loanId, 'amount' => $amount,
        'paymentMethod' => 'cash'], 201, 'admin records fee + 10,000')['payment']['paymentId'];
    $lp = bn_row('SELECT penaltyPortion FROM loan_payments WHERE paymentId = :p', [':p' => $pid]);
    bn_assert_same($fee0, $lp['penaltyPortion'], 'the fee was paid first');
    bn_assert_same([['amountPaid' => $fee0, 'status' => 'paid']], bn_rows('SELECT amountPaid, status FROM '
        . 'penalty_settlements WHERE loanPaymentId = :p', [':p' => $pid]), 'settlement linked to the repayment');
    bn_assert_same('0.00', bn_call('loan_balance', $c->chair, ['loanId' => $loanId], [], 200, 'mid')['penalty']['amountOutstanding'],
        'no fee owed after paying it');

    bn_call('reverse_repayment', $c->chair, [], ['paymentId' => $pid, 'reason' => 'Paid by the wrong member'], 200,
        'chair reverses');
    bn_assert_same($fee0, bn_call('loan_balance', $c->chair, ['loanId' => $loanId], [], 200, 'after')['penalty']['amountOutstanding'],
        'the late fee is owed again');
    bn_assert_same([['amountPaid' => '0.00', 'status' => 'reversed']], bn_rows('SELECT amountPaid, status FROM '
        . 'penalty_settlements WHERE loanPaymentId = :p', [':p' => $pid]), 'settlement undone in place');
    bn_assert_same(['0.00', '0.00', '100000.00'], array_values(bn_row('SELECT penaltiesCharged, amountRepaid, '
        . 'remainingBalance FROM loans WHERE loanId = :l', [':l' => $loanId])), 'loan totals back');
    bn_assert_same('overdue', bn_row('SELECT status FROM loan_repayment_schedule WHERE loanId = :l AND month = 1',
        [':l' => $loanId])['status'], 'the late instalment is overdue again');
    bn_assert_same($o0, bn_money_oracle($c->groupId), 'oracle back to before');
    bn_rv_reconciles($c, 'after fee reversal');
    bn_call('get_statement', $c->chair, ['groupId' => $c->groupId, 'uid' => $c->m2], [], 200, 'statement reads');

    // A repayment whose fee was settled before the link existed cannot be reversed here.
    $pid2 = bn_call('record_repayment', $c->admin, [], ['loanId' => $loanId, 'amount' => $amount,
        'paymentMethod' => 'cash', 'confirmRepeat' => true], 201, 'again')['payment']['paymentId'];
    bn_pdo()->prepare('UPDATE penalty_settlements SET loanPaymentId = NULL WHERE loanPaymentId = :p AND groupId = :g')
        ->execute([':p' => $pid2, ':g' => $c->groupId]);
    bn_call('reverse_repayment', $c->chair, [], ['paymentId' => $pid2, 'reason' => 'Paid by the wrong member'], 409,
        'unlinked fee refused');
});

bn_test('c2b_sheet_batch_reversal_all_or_nothing', function () {
    $c = bn_rv_group('C2b sheet');
    $year = (int) date('Y');
    $changes = [
        ['uid' => $c->m1, 'paymentType' => 'seed_money', 'year' => $year, 'month' => null, 'amount' => '300.00'],
        ['uid' => $c->m2, 'paymentType' => 'seed_money', 'year' => $year, 'month' => null, 'amount' => '200.00'],
    ];
    $key = bin2hex(random_bytes(4)) . '-0000-4000-8000-' . bin2hex(random_bytes(6));
    $o0 = bn_money_oracle($c->groupId);
    $d = bn_call('sheet_save_contributions', $c->admin, [], ['groupId' => $c->groupId, 'mode' => 'save',
        'idempotencyKey' => $key, 'paymentMethod' => 'cash', 'changes' => $changes], 201, 'admin sheet save');
    bn_assert_true(is_string($d['rows'][0]['entryLogId']) && is_string($d['rows'][1]['entryLogId']),
        'saved rows carry their entry');
    $logId = (string) bn_row("SELECT logId FROM audit_logs WHERE groupId = :g AND action = 'sheet.saveContributions'",
        [':g' => $c->groupId])['logId'];

    // A row changed after the batch (m2 topped up) refuses the whole batch; nothing is written.
    $pid2 = (string) $d['rows'][1]['paymentId'];
    bn_pdo()->prepare('UPDATE audit_logs SET timestamp = NOW() - INTERVAL 1 HOUR WHERE groupId = :g AND entityId = :p')
        ->execute([':g' => $c->groupId, ':p' => $pid2]);
    bn_call('record_payment', $c->admin, [], bn_rv_seed($c, $c->m2, '100.00'), 201, 'm2 topped up after the batch');
    bn_call('sheet_reverse_contributions', $c->chair, [], ['groupId' => $c->groupId, 'logId' => $logId,
        'reason' => 'Wrong sheet'], 409, 'changed row refuses the batch');
    bn_assert_same('300.00', bn_rv_pay((string) $d['rows'][0]['paymentId'])['amountPaid'], 'm1 untouched (all-or-nothing)');

    bn_rv_reverse($c->chair, $pid2, 200, 'undo the top-up first');
    bn_call('sheet_reverse_contributions', $c->admin, [], ['groupId' => $c->groupId, 'logId' => $logId,
        'reason' => 'Wrong sheet'], 403, 'plain admin refused');
    $r = bn_call('sheet_reverse_contributions', $c->chair, [], ['groupId' => $c->groupId, 'logId' => $logId,
        'reason' => 'Wrong sheet'], 200, 'chair reverses the batch');
    bn_assert_same([2, '500.00'], [$r['count'], $r['total']], 'both rows');
    bn_assert_same(2, (int) bn_row('SELECT COUNT(*) AS n FROM money_reversals WHERE batchLogId = :l', [':l' => $logId])['n'],
        'batchLogId on both');
    bn_assert_same($o0, bn_money_oracle($c->groupId), 'oracle back to before the batch');
    bn_call('sheet_reverse_contributions', $c->chair, [], ['groupId' => $c->groupId, 'logId' => $logId,
        'reason' => 'Wrong sheet'], 409, 'batch again refused');
});
