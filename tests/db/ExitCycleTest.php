<?php
/**
 * P1-7: member exits and the cycle share-out, in-process on the test DB.
 *
 * Group: chair + members A, T, D, R each pay seed money 100,000. Share-out
 * returns capital and refunds interest to whoever paid it (15/15/15 loans).
 *   A borrows 100,000 / 1 month (interest 15,000) and repays in full.
 *   D borrows 100,000 / 2 months (interest 15,000 + 7,500), repays month 1
 *     (65,000), then dies: 57,500 is written off; the estate gets
 *     capital 100,000 + interest refund 15,000 = 115,000.
 *   T is terminated (stays in the share-out); R resigns (gap-1: paid 0 today).
 * Hand-computed cash on hand (in - out): 380,000 after setup, 265,000 after
 * the estate, 50,000 after the share-out of 215,000 (A 115,000 + T 100,000).
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require_once __DIR__ . '/../lib/scenario.php';

$bnExit = new stdClass();

function bn_exit_ctx(stdClass $c): stdClass
{
    if (isset($c->groupId)) {
        return $c;
    }
    $c->chair = bn_fixture_user('Exit chair');
    $c->groupId = bn_fixture_group($c->chair, 'Exit and cycle');
    bn_rules($c->groupId, [
        'seedMoneyAmount' => '100000.00',
        'seedMoneyRequired' => 1,
        'seedMoneyDueDate' => bn_day(30),
        'monthlyContributionAmount' => '0.00',
        'monthlyContributionRequired' => 0,
        'cycleDurationStartDate' => bn_day(-30),
        'cycleDurationEndDate' => null,
        'shareOutReturnsCapital' => 1,
        'shareOutInterestMethod' => 'refund_to_payer',
        'shareOutPenalties' => 1,
        'loanInterestRateMonth1' => '15.00',
        'loanInterestRateMonth2' => '15.00',
        'loanInterestRateMonth3' => '15.00',
        'loanInterestCalculationMethod' => 'reduced_balance',
        'loanRulesMaxLoanAmount' => '1000000.00',
        'loanRulesMinRepaymentMonths' => 1,
        'loanRulesMaxRepaymentMonths' => 3,
        'loanRulesMaxActiveLoansByMember' => 1,
        'loanTermBandEnabled' => 0,
        'loanPenaltyType' => 'fixed',
        'loanPenaltyPeriod' => 'day',
        'loanPenaltyDailyAmount' => '5000.00',
        'contributionPenaltyDailyAmount' => '5000.00',
    ]);
    foreach (['a' => 'A active', 't' => 'T terminated', 'd' => 'D deceased', 'r' => 'R resigned'] as $k => $label) {
        $c->$k = bn_fixture_member($c->groupId, 'member', $label);
    }
    return $c;
}

function bn_exit_loan(stdClass $c, string $uid, string $principal, int $months, array $repayments): string
{
    $d = bn_call('request_loan', $uid, [], ['groupId' => $c->groupId, 'principalAmount' => $principal,
        'repaymentPeriod' => $months, 'purpose' => '[TEST]'], 201, "request {$principal}");
    $loanId = (string) $d['loan']['loanId'];
    bn_call('approve_loan', $c->chair, [], ['loanId' => $loanId], 200, "approve {$principal}");
    foreach ($repayments as $amount) {
        $r = bn_call('record_repayment', $uid, [], ['loanId' => $loanId, 'amount' => $amount,
            'paymentMethod' => 'cash'], 201, "repay {$amount}");
        bn_call('approve_repayment', $c->chair, [], ['paymentId' => $r['payment']['paymentId']], 200, "approve repay {$amount}");
    }
    return $loanId;
}

/** Oracle cash must equal the hand-computed figure AND payments.accountingSummary. */
function bn_exit_invariant(stdClass $c, int $expectedCashMinor, string $when): void
{
    $o = bn_money_oracle($c->groupId);
    bn_assert_same(money_from_minor($expectedCashMinor), money_from_minor($o['cash']), "oracle cash on hand {$when}");
    bn_assert_true($o['cash'] >= 0, "cash on hand is not negative {$when}");
    $acc = bn_call('group_accounting_summary', $c->chair, ['groupId' => $c->groupId], [], 200, 'accounting');
    bn_assert_same(money_from_minor($o['cash']), $acc['cashPosition'],
        "payments.accountingSummary cashPosition vs oracle (in " . money_from_minor($o['in'])
        . ' - out ' . money_from_minor($o['out']) . ") {$when}");
}

function bn_exit_preview_row(array $preview, string $uid): ?array
{
    foreach ($preview['members'] as $m) {
        if ($m['uid'] === $uid) {
            return $m;
        }
    }
    return null;
}

bn_test('exit_setup_seed_and_loans', function () use ($bnExit) {
    $c = bn_exit_ctx($bnExit);
    foreach ([$c->a, $c->t, $c->d, $c->r] as $uid) {
        $d = bn_call('record_payment', $c->chair, [], ['groupId' => $c->groupId, 'targetUid' => $uid,
            'paymentType' => 'seed_money', 'paymentMethod' => 'cash', 'amount' => '100000.00'], 201, 'seed');
        bn_call('approve_payment', $c->chair, [], ['paymentId' => $d['payment']['paymentId']], 200, 'approve seed');
    }
    $c->loanA = bn_exit_loan($c, $c->a, '100000', 1, ['115000.00']);
    $c->loanD = bn_exit_loan($c, $c->d, '100000', 2, ['65000.00']);
    bn_assert_same('completed', bn_row('SELECT status FROM loans WHERE loanId = :l', [':l' => $c->loanA])['status'], 'A loan completed');
    bn_assert_same('57500.00', bn_row('SELECT remainingBalance FROM loans WHERE loanId = :l', [':l' => $c->loanD])['remainingBalance'], 'D loan remaining');
});

bn_test('exit_invariant_after_setup', function () use ($bnExit) {
    bn_exit_invariant(bn_exit_ctx($bnExit), 38000000, 'after setup');
});

bn_test('exit_terminated_member_stays_in_share_out', function () use ($bnExit) {
    $c = bn_exit_ctx($bnExit);
    bn_call('lifecycle_record_exit', $c->chair, [], ['groupId' => $c->groupId, 'uid' => $c->chair,
        'reason' => 'terminated'], 422, 'chair cannot exit themselves');
    bn_call('lifecycle_record_exit', $c->chair, [], ['groupId' => $c->groupId, 'uid' => $c->t,
        'reason' => 'terminated', 'exitDate' => date('Y-m-d', strtotime('+1 day'))], 422, 'future exit date');
    bn_call('lifecycle_record_exit', $c->chair, [], ['groupId' => $c->groupId, 'uid' => $c->t,
        'reason' => 'terminated'], 200, 'terminate T');
    $m = bn_row('SELECT status, exitReason, exitSettledAt FROM members WHERE groupId = :g AND uid = :u', [':g' => $c->groupId, ':u' => $c->t]);
    bn_assert_same('terminated', $m['status'], 'T status');
    bn_assert_same(null, $m['exitSettledAt'], 'no money moved on exit');
    bn_call('lifecycle_settle_estate', $c->chair, [], ['groupId' => $c->groupId, 'uid' => $c->t,
        'confirmAmount' => '100000.00'], 409, 'terminated is not settled as an estate');
    $p = bn_call('cycle_payout_preview', $c->chair, ['groupId' => $c->groupId], [], 200, 'preview');
    $row = bn_exit_preview_row($p, $c->t);
    bn_assert_true($row !== null, 'T is in the share-out');
    bn_assert_same(true, $row['isTerminated'], 'T flagged terminated');
    bn_assert_same('100000.00', $row['payoutAmount'], 'T payout = capital back');
    bn_exit_invariant($c, 38000000, 'after terminate');
});

bn_test('exit_resigned_member_payout', function () use ($bnExit) {
    $c = bn_exit_ctx($bnExit);
    bn_call('lifecycle_record_exit', $c->chair, [], ['groupId' => $c->groupId, 'uid' => $c->r,
        'reason' => 'resigned'], 200, 'resign R');
    $m = bn_row('SELECT status, exitReason FROM members WHERE groupId = :g AND uid = :u', [':g' => $c->groupId, ':u' => $c->r]);
    bn_assert_same('inactive', $m['status'], 'R status');
    bn_assert_same('resigned', $m['exitReason'], 'R exitReason');
    $p = bn_call('cycle_payout_preview', $c->chair, ['groupId' => $c->groupId], [], 200, 'preview');
    // Current behaviour (cycle.php:221): an inactive member is left out, so a
    // resigned member is paid 0 and their 100,000 stays in the group.
    bn_assert_same(null, bn_exit_preview_row($p, $c->r), 'R is absent from the share-out (paid 0)');
    bn_exit_invariant($c, 38000000, 'after resign');
    bn_skip('gap-1');
});

bn_test('exit_deceased_estate_paid_once_and_loan_written_off', function () use ($bnExit) {
    $c = bn_exit_ctx($bnExit);
    bn_call('lifecycle_record_exit', $c->chair, [], ['groupId' => $c->groupId, 'uid' => $c->d,
        'reason' => 'deceased', 'paidTo' => '[TEST] next of kin'], 200, 'record death');
    // A confirm amount that does not match the server's figure pays nothing.
    bn_call('lifecycle_settle_estate', $c->chair, [], ['groupId' => $c->groupId, 'uid' => $c->d,
        'confirmAmount' => '114999.99'], 409, 'wrong confirm amount');
    $m = bn_row('SELECT exitSettledAt FROM members WHERE groupId = :g AND uid = :u', [':g' => $c->groupId, ':u' => $c->d]);
    bn_assert_same(null, $m['exitSettledAt'], 'nothing paid on a wrong confirm');

    $s = bn_call('lifecycle_settle_estate', $c->chair, [], ['groupId' => $c->groupId, 'uid' => $c->d,
        'confirmAmount' => '115000.00'], 200, 'settle estate 100,000 capital + 15,000 interest');
    bn_assert_same('115000.00', $s['paidOut'], 'paid out');
    $m = bn_row('SELECT status, exitSettledAmount, exitLoanWrittenOff FROM members WHERE groupId = :g AND uid = :u',
        [':g' => $c->groupId, ':u' => $c->d]);
    bn_assert_same('115000.00', $m['exitSettledAmount'], 'members.exitSettledAmount');
    bn_assert_same('57500.00', $m['exitLoanWrittenOff'], 'members.exitLoanWrittenOff');
    $l = bn_row('SELECT status, remainingBalance FROM loans WHERE loanId = :l', [':l' => $c->loanD]);
    bn_assert_same('defaulted', $l['status'], 'D loan status');
    bn_assert_same('0.00', $l['remainingBalance'], 'D loan balance');
    bn_call('lifecycle_settle_estate', $c->chair, [], ['groupId' => $c->groupId, 'uid' => $c->d,
        'confirmAmount' => '115000.00'], 409, 'second settle');
    bn_assert_same('115000.00', bn_row('SELECT exitSettledAmount FROM members WHERE groupId = :g AND uid = :u',
        [':g' => $c->groupId, ':u' => $c->d])['exitSettledAmount'], 'paid once');
});

bn_test('exit_invariant_after_estate', function () use ($bnExit) {
    bn_exit_invariant(bn_exit_ctx($bnExit), 26500000, 'after the estate settlement');
});

bn_test('exit_cycle_preview_and_equity', function () use ($bnExit) {
    $c = bn_exit_ctx($bnExit);
    $p = bn_call('cycle_payout_preview', $c->chair, ['groupId' => $c->groupId], [], 200, 'preview');
    bn_assert_same(3, count($p['members']), 'chair, A and T are in the share-out');
    bn_assert_same('115000.00', bn_exit_preview_row($p, $c->a)['payoutAmount'] ?? null, 'A: 100,000 + 15,000 interest');
    bn_assert_same('100000.00', bn_exit_preview_row($p, $c->t)['payoutAmount'] ?? null, 'T: 100,000');
    bn_assert_same('0.00', bn_exit_preview_row($p, $c->chair)['payoutAmount'] ?? null, 'chair: nothing put in');
    bn_assert_same(null, bn_exit_preview_row($p, $c->d), 'deceased (already settled) not paid again');
    bn_assert_same('215000.00', $p['summary']['totalPayout'], 'total payout');
    bn_assert_same(true, $p['summary']['balances'], 'preview balances');

    // cycle.equity interest pool vs an independent sum over the share-out members.
    $rows = bn_rows(
        "SELECT lp.interestPortion FROM loan_payments lp JOIN members m ON m.groupId = lp.groupId AND m.uid = lp.uid "
        . "WHERE lp.groupId = :g AND lp.status = 'approved' AND m.status IN ('active','terminated')",
        [':g' => $c->groupId]
    );
    $e = bn_call('cycle_equity', $c->chair, ['groupId' => $c->groupId], [], 200, 'equity');
    bn_assert_same(money_from_minor(bn_sum_rows_minor($rows, 'interestPortion')), $e['summary']['groupInterestPool'], 'interest pool');
    bn_assert_same('15000.00', $e['summary']['groupInterestPool'], 'interest pool = A interest');
});

bn_test('exit_cycle_settle_with_no_end_date', function () use ($bnExit) {
    // group_rules.cycleDurationEndDate defaults to NULL (a cycle set by months).
    $c = bn_exit_ctx($bnExit);
    bn_call('cycle_settle', $c->a, [], ['groupId' => $c->groupId, 'confirm' => true], 403, 'member settle');
    bn_call('cycle_settle', $c->chair, [], ['groupId' => $c->groupId, 'confirm' => true], 201,
        'settle a cycle whose cycleDurationEndDate is NULL');
});

bn_test('exit_cycle_settled_once', function () use ($bnExit) {
    $c = bn_exit_ctx($bnExit);
    if (bn_rows('SELECT payoutId FROM cycle_payouts WHERE groupId = :g', [':g' => $c->groupId]) === []) {
        // The previous step could not settle; give the cycle an end date
        // (tomorrow, so every row of today stays inside the window) and settle.
        bn_rules($c->groupId, ['cycleDurationEndDate' => bn_day(1)]);
        bn_call('cycle_settle', $c->chair, [], ['groupId' => $c->groupId, 'confirm' => true], 201, 'settle with an end date');
    }
    $rows = bn_rows("SELECT uid, payoutAmount, memberStatus FROM cycle_payouts WHERE groupId = :g AND status = 'settled'",
        [':g' => $c->groupId]);
    bn_assert_same(3, count($rows), 'payout rows');
    bn_assert_same(21500000, bn_sum_rows_minor($rows, 'payoutAmount'), 'sum of payouts');
    $byUid = array_column($rows, null, 'uid');
    bn_assert_same('115000.00', $byUid[$c->a]['payoutAmount'] ?? null, 'A payout row');
    bn_assert_same('terminated', $byUid[$c->t]['memberStatus'] ?? null, 'T memberStatus');
    bn_call('cycle_settle', $c->chair, [], ['groupId' => $c->groupId, 'confirm' => true], 409, 'second settle');
    bn_assert_same(3, count(bn_rows('SELECT payoutId FROM cycle_payouts WHERE groupId = :g', [':g' => $c->groupId])), 'still 3 rows');
});

bn_test('exit_invariant_after_cycle_settle', function () use ($bnExit) {
    bn_exit_invariant(bn_exit_ctx($bnExit), 5000000, 'after the share-out');
});
