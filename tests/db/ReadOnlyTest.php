<?php
/**
 * P3-4: the read-only gate on a lapsed [TEST] group.
 * Writes answer 402 and change nothing; reads stay open; settling money owed
 * to people (D4) is not refused; an unmanaged group stays writable.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require_once __DIR__ . '/../lib/scenario.php';

const BN_RO_402 = 'This group is read-only: its trial or subscription has ended. Data and exports are still available.';

/** Set a ledger test group's subscription columns (scoped UPDATE). */
function bn_ro_set_sub(string $groupId, ?string $trialEndsAt, ?string $paidUntil, string $status = 'auto'): void
{
    bn_assert_test_group($groupId);
    $stmt = bn_pdo()->prepare(
        'UPDATE `groups` SET trialEndsAt = :t, paidUntil = :p, subscriptionStatus = :s WHERE groupId = :g'
    );
    $stmt->execute([':t' => $trialEndsAt, ':p' => $paidUntil, ':s' => $status, ':g' => $groupId]);
    if ($stmt->rowCount() > 1) {
        throw new LogicException('bn_ro_set_sub touched more than one row.');
    }
}

function bn_ro_ymd(int $offsetDays): string
{
    return substr(bn_day($offsetDays), 0, 10);
}

function bn_ro_rules(string $groupId): void
{
    bn_rules($groupId, [
        'seedMoneyAmount' => '10000.00',
        'seedMoneyDueDate' => bn_day(30),
        'monthlyContributionAmount' => '0.00',
        'loanInterestRateMonth1' => '15.00',
        'loanInterestRateMonth2' => '15.00',
        'loanInterestRateMonth3' => '15.00',
        'loanRulesMaxLoanAmount' => '1000000.00',
        'loanRulesMaxRepaymentMonths' => 3,
        'loanRulesMaxActiveLoansByMember' => 1,
        'loanPenaltyType' => 'fixed',
        'loanPenaltyDailyAmount' => '5000.00',
        'loanPenaltyEnabled' => 1,
        'contributionPenaltyEnabled' => 1,
        'contributionPenaltyDailyAmount' => '5000.00',
    ]);
}

function bn_ro_expect_402(string $fn, string $uid, array $get, array $body, string $label): void
{
    [$code, $env] = call_handler($fn, $uid, $get, $body);
    bn_assert_same(402, $code, $label . ' HTTP');
    bn_assert_same(BN_RO_402, $env['error'] ?? null, $label . ' message');
}

$bnRo = new stdClass();

function bn_ro_ctx(stdClass $c): stdClass
{
    if (isset($c->groupId)) {
        return $c;
    }
    $c->chair = bn_fixture_user('RO chair');
    $c->groupId = bn_fixture_group($c->chair, 'Read-only');
    bn_ro_rules($c->groupId);
    $c->member = bn_fixture_member($c->groupId, 'member', 'RO member');
    $c->outsider = bn_fixture_user('RO outsider');

    // Set up while still on trial: a pending loan and a live invitation code.
    $d = bn_call('request_loan', $c->member, [], ['groupId' => $c->groupId, 'principalAmount' => '50000',
        'repaymentPeriod' => 1, 'purpose' => '[TEST]'], 201, 'pending loan');
    $c->pendingLoan = (string) $d['loan']['loanId'];
    $d = bn_call('create_invitation_code', $c->chair, [], ['groupId' => $c->groupId], 201, 'code');
    $c->code = (string) $d['code'];
    $c->codeId = (string) $d['codeId'];

    // Lapse it: trial ended yesterday, never paid.
    bn_ro_set_sub($c->groupId, bn_ro_ymd(-1), null);
    return $c;
}

bn_test('readonly_lapsed_group_refuses_writes_with_402', function () use ($bnRo) {
    $c = bn_ro_ctx($bnRo);
    $paymentsBefore = bn_row('SELECT COUNT(*) AS n FROM payments WHERE groupId = :g', [':g' => $c->groupId]);

    bn_ro_expect_402('record_payment', $c->member, [], ['groupId' => $c->groupId, 'paymentType' => 'seed_money',
        'paymentMethod' => 'cash', 'amount' => '10000.00'], 'payments.record');
    bn_ro_expect_402('approve_loan', $c->chair, [], ['loanId' => $c->pendingLoan], 'loans.approve');
    bn_ro_expect_402('update_rules', $c->chair, [], ['groupId' => $c->groupId, 'seedMoneyAmount' => '20000.00'],
        'rules.update');

    $paymentsAfter = bn_row('SELECT COUNT(*) AS n FROM payments WHERE groupId = :g', [':g' => $c->groupId]);
    bn_assert_same($paymentsBefore['n'], $paymentsAfter['n'], 'no payment row written');
    $loan = bn_row('SELECT status FROM loans WHERE loanId = :l', [':l' => $c->pendingLoan]);
    bn_assert_same('pending', $loan['status'], 'loan still pending');
    $rules = bn_row('SELECT seedMoneyAmount FROM group_rules WHERE groupId = :g', [':g' => $c->groupId]);
    bn_assert_same('10000.00', (string) $rules['seedMoneyAmount'], 'rules unchanged');
});

bn_test('readonly_codes_redeem_refused_and_nothing_written', function () use ($bnRo) {
    $c = bn_ro_ctx($bnRo);
    bn_ro_expect_402('redeem_invitation_code', $c->outsider, [], ['code' => $c->code], 'codes.redeem');

    $code = bn_row('SELECT usedCount FROM invitation_codes WHERE codeId = :c', [':c' => $c->codeId]);
    bn_assert_same(0, (int) $code['usedCount'], 'usedCount unchanged');
    $uses = bn_row('SELECT COUNT(*) AS n FROM invitation_code_uses WHERE codeId = :c', [':c' => $c->codeId]);
    bn_assert_same(0, (int) $uses['n'], 'no invitation_code_uses row');
    $mem = bn_row('SELECT COUNT(*) AS n FROM members WHERE groupId = :g AND uid = :u',
        [':g' => $c->groupId, ':u' => $c->outsider]);
    bn_assert_same(0, (int) $mem['n'], 'outsider did not join');
});

bn_test('readonly_non_member_gets_403_not_402', function () use ($bnRo) {
    $c = bn_ro_ctx($bnRo);
    [$code] = call_handler('record_payment', $c->outsider, [], ['groupId' => $c->groupId,
        'paymentType' => 'seed_money', 'paymentMethod' => 'cash', 'amount' => '10000.00']);
    bn_assert_same(403, $code, 'membership is checked before writability');
});

bn_test('readonly_lapsed_group_reads_stay_open', function () use ($bnRo) {
    $c = bn_ro_ctx($bnRo);
    bn_call('list_payments', $c->member, ['groupId' => $c->groupId], [], 200, 'payments.list');
    $g = bn_call('get_group', $c->member, ['groupId' => $c->groupId], [], 200, 'groups.get');
    bn_assert_same('lapsed', $g['subscription']['state'] ?? null, 'groups.get subscription.state');
    bn_assert_same(bn_ro_ymd(-1), $g['subscription']['trialEndsAt'] ?? null, 'groups.get trialEndsAt');
    bn_assert_true(array_key_exists('paidUntil', $g['subscription']), 'groups.get has paidUntil');
    bn_assert_same(null, $g['subscription']['paidUntil'], 'groups.get paidUntil');
});

bn_test('readonly_trial_end_day_is_writable_and_unmanaged_stays_writable', function () {
    $chair = bn_fixture_user('RO boundary chair');
    $groupId = bn_fixture_group($chair, 'Read-only boundary');
    bn_ro_rules($groupId);

    // today = trialEndsAt: still writable.
    bn_ro_set_sub($groupId, bn_ro_ymd(0), null);
    bn_call('update_rules', $chair, [], ['groupId' => $groupId, 'seedMoneyAmount' => '11000.00'], 200,
        'rules.update on the last trial day');

    // Both dates NULL + auto = unmanaged (pre-subscription groups): writable.
    bn_ro_set_sub($groupId, null, null);
    bn_call('update_rules', $chair, [], ['groupId' => $groupId, 'seedMoneyAmount' => '12000.00'], 200,
        'rules.update on an unmanaged group');

    // Suspended beats a future paidUntil.
    bn_ro_set_sub($groupId, null, bn_ro_ymd(30), 'suspended');
    bn_ro_expect_402('update_rules', $chair, [], ['groupId' => $groupId, 'seedMoneyAmount' => '13000.00'],
        'rules.update on a suspended group');

    // Exempt beats a past trial.
    bn_ro_set_sub($groupId, bn_ro_ymd(-5), null, 'exempt');
    bn_call('update_rules', $chair, [], ['groupId' => $groupId, 'seedMoneyAmount' => '14000.00'], 200,
        'rules.update on an exempt group');
});

bn_test('readonly_cycle_settle_is_not_refused_d4', function () use ($bnRo) {
    $c = bn_ro_ctx($bnRo);
    // cycle.php is being changed by another task: assert only that the
    // read-only gate does not refuse the settle (D4), whatever it answers.
    [$code, $env] = call_handler('cycle_settle', $c->chair, [], ['groupId' => $c->groupId, 'confirm' => true]);
    bn_assert_true($code !== 402, 'cycle.settle not refused by the gate (got ' . $code . ': '
        . json_encode($env['error'] ?? null) . ')');
});
