<?php
/**
 * ONE CLOCK: MySQL NOW() and PHP agree (Malawi time, UTC+2), so a repayment
 * made between 00:00 and 02:00 local falls on exactly one side of a cycle
 * settle. Before config/database.php set the session zone, NOW() was GMT:
 * a settle at 01:00 local recorded cycleEndDate as the PREVIOUS day 23:00, so
 * a next cycle starting that day re-counted the 00:30 repayment's interest.
 *
 * The settle scenario runs on a fixed MySQL clock (SET timestamp) so the
 * HANDLERS write every stamp themselves; the clock is reset in finally.
 * D = yesterday (local), so every mocked time is in the past.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require_once __DIR__ . '/../lib/scenario.php';

/** Run $fn with MySQL NOW() frozen at local 'Y-m-d H:i:s' $at; always reset. */
function bn_clock_at(string $at, callable $fn)
{
    $epoch = (new DateTimeImmutable($at, new DateTimeZone('Africa/Blantyre')))->getTimestamp();
    $pdo = bn_pdo();
    $pdo->exec('SET timestamp = ' . (int) $epoch);
    try {
        return $fn();
    } finally {
        $pdo->exec('SET timestamp = DEFAULT');
    }
}

bn_test('clock_db_and_php_agree', function () {
    bn_assert_same('Africa/Blantyre', date_default_timezone_get(), 'PHP zone (config.php, loaded by tests/bootstrap.php)');
    $pdo = bn_pdo();
    bn_assert_same('+02:00', (string) $pdo->query('SELECT @@session.time_zone')->fetchColumn(), 'DB session zone');
    $dbNow = new DateTimeImmutable((string) $pdo->query('SELECT NOW()')->fetchColumn(), new DateTimeZone('Africa/Blantyre'));
    $phpNow = new DateTimeImmutable(date('Y-m-d H:i:s'), new DateTimeZone('Africa/Blantyre'));
    $diff = abs($dbNow->getTimestamp() - $phpNow->getTimestamp());
    bn_assert_true($diff <= 120, "SELECT NOW() matches PHP date() within 2 minutes (diff {$diff}s)");
    bn_assert_same(date('Y-m-d'), (string) $pdo->query('SELECT CURDATE()')->fetchColumn(), 'CURDATE() is the local date');
});

bn_test('clock_repayment_at_0030_counted_once_across_a_0100_settle', function () {
    $d = substr(bn_day(-1), 0, 10);
    $chair = bn_fixture_user('Clock chair');
    $groupId = bn_fixture_group($chair, 'Clock settle');
    bn_rules($groupId, [
        'seedMoneyAmount' => '100000.00',
        'seedMoneyRequired' => 1,
        'seedMoneyDueDate' => bn_day(30),
        'monthlyContributionAmount' => '0.00',
        'monthlyContributionRequired' => 0,
        'cycleDurationStartDate' => bn_day(-31),
        'cycleDurationEndDate' => null,
        'shareOutReturnsCapital' => 0,
        'shareOutInterestMethod' => 'refund_to_payer',
        'shareOutPenalties' => 0,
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
        'guarantorsRequired' => 0,
        'requireArrearsClearedBeforeLoan' => 0,
        'requirePenaltiesClearedBeforeLoan' => 0,
        'exitPayoutPolicy' => 'none',
        'minMembershipMonths' => 0,
    ]);
    $a = bn_fixture_member($groupId, 'member', 'Clock A');

    // D 00:10: seed money, then a 100,000 / 1-month loan at 15%.
    $loanId = bn_clock_at($d . ' 00:10:00', function () use ($chair, $groupId, $a) {
        $p = bn_call('record_payment', $chair, [], ['groupId' => $groupId, 'targetUid' => $a,
            'paymentType' => 'seed_money', 'paymentMethod' => 'cash', 'amount' => '100000.00'], 201, 'seed');
        // C2: the chair's record for a member counts at once (no approve step).
        bn_assert_same(false, $p['awaitingApproval'], 'seed counted at once');
        $l = bn_call('request_loan', $a, [], ['groupId' => $groupId, 'principalAmount' => '100000',
            'repaymentPeriod' => 1, 'purpose' => '[TEST] clock'], 201, 'request loan');
        bn_call('approve_loan', $chair, [], ['loanId' => $l['loan']['loanId']], 200, 'approve loan');
        return (string) $l['loan']['loanId'];
    });

    // D 00:30 local: repaid in full, 15,000 of it interest.
    $paymentId = bn_clock_at($d . ' 00:30:00', function () use ($chair, $a, $loanId) {
        $r = bn_call('record_repayment', $a, [], ['loanId' => $loanId, 'amount' => '115000.00',
            'paymentMethod' => 'cash'], 201, 'repay 115,000');
        bn_assert_same('15000.00', $r['allocation']['interestPortion'], 'interest portion 15,000');
        bn_call('approve_repayment', $chair, [], ['paymentId' => $r['payment']['paymentId']], 200, 'approve repay');
        return (string) $r['payment']['paymentId'];
    });
    $lp = bn_row('SELECT paidAt, approvedAt FROM loan_payments WHERE paymentId = :p', [':p' => $paymentId]);
    bn_assert_same($d . ' 00:30:00', $lp['paidAt'], 'paidAt is local 00:30 on D');
    bn_assert_same($d . ' 00:30:00', $lp['approvedAt'], 'approvedAt is local 00:30 on D');

    // D 01:00 local: the months-based cycle (no end date) is settled; the
    // handler records NOW() as its end.
    bn_clock_at($d . ' 01:00:00', function () use ($chair, $groupId) {
        bn_call('cycle_settle', $chair, [], ['groupId' => $groupId, 'confirm' => true], 201, 'settle at 01:00');
    });
    $rows = bn_rows("SELECT uid, cycleEndDate, settledAt, totalInterestPaid FROM cycle_payouts "
        . "WHERE groupId = :g AND status = 'settled'", [':g' => $groupId]);
    bn_assert_true(count($rows) > 0, 'cycle 1 settled');
    $cycle1InterestMinor = 0;
    foreach ($rows as $row) {
        // Before the fix this read D-1 23:00:00 (GMT).
        bn_assert_same($d . ' 01:00:00', $row['cycleEndDate'], 'cycleEndDate is local 01:00 on D');
        bn_assert_same($d . ' 01:00:00', $row['settledAt'], 'settledAt is local 01:00 on D');
        $cycle1InterestMinor += money_to_minor($row['totalInterestPaid']);
    }
    bn_assert_same(1500000, $cycle1InterestMinor, 'cycle 1 counts the 00:30 interest once');
    $countBefore = count($rows);

    // Next cycle starting on the settle DATE (00:00): it overlaps the settled
    // window, so it cannot be settled again (under GMT it could, paying twice).
    bn_rules($groupId, ['cycleDurationStartDate' => $d . ' 00:00:00']);
    bn_call('cycle_settle', $chair, [], ['groupId' => $groupId, 'confirm' => true], 409, 'next cycle from D 00:00');
    bn_assert_same($countBefore, (int) bn_row("SELECT COUNT(*) AS n FROM cycle_payouts WHERE groupId = :g",
        [':g' => $groupId])['n'], 'refused settle wrote nothing');

    // Next cycle starting at the recorded end: the 00:30 repayment is outside it.
    bn_rules($groupId, ['cycleDurationStartDate' => $d . ' 01:00:00']);
    $p = bn_call('cycle_payout_preview', $chair, ['groupId' => $groupId], [], 200, 'cycle 2 preview');
    $cycle2InterestMinor = 0;
    foreach ($p['members'] as $m) {
        $cycle2InterestMinor += money_to_minor($m['totalInterestPaid']);
    }
    bn_assert_same(0, $cycle2InterestMinor, 'cycle 2 does not count the 00:30 interest again');
    bn_assert_same(1500000, $cycle1InterestMinor + $cycle2InterestMinor, 'counted exactly once across both cycles');
});
