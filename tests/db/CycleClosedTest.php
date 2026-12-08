<?php
/**
 * SIMPLIFY_PLAN C2c (owner decision 2026-12-08, binding): once a cycle is
 * shared out, its unpaid / part-paid contributions are CLOSED - no longer
 * owed, no more late fees, never block a loan; history shows them as
 * "Not paid - cycle closed". Obligations of the CURRENT cycle are unchanged.
 * "Closed" is derived on read (payment_obligation_closed); no payment row is
 * changed.
 *
 * Date-robust: the months are relative to today. With B = the 1st of this
 * month, due day 1, 5,000.00 a month, fixed late fee 100.00/day, grace 0:
 *   - B-3 months: closed, unpaid by both members
 *   - B-2 months: closed, m1 part-paid 2,500 of 5,000 (paid inside the window)
 *   - B-1 month and this month: the current cycle, m1 paid both in full,
 *     m2 paid nothing (B-1 is late with a late fee).
 * The settled share-out window is [1st of B-3, last day of B-2]. Skipped in
 * January-March, when B-3 falls in the previous calendar year.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require_once __DIR__ . '/../lib/scenario.php';

$bnCc = new stdClass();

function bn_cc_month(DateTimeImmutable $d): string
{
    return $d->format('F');
}

/**
 * Fixtures stamp joinedAt = NOW(); a share-out closes only what was owed by a
 * member who was in the group during its window (joinedAt <= window end), so
 * the members of the settled cycle are dated back to when they joined.
 */
function bn_cc_set_joined(string $groupId, array $uids, string $joinedAt): void
{
    bn_assert_test_group($groupId);
    foreach ($uids as $uid) {
        bn_pdo()->prepare('UPDATE members SET joinedAt = :j WHERE groupId = :g AND uid = :u')
            ->execute([':j' => $joinedAt, ':g' => $groupId, ':u' => $uid]);
    }
}

function bn_cc_ctx(stdClass $c): stdClass
{
    if (isset($c->groupId)) {
        return $c;
    }
    $base = new DateTimeImmutable('first day of this month');
    $c->year = (int) $base->format('Y');
    $c->unpaidMonth = bn_cc_month($base->modify('-3 months'));
    $c->partMonth = bn_cc_month($base->modify('-2 months'));
    $c->prevMonth = bn_cc_month($base->modify('-1 month'));
    $c->thisMonth = bn_cc_month($base);
    $c->windowStart = $base->modify('-3 months')->format('Y-m-d 00:00:00');
    $c->windowEnd = $base->modify('-1 month')->modify('-1 day')->format('Y-m-d 00:00:00');
    $c->paidInWindow = $base->modify('-2 months')->modify('+3 days')->format('Y-m-d 00:00:00');

    $c->chair = bn_fixture_user('C2c chair');
    $c->groupId = bn_fixture_group($c->chair, 'C2c closed at share-out');
    bn_rules($c->groupId, [
        'seedMoneyAmount' => '0.00',
        'seedMoneyRequired' => 0,
        'serviceFeeRequired' => 0,
        'monthlyContributionAmount' => '5000.00',
        'monthlyContributionRequired' => 1,
        'monthlyContributionAllowPartialPayment' => 1,
        'monthlyContributionDayOfMonth' => 1,
        'cycleDurationStartDate' => $c->windowStart,
        'cycleDurationEndDate' => null,
        'cycleDurationMonths' => 0,
        'contributionPenaltyEnabled' => 1,
        'contributionPenaltyType' => 'fixed',
        'contributionPenaltyPeriod' => 'day',
        'contributionPenaltyDailyAmount' => '100.00',
        'contributionPenaltyGracePeriodDays' => 0,
        // The loan gate ON, so "never blocks a loan" is a real check.
        'requireArrearsClearedBeforeLoan' => 1,
        'requirePenaltiesClearedBeforeLoan' => 1,
        'loanInterestRateMonth1' => '15.00',
        'loanInterestRateMonth2' => '15.00',
        'loanInterestRateMonth3' => '15.00',
        'loanInterestCalculationMethod' => 'reduced_balance',
        'loanRulesMaxLoanAmount' => '1000000.00',
        'loanRulesMinRepaymentMonths' => 1,
        'loanRulesMaxRepaymentMonths' => 3,
        'loanRulesMaxActiveLoansByMember' => 5,
        'loanTermBandEnabled' => 0,
        'loanRepaymentDayOfMonth' => null,
        'loanMaxSavingsMultiple' => null,
        'guarantorsRequired' => 0,
    ]);
    $c->m1 = bn_fixture_member($c->groupId, 'member', 'C2c part-paid member');
    $c->m2 = bn_fixture_member($c->groupId, 'member', 'C2c unpaid member');
    $c->m3 = bn_fixture_member($c->groupId, 'member', 'C2c fully paid member');

    // m1: 2,500 of the B-2 month, paid inside the window; B-1 and this month in full.
    foreach ([[$c->partMonth, '2500.00'], [$c->prevMonth, '5000.00'], [$c->thisMonth, '5000.00']] as [$month, $amount]) {
        bn_call('record_payment', $c->chair, [], [
            'groupId' => $c->groupId, 'targetUid' => $c->m1, 'paymentType' => 'monthly_contribution',
            'month' => $month, 'year' => $c->year, 'paymentMethod' => 'cash', 'amount' => $amount,
        ], 201, 'm1 pays ' . $month);
    }
    // m3: the B-2 month paid IN FULL inside the window; B-1 and this month too.
    foreach ([$c->partMonth, $c->prevMonth, $c->thisMonth] as $month) {
        bn_call('record_payment', $c->chair, [], [
            'groupId' => $c->groupId, 'targetUid' => $c->m3, 'paymentType' => 'monthly_contribution',
            'month' => $month, 'year' => $c->year, 'paymentMethod' => 'cash', 'amount' => '5000.00',
        ], 201, 'm3 pays ' . $month);
    }
    bn_assert_test_group($c->groupId);
    // Everyone (the chair too) was a member for the whole settled cycle.
    bn_cc_set_joined($c->groupId, [$c->chair, $c->m1, $c->m2, $c->m3], $c->windowStart);
    foreach ([$c->m1, $c->m3] as $uid) {
        bn_pdo()->prepare(
            "UPDATE payments SET paidAt = :d WHERE groupId = :g AND uid = :u AND paymentType = 'monthly_contribution' "
            . 'AND year = :y AND month = :m'
        )->execute([':d' => $c->paidInWindow, ':g' => $c->groupId, ':u' => $uid, ':y' => $c->year, ':m' => $c->partMonth]);
    }

    // BEFORE the share-out: the part-paid month is owed and blocks the flag.
    $c->flagsBefore = payment_recompute_member_flags(getDbConnection(), $c->groupId, $c->m1,
        payment_fetch_rules(getDbConnection(), $c->groupId));
    $c->oblBefore = bn_cc_obligations($c, $c->m1);

    // The share-out of [B-3 .. end of B-2] is settled (one row per member).
    foreach ([$c->m1, $c->m2, $c->m3] as $uid) {
        bn_pdo()->prepare(
            'INSERT INTO cycle_payouts (groupId, uid, cycleStartDate, cycleEndDate, status, settledBy, settledAt, '
            . "createdAt, updatedAt) VALUES (:g, :u, :s, :e, 'settled', :u2, NOW(), NOW(), NOW())"
        )->execute([':g' => $c->groupId, ':u' => $uid, ':s' => $c->windowStart, ':e' => $c->windowEnd, ':u2' => $c->chair]);
    }
    return $c;
}

function bn_cc_skip_early_year(): void
{
    if ((int) date('n') <= 3) {
        bn_skip('January-March: the closed months would fall in the previous calendar year');
    }
}

function bn_cc_obligations(stdClass $c, string $uid): array
{
    return bn_call('my_obligations', $c->chair, ['groupId' => $c->groupId, 'uid' => $uid, 'year' => (string) $c->year],
        [], 200, 'obligations');
}

function bn_cc_month_row(array $ob, string $month): array
{
    foreach ($ob['monthlyContributions']['months'] as $m) {
        if ($m['month'] === $month) {
            return $m;
        }
    }
    throw new BnAssertFail('month ' . $month . ' missing from obligations');
}

function bn_cc_find(array $rows, string $uid): ?array
{
    foreach ($rows as $row) {
        if ((string) $row['uid'] === $uid) {
            return $row;
        }
    }
    return null;
}

bn_test('c2c_before_share_out_the_part_paid_month_was_owed', function () use ($bnCc) {
    bn_cc_skip_early_year();
    $c = bn_cc_ctx($bnCc);
    // Control: the same data before the settled row really was owed.
    bn_assert_same(0, $c->flagsBefore['eligibleForLoan'], 'before: eligibleForLoan 0');
    bn_assert_same(true, bn_cc_month_row($c->oblBefore, $c->partMonth)['counts'], 'before: part-paid month owed');
    bn_assert_same('7500.00', $c->oblBefore['summary']['overdue'], 'before: 5,000 unpaid + 2,500 rest overdue');
    bn_assert_true(money_to_minor($c->oblBefore['summary']['penaltyAccrued']) > 0, 'before: late fees accrue');
});

bn_test('c2c_closed_part_paid_and_unpaid_months_are_not_owed', function () use ($bnCc) {
    bn_cc_skip_early_year();
    $c = bn_cc_ctx($bnCc);
    $ob = bn_cc_obligations($c, $c->m1);
    foreach ([$c->unpaidMonth, $c->partMonth] as $month) {
        $m = bn_cc_month_row($ob, $month);
        bn_assert_same(
            [true, false, false, false, '0.00', '0.00', 'Not paid - cycle closed'],
            [$m['closed'], $m['counts'], $m['inCycle'], $m['overdue'], $m['arrears'],
                $m['penalty']['amountOutstanding'], $m['statusLabel']],
            $month . ' closed: not owed, no late fee, history label'
        );
    }
    bn_assert_same('2500.00', bn_cc_month_row($ob, $c->partMonth)['amountPaid'], 'the 2,500 paid is still shown');
    bn_assert_same(
        ['0.00', '0.00', '0.00', '0.00'],
        [$ob['summary']['arrears'], $ob['summary']['overdue'], $ob['summary']['penaltyAccrued'], $ob['summary']['totalOwed']],
        'm1 owes nothing'
    );
    bn_assert_same('12500.00', $ob['summary']['contributed'], 'money paid still counts: 2,500 + 5,000 + 5,000');
    bn_assert_same(false, bn_cc_month_row($ob, $c->prevMonth)['closed'], 'current-cycle month is not closed');
});

bn_test('c2c_closed_months_do_not_block_the_loan_gate_or_the_flags', function () use ($bnCc) {
    bn_cc_skip_early_year();
    $c = bn_cc_ctx($bnCc);
    $e = bn_call('loan_eligibility_endpoint', $c->m1, ['groupId' => $c->groupId], [], 200, 'm1 eligibility');
    bn_assert_same(['0.00', '0.00', true, []], [$e['arrears'], $e['penalties'], $e['eligible'], $e['reasons']],
        'gate ON: closed months never block');
    $flags = payment_recompute_member_flags(getDbConnection(), $c->groupId, $c->m1,
        payment_fetch_rules(getDbConnection(), $c->groupId));
    bn_assert_same(['seedMoneyPaid' => 1, 'monthlyContributionsCurrent' => 1, 'eligibleForLoan' => 1], $flags,
        'flags follow the real gate: nothing else owed -> eligible');
    $row = bn_row('SELECT eligibleForLoan FROM members WHERE groupId = :g AND uid = :u', [':g' => $c->groupId, ':u' => $c->m1]);
    bn_assert_same(1, (int) $row['eligibleForLoan'], 'stored flag written');
    // The payment row itself is not changed: closed is derived.
    $p = bn_row("SELECT amountPaid, arrears, approvalStatus FROM payments WHERE groupId = :g AND uid = :u AND month = :m AND year = :y",
        [':g' => $c->groupId, ':u' => $c->m1, ':m' => $c->partMonth, ':y' => $c->year]);
    bn_assert_same(['2500.00', '2500.00', 'approved'], [$p['amountPaid'], $p['arrears'], $p['approvalStatus']],
        'row untouched');
});

bn_test('c2c_current_cycle_obligation_still_owed_with_its_late_fee', function () use ($bnCc) {
    bn_cc_skip_early_year();
    $c = bn_cc_ctx($bnCc);
    $ob = bn_cc_obligations($c, $c->m2);
    $prev = bn_cc_month_row($ob, $c->prevMonth);
    bn_assert_same([false, true, true, '5000.00', null], [$prev['closed'], $prev['counts'], $prev['overdue'],
        $prev['arrears'], $prev['statusLabel']], 'B-1 month of the current cycle is owed and late');
    bn_assert_true(money_to_minor($prev['penalty']['amountOutstanding']) > 0, 'B-1 month accrues its late fee');
    foreach ([$c->unpaidMonth, $c->partMonth] as $month) {
        $m = bn_cc_month_row($ob, $month);
        bn_assert_same([true, false, '0.00'], [$m['closed'], $m['counts'], $m['penalty']['amountOutstanding']],
            'entirely unpaid month of the settled cycle is closed: ' . $month);
    }
    $thisLate = (int) date('j') > 1;
    $expectedOverdue = money_from_minor(500000 * ($thisLate ? 2 : 1));
    bn_assert_same($expectedOverdue, $ob['summary']['overdue'], 'm2 overdue = current-cycle months only');
    bn_assert_same('10000.00', $ob['summary']['arrears'], 'm2 owes the two current-cycle months only');

    $e = bn_call('loan_eligibility_endpoint', $c->m2, ['groupId' => $c->groupId], [], 200, 'm2 eligibility');
    bn_assert_same([false, $expectedOverdue], [$e['eligible'], $e['arrears']], 'm2 still blocked by the current cycle');
});

bn_test('c2c_group_figures_agree_and_leave_out_closed_months', function () use ($bnCc) {
    bn_cc_skip_early_year();
    $c = bn_cc_ctx($bnCc);
    $g = ['groupId' => $c->groupId, 'year' => (string) $c->year];
    $ob2 = bn_cc_obligations($c, $c->m2);
    $card = bn_call('group_arrears_summary', $c->chair, $g, [], 200, 'arrears card');
    $drill = bn_call('group_member_breakdown', $c->chair, $g + ['figure' => 'arrears'], [], 200, 'drilldown');
    $comp = bn_call('group_compliance_summary', $c->chair, $g, [], 200, 'compliance');

    // The card is the whole group: every ACTIVE member, the chair included
    // (create_group makes the chair an active senior_admin who paid nothing).
    // It must equal the sum of each member's own obligations, closed months
    // left out of every one of them.
    $overdueMinor = 0;
    $penaltyMinor = 0;
    foreach ([$c->chair, $c->m1, $c->m2, $c->m3] as $uid) {
        $o = bn_cc_obligations($c, $uid);
        $overdueMinor += money_to_minor($o['summary']['overdue']);
        $penaltyMinor += money_to_minor($o['summary']['penaltyAccrued']);
    }
    bn_assert_same(money_from_minor($overdueMinor), $card['arrears'], 'card overdue = sum of every member\'s overdue');
    bn_assert_same(money_from_minor($penaltyMinor), $card['penaltyAccrued'], 'card late fees = sum of every member\'s late fees');
    // Chair and m2 each owe only the current cycle (closed months left out).
    $thisLate = (int) date('j') > 1;
    bn_assert_same(money_from_minor(2 * 500000 * ($thisLate ? 2 : 1)), $card['arrears'],
        'card overdue = chair + m2, current-cycle months only');
    bn_assert_same(null, bn_cc_find($drill['members'], $c->m1), 'm1 is not in the arrears drill-down');
    bn_assert_same(null, bn_cc_find($comp['behind'], $c->m1), 'm1 is not behind in compliance');
    $m2 = bn_cc_find($comp['behind'], $c->m2);
    bn_assert_true($m2 !== null, 'm2 is behind');
    foreach ($m2['items'] as $item) {
        bn_assert_true(!in_array($item['month'] ?? null, [$c->unpaidMonth, $c->partMonth], true),
            'compliance lists no closed month');
    }
    bn_assert_same('10000.00', $m2['owed'], 'm2 owes the two current-cycle months');
});

bn_test('c2c_history_list_export_and_sheet_say_cycle_closed', function () use ($bnCc) {
    bn_cc_skip_early_year();
    $c = bn_cc_ctx($bnCc);
    // payments.list, as the member (own rows only).
    $list = bn_call('list_payments', $c->m1, ['groupId' => $c->groupId, 'year' => (string) $c->year], [], 200, 'm1 list');
    $part = null;
    foreach ($list['payments'] as $p) {
        if ($p['month'] === $c->partMonth) {
            $part = $p;
        }
    }
    bn_assert_true($part !== null, 'part-paid row listed');
    bn_assert_same([true, 'Not paid - cycle closed', '0.00', '0.00', 'approved'],
        [$part['closed'], $part['statusLabel'], $part['arrears'], $part['penalty']['amountOutstanding'], $part['approvalStatus']],
        'history row: closed label, nothing owed, approvalStatus kept');
    bn_assert_same(['0.00', '0.00'], [$list['summary']['arrears'], $list['summary']['penaltyAccrued']], 'm1 list summary owes nothing');

    // Export (payments sheet), member scope.
    $pdo = getDbConnection();
    $sheet = export_rows_payments($pdo, ['groupId' => $c->groupId, 'uid' => $c->m1], []);
    $found = false;
    foreach ($sheet['rows'] as $r) {
        if ($r[3] === $c->partMonth) {
            bn_assert_same([0, 'Not paid - cycle closed'], [$r[6], $r[7]], 'export: arrears 0, status closed');
            $found = true;
        }
    }
    bn_assert_true($found, 'export has the part-paid row');

    // Contribution sheet grid.
    $grid = sheet_contribution_grid($pdo, $c->groupId, $c->year);
    $row = bn_cc_find($grid['rows'], $c->m1);
    $cell = $row['cells'][$c->partMonth];
    bn_assert_same([true, false, 'Not paid - cycle closed'], [$cell['closed'], $cell['counts'], $cell['statusLabel']],
        'sheet cell closed');
    bn_assert_same('0.00', $row['totals']['arrears'], 'sheet: m1 row owes nothing');
    $row2 = bn_cc_find($grid['rows'], $c->m2);
    bn_assert_same('10000.00', $row2['totals']['arrears'], 'sheet: m2 row owes the current cycle only');
});

bn_test('c2c_seed_due_on_the_settled_end_day_is_closed_the_next_day_is_not', function () {
    $chair = bn_fixture_user('C2c seed chair');
    $groupId = bn_fixture_group($chair, 'C2c seed closed');
    $end = bn_day(-30);
    bn_rules($groupId, [
        'seedMoneyAmount' => '1000.00',
        'seedMoneyRequired' => 1,
        'seedMoneyDueDate' => $end,               // edge: due ON the settled end day
        'monthlyContributionAmount' => null,
        'monthlyContributionRequired' => 0,
        'serviceFeeRequired' => 0,
        'cycleDurationStartDate' => bn_day(-90),
        'cycleDurationEndDate' => null,
        'contributionPenaltyEnabled' => 1,
        'contributionPenaltyType' => 'fixed',
        'contributionPenaltyPeriod' => 'day',
        'contributionPenaltyDailyAmount' => '10.00',
        'contributionPenaltyGracePeriodDays' => 0,
    ]);
    $m = bn_fixture_member($groupId, 'member', 'C2c seed member');
    bn_call('record_payment', $chair, [], ['groupId' => $groupId, 'targetUid' => $m, 'paymentType' => 'seed_money',
        'paymentMethod' => 'cash', 'amount' => '400.00'], 201, 'seed 400');
    bn_assert_test_group($groupId);
    bn_pdo()->prepare('UPDATE payments SET paidAt = :d WHERE groupId = :g AND uid = :u')
        ->execute([':d' => bn_day(-40), ':g' => $groupId, ':u' => $m]);
    bn_cc_set_joined($groupId, [$m], bn_day(-90));
    bn_pdo()->prepare(
        'INSERT INTO cycle_payouts (groupId, uid, cycleStartDate, cycleEndDate, status, settledBy, settledAt, '
        . "createdAt, updatedAt) VALUES (:g, :u, :s, :e, 'settled', :u2, NOW(), NOW(), NOW())"
    )->execute([':g' => $groupId, ':u' => $m, ':s' => bn_day(-90), ':e' => $end, ':u2' => $chair]);

    $ob = bn_call('my_obligations', $chair, ['groupId' => $groupId, 'uid' => $m], [], 200, 'seed obligations');
    bn_assert_same([true, '0.00', false, '0.00', 'Not paid - cycle closed'],
        [$ob['seedMoney']['closed'], $ob['seedMoney']['arrears'], $ob['seedMoney']['overdue'],
            $ob['seedMoney']['penalty']['amountOutstanding'], $ob['seedMoney']['statusLabel']],
        'seed due on the end day: closed, no late fee');
    bn_assert_same('0.00', $ob['summary']['totalOwed'], 'nothing owed');
    $flags = payment_recompute_member_flags(getDbConnection(), $groupId, $m, payment_fetch_rules(getDbConnection(), $groupId));
    bn_assert_same([0, 1], [$flags['seedMoneyPaid'], $flags['eligibleForLoan']],
        'seedMoneyPaid stays the truth (0); a closed seed does not block eligibility');

    // Control: due the day AFTER the settled end -> still owed, late fee accrues.
    // The 400 is moved to AFTER the share-out too: money paid inside a settled
    // cycle closes the rest whatever the due day (next test), so the control
    // needs a part-payment of the current cycle.
    bn_rules($groupId, ['seedMoneyDueDate' => bn_day(-29)]);
    bn_pdo()->prepare('UPDATE payments SET paidAt = :d WHERE groupId = :g AND uid = :u')
        ->execute([':d' => bn_day(-20), ':g' => $groupId, ':u' => $m]);
    $ob = bn_call('my_obligations', $chair, ['groupId' => $groupId, 'uid' => $m], [], 200, 'seed obligations after');
    bn_assert_same([false, '600.00', true], [$ob['seedMoney']['closed'], $ob['seedMoney']['arrears'], $ob['seedMoney']['overdue']],
        'seed due after the window: owed');
    bn_assert_true(money_to_minor($ob['seedMoney']['penalty']['amountOutstanding']) > 0, 'its late fee accrues');
    $flags = payment_recompute_member_flags(getDbConnection(), $groupId, $m, payment_fetch_rules(getDbConnection(), $groupId));
    bn_assert_same(0, $flags['eligibleForLoan'], 'open seed blocks eligibility');
});

bn_test('c2c_a_fully_paid_month_of_the_settled_cycle_keeps_its_paid_status', function () use ($bnCc) {
    bn_cc_skip_early_year();
    $c = bn_cc_ctx($bnCc);
    $m = bn_cc_month_row(bn_cc_obligations($c, $c->m3), $c->partMonth);
    bn_assert_same([false, null, true, '5000.00', '0.00'],
        [$m['closed'], $m['statusLabel'], $m['inCycle'], $m['amountPaid'], $m['arrears']],
        'paid month: no closed label, still a cycle month');
    // The stored status of the fully paid row (a cleared obligation is
    // 'completed', a part-paid one 'approved'): history must show exactly it.
    $stored = bn_row("SELECT approvalStatus FROM payments WHERE groupId = :g AND uid = :u "
        . "AND paymentType = 'monthly_contribution' AND month = :m AND year = :y",
        [':g' => $c->groupId, ':u' => $c->m3, ':m' => $c->partMonth, ':y' => $c->year])['approvalStatus'];
    bn_assert_true(in_array($stored, ['approved', 'completed'], true), 'the paid row is a settled row');
    $list = bn_call('list_payments', $c->m3, ['groupId' => $c->groupId, 'year' => (string) $c->year], [], 200, 'm3 list');
    $seen = false;
    foreach ($list['payments'] as $p) {
        if ($p['month'] === $c->partMonth) {
            bn_assert_same([false, null, $stored], [$p['closed'], $p['statusLabel'], $p['approvalStatus']],
                'paid history row keeps its own status');
            $seen = true;
        }
    }
    bn_assert_true($seen, 'the paid row is listed');
    $sheet = export_rows_payments(getDbConnection(), ['groupId' => $c->groupId, 'uid' => $c->m3], []);
    $seen = false;
    foreach ($sheet['rows'] as $r) {
        if ($r[3] === $c->partMonth) {
            bn_assert_same($stored, $r[7], 'export: a paid row keeps its own status');
            $seen = true;
        }
    }
    bn_assert_true($seen, 'the paid row is exported');
});

bn_test('c2c_a_member_who_joined_after_the_share_out_still_owes_its_seed', function () {
    // Seed money has a FIXED group due date. A share-out whose window holds
    // that date closes the seed only for members who were in the group during
    // the window (joinedAt <= window end, inclusive); a later joiner owes it.
    $chair = bn_fixture_user('C2c join chair');
    $groupId = bn_fixture_group($chair, 'C2c joined after share-out');
    $end = bn_day(-30);
    bn_rules($groupId, [
        'seedMoneyAmount' => '1000.00',
        'seedMoneyRequired' => 1,
        'seedMoneyDueDate' => bn_day(-60),       // inside the settled window
        'monthlyContributionAmount' => null,
        'monthlyContributionRequired' => 0,
        'serviceFeeRequired' => 0,
        'cycleDurationStartDate' => bn_day(-90),
        'cycleDurationEndDate' => null,
        'contributionPenaltyEnabled' => 1,
        'contributionPenaltyType' => 'fixed',
        'contributionPenaltyPeriod' => 'day',
        'contributionPenaltyDailyAmount' => '10.00',
        'contributionPenaltyGracePeriodDays' => 0,
    ]);
    $old = bn_fixture_member($groupId, 'member', 'C2c in the cycle');
    $edge = bn_fixture_member($groupId, 'member', 'C2c joined on the end day');
    $late = bn_fixture_member($groupId, 'member', 'C2c joined after');
    bn_assert_test_group($groupId);
    bn_cc_set_joined($groupId, [$chair, $old], bn_day(-90));
    bn_cc_set_joined($groupId, [$edge], $end);                   // edge: ON the end day = in the cycle
    bn_cc_set_joined($groupId, [$late], bn_day(-29));            // the day AFTER the end = not
    foreach ([$chair, $old, $edge, $late] as $uid) {
        bn_pdo()->prepare(
            'INSERT INTO cycle_payouts (groupId, uid, cycleStartDate, cycleEndDate, status, settledBy, settledAt, '
            . "createdAt, updatedAt) VALUES (:g, :u, :s, :e, 'settled', :u2, NOW(), NOW(), NOW())"
        )->execute([':g' => $groupId, ':u' => $uid, ':s' => bn_day(-90), ':e' => $end, ':u2' => $chair]);
    }
    $pdo = getDbConnection();

    foreach (['in the cycle' => $old, 'joined on the end day' => $edge] as $who => $uid) {
        $ob = bn_call('my_obligations', $chair, ['groupId' => $groupId, 'uid' => $uid], [], 200, 'seed ' . $who);
        bn_assert_same([true, '0.00', false, '0.00'],
            [$ob['seedMoney']['closed'], $ob['seedMoney']['arrears'], $ob['seedMoney']['overdue'],
                $ob['seedMoney']['penalty']['amountOutstanding']],
            'member ' . $who . ': seed closed by the share-out');
        $flags = payment_recompute_member_flags($pdo, $groupId, $uid, payment_fetch_rules($pdo, $groupId));
        bn_assert_same(1, $flags['eligibleForLoan'], 'member ' . $who . ': not blocked');
    }

    // Joined after the window: the seed is still owed, late, with its late fee.
    $ob = bn_call('my_obligations', $chair, ['groupId' => $groupId, 'uid' => $late], [], 200, 'seed joined after');
    bn_assert_same([false, null, '1000.00', true],
        [$ob['seedMoney']['closed'], $ob['seedMoney']['statusLabel'], $ob['seedMoney']['arrears'], $ob['seedMoney']['overdue']],
        'joined after: seed owed in full, not closed');
    bn_assert_true(money_to_minor($ob['seedMoney']['penalty']['amountOutstanding']) > 0, 'joined after: late fee accrues');
    $flags = payment_recompute_member_flags($pdo, $groupId, $late, payment_fetch_rules($pdo, $groupId));
    bn_assert_same([0, 0], [$flags['seedMoneyPaid'], $flags['eligibleForLoan']], 'joined after: seed blocks the loan');

    // Group figures: only the later joiner owes (chair, old and edge are closed).
    $card = bn_call('group_arrears_summary', $chair, ['groupId' => $groupId], [], 200, 'card');
    bn_assert_same(['1000.00', 1], [$card['arrears'], $card['membersInArrears']], 'card: the later joiner\'s seed only');
    $comp = bn_call('group_compliance_summary', $chair, ['groupId' => $groupId], [], 200, 'compliance');
    bn_assert_same([$late], array_map(static fn($r) => (string) $r['uid'], $comp['behind']), 'compliance: only the later joiner');
    $grid = sheet_contribution_grid($pdo, $groupId, (int) date('Y'));
    bn_assert_same([false, true], [bn_cc_find($grid['rows'], $late)['cells']['seed_money']['closed'],
        bn_cc_find($grid['rows'], $old)['cells']['seed_money']['closed']], 'sheet: closed for the old member only');
});

bn_test('c2c_part_paid_before_the_share_out_due_after_it_is_closed_and_its_top_up_refused', function () {
    // Review blocker: 4,000 of a 10,000 month is paid (approved) BEFORE the
    // share-out settles, the month is due AFTER the window. The 4,000 was
    // counted in the shared-out cycle and a top-up is refused, so the rest is
    // closed too: not owed, no late fee, never blocks a loan.
    bn_cc_skip_early_year();
    $base = new DateTimeImmutable('first day of this month');
    $year = (int) $base->format('Y');
    $prevMonth = bn_cc_month($base->modify('-1 month'));     // due on its 1st, AFTER the window
    $thisMonth = bn_cc_month($base);
    $windowStart = $base->modify('-2 months')->format('Y-m-d 00:00:00');
    $windowEnd = $base->modify('-1 month')->modify('-1 day')->format('Y-m-d 00:00:00');
    $paidInWindow = $base->modify('-2 months')->modify('+3 days')->format('Y-m-d 00:00:00');

    $chair = bn_fixture_user('C2c early chair');
    $groupId = bn_fixture_group($chair, 'C2c paid before share-out');
    bn_rules($groupId, [
        'seedMoneyAmount' => '0.00', 'seedMoneyRequired' => 0, 'serviceFeeRequired' => 0,
        'monthlyContributionAmount' => '10000.00', 'monthlyContributionRequired' => 1,
        'monthlyContributionAllowPartialPayment' => 1, 'monthlyContributionDayOfMonth' => 1,
        'cycleDurationStartDate' => $windowStart, 'cycleDurationEndDate' => null, 'cycleDurationMonths' => 0,
        'contributionPenaltyEnabled' => 1, 'contributionPenaltyType' => 'fixed', 'contributionPenaltyPeriod' => 'day',
        'contributionPenaltyDailyAmount' => '100.00', 'contributionPenaltyGracePeriodDays' => 0,
        'requireArrearsClearedBeforeLoan' => 1, 'requirePenaltiesClearedBeforeLoan' => 1,
        'loanInterestRateMonth1' => '15.00', 'loanInterestRateMonth2' => '15.00', 'loanInterestRateMonth3' => '15.00',
        'loanInterestCalculationMethod' => 'reduced_balance', 'loanRulesMaxLoanAmount' => '1000000.00',
        'loanRulesMinRepaymentMonths' => 1, 'loanRulesMaxRepaymentMonths' => 3, 'loanRulesMaxActiveLoansByMember' => 5,
        'loanTermBandEnabled' => 0, 'loanRepaymentDayOfMonth' => null, 'loanMaxSavingsMultiple' => null,
        'guarantorsRequired' => 0,
    ]);
    $a = bn_fixture_member($groupId, 'member', 'C2c paid early');
    $b = bn_fixture_member($groupId, 'member', 'C2c paid after');
    $pay = static function (string $uid, string $month, string $amount, int $expect, string $label) use ($chair, $groupId, $year): array {
        return bn_call('record_payment', $chair, [], [
            'groupId' => $groupId, 'targetUid' => $uid, 'paymentType' => 'monthly_contribution',
            'month' => $month, 'year' => $year, 'paymentMethod' => 'cash', 'amount' => $amount,
        ], $expect, $label);
    };
    // Both pay this month in full, so the previous month is all either can owe.
    $pay($a, $thisMonth, '10000.00', 201, 'A pays this month');
    $pay($b, $thisMonth, '10000.00', 201, 'B pays this month');
    $pay($a, $prevMonth, '4000.00', 201, 'A pays 4,000 early');
    bn_assert_test_group($groupId);
    bn_pdo()->prepare(
        "UPDATE payments SET paidAt = :d WHERE groupId = :g AND uid = :u AND paymentType = 'monthly_contribution' "
        . 'AND year = :y AND month = :m'
    )->execute([':d' => $paidInWindow, ':g' => $groupId, ':u' => $a, ':y' => $year, ':m' => $prevMonth]);
    bn_cc_set_joined($groupId, [$chair, $a, $b], $windowStart);
    foreach ([$chair, $a, $b] as $uid) {
        bn_pdo()->prepare(
            'INSERT INTO cycle_payouts (groupId, uid, cycleStartDate, cycleEndDate, status, settledBy, settledAt, '
            . "createdAt, updatedAt) VALUES (:g, :u, :s, :e, 'settled', :u2, NOW(), NOW(), NOW())"
        )->execute([':g' => $groupId, ':u' => $uid, ':s' => $windowStart, ':e' => $windowEnd, ':u2' => $chair]);
    }
    // Control member: 4,000 of the same month paid AFTER the share-out.
    $pay($b, $prevMonth, '4000.00', 201, 'B pays 4,000 after the share-out');

    $obl = static fn(string $uid): array => bn_call('my_obligations', $chair,
        ['groupId' => $groupId, 'uid' => $uid, 'year' => (string) $year], [], 200, 'obligations');
    $monthRow = static function (array $ob) use ($prevMonth): array {
        foreach ($ob['monthlyContributions']['months'] as $m) {
            if ($m['month'] === $prevMonth) {
                return $m;
            }
        }
        throw new BnAssertFail('month missing');
    };

    // A: closed - not owed, no late fee, the history label; the 4,000 still shown.
    $obA = $obl($a);
    $m = $monthRow($obA);
    bn_assert_same([true, false, false, '0.00', '0.00', 'Not paid - cycle closed', '4000.00'],
        [$m['closed'], $m['counts'], $m['overdue'], $m['arrears'], $m['penalty']['amountOutstanding'],
            $m['statusLabel'], $m['amountPaid']],
        'A: part-paid before the share-out, due after it -> closed');
    bn_assert_same(['0.00', '0.00', '0.00', '0.00'],
        [$obA['summary']['arrears'], $obA['summary']['overdue'], $obA['summary']['penaltyAccrued'], $obA['summary']['totalOwed']],
        'A owes nothing');

    // B (control): part-paid after the share-out -> 6,000 still owed, late, with its fee.
    $obB = $obl($b);
    $m = $monthRow($obB);
    bn_assert_same([false, true, true, '6000.00', null], [$m['closed'], $m['counts'], $m['overdue'], $m['arrears'], $m['statusLabel']],
        'B: current-cycle part-payment, 6,000 still owed');
    bn_assert_true(money_to_minor($m['penalty']['amountOutstanding']) > 0, 'B: late fee accrues');

    // Loan gate (gate ON): A not blocked, B blocked.
    $e = bn_call('loan_eligibility_endpoint', $a, ['groupId' => $groupId], [], 200, 'A eligibility');
    bn_assert_same(['0.00', '0.00', true, []], [$e['arrears'], $e['penalties'], $e['eligible'], $e['reasons']],
        'A: the closed month never blocks a loan');
    $pdo = getDbConnection();
    $flags = payment_recompute_member_flags($pdo, $groupId, $a, payment_fetch_rules($pdo, $groupId));
    bn_assert_same(1, $flags['eligibleForLoan'], 'A: stored flag eligible');
    $e = bn_call('loan_eligibility_endpoint', $b, ['groupId' => $groupId], [], 200, 'B eligibility');
    bn_assert_same([false, '6000.00'], [$e['eligible'], $e['arrears']], 'B: still blocked by the 6,000');

    // Group card = sum of every member's own figures; A in no list, B is.
    $g = ['groupId' => $groupId, 'year' => (string) $year];
    $card = bn_call('group_arrears_summary', $chair, $g, [], 200, 'card');
    $overdueMinor = 0;
    foreach ([$chair, $a, $b] as $uid) {
        $overdueMinor += money_to_minor($obl($uid)['summary']['overdue']);
    }
    bn_assert_same(money_from_minor($overdueMinor), $card['arrears'], 'card = sum of members\' overdue');
    $drill = bn_call('group_member_breakdown', $chair, $g + ['figure' => 'arrears'], [], 200, 'drill-down');
    bn_assert_same(null, bn_cc_find($drill['members'], $a), 'A not in the arrears drill-down');
    bn_assert_true(bn_cc_find($drill['members'], $b) !== null, 'B in the arrears drill-down');
    $comp = bn_call('group_compliance_summary', $chair, $g, [], 200, 'compliance');
    bn_assert_same(null, bn_cc_find($comp['behind'], $a), 'A not behind in compliance');
    bn_assert_same('6000.00', bn_cc_find($comp['behind'], $b)['owed'], 'B behind by 6,000');

    // History: A's row says closed.
    $list = bn_call('list_payments', $a, ['groupId' => $groupId, 'year' => (string) $year], [], 200, 'A list');
    $row = null;
    foreach ($list['payments'] as $p) {
        if ($p['month'] === $prevMonth) {
            $row = $p;
        }
    }
    bn_assert_same([true, 'Not paid - cycle closed', '0.00'], [$row['closed'] ?? null, $row['statusLabel'] ?? null, $row['arrears'] ?? null],
        'A history row: closed');

    // Top-up: A refused with the same message, B accepted.
    $r = $pay($a, $prevMonth, '6000.00', 409, 'A top-up refused');
    bn_assert_same('Part of this obligation was paid in a cycle that has already been shared out, '
        . 'so it cannot be topped up.', $r['error'] ?? null, 'A: the same refusal message');
    $pay($b, $prevMonth, '6000.00', 201, 'B top-up accepted');
    $m = $monthRow($obl($b));
    bn_assert_same([false, '10000.00', '0.00'], [$m['closed'], $m['amountPaid'], $m['arrears']], 'B: month now paid in full');
});

// Final review 2026-12-08: the closed window is half-open [start, end) like the share-out's own window,
// so a contribution due on the first day of the NEXT cycle (= the settled end at 00:00) stays owed.
bn_test('c2c_closed_window_is_half_open_like_the_shareout', function () {
    $w = ['start' => '2026-01-01', 'end' => '2027-01-01', 'startAt' => '2026-01-01 00:00:00', 'endAt' => '2027-01-01 00:00:00'];
    $rules = ['settledWindows' => [$w]];
    bn_assert_same(true, payment_obligation_closed($rules, '2026-01-01', 'k1'), 'due on the first day: closed');
    bn_assert_same(true, payment_obligation_closed($rules, '2026-12-31', 'k2'), 'due on the last day: closed');
    bn_assert_same(false, payment_obligation_closed($rules, '2027-01-01', 'k3'), 'due on the next cycle\'s first day: owed');
    $w2 = ['start' => '2026-01-01', 'end' => '2026-12-31', 'startAt' => '2026-01-01 00:00:00', 'endAt' => '2026-12-31 23:59:59'];
    bn_assert_same(true, payment_obligation_closed(['settledWindows' => [$w2]], '2026-12-31', 'k4'), 'end at 23:59:59 keeps its last day closed');
});
