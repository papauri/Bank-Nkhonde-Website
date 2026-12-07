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
 *   T is terminated (stays in the share-out); R resigns under exitPayoutPolicy
 *   'none' (P3-11): R is in the share-out and paid 0, and their 100,000 stays.
 * Hand-computed cash on hand (in - out): 380,000 after setup, 265,000 after
 * the estate, 50,000 after the share-out of 215,000 (A 115,000 + T 100,000).
 *
 * principal_only and principal_plus_share each run in their own small group
 * (chair, A, R; R borrows 100,000 for 1 month at 15% and repays 115,000;
 * shareOutReturnsCapital 0), cash 215,000 before the settle:
 *   principal_only, refund_to_payer: R 100,000, R's 15,000 interest withheld
 *     -> cash 115,000 after.
 *   principal_plus_share, split_equally: 15,000 / 3 sharers = 5,000 each;
 *     R 105,000, A 5,000, chair 5,000 -> cash 100,000 after.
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
        'loanPenaltyEnabled' => 1,
        'contributionPenaltyEnabled' => 1,
        'contributionPenaltyDailyAmount' => '5000.00',
        'exitPayoutPolicy' => 'none',
        'minMembershipMonths' => 0,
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
        // C2: the chair's record for a member counts at once (no approve step).
        bn_assert_same(false, $d['awaitingApproval'], 'seed counted at once');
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
    // Correction 8: a resignation is recorded once.
    bn_call('lifecycle_record_exit', $c->chair, [], ['groupId' => $c->groupId, 'uid' => $c->r,
        'reason' => 'resigned'], 409, 'second resignation');
    $p = bn_call('cycle_payout_preview', $c->chair, ['groupId' => $c->groupId], [], 200, 'preview');
    // exitPayoutPolicy 'none': R is in the share-out, paid 0, and their
    // 100,000 stays with the group.
    $row = bn_exit_preview_row($p, $c->r);
    bn_assert_true($row !== null, 'R is in the share-out');
    bn_assert_same(true, $row['isResigned'], 'R flagged resigned');
    bn_assert_same('none', $row['exitPayoutPolicy'], 'R policy');
    bn_assert_same('0.00', $row['payoutAmount'], 'none pays 0');
    bn_assert_same('0.00', $row['capitalReturn'], 'none returns no savings');
    bn_assert_same(true, $p['summary']['balances'], 'preview balances');
    bn_exit_invariant($c, 38000000, 'after resign');
});

bn_test('exit_min_membership_months_boundary', function () use ($bnExit) {
    $c = bn_exit_ctx($bnExit);
    // Joined 31 Jan last year; 1 month later is clamped to the end of February.
    $y = (int) date('Y') - 1;
    $earliest = sprintf('%04d-02-%s', $y, (new DateTimeImmutable("{$y}-02-01"))->format('t'));
    $dayBefore = (new DateTimeImmutable($earliest))->modify('-1 day')->format('Y-m-d');
    $m = bn_fixture_member($c->groupId, 'member', 'M min months');
    bn_set_member_joined($c->groupId, $m, "{$y}-01-31 09:00:00");
    bn_rules($c->groupId, ['minMembershipMonths' => 1]);
    try {
        $env = bn_call('lifecycle_record_exit', $c->chair, [], ['groupId' => $c->groupId, 'uid' => $m,
            'reason' => 'resigned', 'exitDate' => $dayBefore], 422, 'the day before the earliest date');
        bn_assert_true(strpos((string) ($env['error'] ?? ''), "earliest resignation date is {$earliest}") !== false,
            'message names the earliest date (' . ($env['error'] ?? '') . ')');
        bn_call('lifecycle_record_exit', $c->chair, [], ['groupId' => $c->groupId, 'uid' => $m,
            'reason' => 'resigned', 'exitDate' => $earliest], 200, 'exactly the earliest date');
    } finally {
        bn_rules($c->groupId, ['minMembershipMonths' => 0]);
    }
    // Resigned before this cycle started: not part of this share-out.
    $p = bn_call('cycle_payout_preview', $c->chair, ['groupId' => $c->groupId], [], 200, 'preview');
    bn_assert_same(null, bn_exit_preview_row($p, $m), 'an earlier-cycle resignation is not in this share-out');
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
    bn_assert_same(4, count($p['members']), 'chair, A, T and R are in the share-out');
    bn_assert_same('115000.00', bn_exit_preview_row($p, $c->a)['payoutAmount'] ?? null, 'A: 100,000 + 15,000 interest');
    bn_assert_same('100000.00', bn_exit_preview_row($p, $c->t)['payoutAmount'] ?? null, 'T: 100,000');
    bn_assert_same('0.00', bn_exit_preview_row($p, $c->r)['payoutAmount'] ?? null, 'R: none pays 0');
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
    bn_assert_same(4, count($rows), 'payout rows');
    bn_assert_same(21500000, bn_sum_rows_minor($rows, 'payoutAmount'), 'sum of payouts');
    $byUid = array_column($rows, null, 'uid');
    bn_assert_same('115000.00', $byUid[$c->a]['payoutAmount'] ?? null, 'A payout row');
    bn_assert_same('terminated', $byUid[$c->t]['memberStatus'] ?? null, 'T memberStatus');
    bn_assert_same('resigned', $byUid[$c->r]['memberStatus'] ?? null, 'R memberStatus');
    bn_assert_same('0.00', $byUid[$c->r]['payoutAmount'] ?? null, 'R paid 0 (none)');
    $list = bn_call('cycle_payouts_list', $c->chair, ['groupId' => $c->groupId], [], 200, 'settled record');
    bn_assert_same(true, $list['summary']['balances'], 'settled record balances with capital returned');
    bn_call('cycle_settle', $c->chair, [], ['groupId' => $c->groupId, 'confirm' => true], 409, 'second settle');
    bn_assert_same(4, count(bn_rows('SELECT payoutId FROM cycle_payouts WHERE groupId = :g', [':g' => $c->groupId])), 'still 4 rows');
});

bn_test('exit_cycle_cannot_resettle_after_start_date_moves_l7', function () use ($bnExit) {
    $c = bn_exit_ctx($bnExit);
    // Moving the start back (a new cycleStartDate, so the old unique key no
    // longer collides) must not reopen money already settled.
    bn_rules($c->groupId, ['cycleDurationStartDate' => bn_day(-60)]);
    try {
        bn_call('cycle_settle', $c->chair, [], ['groupId' => $c->groupId, 'confirm' => true], 409,
            'settle after the start moved back');
    } finally {
        bn_rules($c->groupId, ['cycleDurationStartDate' => bn_day(-30)]);
    }
    bn_assert_same(4, count(bn_rows('SELECT payoutId FROM cycle_payouts WHERE groupId = :g', [':g' => $c->groupId])),
        'no new payout rows');
});

bn_test('exit_invariant_after_cycle_settle', function () use ($bnExit) {
    bn_exit_invariant(bn_exit_ctx($bnExit), 5000000, 'after the share-out');
});

/* ---- principal_only / principal_plus_share, each in its own small group ---- */

function bn_exit_policy_group(string $policy, string $method): stdClass
{
    $c = new stdClass();
    $c->chair = bn_fixture_user('Policy chair');
    $c->groupId = bn_fixture_group($c->chair, 'Exit policy ' . $policy);
    bn_rules($c->groupId, [
        'seedMoneyAmount' => '100000.00',
        'seedMoneyRequired' => 1,
        'seedMoneyDueDate' => bn_day(30),
        'monthlyContributionAmount' => '0.00',
        'monthlyContributionRequired' => 0,
        'cycleDurationStartDate' => bn_day(-30),
        'cycleDurationEndDate' => null,
        'shareOutReturnsCapital' => 0,
        'shareOutInterestMethod' => $method,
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
        'loanPenaltyEnabled' => 1,
        'contributionPenaltyEnabled' => 1,
        'contributionPenaltyDailyAmount' => '5000.00',
        'exitPayoutPolicy' => $policy,
        'minMembershipMonths' => 0,
    ]);
    $c->a = bn_fixture_member($c->groupId, 'member', 'A active');
    $c->r = bn_fixture_member($c->groupId, 'member', 'R resigns');
    foreach ([$c->a, $c->r] as $uid) {
        $d = bn_call('record_payment', $c->chair, [], ['groupId' => $c->groupId, 'targetUid' => $uid,
            'paymentType' => 'seed_money', 'paymentMethod' => 'cash', 'amount' => '100000.00'], 201, 'seed');
        // C2: the chair's record for a member counts at once (no approve step).
        bn_assert_same(false, $d['awaitingApproval'], 'seed counted at once');
    }
    bn_exit_loan($c, $c->r, '100000', 1, ['115000.00']);
    bn_exit_invariant($c, 21500000, "{$policy} before resign");
    bn_call('lifecycle_record_exit', $c->chair, [], ['groupId' => $c->groupId, 'uid' => $c->r,
        'reason' => 'resigned'], 200, "resign R ({$policy})");
    return $c;
}

/** Settle, then check R's recorded row and the cash invariant. */
function bn_exit_policy_settle(stdClass $c, string $paid, string $withheld, string $entitled, int $cashAfterMinor): void
{
    bn_call('cycle_settle', $c->chair, [], ['groupId' => $c->groupId, 'confirm' => true], 201, 'settle');
    $r = bn_row("SELECT payoutAmount, payoutWithheld, payoutEntitled, memberStatus FROM cycle_payouts "
        . "WHERE groupId = :g AND uid = :u AND status = 'settled'", [':g' => $c->groupId, ':u' => $c->r]);
    bn_assert_same($paid, $r['payoutAmount'] ?? null, 'R payoutAmount');
    bn_assert_same($withheld, $r['payoutWithheld'] ?? null, 'R payoutWithheld');
    bn_assert_same($entitled, $r['payoutEntitled'] ?? null, 'R payoutEntitled = paid + withheld');
    bn_assert_same('resigned', $r['memberStatus'] ?? null, 'R memberStatus');
    $list = bn_call('cycle_payouts_list', $c->chair, ['groupId' => $c->groupId], [], 200, 'settled record');
    bn_assert_same(true, $list['summary']['balances'], 'settled record balances (withheld + capital counted)');
    bn_assert_same($withheld, $list['summary']['totalWithheld'], 'settled record withheld');
    bn_exit_invariant($c, $cashAfterMinor, 'after the settle');
    bn_call('cycle_settle', $c->chair, [], ['groupId' => $c->groupId, 'confirm' => true], 409, 'second settle');
}

bn_test('exit_resigned_principal_only_gets_savings_and_interest_is_withheld', function () {
    $c = bn_exit_policy_group('principal_only', 'refund_to_payer');
    $p = bn_call('cycle_payout_preview', $c->chair, ['groupId' => $c->groupId], [], 200, 'preview');
    $r = bn_exit_preview_row($p, $c->r);
    bn_assert_same('principal_only', $r['exitPayoutPolicy'] ?? null, 'policy');
    bn_assert_same('100000.00', $r['capitalReturn'] ?? null, 'savings back even with shareOutReturnsCapital 0');
    bn_assert_same('0.00', $r['interestRefund'] ?? null, 'no interest share');
    bn_assert_same('15000.00', $r['payoutWithheld'] ?? null, 'own refund_to_payer interest withheld');
    bn_assert_same('100000.00', $r['payoutAmount'] ?? null, 'R payout');
    bn_assert_same('0.00', bn_exit_preview_row($p, $c->a)['payoutAmount'] ?? null, 'A: no capital return, no interest');
    bn_assert_same('100000.00', $p['summary']['totalPayout'], 'total payout');
    bn_assert_same('15000.00', $p['summary']['totalWithheld'], 'total withheld');
    bn_assert_same(true, $p['summary']['balances'], 'balances');
    // lifecycle reads the same figure (one source).
    $l = bn_call('lifecycle_exit_preview', $c->chair, ['groupId' => $c->groupId, 'uid' => $c->r], [], 200,
        'lifecycle preview');
    bn_assert_same('100000.00', $l['entitlement']['total'], 'lifecycle agrees with the share-out');
    bn_exit_policy_settle($c, '100000.00', '15000.00', '115000.00', 11500000);
});

bn_test('exit_resigned_principal_plus_share_gets_savings_and_share', function () {
    $c = bn_exit_policy_group('principal_plus_share', 'split_equally');
    $p = bn_call('cycle_payout_preview', $c->chair, ['groupId' => $c->groupId], [], 200, 'preview');
    $r = bn_exit_preview_row($p, $c->r);
    bn_assert_same('100000.00', $r['capitalReturn'] ?? null, 'savings back');
    bn_assert_same('5000.00', $r['interestRefund'] ?? null, 'R counted in the split: 15,000 / 3');
    bn_assert_same('105000.00', $r['payoutAmount'] ?? null, 'R payout');
    bn_assert_same('5000.00', bn_exit_preview_row($p, $c->a)['payoutAmount'] ?? null, 'A share');
    bn_assert_same('5000.00', bn_exit_preview_row($p, $c->chair)['payoutAmount'] ?? null, 'chair share');
    bn_assert_same('115000.00', $p['summary']['totalPayout'], 'total payout');
    bn_assert_same('0.00', $p['summary']['totalWithheld'], 'nothing withheld');
    bn_assert_same(true, $p['summary']['balances'], 'balances');
    bn_exit_policy_settle($c, '105000.00', '0.00', '105000.00', 10000000);
});

/* ---- D3: a resigned member's loan is deducted from their exit payout ----
   Own small group each (chair, A, R), principal_only + refund_to_payer,
   shareOutReturnsCapital 0, so R's gross payout is exactly their 100,000
   savings and A/chair get 0. Seeds 200,000; R then borrows for 1 month at 15%.
     smaller: R borrows 50,000 (57,500 due), the instalment is 10 days overdue
       (penalty P at 1,000/day, read from repayments.balance). Offset
       57,500 + P, net 42,500 - P; cash 150,000 -> 50,000 + 57,500 + P.
     larger:  R borrows 150,000 (172,500 due). Offset 100,000 (all of the
       payout), net 0, 72,500 stays on the loan; cash 50,000 -> 50,000. */

function bn_exit_offset_group(string $principal, ?string $pastDueDate): stdClass
{
    $c = new stdClass();
    $c->chair = bn_fixture_user('Offset chair');
    $c->groupId = bn_fixture_group($c->chair, 'Exit loan offset');
    bn_rules($c->groupId, [
        'seedMoneyAmount' => '100000.00',
        'seedMoneyRequired' => 1,
        'seedMoneyDueDate' => bn_day(30),
        'monthlyContributionAmount' => '0.00',
        'monthlyContributionRequired' => 0,
        'cycleDurationStartDate' => bn_day(-30),
        'cycleDurationEndDate' => null,
        'shareOutReturnsCapital' => 0,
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
        'loanPenaltyDailyAmount' => '1000.00',
        'loanPenaltyGracePeriodDays' => 0,
        'loanPenaltyEnabled' => 1,
        'contributionPenaltyEnabled' => 1,
        'contributionPenaltyDailyAmount' => '5000.00',
        'exitPayoutPolicy' => 'principal_only',
        'minMembershipMonths' => 0,
    ]);
    $c->a = bn_fixture_member($c->groupId, 'member', 'A active');
    $c->r = bn_fixture_member($c->groupId, 'member', 'R resigns owing');
    foreach ([$c->a, $c->r] as $uid) {
        $d = bn_call('record_payment', $c->chair, [], ['groupId' => $c->groupId, 'targetUid' => $uid,
            'paymentType' => 'seed_money', 'paymentMethod' => 'cash', 'amount' => '100000.00'], 201, 'seed');
        // C2: the chair's record for a member counts at once (no approve step).
        bn_assert_same(false, $d['awaitingApproval'], 'seed counted at once');
    }
    $c->loan = bn_exit_loan($c, $c->r, $principal, 1, []);
    if ($pastDueDate !== null) {
        bn_update_schedule($c->loan, 1, ['dueDate' => $pastDueDate]);
    }
    bn_call('lifecycle_record_exit', $c->chair, [], ['groupId' => $c->groupId, 'uid' => $c->r,
        'reason' => 'resigned'], 200, 'resign R owing');
    return $c;
}

/** The approved offset rows written by the settle for R's loan. */
function bn_exit_offset_rows(stdClass $c): array
{
    return bn_rows(
        'SELECT amount, principalPortion, interestPortion, penaltyPortion, paymentMethod, notes '
        . "FROM loan_payments WHERE loanId = :l AND status = 'approved' AND notes LIKE 'Offset from exit payout%'",
        [':l' => $c->loan]
    );
}

/**
 * cycle_payouts.loanOffsetAmount on R's row (NULL on A's), and the settled
 * read endpoint's loanOffset / netPayout per row and in the totals.
 */
function bn_exit_offset_recorded(stdClass $c, string $offset, string $net): void
{
    bn_assert_same($offset, bn_row('SELECT loanOffsetAmount FROM cycle_payouts WHERE groupId = :g AND uid = :u',
        [':g' => $c->groupId, ':u' => $c->r])['loanOffsetAmount'] ?? 'missing', 'R cycle_payouts.loanOffsetAmount');
    $aRow = bn_row('SELECT loanOffsetAmount FROM cycle_payouts WHERE groupId = :g AND uid = :u',
        [':g' => $c->groupId, ':u' => $c->a]);
    bn_assert_true($aRow !== null && $aRow['loanOffsetAmount'] === null, 'A loanOffsetAmount is NULL');

    $list = bn_call('cycle_payouts_list', $c->chair, ['groupId' => $c->groupId], [], 200, 'settled record');
    $byUid = array_column($list['payouts'], null, 'uid');
    bn_assert_same('100000.00', $byUid[$c->r]['payoutAmount'] ?? null, 'settled record gross');
    bn_assert_same($offset, $byUid[$c->r]['loanOffset'] ?? null, 'settled record loan offset');
    bn_assert_same($net, $byUid[$c->r]['netPayout'] ?? null, 'settled record net = gross - offset');
    bn_assert_true(isset($byUid[$c->a]) && array_key_exists('loanOffset', $byUid[$c->a])
        && $byUid[$c->a]['loanOffset'] === null, 'A: loanOffset null in the settled record');
    bn_assert_same('0.00', $byUid[$c->a]['netPayout'] ?? null, 'A net');
    bn_assert_same($offset, $list['summary']['totalLoanOffset'], 'settled total offset');
    bn_assert_same($net, $list['summary']['totalNetPayout'], 'settled total handed over');
    bn_assert_same(true, $list['summary']['balances'], 'settled record still balances');
}

bn_test('exit_resigned_loan_smaller_than_payout_is_cleared_from_it', function () {
    $c = bn_exit_offset_group('50000', bn_day(-10));
    $bal = bn_call('loan_balance', $c->chair, ['loanId' => $c->loan], [], 200, 'R loan balance');
    $penMinor = money_to_minor($bal['penalty']['amountOutstanding']);
    bn_assert_true($penMinor > 0, 'the overdue instalment has accrued a penalty (' . $bal['penalty']['amountOutstanding'] . ')');
    $owedMinor = 5750000 + $penMinor;
    bn_assert_true($owedMinor < 10000000, 'balance is smaller than the 100,000 payout');
    bn_exit_invariant($c, 15000000, 'offset-smaller before settle');

    $p = bn_call('cycle_payout_preview', $c->chair, ['groupId' => $c->groupId], [], 200, 'preview');
    $r = bn_exit_preview_row($p, $c->r);
    bn_assert_same('100000.00', $r['payoutAmount'] ?? null, 'preview gross');
    bn_assert_same(money_from_minor($owedMinor), $r['loanBalance'] ?? null, 'preview loan balance incl. penalty');
    bn_assert_same(money_from_minor($owedMinor), $r['loanOffset'] ?? null, 'preview offset = balance');
    bn_assert_same(money_from_minor(10000000 - $owedMinor), $r['netPayout'] ?? null, 'preview net = gross - balance');
    $rowA = bn_exit_preview_row($p, $c->a) ?? [];
    bn_assert_same(null, array_key_exists('loanBalance', $rowA) ? $rowA['loanBalance'] : 'missing', 'A: no loan balance read');
    bn_assert_same('0.00', $rowA['loanOffset'] ?? null, 'A not offset');
    bn_assert_same(money_from_minor($owedMinor), $p['summary']['totalLoanOffset'], 'preview total offset');
    bn_assert_same(true, $p['summary']['balances'], 'preview balances');

    $s = bn_call('cycle_settle', $c->chair, [], ['groupId' => $c->groupId, 'confirm' => true], 201, 'settle');
    bn_assert_same(money_from_minor($owedMinor), $s['totalLoanOffset'], 'settle total offset');
    bn_assert_same(money_from_minor(10000000 - $owedMinor), $s['totalNetPayout'], 'settle net handed over');

    $row = bn_row('SELECT payoutAmount, payoutEntitled, payoutWithheld, memberStatus, status FROM cycle_payouts '
        . 'WHERE groupId = :g AND uid = :u', [':g' => $c->groupId, ':u' => $c->r]);
    bn_assert_same('100000.00', $row['payoutAmount'], 'payoutAmount stays gross');
    bn_assert_same('100000.00', $row['payoutEntitled'], 'entitled');
    bn_assert_same('0.00', $row['payoutWithheld'], 'offset is not withheld');
    bn_assert_same('settled', $row['status'], 'payout row settled');
    bn_exit_offset_recorded($c, money_from_minor($owedMinor), money_from_minor(10000000 - $owedMinor));

    $loan = bn_row('SELECT status, remainingBalance, amountRepaid, penaltiesCharged FROM loans WHERE loanId = :l',
        [':l' => $c->loan]);
    bn_assert_same('completed', $loan['status'], 'loan cleared');
    bn_assert_same('0.00', $loan['remainingBalance'], 'nothing left on the loan');
    bn_assert_same('57500.00', $loan['amountRepaid'], 'interest + principal repaid');
    bn_assert_same(money_from_minor($penMinor), $loan['penaltiesCharged'], 'penalty recorded on the loan');
    $sched = bn_rows('SELECT status FROM loan_repayment_schedule WHERE loanId = :l', [':l' => $c->loan]);
    bn_assert_same(['paid'], array_values(array_unique(array_column($sched, 'status'))), 'every instalment paid');

    $off = bn_exit_offset_rows($c);
    bn_assert_same(1, count($off), 'one approved offset repayment');
    bn_assert_same(money_from_minor($owedMinor), $off[0]['amount'], 'offset amount');
    bn_assert_same(money_from_minor($penMinor), $off[0]['penaltyPortion'], 'penalty taken first');
    bn_assert_same('7500.00', $off[0]['interestPortion'], 'then interest');
    bn_assert_same('50000.00', $off[0]['principalPortion'], 'then principal');
    bn_assert_same(null, $off[0]['paymentMethod'], 'no cash method on an offset');
    $ps = bn_rows('SELECT amountPaid, status, paymentId FROM penalty_settlements WHERE loanId = :l', [':l' => $c->loan]);
    bn_assert_same(1, count($ps), 'one penalty settlement keyed by loanId');
    bn_assert_same(money_from_minor($penMinor), $ps[0]['amountPaid'], 'penalty settled');
    bn_assert_same('paid', $ps[0]['status'], 'penalty fully settled');
    bn_assert_same(null, $ps[0]['paymentId'], 'loan penalty has no contribution paymentId');

    // Cash: 150,000 + offset in - 100,000 gross out = 50,000 + offset.
    bn_exit_invariant($c, 5000000 + $owedMinor, 'offset-smaller after settle');
    bn_call('cycle_settle', $c->chair, [], ['groupId' => $c->groupId, 'confirm' => true], 409, 'second settle');
    bn_assert_same(1, count(bn_exit_offset_rows($c)), 'still one offset row');
    bn_exit_invariant($c, 5000000 + $owedMinor, 'offset-smaller after the refused second settle');
});

bn_test('exit_resigned_loan_larger_than_payout_keeps_the_rest', function () {
    $c = bn_exit_offset_group('150000', null);
    bn_exit_invariant($c, 5000000, 'offset-larger before settle');

    // A repayment awaiting approval blocks the settle (it would be charged twice).
    // C2: the chair's record would count at once; the pending one is the borrower's own.
    $pend = bn_call('record_repayment', $c->r, [], ['loanId' => $c->loan, 'amount' => '1000.00',
        'paymentMethod' => 'cash'], 201, 'pending repayment');
    $p = bn_call('cycle_payout_preview', $c->chair, ['groupId' => $c->groupId], [], 200, 'preview with pending');
    bn_assert_same(true, bn_exit_preview_row($p, $c->r)['loanRepaymentPending'] ?? null, 'preview flags the pending repayment');
    bn_call('cycle_settle', $c->chair, [], ['groupId' => $c->groupId, 'confirm' => true], 409, 'settle refused while pending');
    bn_assert_same(0, count(bn_rows('SELECT payoutId FROM cycle_payouts WHERE groupId = :g', [':g' => $c->groupId])),
        'nothing written by the refused settle');
    bn_call('reject_repayment', $c->chair, [], ['paymentId' => $pend['payment']['paymentId'],
        'rejectionReason' => '[TEST] not received'], 200, 'reject pending');

    $p = bn_call('cycle_payout_preview', $c->chair, ['groupId' => $c->groupId], [], 200, 'preview');
    $r = bn_exit_preview_row($p, $c->r);
    bn_assert_same('100000.00', $r['payoutAmount'] ?? null, 'preview gross');
    bn_assert_same('172500.00', $r['loanBalance'] ?? null, 'preview loan balance');
    bn_assert_same('100000.00', $r['loanOffset'] ?? null, 'whole payout offset');
    bn_assert_same('0.00', $r['netPayout'] ?? null, 'nothing handed over');
    bn_assert_same(false, $r['loanRepaymentPending'] ?? null, 'no pending repayment');

    $s = bn_call('cycle_settle', $c->chair, [], ['groupId' => $c->groupId, 'confirm' => true], 201, 'settle');
    bn_assert_same('100000.00', $s['totalLoanOffset'], 'settle total offset');
    bn_assert_same('0.00', $s['totalNetPayout'], 'settle net');

    $loan = bn_row('SELECT status, remainingBalance, amountRepaid FROM loans WHERE loanId = :l', [':l' => $c->loan]);
    bn_assert_same('approved', $loan['status'], 'loan stays open');
    bn_assert_same('72500.00', $loan['remainingBalance'], 'shortfall stays on the loan');
    bn_assert_same('100000.00', $loan['amountRepaid'], 'repaid by the offset');
    $off = bn_exit_offset_rows($c);
    bn_assert_same(1, count($off), 'one approved offset repayment');
    bn_assert_same('100000.00', $off[0]['amount'], 'offset = payout');
    bn_assert_same('22500.00', $off[0]['interestPortion'], 'interest first');
    bn_assert_same('77500.00', $off[0]['principalPortion'], 'then principal');
    bn_assert_same('100000.00', bn_row('SELECT payoutAmount FROM cycle_payouts WHERE groupId = :g AND uid = :u',
        [':g' => $c->groupId, ':u' => $c->r])['payoutAmount'], 'payoutAmount stays gross');
    bn_exit_offset_recorded($c, '100000.00', '0.00');

    bn_exit_invariant($c, 5000000, 'offset-larger after settle');
    bn_call('cycle_settle', $c->chair, [], ['groupId' => $c->groupId, 'confirm' => true], 409, 'second settle');
    bn_assert_same(1, count(bn_exit_offset_rows($c)), 'still one offset row');
    bn_assert_same('72500.00', bn_row('SELECT remainingBalance FROM loans WHERE loanId = :l', [':l' => $c->loan])['remainingBalance'],
        'second settle took nothing more');
});
