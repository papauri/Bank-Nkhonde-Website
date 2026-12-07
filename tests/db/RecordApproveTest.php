<?php
/**
 * SIMPLIFY_PLAN C2 RECORD AND APPROVE (S1 corrections 1-8, owner Q2 2026-12-07,
 * one-admin groups 2026-12-08), on the test DB.
 *
 * An admin role recording for ANOTHER member counts at once (approved,
 * approvedBy = recorder, penalty settled, standing recomputed, one entry audit
 * row), in one transaction. A member's upload waits. An admin's own payment
 * waits for a DIFFERENT admin, except in a one-admin group (selfApproved).
 * Double submits: 120 s repeat guard (409 unless confirmRepeat) and an
 * idempotencyKey replay. A top-up across a settled share-out is refused.
 *
 * Seed money 1,000.00 due today-10, fixed penalty 5.00/day, grace 0: an unpaid
 * member owes a 50.00 penalty.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require_once __DIR__ . '/../lib/scenario.php';

const BN_RA_OWN = 'Another admin must approve your own payment.';

function bn_ra_uuid(): string
{
    $h = bin2hex(random_bytes(16));
    return substr($h, 0, 8) . '-' . substr($h, 8, 4) . '-' . substr($h, 12, 4) . '-' . substr($h, 16, 4)
        . '-' . substr($h, 20, 12);
}

/** Object keys sorted at every level (MySQL's JSON type re-orders stored keys). */
function bn_ra_ksort($v)
{
    if (!is_array($v)) {
        return $v;
    }
    $v = array_map('bn_ra_ksort', $v);
    if (!array_is_list($v)) {
        ksort($v);
    }
    return $v;
}

/** A group with seed 1,000.00 (penalty 50.00 owed); $secondAdmin adds an 'admin'. */
function bn_ra_group(string $label, bool $secondAdmin): stdClass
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
    ]);
    $c->admin2 = $secondAdmin ? bn_fixture_member($c->groupId, 'admin', $label . ' second admin') : null;
    $c->m1 = bn_fixture_member($c->groupId, 'member', $label . ' member one');
    $c->m2 = bn_fixture_member($c->groupId, 'member', $label . ' member two');
    return $c;
}

function bn_ra_seed(stdClass $c, ?string $target, string $amount, array $extra = []): array
{
    $body = ['groupId' => $c->groupId, 'paymentType' => 'seed_money', 'paymentMethod' => 'cash', 'amount' => $amount];
    if ($target !== null) {
        $body['targetUid'] = $target;
    }
    return array_merge($body, $extra);
}

function bn_ra_row(stdClass $c, string $uid): ?array
{
    return bn_row("SELECT * FROM payments WHERE groupId = :g AND uid = :u AND paymentType = 'seed_money'",
        [':g' => $c->groupId, ':u' => $uid]);
}

function bn_ra_entries(string $groupId, string $entityId): array
{
    return bn_rows('SELECT * FROM audit_logs WHERE groupId = :g AND entityId = :e AND action IN '
        . "('payment.entry', 'repayment.entry') ORDER BY timestamp", [':g' => $groupId, ':e' => $entityId]);
}

/** A 2-month 100,000.00 loan (no interest) for $uid, schedule 2 x 50,000.00 due in the future. */
function bn_ra_loan(stdClass $c, string $uid, array $over = []): string
{
    $loanId = bn_fixture_loan_row($c->groupId, $uid, $over);
    bn_fixture_schedule_row($loanId, 1, bn_day(20), '50000.00');
    bn_fixture_schedule_row($loanId, 2, bn_day(50), '50000.00');
    return $loanId;
}

bn_test('c2_admin_record_for_another_counts_at_once', function () {
    $c = bn_ra_group('C2 record', true);
    $d = bn_call('record_payment', $c->chair, [], bn_ra_seed($c, $c->m1, '1000.00', ['penaltyAmount' => '50.00']),
        201, 'chair records seed + penalty for m1');
    bn_assert_same(false, $d['awaitingApproval'], 'counts now (awaitingApproval false)');
    bn_assert_same(false, $d['selfApproved'], 'not self-approved');
    bn_assert_same('50.00', $d['penaltySettled'], 'penalty settled in the envelope');
    $pid = (string) $d['payment']['paymentId'];

    $row = bn_ra_row($c, $c->m1);
    bn_assert_same('completed', $row['approvalStatus'], 'row completed (1,000 of 1,000)');
    bn_assert_same($c->chair, $row['approvedBy'], 'approvedBy = recorder');
    bn_assert_same('1000.00', $row['amountPaid'], 'amountPaid');
    bn_assert_same('0.00', $row['penaltyAmountClaimed'], 'penalty claim converted');
    bn_assert_same(null, $row['priorVerifiedAmount'], 'nothing left to restore');

    $ps = bn_rows('SELECT amountPaid, status, settledBy FROM penalty_settlements WHERE paymentId = :p', [':p' => $pid]);
    bn_assert_same([['amountPaid' => '50.00', 'status' => 'paid', 'settledBy' => $c->chair]], $ps,
        'one penalty_settlements row, quoted == settled');

    $m = bn_row('SELECT seedMoneyPaid FROM members WHERE groupId = :g AND uid = :u', [':g' => $c->groupId, ':u' => $c->m1]);
    bn_assert_same(1, (int) $m['seedMoneyPaid'], 'standing recomputed from the ledger');

    $e = bn_ra_entries($c->groupId, $pid);
    bn_assert_same(1, count($e), 'ONE entry audit row');
    bn_assert_same(['payment.entry', 'payment', $c->chair], [$e[0]['action'], $e[0]['entityType'], $e[0]['performedBy']],
        'entry row shape');
    $after = json_decode((string) $e[0]['changesAfterJson'], true);
    bn_assert_same(['1000.00', '50.00', $c->chair, $c->chair, $row['paidAt'], false],
        [$after['added'], $after['penaltySettled'], $after['recordedBy'], $after['approvedBy'], $after['paidAt'],
            $after['selfApproved']], 'entry {added, penaltySettled, recordedBy, approvedBy, paidAt, selfApproved}');

    // A partial top-up by the admin: added is the top-up only, and the row stays one row.
    $d = bn_call('record_payment', $c->chair, [], bn_ra_seed($c, $c->m2, '400.00'), 201, 'chair records 400 for m2');
    bn_assert_same('approved', $d['payment']['approvalStatus'], '400 of 1,000 -> approved');
    $d2 = bn_call('record_payment', $c->chair, [], bn_ra_seed($c, $c->m2, '250.00'), 201, 'chair tops up 250');
    bn_assert_same((string) $d['payment']['paymentId'], (string) $d2['payment']['paymentId'], 'same obligation row');
    bn_assert_same('650.00', $d2['payment']['amountPaid'], 'amountPaid 650');
    $e = bn_ra_entries($c->groupId, (string) $d2['payment']['paymentId']);
    $added = array_map(fn ($r) => json_decode((string) $r['changesAfterJson'], true)['added'], $e);
    sort($added);
    bn_assert_same(['250.00', '400.00'], $added, 'one entry per approval, each with its own added');
});

bn_test('c2_member_upload_stays_pending', function () {
    $c = bn_ra_group('C2 upload', true);
    $d = bn_call('record_payment', $c->m1, [], bn_ra_seed($c, null, '300.00'), 201, 'member uploads');
    bn_assert_same(true, $d['awaitingApproval'], 'awaitingApproval');
    bn_assert_same('pending', bn_ra_row($c, $c->m1)['approvalStatus'], 'pending');
    bn_assert_same([], bn_ra_entries($c->groupId, (string) $d['payment']['paymentId']), 'no entry row yet');
    // A member still cannot record for someone else.
    bn_call('record_payment', $c->m1, [], bn_ra_seed($c, $c->m2, '1.00'), 403, 'member on behalf');
    // The upload is approved by an admin: the entry names the member as recorder.
    bn_call('approve_payment', $c->admin2, [], ['paymentId' => $d['payment']['paymentId']], 200, 'admin approves');
    $e = bn_ra_entries($c->groupId, (string) $d['payment']['paymentId']);
    $after = json_decode((string) $e[0]['changesAfterJson'], true);
    bn_assert_same([1, '300.00', $c->m1, $c->admin2], [count($e), $after['added'], $after['recordedBy'], $after['approvedBy']],
        'entry of a standalone approval');
});

bn_test('c2_own_payment_waits_for_a_different_admin', function () {
    $c = bn_ra_group('C2 own', true);
    $d = bn_call('record_payment', $c->chair, [], bn_ra_seed($c, null, '500.00'), 201, 'chair own payment');
    bn_assert_same(true, $d['awaitingApproval'], 'own payment waits');
    // targetUid = self is still "own".
    $pid = (string) $d['payment']['paymentId'];
    bn_assert_same('pending', bn_ra_row($c, $c->chair)['approvalStatus'], 'pending');

    $env = bn_call('approve_payment', $c->chair, [], ['paymentId' => $pid], 403, 'same admin approves own');
    bn_assert_same(BN_RA_OWN, $env['error'] ?? null, '403 message');
    bn_assert_same('pending', bn_ra_row($c, $c->chair)['approvalStatus'], 'still pending after the 403');

    $a = bn_call('approve_payment', $c->admin2, [], ['paymentId' => $pid], 200, 'different admin approves');
    bn_assert_same(false, $a['selfApproved'], 'not self-approved');
    $row = bn_ra_row($c, $c->chair);
    bn_assert_same(['approved', $c->admin2], [$row['approvalStatus'], $row['approvedBy']], 'approved by the other admin');

    // targetUid equal to the caller is the caller's own payment too.
    $d = bn_call('record_payment', $c->admin2, [], bn_ra_seed($c, $c->admin2, '10.00'), 201, 'admin2 own via targetUid');
    bn_assert_same(true, $d['awaitingApproval'], 'targetUid = self waits');
    bn_assert_same(0, (int) $d['payment']['recordedManually'], 'not on behalf');
});

// Review 2026-12-08: uid columns are case-insensitive, so a targetUid that differs from the
// caller's own uid only in letter case is still the caller's OWN payment (no self-approval).
bn_test('c2_own_payment_with_case_changed_target_uid_still_waits', function () {
    $c = bn_ra_group('C2 own case', true);
    $d = bn_call('record_payment', $c->chair, [], bn_ra_seed($c, strtoupper($c->chair), '500.00'), 201,
        'chair own payment, upper-case targetUid');
    bn_assert_same(true, $d['awaitingApproval'], 'own payment still waits');
    bn_assert_same(0, (int) $d['payment']['recordedManually'], 'not on behalf');
    bn_assert_same($c->chair, (string) $d['payment']['uid'], 'row stored under the canonical uid');
    $env = bn_call('approve_payment', $c->chair, [], ['paymentId' => (string) $d['payment']['paymentId']], 403,
        'same admin cannot approve it');
    bn_assert_same(BN_RA_OWN, $env['error'] ?? null, '403 message');
});

bn_test('c2_one_admin_group_own_payment_counts_flagged', function () {
    $c = bn_ra_group('C2 one admin', false);
    $d = bn_call('record_payment', $c->chair, [], bn_ra_seed($c, null, '200.00'), 201, 'sole admin own payment');
    bn_assert_same(false, $d['awaitingApproval'], 'counts now');
    bn_assert_same(true, $d['selfApproved'], 'flagged selfApproved');
    $row = bn_ra_row($c, $c->chair);
    bn_assert_same(['approved', $c->chair], [$row['approvalStatus'], $row['approvedBy']], 'approved by self');
    $e = bn_ra_entries($c->groupId, (string) $row['paymentId']);
    bn_assert_same(true, json_decode((string) $e[0]['changesAfterJson'], true)['selfApproved'], 'entry flags selfApproved');

    // An inactive second admin does not count as "another admin".
    $x = bn_fixture_member($c->groupId, 'treasurer', 'C2 inactive treasurer');
    bn_pdo()->prepare("UPDATE members SET status = 'inactive' WHERE groupId = :g AND uid = :u")
        ->execute([':g' => $c->groupId, ':u' => $x]);
    $d = bn_call('record_payment', $c->chair, [], bn_ra_seed($c, null, '100.00'), 201, 'own top-up, inactive treasurer');
    bn_assert_same(true, $d['selfApproved'], 'still self-approved');
    // Once a second ACTIVE admin exists the different-admin rule applies.
    bn_fixture_member($c->groupId, 'treasurer', 'C2 active treasurer');
    $d = bn_call('record_payment', $c->chair, [], bn_ra_seed($c, null, '100.00'), 201, 'own top-up, second admin');
    bn_assert_same(true, $d['awaitingApproval'], 'now waits');
});

bn_test('c2_admin_repayment_for_another_moves_schedule_in_one_transaction', function () {
    $c = bn_ra_group('C2 repay', true);
    $loanId = bn_ra_loan($c, $c->m1);
    $d = bn_call('record_repayment', $c->chair, [], ['loanId' => $loanId, 'amount' => '50000.00',
        'paymentMethod' => 'cash'], 201, 'chair records m1 repayment');
    bn_assert_same(false, $d['awaitingApproval'], 'counts now');
    bn_assert_same(['approved', $c->chair], [$d['payment']['status'], $d['payment']['approvedBy']], 'approved by recorder');
    $s = bn_rows('SELECT month, amountPaid, balance, status FROM loan_repayment_schedule WHERE loanId = :l ORDER BY month',
        [':l' => $loanId]);
    bn_assert_same(['50000.00', '0.00', 'paid'], [$s[0]['amountPaid'], $s[0]['balance'], $s[0]['status']], 'month 1 paid');
    bn_assert_same('50000.00', $s[1]['balance'], 'month 2 untouched');
    $loan = bn_row('SELECT amountRepaid, remainingBalance FROM loans WHERE loanId = :l', [':l' => $loanId]);
    bn_assert_same(['50000.00', '50000.00'], [$loan['amountRepaid'], $loan['remainingBalance']], 'loan totals moved');
    $e = bn_ra_entries($c->groupId, (string) $d['payment']['paymentId']);
    $after = json_decode((string) $e[0]['changesAfterJson'], true);
    bn_assert_same([1, 'loan_payment', '50000.00', $c->chair, $c->chair, $loanId],
        [count($e), $e[0]['entityType'], $after['added'], $after['recordedBy'], $after['approvedBy'], $after['loanId']],
        'repayment entry row');

    // ONE transaction: a ledger that cannot take the payment (amountRepaid
    // already 90,000 of 100,000) fails the apply step AFTER the insert and
    // the schedule update; everything rolls back.
    $bad = bn_ra_loan($c, $c->m2, ['amountRepaid' => '90000.00', 'remainingBalance' => '10000.00']);
    bn_call('record_repayment', $c->chair, [], ['loanId' => $bad, 'amount' => '50000.00', 'paymentMethod' => 'cash'],
        500, 'apply fails');
    bn_assert_same([], bn_rows('SELECT paymentId FROM loan_payments WHERE loanId = :l', [':l' => $bad]), 'no payment row');
    bn_assert_same('0.00', bn_row('SELECT amountPaid FROM loan_repayment_schedule WHERE loanId = :l AND month = 1',
        [':l' => $bad])['amountPaid'], 'schedule rolled back');

    // The borrower's own claim still waits.
    $loan2 = bn_ra_loan($c, $c->m2);
    $d = bn_call('record_repayment', $c->m2, [], ['loanId' => $loan2, 'amount' => '1000.00', 'paymentMethod' => 'cash'],
        201, 'borrower records');
    bn_assert_same([true, 'pending'], [$d['awaitingApproval'], $d['payment']['status']], 'borrower claim pending');
});

bn_test('c2_own_repayment_waits_for_a_different_admin', function () {
    $c = bn_ra_group('C2 own repay', true);
    $loanId = bn_ra_loan($c, $c->chair);
    $d = bn_call('record_repayment', $c->chair, [], ['loanId' => $loanId, 'amount' => '1000.00',
        'paymentMethod' => 'cash'], 201, 'chair own repayment');
    bn_assert_same('pending', $d['payment']['status'], 'own repayment waits');
    $env = bn_call('approve_repayment', $c->chair, [], ['paymentId' => $d['payment']['paymentId']], 403, 'self approve');
    bn_assert_same(BN_RA_OWN, $env['error'] ?? null, '403 message');
    bn_call('approve_repayment', $c->admin2, [], ['paymentId' => $d['payment']['paymentId']], 200, 'other admin approves');

    $one = bn_ra_group('C2 own repay solo', false);
    $loanId = bn_ra_loan($one, $one->chair);
    $d = bn_call('record_repayment', $one->chair, [], ['loanId' => $loanId, 'amount' => '1000.00',
        'paymentMethod' => 'cash'], 201, 'sole admin own repayment');
    bn_assert_same(['approved', true], [$d['payment']['status'], $d['selfApproved']], 'counts now, selfApproved');
});

bn_test('c2_double_submit_within_120s_is_refused_unless_confirmed', function () {
    $c = bn_ra_group('C2 repeat', true);
    bn_call('record_payment', $c->chair, [], bn_ra_seed($c, $c->m1, '100.00'), 201, 'first 100');
    $env = bn_call('record_payment', $c->chair, [], bn_ra_seed($c, $c->m1, '100.00'), 409, 'repeat 100');
    bn_assert_same('The same payment was recorded for this member less than 2 minutes ago. Confirm to record it again.',
        $env['error'] ?? null, '409 message');
    bn_assert_same('100.00', bn_ra_row($c, $c->m1)['amountPaid'], 'nothing written by the repeat');
    // A different amount is not a repeat; a confirmed repeat goes through.
    bn_call('record_payment', $c->chair, [], bn_ra_seed($c, $c->m1, '100.01'), 201, 'different amount');
    bn_call('record_payment', $c->chair, [], bn_ra_seed($c, $c->m1, '100.00', ['confirmRepeat' => true]), 201,
        'confirmed repeat');
    bn_assert_same('300.01', bn_ra_row($c, $c->m1)['amountPaid'], 'three payments banked');
    // Another admin recording the same amount is not this admin's repeat.
    bn_call('record_payment', $c->admin2, [], bn_ra_seed($c, $c->m1, '100.00'), 201, 'other admin same amount');

    $loanId = bn_ra_loan($c, $c->m2);
    $body = ['loanId' => $loanId, 'amount' => '1000.00', 'paymentMethod' => 'cash'];
    bn_call('record_repayment', $c->chair, [], $body, 201, 'first repayment');
    $env = bn_call('record_repayment', $c->chair, [], $body, 409, 'repeat repayment');
    bn_assert_same('The same repayment was recorded on this loan less than 2 minutes ago. Confirm to record it again.',
        $env['error'] ?? null, 'repayment 409 message');
    bn_call('record_repayment', $c->chair, [], array_merge($body, ['confirmRepeat' => true]), 201, 'confirmed');
    bn_assert_same('2000.00', bn_row('SELECT amountRepaid FROM loans WHERE loanId = :l', [':l' => $loanId])['amountRepaid'],
        'two repayments applied');
});

bn_test('c2_idempotency_key_replay_returns_first_result_and_writes_nothing', function () {
    $c = bn_ra_group('C2 idem', true);
    $key = bn_ra_uuid();
    $first = bn_call('record_payment', $c->chair, [], bn_ra_seed($c, $c->m1, '100.00', ['idempotencyKey' => $key]),
        201, 'first with key');
    bn_assert_same(false, $first['replayed'], 'first is not a replay');
    $again = bn_call('record_payment', $c->chair, [], bn_ra_seed($c, $c->m1, '100.00', ['idempotencyKey' => $key]),
        201, 'replay with key');
    bn_assert_same(true, $again['replayed'], 'replayed');
    unset($first['replayed'], $again['replayed']);
    bn_assert_same(bn_ra_ksort($first), bn_ra_ksort($again), 'replay returns the first result');
    bn_assert_same('100.00', bn_ra_row($c, $c->m1)['amountPaid'], 'nothing written twice');
    bn_assert_same(1, count(bn_ra_entries($c->groupId, (string) $first['payment']['paymentId'])), 'one entry row');
    $env = bn_call('record_payment', $c->chair, [], bn_ra_seed($c, $c->m1, '200.00', ['idempotencyKey' => $key]),
        409, 'same key, different payment');
    bn_assert_same('This idempotencyKey was already used for a different payment.', $env['error'] ?? null, 'key 409');
    bn_call('record_payment', $c->chair, [], bn_ra_seed($c, $c->m1, '1.00', ['idempotencyKey' => 'nope']), 422, 'bad key');

    $loanId = bn_ra_loan($c, $c->m2);
    $rk = bn_ra_uuid();
    $body = ['loanId' => $loanId, 'amount' => '1000.00', 'paymentMethod' => 'cash', 'idempotencyKey' => $rk];
    $r1 = bn_call('record_repayment', $c->chair, [], $body, 201, 'repayment with key');
    $r2 = bn_call('record_repayment', $c->chair, [], $body, 201, 'repayment replay');
    bn_assert_same([true, (string) $r1['payment']['paymentId']], [$r2['replayed'], (string) $r2['payment']['paymentId']],
        'repayment replay returns the first');
    bn_assert_same(1, count(bn_rows('SELECT paymentId FROM loan_payments WHERE loanId = :l', [':l' => $loanId])),
        'one loan_payments row');

    // Edge: the keyed repayment that COMPLETES the loan still replays (no 409 'not open').
    $full = bn_ra_loan($c, $c->m1);
    $fk = bn_ra_uuid();
    $body = ['loanId' => $full, 'amount' => '100000.00', 'paymentMethod' => 'cash', 'idempotencyKey' => $fk];
    $f1 = bn_call('record_repayment', $c->chair, [], $body, 201, 'full repayment with key');
    bn_assert_same('completed', bn_row('SELECT status FROM loans WHERE loanId = :l', [':l' => $full])['status'], 'loan completed');
    $f2 = bn_call('record_repayment', $c->chair, [], $body, 201, 'replay after completion');
    bn_assert_same([true, (string) $f1['payment']['paymentId']], [$f2['replayed'], (string) $f2['payment']['paymentId']],
        'replay of the completing repayment');
    bn_assert_same(1, count(bn_rows('SELECT paymentId FROM loan_payments WHERE loanId = :l', [':l' => $full])),
        'still one loan_payments row');
    bn_call('record_repayment', $c->chair, [], array_merge($body, ['idempotencyKey' => bn_ra_uuid()]), 409,
        'a new key on the completed loan is refused');
});

bn_test('c2_sheet_save_other_member_counts_own_row_waits', function () {
    $c = new stdClass();
    $year = (int) date('Y') - 1;
    $c->chair = bn_fixture_user('C2 sheet chair');
    $c->groupId = bn_fixture_group($c->chair, 'C2 sheet');
    bn_rules($c->groupId, [
        'seedMoneyAmount' => '1000.00',
        'seedMoneyRequired' => 1,
        'seedMoneyDueDate' => sprintf('%04d-03-31 00:00:00', $year),
        'monthlyContributionAmount' => '100.00',
        'monthlyContributionRequired' => 1,
        'monthlyContributionDayOfMonth' => 5,
        'cycleDurationStartDate' => sprintf('%04d-03-01 00:00:00', $year),
        'cycleDurationEndDate' => sprintf('%04d-10-31 00:00:00', $year),
        'serviceFeeRequired' => 0,
        'contributionPenaltyEnabled' => 0,
    ]);
    $c->admin2 = bn_fixture_member($c->groupId, 'admin', 'C2 sheet admin2');
    $c->m1 = bn_fixture_member($c->groupId, 'member', 'C2 sheet member');
    $d = bn_call('sheet_save_contributions', $c->chair, [], [
        'groupId' => $c->groupId, 'mode' => 'save', 'idempotencyKey' => bn_ra_uuid(), 'paymentMethod' => 'cash',
        'changes' => [
            ['uid' => $c->m1, 'paymentType' => 'monthly_contribution', 'year' => $year, 'month' => 'April', 'amount' => '100.00'],
            ['uid' => $c->chair, 'paymentType' => 'monthly_contribution', 'year' => $year, 'month' => 'April', 'amount' => '100.00'],
        ],
    ], 201, 'sheet save');
    $byUid = [];
    foreach ($d['rows'] as $r) {
        $byUid[$r['uid']] = $r;
    }
    bn_assert_same(['saved', 'completed'], [$byUid[$c->m1]['status'], $byUid[$c->m1]['approvalStatus']],
        'another member row counts at once');
    bn_assert_same(['saved', 'pending'], [$byUid[$c->chair]['status'], $byUid[$c->chair]['approvalStatus']],
        'own row waits');
    $m = bn_row("SELECT approvalStatus, approvedBy FROM payments WHERE paymentId = :p",
        [':p' => $byUid[$c->m1]['paymentId']]);
    bn_assert_same(['completed', $c->chair], [$m['approvalStatus'], $m['approvedBy']], 'stored approved by the saver');
    bn_assert_same(1, count(bn_ra_entries($c->groupId, $byUid[$c->m1]['paymentId'])), 'entry row for the counted row');
    bn_assert_same([], bn_ra_entries($c->groupId, $byUid[$c->chair]['paymentId']), 'no entry for the pending row');
    bn_call('approve_payment', $c->admin2, [], ['paymentId' => $byUid[$c->chair]['paymentId']], 200, 'admin2 approves');
});

bn_test('c2_topup_across_a_settled_shareout_is_refused', function () {
    $c = bn_ra_group('C2 topup', true);
    // m1: 400 verified, paid 40 days ago; a share-out settled 20 days ago.
    bn_call('record_payment', $c->chair, [], bn_ra_seed($c, $c->m1, '400.00'), 201, 'm1 400');
    bn_assert_test_group($c->groupId);
    bn_pdo()->prepare('UPDATE payments SET paidAt = :d WHERE groupId = :g AND uid = :u')
        ->execute([':d' => bn_day(-40), ':g' => $c->groupId, ':u' => $c->m1]);
    bn_pdo()->prepare(
        'INSERT INTO cycle_payouts (groupId, uid, cycleStartDate, cycleEndDate, status, settledBy, settledAt, '
        . "createdAt, updatedAt) VALUES (:g, :u, :s, :e, 'settled', :u2, NOW(), NOW(), NOW())"
    )->execute([':g' => $c->groupId, ':u' => $c->chair, ':s' => bn_day(-120), ':e' => bn_day(-20), ':u2' => $c->chair]);

    $msg = 'Part of this obligation was paid in a cycle that has already been shared out, so it cannot be topped up.';
    $env = bn_call('record_payment', $c->chair, [], bn_ra_seed($c, $c->m1, '100.00'), 409, 'admin top-up');
    bn_assert_same($msg, $env['error'] ?? null, '409 message');
    $env = bn_call('record_payment', $c->m1, [], bn_ra_seed($c, null, '100.00'), 409, 'member top-up');
    bn_assert_same($msg, $env['error'] ?? null, 'member 409 message');
    $row = bn_ra_row($c, $c->m1);
    bn_assert_same(['approved', '400.00', bn_day(-40)], [$row['approvalStatus'], $row['amountPaid'], $row['paidAt']],
        'row untouched: the settled 400 is never counted again');

    // Control: verified AFTER the settled end, a top-up is fine.
    bn_call('record_payment', $c->chair, [], bn_ra_seed($c, $c->m2, '400.00'), 201, 'm2 400');
    $d = bn_call('record_payment', $c->chair, [], bn_ra_seed($c, $c->m2, '100.00'), 201, 'm2 top-up');
    bn_assert_same(['approved', '500.00'], [$d['payment']['approvalStatus'], $d['payment']['amountPaid']], 'top-up counted');
});
