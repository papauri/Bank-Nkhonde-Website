<?php
/**
 * SIMPLIFY_PLAN C14: statement.get summary / monthly / ifCycleEndedToday
 * (api/handlers/statement.php) on the TEST DB.
 *
 * Reuses ShareOutTest.php's fixture helpers (bn_so_group, bn_so_pay, bn_so_loan,
 * bn_so_three_months, bn_so_contribution_penalty): run.php requires every
 * tests/db/*Test.php in sorted order before any test runs, and "ShareOut" sorts
 * before "Statement".
 *
 * Group "Statement": chair (senior_admin), admin, M1 borrower, M2 saver; the
 * cycle started 120 days ago. Everyone pays seed 100,000 (today). M1 also pays
 * 3 x 10,000 monthly (advance), a 5,000 service fee, a 2,000 contribution late
 * fee; borrows 50,000 (1 month, 15%) and repays 57,500, then borrows 30,000
 * (open). M2 has one extra 10,000 monthly contribution dated 60 days ago (a
 * second month in `monthly`).
 *   M1 summary: contributed 130,000 (seed + monthly; the fee is NOT savings),
 *   serviceFeesPaid 5,000, borrowed 80,000, repaid 57,500, lateFeesPaid 2,000.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require_once __DIR__ . '/../lib/scenario.php';

$bnSt = new stdClass();

/** An approved payment with an explicit date (a second month), scoped to a test group. */
function bn_st_dated_payment(string $groupId, string $uid, string $type, string $amount, string $at, string $by): void
{
    bn_assert_test_group($groupId);
    $d = new DateTimeImmutable($at);
    bn_pdo()->prepare(
        'INSERT INTO payments (paymentId, paymentType, groupId, year, uid, totalAmount, amountPaid, arrears, '
        . 'approvalStatus, dueDate, paidAt, approvedAt, approvedBy, paymentMethod, month, createdAt, updatedAt) '
        . "VALUES (:id, :type, :g, :y, :u, :t, :p, '0.00', 'approved', :due, :paidAt, :approvedAt, :by, 'cash', "
        . ':month, NOW(), NOW())'
    )->execute([
        ':id' => bin2hex(random_bytes(16)), ':type' => $type, ':g' => $groupId, ':y' => (int) $d->format('Y'),
        ':u' => $uid, ':t' => $amount, ':p' => $amount, ':due' => $at, ':paidAt' => $at, ':approvedAt' => $at,
        ':by' => $by, ':month' => PAYMENT_MONTHS[(int) $d->format('n') - 1],
    ]);
}

function bn_st_ctx(stdClass $c): stdClass
{
    if (isset($c->groupId)) {
        return $c;
    }
    $g = bn_so_group('Statement', [
        'cycleDurationStartDate' => bn_day(-120),
        'monthlyContributionAmount' => '10000.00',
        'monthlyContributionRequired' => 1,
        'monthlyContributionDayOfMonth' => null,
        'serviceFeeAmount' => '5000.00',
        'serviceFeeRequired' => 1,
        'serviceFeeDueDate' => bn_day(30),
    ]);
    foreach (get_object_vars($g) as $k => $v) {
        $c->$k = $v;
    }
    $c->admin = bn_fixture_member($c->groupId, 'admin', 'St admin');
    $c->m1 = bn_fixture_member($c->groupId, 'member', 'St M1 borrower');
    $c->m2 = bn_fixture_member($c->groupId, 'member', 'St M2 saver');
    foreach ([$c->chair, $c->admin, $c->m1, $c->m2] as $uid) {
        $seed = bn_so_pay($c, $uid, 'seed_money', '100000.00');
        if ($uid === $c->m1) {
            $c->m1Seed = $seed;
        }
    }
    bn_so_three_months($c, $c->m1, '10000.00');
    bn_so_pay($c, $c->m1, 'service_fee', '5000.00');
    bn_so_contribution_penalty($c, $c->m1, $c->m1Seed, '2000.00');
    bn_so_loan($c, $c->m1, '50000', ['57500.00']);
    $c->openLoan = bn_so_loan($c, $c->m1, '30000', []);
    bn_st_dated_payment($c->groupId, $c->m2, 'monthly_contribution', '10000.00',
        (new DateTimeImmutable('today'))->modify('-60 day')->format('Y-m-d 10:00:00'), $c->chair);
    return $c;
}

function bn_st_get(string $groupId, string $uid, array $get = [], int $expect = 200, string $label = 'statement.get'): array
{
    return bn_call('get_statement', $uid, array_merge(['groupId' => $groupId], $get), [], $expect, $label);
}

/** (a) the summary is exactly the typed ledger lines; monthly adds up to it. */
function bn_st_assert_reconciles(array $s, string $who): void
{
    $saved = 0;
    $fees = 0;
    foreach ($s['contributions']['lines'] as $line) {
        if ($line['type'] === 'service_fee') {
            $fees += $line['amountMinor'];
        } else {
            $saved += $line['amountMinor'];
        }
    }
    $sum = $s['summary'];
    bn_assert_same($saved, $sum['contributedMinor'], "{$who}: contributed = seed + monthly lines");
    bn_assert_same(money_from_minor($saved), $sum['contributed'], "{$who}: contributed string");
    bn_assert_same($fees, $sum['serviceFeesPaidMinor'], "{$who}: service fees = service_fee lines");
    bn_assert_same($s['loanAccount']['totalDisbursedMinor'], $sum['borrowedMinor'], "{$who}: borrowed = disbursed");
    bn_assert_same($s['loanAccount']['totalRepaidMinor'], $sum['repaidMinor'], "{$who}: repaid = repaid");
    bn_assert_same($s['penalties']['totalChargedMinor'], $sum['lateFeesPaidMinor'], "{$who}: late fees = penalties charged");

    $mc = 0;
    $mb = 0;
    $mr = 0;
    $prev = '';
    foreach ($s['monthly'] as $m) {
        bn_assert_true(preg_match('/^\d{4}-\d{2}$/', $m['month']) === 1, "{$who}: month format {$m['month']}");
        bn_assert_true(strcmp($prev, $m['month']) < 0, "{$who}: months ascending and unique");
        bn_assert_true($m['contributedMinor'] + $m['borrowedMinor'] + $m['repaidMinor'] > 0, "{$who}: no empty month");
        bn_assert_same(money_from_minor($m['contributedMinor']), $m['contributed'], "{$who}: month string");
        $prev = $m['month'];
        $mc += $m['contributedMinor'];
        $mb += $m['borrowedMinor'];
        $mr += $m['repaidMinor'];
    }
    bn_assert_same($sum['contributedMinor'], $mc, "{$who}: monthly contributed sums to the summary");
    bn_assert_same($sum['borrowedMinor'], $mb, "{$who}: monthly borrowed sums to the summary");
    bn_assert_same($sum['repaidMinor'], $mr, "{$who}: monthly repaid sums to the summary");
}

bn_test('statement_a_summary_and_monthly_reconcile_to_the_ledgers', function () use ($bnSt) {
    $c = bn_st_ctx($bnSt);
    $s = bn_st_get($c->groupId, $c->m1);
    bn_st_assert_reconciles($s, 'M1');
    $sum = $s['summary'];
    bn_assert_same('130000.00', $sum['contributed'], 'M1 contributed: seed + 3 monthly, not the fee');
    bn_assert_same('5000.00', $sum['serviceFeesPaid'], 'M1 service fee kept apart');
    bn_assert_same('80000.00', $sum['borrowed'], 'M1 borrowed 50,000 + 30,000');
    bn_assert_same('57500.00', $sum['repaid'], 'M1 repaid (principal + interest)');
    bn_assert_same('2000.00', $sum['lateFeesPaid'], 'M1 late fee');
    // disbursedAmount is stored as 0.00 (never written): the ledger falls back to the approved amount.
    foreach ($s['loanAccount']['lines'] as $line) {
        bn_assert_true($line['amountMinor'] > 0, 'no 0.00 disbursement or repayment line');
        bn_assert_true($line['runningOutstandingMinor'] >= 0, 'running loan principal never negative');
    }
    bn_assert_same('30000.00', $s['loanAccount']['outstanding'], 'M1 principal still out: the open 30,000');

    $s2 = bn_st_get($c->groupId, $c->m2);
    bn_st_assert_reconciles($s2, 'M2');
    bn_assert_same('110000.00', $s2['summary']['contributed'], 'M2 contributed');
    bn_assert_same(2, count($s2['monthly']), 'M2: two months (60 days ago, today)');
    bn_assert_same('10000.00', $s2['monthly'][0]['contributed'], 'M2 older month first');
    bn_assert_same('0.00', $s2['summary']['borrowed'], 'M2 borrowed nothing');

    // The year filter flows through: the summary still equals the filtered lines.
    $year = (int) date('Y');
    $sy = bn_st_get($c->groupId, $c->m2, ['year' => (string) $year]);
    bn_st_assert_reconciles($sy, 'M2 ' . $year);
});

bn_test('statement_b_if_cycle_ended_today_equals_cycle_pool', function () use ($bnSt) {
    $c = bn_st_ctx($bnSt);
    foreach ([$c->m1, $c->m2, $c->admin] as $uid) {
        $s = bn_st_get($c->groupId, $uid);
        $pool = bn_call('cycle_pool', $uid, ['groupId' => $c->groupId], [], 200, 'pool');
        $line = $s['ifCycleEndedToday'];
        $me = $pool['me'];
        bn_assert_same(true, $line['available'], 'available');
        bn_assert_same(false, $line['settled'], 'live, not settled');
        bn_assert_same($me['wouldReceive'], $line['takeHome'], 'takeHome = cycle.pool wouldReceive');
        foreach (['savings', 'savingsBack', 'interestShare', 'penaltyShare', 'grossPayout', 'outstandingLoan',
                     'loanCleared', 'loanShortfall'] as $k) {
            bn_assert_same($me[$k], $line[$k], "{$k} = cycle.pool");
        }
        bn_assert_same(money_from_minor(money_to_minor($me['interestShare']) + money_to_minor($me['penaltyShare'])),
            $line['profitShare'], 'profitShare = interest + penalty share');
        bn_assert_true(!array_key_exists('pool', $line), 'no pool totals in the statement');
        $json = json_encode($line);
        foreach ([$c->chair, $c->admin, $c->m1, $c->m2] as $other) {
            bn_assert_true(strpos($json, $other) === false, 'no member uid in the line');
        }
    }
    $s = bn_st_get($c->groupId, $c->m1);
    bn_assert_same('34500.00', $s['ifCycleEndedToday']['outstandingLoan'], 'M1 open loan cleared in full');
});

bn_test('statement_c_hidden_from_members_when_the_pool_is_hidden', function () use ($bnSt) {
    $c = bn_st_ctx($bnSt);
    bn_rules($c->groupId, ['showDividendPool' => 0]);
    try {
        $s = bn_st_get($c->groupId, $c->m2);
        bn_assert_same(['hidden' => true], $s['ifCycleEndedToday'], 'member: hidden, nothing else');
        bn_assert_same('110000.00', $s['summary']['contributed'], 'the rest of the statement still loads');
        $a = bn_st_get($c->groupId, $c->admin, ['uid' => $c->m2]);
        bn_assert_same(true, $a['ifCycleEndedToday']['available'], 'admin still sees it');
        $own = bn_st_get($c->groupId, $c->admin);
        bn_assert_same(true, $own['ifCycleEndedToday']['available'], 'admin own line still shown');
    } finally {
        bn_rules($c->groupId, ['showDividendPool' => 1]);
    }
});

bn_test('statement_d_admin_uid_override_and_member_403', function () use ($bnSt) {
    $c = bn_st_ctx($bnSt);
    $own = bn_st_get($c->groupId, $c->m1);
    $byAdmin = bn_st_get($c->groupId, $c->admin, ['uid' => $c->m1]);
    bn_assert_same($own['summary'], $byAdmin['summary'], 'admin ?uid= gets M1 summary');
    bn_assert_same($own['monthly'], $byAdmin['monthly'], 'admin ?uid= gets M1 monthly');
    bn_assert_same($own['ifCycleEndedToday'], $byAdmin['ifCycleEndedToday'], 'admin ?uid= gets M1 line');
    bn_st_get($c->groupId, $c->m2, ['uid' => $c->m1], 403, 'member asks for another member');
    bn_st_get($c->groupId, bn_fixture_user('St stranger'), [], 403, 'non-member');
});

bn_test('statement_e_loan_owed_equals_the_loan_balance_card', function () use ($bnSt) {
    $c = bn_st_ctx($bnSt);
    $tr = bn_call('group_loan_transparency', $c->m1, ['groupId' => $c->groupId], [], 200, 'loans.transparency');
    $rows = [];
    foreach ($tr['members'] as $m) {
        $rows[$m['uid']] = $m;
    }
    foreach ([$c->m1, $c->m2] as $uid) {
        $s = bn_st_get($c->groupId, $uid);
        bn_assert_same($rows[$uid]['outstanding'], $s['summary']['loanOwed'], 'loanOwed = card source');
    }
    $s = bn_st_get($c->groupId, $c->m1);
    bn_assert_same('34500.00', $s['summary']['loanOwed'], 'M1 owes the open loan with its interest');
    // Not year-filtered: a year with no lines still shows today's balance.
    $old = bn_st_get($c->groupId, $c->m1, ['year' => '2001']);
    bn_assert_same('34500.00', $old['summary']['loanOwed'], 'loanOwed is all time');
    bn_assert_same('0.00', $old['summary']['borrowed'], 'borrowed follows the year');
    echo '    [defs] M1 loanOwed=' . $s['summary']['loanOwed']
        . ' transparency.outstanding=' . $rows[$c->m1]['outstanding']
        . ' loanAccount.outstanding=' . $s['loanAccount']['outstanding']
        . ' cycle.outstandingLoan=' . $s['ifCycleEndedToday']['outstandingLoan'] . "\n";
});

bn_test('statement_f_no_cycle_or_unpriceable_share_out_still_200', function () {
    // No cycle start set.
    $c = bn_so_group('Statement no cycle', ['cycleDurationStartDate' => null]);
    $c->m1 = bn_fixture_member($c->groupId, 'member', 'St NC M1');
    bn_so_pay($c, $c->m1, 'seed_money', '100000.00');
    $s = bn_st_get($c->groupId, $c->m1, [], 200, 'statement with no cycle');
    bn_assert_same(false, $s['ifCycleEndedToday']['available'], 'no cycle: not available');
    bn_assert_true(strpos($s['ifCycleEndedToday']['reason'], 'cycle dates') !== false, 'no cycle: plain reason');
    bn_assert_same('100000.00', $s['summary']['contributed'], 'no cycle: the summary still loads');

    // A share-out that cannot be computed (an open loan the penalty engine cannot price).
    $d = bn_so_group('Statement unpriceable', []);
    $d->m1 = bn_fixture_member($d->groupId, 'member', 'St UP M1');
    bn_so_pay($d, $d->m1, 'seed_money', '100000.00');
    bn_so_loan($d, $d->m1, '50000', []);
    bn_rules($d->groupId, ['loanPenaltyDailyAmount' => null]);
    $pool = call_handler('cycle_pool', $d->m1, ['groupId' => $d->groupId]);
    bn_assert_true($pool[0] >= 500, 'cycle.pool cannot compute it either (' . $pool[0] . ')');
    $s = bn_st_get($d->groupId, $d->m1, [], 200, 'statement with an unpriceable loan');
    bn_assert_same(false, $s['ifCycleEndedToday']['available'], 'unpriceable: not available');
    bn_assert_true(strpos($s['ifCycleEndedToday']['reason'], 'loanPenalty') === false, 'no internal detail shown');
    bn_assert_same('50000.00', $s['summary']['borrowed'], 'unpriceable: the summary still loads');
});

bn_test('statement_settled_cycle_shows_what_was_paid', function () {
    $c = bn_so_group('Statement settled', ['shareOutInterestMethod' => 'refund_to_payer']);
    $c->m1 = bn_fixture_member($c->groupId, 'member', 'St S M1');
    $c->m2 = bn_fixture_member($c->groupId, 'member', 'St S M2');
    foreach ([$c->m1, $c->m2] as $uid) {
        bn_so_pay($c, $uid, 'seed_money', '100000.00');
    }
    bn_so_loan($c, $c->m1, '50000', []);
    bn_call('cycle_settle', $c->chair, [], ['groupId' => $c->groupId, 'confirm' => true], 201, 'settle');
    $pool = bn_call('cycle_pool', $c->m1, ['groupId' => $c->groupId], [], 200, 'pool after settle');
    $line = bn_st_get($c->groupId, $c->m1)['ifCycleEndedToday'];
    bn_assert_same(true, $line['settled'], 'settled');
    bn_assert_same($pool['me']['netPaid'], $line['takeHome'], 'takeHome = netPaid');
    bn_assert_same('50000.00', $line['takeHome'], '107,500 - 57,500');
    bn_assert_same($pool['me']['grossPayout'], $line['grossPayout'], 'gross = stored');
    bn_assert_same(null, $line['outstandingLoan'], 'no live loan figure after settle');
});
