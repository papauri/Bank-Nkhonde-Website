<?php
/**
 * P1-5: contributions scenario, in-process on the test DB.
 *
 * Seed money MWK 1,000,000 due today-10, fixed penalty 5,000/day, grace 0, so
 * an unpaid member is 10 days late = 50,000. Monthly contribution 50,000; the
 * cycle starts next month so no current-year month is owed (keeps the figures
 * independent of today's date) and next month can be paid in advance.
 * Every step checks the DB rows, not only the response code.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require_once __DIR__ . '/../lib/scenario.php';

$bnCon = new stdClass();

function bn_con_ctx(stdClass $c): stdClass
{
    if (isset($c->groupId)) {
        return $c;
    }
    $c->chair = bn_fixture_user('Contrib chair');
    $c->groupId = bn_fixture_group($c->chair, 'Contributions');
    bn_rules($c->groupId, [
        'seedMoneyAmount' => '1000000.00',
        'seedMoneyRequired' => 1,
        'seedMoneyDueDate' => bn_day(-10),
        'monthlyContributionAmount' => '50000.00',
        'monthlyContributionRequired' => 1,
        'monthlyContributionDayOfMonth' => null,
        'cycleDurationStartDate' => (new DateTimeImmutable('first day of next month'))->format('Y-m-d 00:00:00'),
        'cycleDurationEndDate' => null,
        'serviceFeeRequired' => 0,
        'contributionPenaltyEnabled' => 1,
        'contributionPenaltyType' => 'fixed',
        'contributionPenaltyPeriod' => 'day',
        'contributionPenaltyDailyAmount' => '5000.00',
        'contributionPenaltyGracePeriodDays' => 0,
        'loanPenaltyEnabled' => 1,
        'loanPenaltyDailyAmount' => '5000.00',
    ]);
    foreach (['paid' => 'On time', 'late' => 'Late', 'part' => 'Partial', 'adv' => 'Advance', 'top' => 'Top-up'] as $k => $label) {
        $c->$k = bn_fixture_member($c->groupId, 'member', $label);
    }
    return $c;
}

/** The admin's view of one member's obligations. */
function bn_con_obligations(stdClass $c, string $uid): array
{
    return bn_call('my_obligations', $c->chair, ['groupId' => $c->groupId, 'uid' => $uid], [], 200, 'obligations');
}

/** Chair records a payment on behalf of $uid. */
function bn_con_record(stdClass $c, string $uid, string $amount, array $extra = [], int $expect = 201): array
{
    return bn_call('record_payment', $c->chair, [], array_merge([
        'groupId' => $c->groupId,
        'targetUid' => $uid,
        'paymentType' => 'seed_money',
        'paymentMethod' => 'cash',
        'amount' => $amount,
    ], $extra), $expect, "record {$amount}");
}

/** The member's own upload (C2: the only way a claim still waits for approval). */
function bn_con_upload(stdClass $c, string $uid, string $amount, int $expect = 201): array
{
    return bn_call('record_payment', $uid, [], [
        'groupId' => $c->groupId,
        'paymentType' => 'seed_money',
        'paymentMethod' => 'cash',
        'amount' => $amount,
    ], $expect, "upload {$amount}");
}

function bn_con_seed_row(stdClass $c, string $uid): ?array
{
    return bn_row(
        "SELECT * FROM payments WHERE groupId = :g AND uid = :u AND paymentType = 'seed_money'",
        [':g' => $c->groupId, ':u' => $uid]
    );
}

bn_test('contrib_unpaid_member_owes_seed_plus_10_days_penalty', function () use ($bnCon) {
    $c = bn_con_ctx($bnCon);
    $o = bn_con_obligations($c, $c->late);
    bn_assert_same('1000000.00', $o['seedMoney']['arrears'], 'seed arrears');
    bn_assert_same(10, $o['seedMoney']['penalty']['daysCharged'], 'days late');
    bn_assert_same('50000.00', $o['seedMoney']['penalty']['amountOutstanding'], 'penalty 5,000 x 10');
    bn_assert_same('1050000.00', $o['summary']['totalOwed'], 'total owed');
    bn_assert_same(null, bn_con_seed_row($c, $c->late), 'no payments row for an unpaid member');
});

bn_test('contrib_pending_claim_is_not_money', function () use ($bnCon) {
    $c = bn_con_ctx($bnCon);
    // C2: a chair's record for a member counts at once, so the pending claim
    // is the member's own upload.
    $d = bn_con_upload($c, $c->paid, '1000000.00');
    $c->paidPaymentId = (string) $d['payment']['paymentId'];
    $row = bn_con_seed_row($c, $c->paid);
    bn_assert_same('pending', $row['approvalStatus'], 'row status');
    bn_assert_same('1000000.00', $row['amountPaid'], 'row amountPaid');
    bn_assert_same('0.00', $row['arrears'], 'row arrears');
    bn_assert_same(0, (int) $row['recordedManually'], 'uploaded by the member, not on behalf');
    $o = bn_con_obligations($c, $c->paid);
    bn_assert_same('0.00', $o['seedMoney']['amountPaid'], 'verified paid while pending');
    bn_assert_same('1000000.00', $o['seedMoney']['arrears'], 'still owed while pending');
    // A second claim while one is pending is refused.
    bn_con_upload($c, $c->paid, '1.00', 409);
    bn_con_record($c, $c->paid, '1.00', [], 409);
});

bn_test('contrib_full_payment_approved_clears_arrears_and_penalty', function () use ($bnCon) {
    $c = bn_con_ctx($bnCon);
    bn_call('approve_payment', $c->chair, [], ['paymentId' => $c->paidPaymentId], 200, 'approve');
    $row = bn_con_seed_row($c, $c->paid);
    bn_assert_same('completed', $row['approvalStatus'], 'row status');
    $m = bn_row('SELECT seedMoneyPaid FROM members WHERE groupId = :g AND uid = :u', [':g' => $c->groupId, ':u' => $c->paid]);
    bn_assert_same(1, (int) $m['seedMoneyPaid'], 'members.seedMoneyPaid');
    $o = bn_con_obligations($c, $c->paid);
    bn_assert_same('1000000.00', $o['seedMoney']['amountPaid'], 'verified paid');
    bn_assert_same('0.00', $o['seedMoney']['arrears'], 'arrears');
    // Current behaviour: once nothing is owed, the late penalty is not charged.
    bn_assert_same('0.00', $o['seedMoney']['penalty']['amountOutstanding'], 'penalty after full payment');
    // Edge: anything more is refused, never credited.
    bn_con_record($c, $c->paid, '0.01', [], 409);
    bn_call('approve_payment', $c->chair, [], ['paymentId' => $c->paidPaymentId], 409, 'second approve');
});

bn_test('contrib_partial_payment_keeps_full_penalty_running', function () use ($bnCon) {
    $c = bn_con_ctx($bnCon);
    // C2: the chair's record for a member counts at once (no approve step).
    $d = bn_con_record($c, $c->part, '400000.00');
    bn_assert_same(false, $d['awaitingApproval'], 'counted at once');
    $c->partPaymentId = (string) $d['payment']['paymentId'];
    $row = bn_con_seed_row($c, $c->part);
    bn_assert_same('approved', $row['approvalStatus'], 'row status (not completed)');
    bn_assert_same('600000.00', $row['arrears'], 'row arrears');
    $m = bn_row('SELECT seedMoneyPaid FROM members WHERE groupId = :g AND uid = :u', [':g' => $c->groupId, ':u' => $c->part]);
    bn_assert_same(0, (int) $m['seedMoneyPaid'], 'members.seedMoneyPaid');
    $o = bn_con_obligations($c, $c->part);
    bn_assert_same('600000.00', $o['seedMoney']['arrears'], 'arrears');
    bn_assert_same('50000.00', $o['seedMoney']['penalty']['amountOutstanding'], 'fixed penalty unchanged by a part payment');
    // Edge: one tambala over the outstanding 600,000 is refused.
    bn_con_record($c, $c->part, '600000.01', [], 422);
});

bn_test('contrib_penalty_part_paid_then_waived', function () use ($bnCon) {
    $c = bn_con_ctx($bnCon);
    // C2: recorded by the chair = approved at once, penalty settled in the same transaction.
    $d = bn_con_record($c, $c->part, '100000.00', ['penaltyAmount' => '20000.00']);
    bn_assert_same('20000.00', $d['penaltySettled'], 'penalty settled');
    $s = bn_rows('SELECT amountPaid, amountWaived, status, loanId FROM penalty_settlements WHERE paymentId = :p',
        [':p' => $c->partPaymentId]);
    bn_assert_same(1, count($s), 'one settlement row');
    bn_assert_same('20000.00', $s[0]['amountPaid'], 'settlement amountPaid');
    bn_assert_same('partial', $s[0]['status'], 'settlement status');
    bn_assert_same(null, $s[0]['loanId'], 'contribution settlement has no loanId');
    $row = bn_con_seed_row($c, $c->part);
    bn_assert_same('0.00', $row['penaltyAmountClaimed'], 'claim cleared after settlement');
    bn_assert_same('500000.00', $row['amountPaid'], 'row amountPaid');
    $o = bn_con_obligations($c, $c->part);
    bn_assert_same('500000.00', $o['seedMoney']['arrears'], 'arrears after top-up');
    bn_assert_same('30000.00', $o['seedMoney']['penalty']['amountOutstanding'], 'penalty 50,000 - 20,000 paid');

    // Owner 2026-12-11: a plain member cannot waive; treasurer and admin can, part or whole, with a reason.
    $treasurer = bn_fixture_member($c->groupId, 'treasurer', 'Contrib treasurer');
    $admin = bn_fixture_member($c->groupId, 'admin', 'Contrib admin');
    $body = ['paymentId' => $c->partPaymentId, 'waivedReason' => '[TEST] hardship'];
    bn_call('waive_contribution_penalty', $c->part, [], $body, 403, 'member waive');
    bn_call('waive_contribution_penalty', $treasurer, [], $body + ['amount' => '30000.01'], 422, 'one tambala over');
    bn_call('waive_contribution_penalty', $treasurer, [], $body + ['amount' => '0.00'], 422, 'zero');
    bn_call('waive_contribution_penalty', $treasurer, [], $body + ['amount' => '-5'], 422, 'negative');
    bn_call('waive_contribution_penalty', $treasurer, [], ['paymentId' => $c->partPaymentId, 'waivedReason' => 'ab'], 422, 'short reason');
    bn_call('waive_contribution_penalty', $treasurer, [], ['paymentId' => $c->partPaymentId, 'waivedReason' => str_repeat('x', 256)], 422, 'long reason');
    bn_assert_same(0, count(bn_rows("SELECT 1 FROM penalty_settlements WHERE paymentId = :p AND status = 'waived'", [':p' => $c->partPaymentId])),
        'no waiver row after refusals');
    $d = bn_call('waive_contribution_penalty', $treasurer, [], $body + ['amount' => '10000.00'], 200, 'treasurer part waive');
    bn_assert_same('20000.00', $d['penalty']['amountOutstanding'], 'the rest stays owed');
    $o = bn_con_obligations($c, $c->part);
    bn_assert_same('20000.00', $o['seedMoney']['penalty']['amountOutstanding'], 'engine outstanding = 30,000 - 10,000');
    $a = bn_row("SELECT performedBy, entityId, changesAfterJson FROM audit_logs WHERE groupId = :g AND action = 'penalty.waived'",
        [':g' => $c->groupId]);
    bn_assert_same([$treasurer, $c->part], [$a['performedBy'] ?? null, $a['entityId'] ?? null], 'audit: who, whom');
    $j = json_decode((string) ($a['changesAfterJson'] ?? ''), true);
    bn_assert_same(['contribution', $c->partPaymentId, '10000.00', '30000.00', '20000.00', '[TEST] hardship'],
        [$j['kind'] ?? null, $j['paymentId'] ?? null, $j['amount'] ?? null, $j['outstandingBefore'] ?? null,
            $j['outstandingAfter'] ?? null, $j['reason'] ?? null], 'audit: kind, payment, amount, before, after, reason');
    $d = bn_call('waive_contribution_penalty', $admin, [], ['paymentId' => $c->partPaymentId, 'waivedReason' => '[TEST] rest'], 200, 'admin full waive');
    bn_assert_same('0.00', $d['penalty']['amountOutstanding'], 'penalty after waiver');
    $w = bn_rows("SELECT amountWaived FROM penalty_settlements WHERE paymentId = :p AND status = 'waived'", [':p' => $c->partPaymentId]);
    bn_assert_same('30000.00', money_from_minor(bn_sum_rows_minor($w, 'amountWaived')), 'waived in all');
    // Nothing left to waive (edge).
    bn_call('waive_contribution_penalty', $c->chair, [], ['paymentId' => $c->partPaymentId, 'waivedReason' => '[TEST] again'], 409, 'second waive');
    $feed = bn_call('activity_list', $c->part, ['groupId' => $c->groupId, 'perPage' => 'all', 'type' => 'payment'], [], 200, 'activity');
    $lines = [];
    foreach ($feed['rows'] as $r) {
        if (strpos($r['what'], 'Contribution late fee waived') === 0) {
            $lines[] = [$r['what'], $r['amount'], $r['byName'], $r['forName']];
        }
    }
    usort($lines, fn ($x, $y) => strcmp($x[0], $y[0]));
    bn_assert_same([
        ['Contribution late fee waived: [TEST] hardship', '10000.00', '[TEST] Contrib treasurer', '[TEST] Partial'],
        ['Contribution late fee waived: [TEST] rest', '20000.00', '[TEST] Contrib admin', '[TEST] Partial'],
    ], $lines, 'activity lines for the two waivers');
});

bn_test('contrib_own_late_fee_needs_another_admin_unless_only_admin', function () {
    // ONE-ADMIN GROUPS (owner 2026-12-08) applied to waivers, on a contribution row.
    $c = new stdClass();
    $c->chair = bn_fixture_user('Solo contrib chair');
    $c->groupId = bn_fixture_group($c->chair, 'Solo contrib waiver');
    bn_rules($c->groupId, [
        'seedMoneyAmount' => '1000000.00',
        'seedMoneyRequired' => 1,
        'seedMoneyDueDate' => bn_day(-10),
        'monthlyContributionRequired' => 0,
        'cycleDurationStartDate' => (new DateTimeImmutable('first day of next month'))->format('Y-m-d 00:00:00'),
        'cycleDurationEndDate' => null,
        'serviceFeeRequired' => 0,
        'contributionPenaltyEnabled' => 1,
        'contributionPenaltyType' => 'fixed',
        'contributionPenaltyPeriod' => 'day',
        'contributionPenaltyDailyAmount' => '5000.00',
        'contributionPenaltyGracePeriodDays' => 0,
    ]);
    bn_con_record($c, $c->chair, '100000.00');
    $paymentId = (string) bn_con_seed_row($c, $c->chair)['paymentId'];
    $body = ['paymentId' => $paymentId, 'amount' => '1000.00', 'waivedReason' => '[TEST] only admin'];

    bn_call('waive_contribution_penalty', $c->chair, [], $body, 200, 'only admin waives own fee');
    $j = json_decode((string) bn_row("SELECT changesAfterJson FROM audit_logs WHERE groupId = :g AND action = 'penalty.waived'",
        [':g' => $c->groupId])['changesAfterJson'], true);
    bn_assert_same([true, '1000.00'], [$j['selfWaived'] ?? null, $j['amount'] ?? null], 'audit marks the own-fee waiver');
    $feed = bn_call('activity_list', $c->chair, ['groupId' => $c->groupId, 'perPage' => 'all', 'type' => 'payment'], [], 200, 'activity');
    $what = array_values(array_filter(array_column($feed['rows'], 'what'), fn ($w) => strpos($w, 'Contribution late fee waived') === 0));
    bn_assert_same(['Contribution late fee waived: [TEST] only admin (own fee, only admin)'], $what, 'activity marks the own-fee waiver');

    $admin = bn_fixture_member($c->groupId, 'admin', 'Solo contrib admin');
    [$code, $env] = call_handler('waive_contribution_penalty', $c->chair, [], $body);
    bn_assert_same([403, 'Another admin must waive your own late fee.'], [$code, $env['error'] ?? null], 'own fee refused with another admin');
    bn_assert_same(1, count(bn_rows("SELECT 1 FROM penalty_settlements WHERE paymentId = :p AND status = 'waived'", [':p' => $paymentId])),
        'the refusal wrote no waiver');
    bn_call('waive_contribution_penalty', $admin, [], $body, 200, 'another admin waives the chair fee');
});

bn_test('contrib_rejected_topup_keeps_the_verified_part_payment', function () use ($bnCon) {
    // 400,000 approved, then a 100,000 top-up is recorded and REJECTED. The
    // member's verified 400,000 must survive the rejection.
    $c = bn_con_ctx($bnCon);
    $d = bn_con_record($c, $c->top, '400000.00');
    $pid = (string) $d['payment']['paymentId'];
    bn_assert_same('approved', $d['payment']['approvalStatus'], 'the chair 400,000 counts at once');
    // C2: the top-up that can be rejected is the member's own (pending) upload.
    bn_con_upload($c, $c->top, '100000.00');
    bn_call('reject_payment', $c->chair, [], ['paymentId' => $pid, 'rejectionReason' => '[TEST] no receipt'], 200, 'reject top-up');
    $row = bn_con_seed_row($c, $c->top);
    $o = bn_con_obligations($c, $c->top);
    bn_assert_same('400000.00', $row['amountPaid'], 'payments.amountPaid after the rejected top-up (row status ' . $row['approvalStatus'] . ')');
    bn_assert_same('400000.00', $o['seedMoney']['amountPaid'], 'verified seed paid after the rejected top-up');
    bn_assert_same('approved', $row['approvalStatus'], 'row keeps its verified status after the rejected top-up');
    bn_assert_same('600000.00', $row['arrears'], 'arrears = 1,000,000 - 400,000');
    bn_assert_same(null, $row['priorVerifiedAmount'], 'nothing left to restore after the reject');
    // Edge: the next top-up starts from the restored 400,000, so 600,000.01 overpays.
    bn_con_record($c, $c->top, '600000.01', [], 422);
});

bn_test('contrib_monthly_paid_in_advance', function () use ($bnCon) {
    $c = bn_con_ctx($bnCon);
    $next = new DateTimeImmutable('first day of next month');
    $month = PAYMENT_MONTHS[(int) $next->format('n') - 1];
    $d = bn_call('record_payment', $c->chair, [], [
        'groupId' => $c->groupId, 'targetUid' => $c->adv, 'paymentType' => 'monthly_contribution',
        'month' => $month, 'year' => (int) $next->format('Y'), 'paymentMethod' => 'mobile_money',
        'amount' => '50000.00', 'isAdvancedPayment' => true,
    ], 201, 'record advance');
    $pid = (string) $d['payment']['paymentId'];
    $row = bn_row('SELECT * FROM payments WHERE paymentId = :p', [':p' => $pid]);
    bn_assert_same(1, (int) $row['isAdvancedPayment'], 'isAdvancedPayment');
    bn_assert_true(substr((string) $row['dueDate'], 0, 10) > date('Y-m-d'), 'due date is in the future');
    bn_assert_same('0.00', $row['arrears'], 'arrears');
    // C2: recorded by the chair = approved at once.
    $row = bn_row('SELECT approvalStatus FROM payments WHERE paymentId = :p', [':p' => $pid]);
    bn_assert_same('completed', $row['approvalStatus'], 'advance row status');
    // Edge: advance means early, not extra.
    bn_call('record_payment', $c->chair, [], [
        'groupId' => $c->groupId, 'targetUid' => $c->adv, 'paymentType' => 'monthly_contribution',
        'month' => $month, 'year' => (int) $next->format('Y'), 'paymentMethod' => 'cash',
        'amount' => '1.00', 'isAdvancedPayment' => true,
    ], 409, 'advance over a paid month');
});

bn_test('contrib_money_oracle_matches_accounting_summary', function () use ($bnCon) {
    $c = bn_con_ctx($bnCon);
    $oracle = bn_money_oracle($c->groupId);
    $acc = bn_call('group_accounting_summary', $c->chair, ['groupId' => $c->groupId], [], 200, 'accounting');
    bn_assert_same(money_from_minor($oracle['cash']), $acc['cashPosition'], 'cash on hand: independent oracle vs payments.accountingSummary');
    bn_assert_same('20000.00', $acc['penaltiesCollected'], 'penalties collected');
    bn_assert_same('30000.00', $acc['penaltiesWaived'], 'penalties waived');
});
