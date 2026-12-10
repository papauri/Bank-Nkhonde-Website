<?php
/**
 * STORY_PLAN S1 (owner 2026-12-10): highlight fields, breakdown parts and the
 * member pool card sources, on the TEST DB.
 *
 * Reuses ShareOutTest.php's fixture helpers (bn_so_group, bn_so_pay,
 * bn_so_loan): run.php requires every tests/db/*Test.php in sorted order, and
 * "ShareOut" sorts before "Story".
 *
 * Group "Story": chair (senior_admin), admin, M1..M5. Seed money 100,000 was
 * due 10 days ago (late penalties off). Everyone except M5 pays it. 1-month
 * loans at 15%:
 *   M1 50,000 repaid 57,500 (interest 7,500)
 *   M2 40,000 repaid 46,000 (interest 6,000)
 *   M3 30,000 repaid 34,500 (interest 4,500)
 *   M4 20,000 OPEN, its instalment moved to 5 days ago (late, penalty runs)
 *   M5 no loan, seed unpaid (BEHIND)
 * Top borrower (this cycle): M1, M2, M3 (not M4 at 20,000; not M5 at 0).
 * Top interest (this cycle): M1, M2, M3 (M4 has paid none).
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require_once __DIR__ . '/../lib/scenario.php';
require_once __DIR__ . '/../../api/lib/highlights.php';

$bnStory = new stdClass();

function bn_story_ctx(stdClass $c): stdClass
{
    if (isset($c->groupId)) {
        return $c;
    }
    $g = bn_so_group('Story', ['seedMoneyDueDate' => bn_day(-10)]);
    foreach (get_object_vars($g) as $k => $v) {
        $c->$k = $v;
    }
    $c->admin = bn_fixture_member($c->groupId, 'admin', 'Story admin');
    foreach (['m1', 'm2', 'm3', 'm4', 'm5'] as $k) {
        $c->$k = bn_fixture_member($c->groupId, 'member', 'Story ' . strtoupper($k));
    }
    foreach ([$c->chair, $c->admin, $c->m1, $c->m2, $c->m3, $c->m4] as $uid) {
        bn_so_pay($c, $uid, 'seed_money', '100000.00');
    }
    bn_so_loan($c, $c->m1, '50000', ['57500.00']);
    bn_so_loan($c, $c->m2, '40000', ['46000.00']);
    bn_so_loan($c, $c->m3, '30000', ['34500.00']);
    $c->m4Loan = bn_so_loan($c, $c->m4, '20000', []);
    bn_update_schedule($c->m4Loan, 1, ['dueDate' => bn_day(-5)]);
    return $c;
}

/** Stored-row oracle: this cycle's principal borrowed and interest paid per uid (minor units). */
function bn_story_oracle(stdClass $c): array
{
    $start = (string) bn_row('SELECT cycleDurationStartDate FROM group_rules WHERE groupId = :g',
        [':g' => $c->groupId])['cycleDurationStartDate'];
    $out = [];
    foreach (bn_rows("SELECT borrowerId, principalAmount FROM loans WHERE groupId = :g "
        . "AND status IN ('approved','disbursed','completed') AND approvedAt >= :s",
        [':g' => $c->groupId, ':s' => $start]) as $r) {
        $out[$r['borrowerId']]['b'] = ($out[$r['borrowerId']]['b'] ?? 0) + money_to_minor(trim((string) $r['principalAmount']));
    }
    foreach (bn_rows("SELECT uid, interestPortion FROM loan_payments WHERE groupId = :g AND status = 'approved' "
        . 'AND paidAt >= :s', [':g' => $c->groupId, ':s' => $start]) as $r) {
        $out[$r['uid']]['i'] = ($out[$r['uid']]['i'] ?? 0) + money_to_minor(trim((string) $r['interestPortion']));
    }
    return $out;
}

function bn_story_row(array $rows, string $uid, string $key = 'uid'): ?array
{
    foreach ($rows as $r) {
        if ((string) $r[$key] === $uid) {
            return $r;
        }
    }
    return null;
}

bn_test('story_top_three_rule_ties_and_zero', function () {
    $top = bn_top_three(['a' => 500, 'b' => 500, 'c' => 300, 'd' => 300, 'e' => 100, 'f' => 0]);
    ksort($top);
    bn_assert_same(['a' => true, 'b' => true, 'c' => true, 'd' => true], $top, 'a tie for third marks both');
    bn_assert_same([], bn_top_three(['a' => 0, 'b' => 0]), 'nobody with 0 is top');
    $top = bn_top_three(['a' => 4, 'b' => 3, 'c' => 2, 'd' => 1]);
    ksort($top);
    bn_assert_same(['a' => true, 'b' => true, 'c' => true], $top, 'no tie: exactly 3');
});

bn_test('story_member_breakdown_highlights_match_the_stored_rows', function () use ($bnStory) {
    $c = bn_story_ctx($bnStory);
    $oracle = bn_story_oracle($c);
    $col = bn_call('group_member_breakdown', $c->chair, ['groupId' => $c->groupId, 'figure' => 'collections'], [],
        200, 'collections');
    $expect = [
        'm1' => ['50000.00', '7500.00', true, true],
        'm2' => ['40000.00', '6000.00', true, true],
        'm3' => ['30000.00', '4500.00', true, true],
        'm4' => ['20000.00', '0.00', false, false],
    ];
    foreach ($expect as $k => [$borrowed, $interest, $topB, $topI]) {
        $row = bn_story_row($col['members'], $c->$k);
        bn_assert_true($row !== null, "{$k} in collections");
        bn_assert_same($borrowed, $row['borrowedThisCycle'], "{$k} borrowed this cycle");
        bn_assert_same($interest, $row['interestPaidThisCycle'], "{$k} interest paid this cycle");
        bn_assert_same($oracle[$c->$k]['b'] ?? 0, $row['borrowedThisCycleMinor'], "{$k} borrowed = stored loans");
        bn_assert_same($oracle[$c->$k]['i'] ?? 0, $row['interestPaidThisCycleMinor'], "{$k} interest = stored interestPortion");
        bn_assert_same($topB, $row['topBorrower'], "{$k} TOP BORROWER");
        bn_assert_same($topI, $row['topInterest'], "{$k} TOP INTEREST");
    }

    $arr = bn_call('group_member_breakdown', $c->chair, ['groupId' => $c->groupId, 'figure' => 'arrears'], [],
        200, 'arrears');
    $m5 = bn_story_row($arr['members'], $c->m5);
    bn_assert_true($m5 !== null, 'M5 owes');
    bn_assert_same(true, $m5['behind'], 'M5 BEHIND (seed past due)');
    bn_assert_same('100000.00', $m5['overdue'], 'M5 overdue = unpaid seed');
    bn_assert_same('0.00', $m5['borrowedThisCycle'], 'M5 borrowed nothing');
    bn_assert_same(false, $m5['topBorrower'], 'M5 not top');
    bn_assert_true(bn_story_row($arr['members'], $c->m1) === null, 'M1 owes nothing');

    // Admin-only: a member is refused.
    bn_call('group_member_breakdown', $c->m1, ['groupId' => $c->groupId, 'figure' => 'arrears'], [], 403, 'member');
});

bn_test('story_sheet_rows_carry_behind_and_highlights_admin_only', function () use ($bnStory) {
    $c = bn_story_ctx($bnStory);
    $g = bn_call('sheet_contributions', $c->chair, ['groupId' => $c->groupId], [], 200, 'sheet');
    $m5 = bn_story_row($g['rows'], $c->m5);
    $m1 = bn_story_row($g['rows'], $c->m1);
    bn_assert_same(true, $m5['behind'], 'sheet: M5 BEHIND');
    bn_assert_same('100000.00', $m5['overdue'], 'sheet: M5 overdue = memberBreakdown overdue');
    bn_assert_same(false, $m1['behind'], 'sheet: M1 not behind');
    bn_assert_same('0.00', $m1['overdue'], 'sheet: M1 overdue 0');
    bn_assert_same(true, $m1['topBorrower'], 'sheet: M1 TOP BORROWER');
    bn_assert_same('7500.00', $m1['interestPaidThisCycle'], 'sheet: M1 interest');
    bn_call('sheet_contributions', $c->m1, ['groupId' => $c->groupId], [], 403, 'sheet: member refused');
});

bn_test('story_loans_list_highlights_admin_only_and_past_due', function () use ($bnStory) {
    $c = bn_story_ctx($bnStory);
    $admin = bn_call('list_loans', $c->chair, ['groupId' => $c->groupId], [], 200, 'loans.list admin');
    $m4 = bn_story_row($admin['loans'], $c->m4, 'borrowerId');
    $m1 = bn_story_row($admin['loans'], $c->m1, 'borrowerId');
    bn_assert_same(true, $m4['pastDue'], 'M4 loan past due');
    bn_assert_same(false, $m1['pastDue'], 'M1 repaid loan not past due');
    bn_assert_same(true, $m1['borrowerHighlights']['topInterest'], 'admin: M1 TOP INTEREST');
    bn_assert_same('20000.00', $m4['borrowerHighlights']['borrowedThisCycle'], 'admin: M4 borrowed');
    bn_assert_same(false, $m4['borrowerHighlights']['topBorrower'], 'admin: M4 not top');

    // Still to be paid back, split: principal + interest + overdue interest + penalty = all owed today.
    bn_assert_true($m4['principalDue'] !== null && $m4['totalOwed'] !== null, 'M4 split known');
    $sum = money_to_minor($m4['principalDue']) + money_to_minor($m4['interestDue'])
        + money_to_minor($m4['rolloverInterestDue']) + money_to_minor($m4['penaltyDue']);
    bn_assert_same(money_to_minor($m4['totalOwed']), $sum, 'M4 parts add up to totalOwed');
    bn_assert_same('20000.00', $m4['principalDue'], 'M4 principal left');
    bn_assert_same('3000.00', $m4['interestDue'], 'M4 interest left');
    bn_assert_true(money_to_minor($m4['penaltyDue']) > 0, 'M4 late penalty running');
    bn_assert_same(null, $m1['principalDue'], 'completed loan: no live split');

    // A member gets their own loan, and never anyone's highlight figures.
    $mine = bn_call('list_loans', $c->m4, ['groupId' => $c->groupId], [], 200, 'loans.list member');
    bn_assert_same(1, count($mine['loans']), 'member: own loan only');
    bn_assert_true(!array_key_exists('borrowerHighlights', $mine['loans'][0]), 'member: no highlights');
    bn_assert_true(strpos(json_encode($mine), 'interestPaidThisCycle') === false, 'member: no interest figures');
});

bn_test('story_transparency_flags_top_borrower_and_late_only', function () use ($bnStory) {
    $c = bn_story_ctx($bnStory);
    $t = bn_call('group_loan_transparency', $c->m5, ['groupId' => $c->groupId], [], 200, 'transparency');
    $want = ['m1' => [true, false], 'm2' => [true, false], 'm3' => [true, false], 'm4' => [false, true],
        'm5' => [false, false]];
    foreach ($want as $k => [$top, $late]) {
        $row = bn_story_row($t['members'], $c->$k);
        bn_assert_same($top, $row['topBorrower'], "transparency {$k} TOP BORROWER");
        bn_assert_same($late, $row['isLate'], "transparency {$k} LATE");
    }
    $json = json_encode($t);
    foreach (['interestPaidThisCycle', 'borrowedThisCycle', 'overdue', 'arrears'] as $key) {
        bn_assert_true(strpos($json, '"' . $key . '"') === false, "transparency: no {$key} for members");
    }
});

bn_test('story_statement_loan_totals_match_the_loan_figures', function () use ($bnStory) {
    $c = bn_story_ctx($bnStory);
    $s1 = bn_call('get_statement', $c->m1, ['groupId' => $c->groupId], [], 200, 'statement M1');
    bn_assert_same(['received' => '50000.00', 'interest' => '7500.00', 'penaltiesPaid' => '0.00',
        'penaltyOwed' => '0.00', 'paid' => '57500.00', 'left' => '0.00', 'leftError' => null],
        $s1['loanTotals'], 'M1 loan totals');
    $s4 = bn_call('get_statement', $c->m4, ['groupId' => $c->groupId], [], 200, 'statement M4');
    $t = bn_call('group_loan_transparency', $c->m4, ['groupId' => $c->groupId], [], 200, 'transparency M4');
    $row = bn_story_row($t['members'], $c->m4);
    bn_assert_same($row['totalBorrowed'], $s4['loanTotals']['received'], 'M4 received = transparency borrowed');
    bn_assert_same($row['totalOwed'], $s4['loanTotals']['left'], 'M4 left = transparency all-in owed');
    $l = bn_story_row(bn_call('list_loans', $c->m4, ['groupId' => $c->groupId], [], 200, 'M4 loan')['loans'],
        $c->m4, 'borrowerId');
    bn_assert_same($l['penaltyDue'], $s4['loanTotals']['penaltyOwed'], 'M4 penalty owed = loans.list');
});

bn_test('story_pool_card_sources_agree_and_respect_the_switch', function () use ($bnStory) {
    $c = bn_story_ctx($bnStory);
    $pool = bn_call('cycle_pool', $c->m1, ['groupId' => $c->groupId], [], 200, 'pool M1');
    $s = bn_call('get_statement', $c->m1, ['groupId' => $c->groupId], [], 200, 'statement M1');
    $line = $s['ifCycleEndedToday'];
    bn_assert_same(true, $line['available'], 'estimate available');
    bn_assert_same(false, $line['settled'], 'not settled');
    bn_assert_same(null, $line['paidOutOn'], 'no payout date yet');
    bn_assert_same($pool['me']['wouldReceive'], $line['takeHome'], 'my share = cycle.pool would receive');
    bn_assert_same($pool['me']['grossPayout'], $line['grossPayout'], 'gross = cycle.pool');
    bn_assert_true((bool) preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', (string) $pool['asOf']), 'pool asOf');

    bn_rules($c->groupId, ['showDividendPool' => 0]);
    try {
        bn_call('cycle_pool', $c->m1, ['groupId' => $c->groupId], [], 403, 'pool hidden');
        $h = bn_call('get_statement', $c->m1, ['groupId' => $c->groupId], [], 200, 'statement hidden');
        bn_assert_same(['hidden' => true], $h['ifCycleEndedToday'], 'my share hidden too');
    } finally {
        bn_rules($c->groupId, ['showDividendPool' => 1]);
    }
});

bn_test('story_pool_card_after_settle_shows_the_final_paid_figures', function () {
    $c = bn_so_group('Story settle', []);
    $c->m1 = bn_fixture_member($c->groupId, 'member', 'SS M1');
    $c->m2 = bn_fixture_member($c->groupId, 'member', 'SS M2');
    foreach ([$c->m1, $c->m2] as $uid) {
        bn_so_pay($c, $uid, 'seed_money', '100000.00');
    }
    bn_so_loan($c, $c->m1, '50000', ['57500.00']);
    bn_call('cycle_settle', $c->chair, [], ['groupId' => $c->groupId, 'confirm' => true], 201, 'settle');

    $pool = bn_call('cycle_pool', $c->m1, ['groupId' => $c->groupId], [], 200, 'pool after settle');
    $line = bn_call('get_statement', $c->m1, ['groupId' => $c->groupId], [], 200, 'statement after')['ifCycleEndedToday'];
    $stored = bn_row("SELECT payoutAmount, loanOffsetAmount, settledAt FROM cycle_payouts WHERE groupId = :g "
        . "AND uid = :u AND status = 'settled'", [':g' => $c->groupId, ':u' => $c->m1]);
    bn_assert_same(true, $line['settled'], 'statement: settled');
    bn_assert_same((string) $stored['settledAt'], $line['paidOutOn'], 'paid out on = stored settledAt');
    bn_assert_same($pool['me']['paidOutOn'], $line['paidOutOn'], 'same date in cycle.pool');
    bn_assert_same($pool['me']['netPaid'], $line['takeHome'], 'final paid = cycle.pool netPaid');
    bn_assert_same(money_from_minor(cycle_minor($stored['payoutAmount']) - cycle_minor($stored['loanOffsetAmount'])),
        $line['takeHome'], 'final paid = stored gross - loan cleared');
});
