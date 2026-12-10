<?php
/**
 * Follow-up table (owner 2026-12-10 "who to follow should be a nice detailed
 * table"): payments.compliance behind[] carries two read-only fields per member.
 *   lateFees   = that member's unpaid late fees, the SAME figure as their own
 *                payments.obligations summary.penaltyAccrued.
 *   lastPaidAt = their most recent APPROVED payments row in the group, or null
 *                (a pending claim is not a payment yet).
 * Both are added in group_compliance_summary(), so payment_compliance_data()
 * (payments.byType's input) does not carry them. A plain member gets 403.
 *
 * Fixture (date-independent, as FiguresAgreeTest): seed 100,000 due 10 days ago,
 * fixed late fee 1,000/day, no grace; service fee 20,000 due in 10 days; no
 * monthly month owed yet (the cycle starts next month).
 *   late: nothing paid              -> lateFees 10,000, lastPaidAt null
 *   part: 40,000 approved today      -> lateFees 10,000 (60,000 still late)
 *   pend: 100,000 pending claim only -> lastPaidAt null
 *   old : 100,000 approved, paid 40 days ago -> lateFees 0, lastPaidAt = that day
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require_once __DIR__ . '/../lib/scenario.php';

$bnFu = new stdClass();

function bn_fu_ctx(stdClass $c): stdClass
{
    if (isset($c->groupId)) {
        return $c;
    }
    $c->chair = bn_fixture_user('FollowUp chair');
    $c->groupId = bn_fixture_group($c->chair, 'Follow-up table');
    bn_rules($c->groupId, [
        'seedMoneyAmount' => '100000.00',
        'seedMoneyRequired' => 1,
        'seedMoneyDueDate' => bn_day(-10),
        'monthlyContributionAmount' => '50000.00',
        'monthlyContributionRequired' => 1,
        'monthlyContributionDayOfMonth' => null,
        'cycleDurationStartDate' => (new DateTimeImmutable('first day of next month'))->format('Y-m-d 00:00:00'),
        'cycleDurationEndDate' => null,
        'serviceFeeRequired' => 1,
        'serviceFeeAmount' => '20000.00',
        'serviceFeeDueDate' => bn_day(10),
        'contributionPenaltyEnabled' => 1,
        'contributionPenaltyType' => 'fixed',
        'contributionPenaltyPeriod' => 'day',
        'contributionPenaltyDailyAmount' => '1000.00',
        'contributionPenaltyGracePeriodDays' => 0,
    ]);
    foreach (['late' => 'Late', 'part' => 'Part paid', 'pend' => 'Pending claim', 'old' => 'Paid last month'] as $k => $label) {
        $c->$k = bn_fixture_member($c->groupId, 'member', $label);
    }
    $seed = function (string $uid, string $amount, bool $approve) use ($c): string {
        $d = bn_call('record_payment', $approve ? $c->chair : $uid, [], [
            'groupId' => $c->groupId, 'targetUid' => $uid, 'paymentType' => 'seed_money',
            'paymentMethod' => 'cash', 'amount' => $amount, 'confirmRepeat' => true,
        ], 201, "record seed {$amount}");
        return (string) $d['payment']['paymentId'];
    };
    $seed($c->part, '40000.00', true);
    $seed($c->pend, '100000.00', false);
    $oldPid = $seed($c->old, '100000.00', true);
    $c->oldPaidAt = bn_day(-40);
    $stmt = bn_pdo()->prepare('UPDATE payments SET paidAt = :d, createdAt = :d2 WHERE paymentId = :p AND groupId = :g');
    $stmt->execute([':d' => $c->oldPaidAt, ':d2' => $c->oldPaidAt, ':p' => $oldPid, ':g' => $c->groupId]);
    if ($stmt->rowCount() !== 1) {
        throw new LogicException('paidAt move matched ' . $stmt->rowCount() . ' rows.');
    }
    $row = bn_row('SELECT COALESCE(paidAt, createdAt) AS at FROM payments WHERE groupId = :g AND uid = :u AND approvalStatus IN (\'approved\', \'completed\')', [':g' => $c->groupId, ':u' => $c->part]);
    $c->partPaidAt = $row === null ? null : (string) $row['at'];
    return $c;
}

function bn_fu_find(array $rows, string $uid): ?array
{
    foreach ($rows as $row) {
        if ((string) $row['uid'] === $uid) {
            return $row;
        }
    }
    return null;
}

bn_test('fu_late_fees_equal_each_members_obligations_penalty_accrued', function () use ($bnFu) {
    $c = bn_fu_ctx($bnFu);
    $comp = bn_call('group_compliance_summary', $c->chair, ['groupId' => $c->groupId], [], 200, 'compliance');
    foreach (['late', 'part', 'pend', 'old'] as $k) {
        $b = bn_fu_find($comp['behind'], $c->$k);
        bn_assert_true($b !== null, "{$k}: in the follow-up list");
        bn_assert_true(array_key_exists('lateFees', $b) && array_key_exists('lastPaidAt', $b), "{$k}: has lateFees + lastPaidAt");
        $obl = bn_call('my_obligations', $c->chair, ['groupId' => $c->groupId, 'uid' => $c->$k], [], 200, "obligations {$k}");
        bn_assert_same($obl['summary']['penaltyAccrued'], $b['lateFees'], "{$k}: lateFees === obligations penaltyAccrued");
    }
    bn_assert_same('10000.00', bn_fu_find($comp['behind'], $c->late)['lateFees'], 'late: 10 days x 1,000');
    bn_assert_same('10000.00', bn_fu_find($comp['behind'], $c->part)['lateFees'], 'part: 60,000 still late, 10 days x 1,000');
    bn_assert_same('0.00', bn_fu_find($comp['behind'], $c->old)['lateFees'], 'old: paid before due, owes only a not-yet-due fee -> 0');
    // The member's own view says the same.
    $own = bn_call('my_obligations', $c->late, ['groupId' => $c->groupId], [], 200, 'obligations as the member');
    bn_assert_same($own['summary']['penaltyAccrued'], bn_fu_find($comp['behind'], $c->late)['lateFees'], 'late: equals the member\'s own obligations');
});

bn_test('fu_last_paid_is_latest_approved_payment_or_null', function () use ($bnFu) {
    $c = bn_fu_ctx($bnFu);
    $comp = bn_call('group_compliance_summary', $c->chair, ['groupId' => $c->groupId], [], 200, 'compliance');
    bn_assert_same(null, bn_fu_find($comp['behind'], $c->late)['lastPaidAt'], 'late: never paid -> null');
    bn_assert_same(null, bn_fu_find($comp['behind'], $c->pend)['lastPaidAt'], 'pend: a pending claim is not a payment -> null');
    bn_assert_same($c->oldPaidAt, bn_fu_find($comp['behind'], $c->old)['lastPaidAt'], 'old: the day it was paid');
    bn_assert_true($c->partPaidAt !== null, 'part: fixture has an approved row');
    bn_assert_same($c->partPaidAt, bn_fu_find($comp['behind'], $c->part)['lastPaidAt'], 'part: its approved payment date');
});

bn_test('fu_fields_only_in_the_wrapper_not_in_by_type_input', function () use ($bnFu) {
    $c = bn_fu_ctx($bnFu);
    $comp = bn_call('group_compliance_summary', $c->chair, ['groupId' => $c->groupId], [], 200, 'compliance');
    $data = payment_compliance_data(bn_pdo(), $c->groupId, (int) date('Y'), (int) date('n') - 1)['payload'];
    foreach ($data['behind'] as $b) {
        bn_assert_true(!array_key_exists('lateFees', $b) && !array_key_exists('lastPaidAt', $b), 'byType input: no new keys');
    }
    // Every existing behind[] key and value unchanged.
    $after = $comp['behind'];
    foreach ($after as &$r) {
        unset($r['lateFees'], $r['lastPaidAt'], $r['lateFeesError']);
    }
    unset($r);
    bn_assert_same(json_encode($data['behind']), json_encode($after), 'behind[]: existing keys and values unchanged');
});

bn_test('fu_plain_member_gets_403_on_compliance', function () use ($bnFu) {
    $c = bn_fu_ctx($bnFu);
    bn_call('group_compliance_summary', $c->late, ['groupId' => $c->groupId], [], 403, 'member compliance');
});

bn_test('fu_refused_penalty_setup_still_200_with_late_fees_null', function () {
    // 'fixed' daily late fee with no daily amount: the engine refuses it. The
    // follow-up list must still load (it feeds the dashboard and Payments page).
    $chair = bn_fixture_user('FollowUp broken chair');
    $groupId = bn_fixture_group($chair, 'Follow-up broken penalty');
    bn_rules($groupId, [
        'seedMoneyAmount' => '100000.00',
        'seedMoneyRequired' => 1,
        'seedMoneyDueDate' => bn_day(-10),
        'contributionPenaltyEnabled' => 1,
        'contributionPenaltyType' => 'fixed',
        'contributionPenaltyPeriod' => 'day',
        'contributionPenaltyDailyAmount' => null,
        'contributionPenaltyGracePeriodDays' => 0,
    ]);
    $m = bn_fixture_member($groupId, 'member', 'Late, broken rule');
    // Precondition: the engine really refuses this set-up (obligations 501s).
    bn_call('my_obligations', $chair, ['groupId' => $groupId, 'uid' => $m], [], 501, 'obligations refuses the set-up');
    $comp = bn_call('group_compliance_summary', $chair, ['groupId' => $groupId], [], 200, 'compliance still 200');
    $b = bn_fu_find($comp['behind'], $m);
    bn_assert_true($b !== null, 'member is in the follow-up list');
    bn_assert_same('100000.00', $b['owed'], 'owed unchanged');
    bn_assert_same(null, $b['lateFees'], 'lateFees null on refusal');
    bn_assert_true(is_string($b['lateFeesError'] ?? null) && str_contains($b['lateFeesError'], 'contributionPenaltyDailyAmount is not set'), 'lateFeesError carries the engine message');
    // Everything else exactly as payment_compliance_data() built it.
    $data = payment_compliance_data(bn_pdo(), $groupId, (int) date('Y'), (int) date('n') - 1)['payload'];
    $after = $comp;
    unset($after['asOf']);
    foreach ($after['behind'] as &$r) {
        unset($r['lateFees'], $r['lastPaidAt'], $r['lateFeesError']);
    }
    unset($r);
    bn_assert_same(json_encode($data), json_encode($after), 'rest of the response unchanged');
});
