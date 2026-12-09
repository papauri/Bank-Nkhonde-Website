<?php
/**
 * DATES_PLAN D1 (owner 2026-12-09: money sections "are missing vital info like
 * dates", "how much money in the group someone can avail"). Read-only fields:
 *   loans.transparency  per member lastLoanOn (latest approvedAt, Y-m-d) and
 *                       nextDueOn (earliest unpaid schedule date over OPEN
 *                       loans, null when none); asOf (top level + summary)
 *   loans.eligibility   groupCanLend = payments.groupMoney availableToLend,
 *                       canAskUpTo = min(group cap, groupCanLend), asOf
 *
 * Fixture: seed 100,000 x 3 (chair-recorded). Member A: one open loan of 60,000,
 * month 1 paid, month 2 (30,000) still due. Member B: a repaid loan of 20,000
 * (20,000 received). Member C: no loan. Cash = 300,000 - 60,000 - 20,000 +
 * 30,000 (A's month 1) + 20,000 = 270,000.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require_once __DIR__ . '/../lib/scenario.php';

$bnLd = new stdClass();

function bn_ld_ctx(stdClass $c): stdClass
{
    if (isset($c->groupId)) {
        return $c;
    }
    $c->chair = bn_fixture_user('Dates chair');
    $c->groupId = bn_fixture_group($c->chair, 'Loan dates');
    bn_rules($c->groupId, [
        'seedMoneyAmount' => '100000.00',
        'seedMoneyRequired' => 1,
        'seedMoneyDueDate' => bn_day(10),
        'contributionPenaltyEnabled' => 0,
    ]);
    $c->a = bn_fixture_member($c->groupId, 'member', 'Dates open');
    $c->b = bn_fixture_member($c->groupId, 'member', 'Dates repaid');
    $c->c = bn_fixture_member($c->groupId, 'member', 'Dates none');
    $c->outsider = bn_fixture_user('Dates outsider');

    foreach ([$c->a, $c->b, $c->c] as $uid) {
        bn_call('record_payment', $c->chair, [], [
            'groupId' => $c->groupId, 'targetUid' => $uid, 'paymentType' => 'seed_money',
            'paymentMethod' => 'cash', 'amount' => '100000.00', 'confirmRepeat' => true,
        ], 201, 'record seed');
    }

    // A: an older repaid loan and a newer open one; lastLoanOn = the newer one.
    $c->aDue1 = bn_day(-5);
    $c->aDue2 = bn_day(25);
    $c->aOpen = bn_fixture_loan_row($c->groupId, $c->a, [
        'principalAmount' => '60000.00', 'approvedAmount' => '60000.00', 'totalRepayment' => '60000.00',
        'monthlyPayment' => '30000.00', 'amountRepaid' => '30000.00', 'remainingBalance' => '30000.00',
        'approvedAt' => bn_ld_d(-35) . ' 09:30:00',
    ]);
    bn_fixture_schedule_row($c->aOpen, 1, $c->aDue1, '0.00', 'paid');
    bn_fixture_schedule_row($c->aOpen, 2, $c->aDue2, '30000.00');
    bn_fixture_loan_payment($c->aOpen, bn_day(-6), '30000.00', '30000.00');

    // B: repaid in full. A leftover schedule row with a balance must not give a date.
    $c->bLoan = bn_fixture_loan_row($c->groupId, $c->b, [
        'principalAmount' => '20000.00', 'approvedAmount' => '20000.00', 'totalRepayment' => '20000.00',
        'monthlyPayment' => '20000.00', 'amountRepaid' => '20000.00', 'remainingBalance' => '0.00',
        'status' => 'completed', 'approvedAt' => bn_ld_d(-60) . ' 14:00:00', 'repaymentPeriod' => 1,
    ]);
    bn_fixture_schedule_row($c->bLoan, 1, bn_day(40), '5.00');
    bn_fixture_loan_payment($c->bLoan, bn_day(-30), '20000.00', '20000.00');
    return $c;
}

/** bn_day() as a bare Y-m-d. */
function bn_ld_d(int $offsetDays): string
{
    return substr(bn_day($offsetDays), 0, 10);
}

function bn_ld_member(array $t, string $uid): array
{
    foreach ($t['members'] as $m) {
        if ($m['uid'] === $uid) {
            return $m;
        }
    }
    throw new LogicException('member not in transparency list');
}

function bn_ld_elig(stdClass $c, string $uid): array
{
    return bn_call('loan_eligibility_endpoint', $uid, ['groupId' => $c->groupId], [], 200, 'loans.eligibility');
}

function bn_ld_is_stamp($v): bool
{
    return (bool) preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', (string) $v);
}

bn_test('d1_transparency_last_loan_and_next_due_per_member', function () use ($bnLd) {
    $c = bn_ld_ctx($bnLd);
    $t = bn_call('group_loan_transparency', $c->c, ['groupId' => $c->groupId], [], 200, 'transparency');

    $a = bn_ld_member($t, $c->a);
    bn_assert_same(bn_ld_d(-35), $a['lastLoanOn'], 'A: last loan on = approval date');
    bn_assert_same(substr($c->aDue2, 0, 10), $a['nextDueOn'], 'A: next due skips the paid month 1');
    bn_assert_same(1, $a['activeLoans'], 'A: one open loan');

    $b = bn_ld_member($t, $c->b);
    bn_assert_same(bn_ld_d(-60), $b['lastLoanOn'], 'B: repaid loan still has a last-loan date');
    bn_assert_same(null, $b['nextDueOn'], 'B: repaid loan has no next due date');

    $n = bn_ld_member($t, $c->c);
    bn_assert_same(null, $n['lastLoanOn'], 'C: never borrowed');
    bn_assert_same(null, $n['nextDueOn'], 'C: nothing due');

    bn_assert_true(bn_ld_is_stamp($t['asOf']), 'asOf is server time');
    bn_assert_same($t['asOf'], $t['summary']['asOf'], 'summary.asOf = asOf');
    bn_assert_same('30000.00', $a['totalOwed'], 'existing figure unchanged: A owes 30,000');
});

bn_test('d1_transparency_next_due_is_earliest_over_open_loans', function () use ($bnLd) {
    $c = bn_ld_ctx($bnLd);
    // C takes two open loans; the earlier unpaid date wins; the later approval is lastLoanOn.
    $l1 = bn_fixture_loan_row($c->groupId, $c->c, [
        'principalAmount' => '1000.00', 'approvedAmount' => '1000.00', 'totalRepayment' => '1000.00',
        'monthlyPayment' => '1000.00', 'remainingBalance' => '1000.00', 'repaymentPeriod' => 1,
        'approvedAt' => bn_ld_d(-3) . ' 08:00:00',
    ]);
    bn_fixture_schedule_row($l1, 1, bn_day(50), '1000.00');
    $l2 = bn_fixture_loan_row($c->groupId, $c->c, [
        'principalAmount' => '1000.00', 'approvedAmount' => '1000.00', 'totalRepayment' => '1000.00',
        'monthlyPayment' => '1000.00', 'remainingBalance' => '1000.00', 'repaymentPeriod' => 1,
        'approvedAt' => bn_ld_d(-10) . ' 08:00:00', 'status' => 'disbursed',
    ]);
    bn_fixture_schedule_row($l2, 1, bn_day(15), '1000.00');

    $t = bn_call('group_loan_transparency', $c->a, ['groupId' => $c->groupId], [], 200, 'transparency');
    $n = bn_ld_member($t, $c->c);
    bn_assert_same(bn_ld_d(15), $n['nextDueOn'], 'C: earliest unpaid date over both open loans');
    bn_assert_same(bn_ld_d(-3), $n['lastLoanOn'], 'C: most recent approval');
    bn_assert_same(2, $n['activeLoans'], 'C: two open loans');
});

bn_test('d1_eligibility_can_ask_up_to_is_smaller_of_cap_and_cash', function () use ($bnLd) {
    $c = bn_ld_ctx($bnLd);
    $gm = bn_call('group_money_now', $c->b, ['groupId' => $c->groupId], [], 200, 'groupMoney');
    $oracleCash = bn_money_oracle($c->groupId)['cash'];
    $cash = $gm['availableToLend'];
    bn_assert_same(money_from_minor(max(0, $oracleCash)), $cash, 'groupMoney available = raw-row oracle');
    bn_assert_true(money_to_minor($cash) > 2000000, 'fixture has more than 20,000 to lend');

    // Cap below cash: the cap.
    bn_rules($c->groupId, ['loanRulesMaxLoanAmount' => '20000.00']);
    $e = bn_ld_elig($c, $c->b);
    bn_assert_same($cash, $e['groupCanLend'], 'groupCanLend = groupMoney.availableToLend');
    bn_assert_same('20000.00', $e['maxLoanAmount'], 'cap reported');
    bn_assert_same('20000.00', $e['canAskUpTo'], 'cap < cash: can ask up to the cap');
    bn_assert_true(bn_ld_is_stamp($e['asOf']), 'asOf is server time');
    bn_assert_true(array_key_exists('eligible', $e) && is_array($e['reasons']), 'eligible/reasons still there');

    // Cap above cash: the cash.
    bn_rules($c->groupId, ['loanRulesMaxLoanAmount' => '99999999.00']);
    $e = bn_ld_elig($c, $c->b);
    bn_assert_same($cash, $e['canAskUpTo'], 'cash < cap: can ask up to the cash');

    // No cap (0.00 is the stored "no cap"): the cash.
    bn_rules($c->groupId, ['loanRulesMaxLoanAmount' => '0.00']);
    $e = bn_ld_elig($c, $c->b);
    bn_assert_same(null, $e['maxLoanAmount'], 'no cap is null');
    bn_assert_same($cash, $e['canAskUpTo'], 'no cap: can ask up to the cash');
});

bn_test('d1_eligibility_short_group_can_ask_for_zero', function () {
    // Edge: negative cash. No payments, one loan of 50,000: cash -50,000.
    $chair = bn_fixture_user('Short chair');
    $groupId = bn_fixture_group($chair, 'Short dates');
    $m = bn_fixture_member($groupId, 'member', 'Short member');
    bn_fixture_loan_row($groupId, $chair, [
        'principalAmount' => '50000.00', 'approvedAmount' => '50000.00', 'totalRepayment' => '50000.00',
        'monthlyPayment' => '25000.00', 'remainingBalance' => '50000.00',
    ]);
    bn_rules($groupId, ['loanRulesMaxLoanAmount' => '10000.00']);
    $e = bn_call('loan_eligibility_endpoint', $m, ['groupId' => $groupId], [], 200, 'short eligibility');
    bn_assert_same('0.00', $e['groupCanLend'], 'short group lends 0.00');
    bn_assert_same('0.00', $e['canAskUpTo'], 'short group: can ask for 0.00 even with a cap');
});

bn_test('d1_other_group_member_is_refused', function () use ($bnLd) {
    $c = bn_ld_ctx($bnLd);
    $otherChair = bn_fixture_user('Other chair');
    $otherGroup = bn_fixture_group($otherChair, 'Other dates');
    $otherMember = bn_fixture_member($otherGroup, 'member', 'Other member');
    foreach ([$otherMember, $c->outsider] as $uid) {
        bn_call('group_loan_transparency', $uid, ['groupId' => $c->groupId], [], 403, 'transparency refused');
        bn_call('loan_eligibility_endpoint', $uid, ['groupId' => $c->groupId], [], 403, 'eligibility refused');
    }
    bn_call('group_loan_transparency', null, ['groupId' => $c->groupId], [], 401, 'anonymous refused');
    bn_call('loan_eligibility_endpoint', null, ['groupId' => $c->groupId], [], 401, 'anonymous refused');
});
