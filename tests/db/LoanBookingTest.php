<?php
/**
 * Loan bookings in advance (owner 2026-12-09): a member books a loan for a month,
 * the month is stored, every member of the group sees the open bookings (never the
 * purpose), and an admin cannot approve a booking before its month starts.
 * Booking deadline / last loan month are SHOWN only (owner: "Show only"), never refused.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require_once __DIR__ . '/../lib/scenario.php';

$bnBook = new stdClass();

function bn_book_ctx(stdClass $c): stdClass
{
    if (isset($c->groupId)) {
        return $c;
    }
    $c->chair = bn_fixture_user('Booking chair');
    $c->groupId = bn_fixture_group($c->chair, 'Bookings');
    bn_rules($c->groupId, [
        'loanInterestRateMonth1' => '10.00',
        'loanInterestRateMonth2' => '10.00',
        'loanInterestRateMonth3' => '10.00',
        'loanInterestCalculationMethod' => 'reduced_balance',
        'loanRulesMaxLoanAmount' => '1000000.00',
        'loanRulesMinRepaymentMonths' => 1,
        'loanRulesMaxRepaymentMonths' => 3,
        'loanRulesMaxActiveLoansByMember' => 1,
        'loanTermBandEnabled' => 0,
        'guarantorsRequired' => 0,
        'requireArrearsClearedBeforeLoan' => 0,
        'requirePenaltiesClearedBeforeLoan' => 0,
        'loanBookingDay' => 15,
        'cycleDurationEndDate' => null,
    ]);
    $c->booker = bn_fixture_member($c->groupId, 'member', 'Booker');
    $c->other = bn_fixture_member($c->groupId, 'member', 'Other member');
    $c->now = new DateTimeImmutable('first day of this month');
    $c->thisMonth = $c->now->format('Y-m');
    $c->nextMonth = $c->now->modify('+1 month')->format('Y-m');
    $c->lastMonth = $c->now->modify('-1 month')->format('Y-m');
    return $c;
}

function bn_book_request(stdClass $c, string $uid, array $extra, int $expect, string $label): array
{
    return bn_call('request_loan', $uid, [], array_merge([
        'groupId' => $c->groupId, 'principalAmount' => '100000', 'repaymentPeriod' => 2,
        'purpose' => '[TEST] medical - private reason',
    ], $extra), $expect, $label);
}

bn_test('booking_months_window_and_deadline', function () {
    $rules = ['loanBookingDay' => 15, 'cycleDurationEndDate' => null];
    $now = new DateTimeImmutable('2026-12-09 10:00:00');
    $months = loan_booking_months($rules, $now);
    bn_assert_same(12, count($months), '12 months without a cycle end');
    bn_assert_same('2026-12', $months[0]['value'], 'starts this month');
    bn_assert_same('December 2026', $months[0]['label'], 'label has the year');
    bn_assert_same('2026-11-15', $months[0]['deadline'], 'this month: 15th of the month before');
    bn_assert_same(true, $months[0]['late'], 'this month is past its deadline');
    bn_assert_same('2027-01', $months[1]['value'], 'next month');
    bn_assert_same('2026-12-15', $months[1]['deadline'], 'next month deadline');
    bn_assert_same(false, $months[1]['late'], 'next month still open on the 9th');
    bn_assert_same('2027-11', $months[11]['value'], 'ends 11 months ahead');

    // Capped at the cycle end month.
    $capped = loan_booking_months(['loanBookingDay' => 31, 'cycleDurationEndDate' => '2027-02-28'], $now);
    bn_assert_same(['2026-12', '2027-01', '2027-02'], array_column($capped, 'value'), 'capped at cycle end');
    bn_assert_same('2026-11-30', $capped[0]['deadline'], 'day 31 clamped to 30 Nov');
    bn_assert_same('2027-01-31', $capped[2]['deadline'], 'day 31 in January');

    // No booking day: no deadline, never late. A cycle that already ended does not cap.
    $open = loan_booking_months(['loanBookingDay' => null, 'cycleDurationEndDate' => '2026-06-30'], $now);
    bn_assert_same(12, count($open), 'an ended cycle does not empty the list');
    bn_assert_same(null, $open[0]['deadline'], 'no deadline');
    bn_assert_same(false, $open[0]['late'], 'never late without a deadline');
});

bn_test('booking_stores_month_and_refuses_bad_months', function () use ($bnBook) {
    $c = bn_book_ctx($bnBook);
    bn_book_request($c, $c->booker, ['targetMonth' => $c->lastMonth], 422, 'past month refused');
    bn_book_request($c, $c->booker, ['targetMonth' => '2026-13'], 422, 'malformed month refused');
    bn_book_request($c, $c->booker, ['targetMonth' => 'next'], 422, 'text month refused');
    bn_book_request($c, $c->booker, ['targetMonth' => $c->now->modify('+12 month')->format('Y-m')], 422,
        'beyond the window refused');
    $d = bn_book_request($c, $c->booker, ['targetMonth' => $c->nextMonth], 201, 'book next month');
    $c->bookedLoan = (string) $d['loan']['loanId'];
    bn_assert_same($c->nextMonth, $d['loan']['targetMonth'] ?? null, 'returned loan carries the month');
    $row = bn_row('SELECT targetMonth, status FROM loans WHERE loanId = :l', [':l' => $c->bookedLoan]);
    bn_assert_same($c->nextMonth, $row['targetMonth'], 'month stored');
    bn_assert_same('pending', $row['status'], 'pending');

    // An old client that sends no month still works; the month is stored as NULL.
    $d2 = bn_book_request($c, $c->other, [], 201, 'no month given');
    $c->otherLoan = (string) $d2['loan']['loanId'];
    $row2 = bn_row('SELECT targetMonth FROM loans WHERE loanId = :l', [':l' => $c->otherLoan]);
    bn_assert_same(null, $row2['targetMonth'], 'omitted month = NULL');
});

bn_test('booking_visible_to_every_member_without_purpose', function () use ($bnBook) {
    $c = bn_book_ctx($bnBook);
    $t = bn_call('group_loan_transparency', $c->other, ['groupId' => $c->groupId], [], 200, 'other member reads');
    $bookings = $t['bookings'] ?? null;
    bn_assert_true(is_array($bookings), 'bookings list present');
    bn_assert_same(2, count($bookings), 'both open bookings listed');
    $mine = null;
    foreach ($bookings as $b) {
        bn_assert_true(!array_key_exists('purpose', $b), 'no purpose key');
        bn_assert_true(!array_key_exists('loanId', $b), 'no loanId key');
        bn_assert_true(!array_key_exists('guarantorName', $b), 'no guarantor key');
        if (($b['uid'] ?? '') === $c->booker) {
            $mine = $b;
        }
    }
    bn_assert_true($mine !== null, "the booker's booking is visible to another member");
    bn_assert_same('100000.00', $mine['amount'], 'amount');
    bn_assert_same($c->nextMonth, $mine['targetMonth'], 'month');
    bn_assert_same(2, $mine['repaymentPeriod'], 'term');
    bn_assert_same('[TEST] Booker', $mine['fullName'], 'name');
    bn_assert_same($c->nextMonth, $bookings[0]['targetMonth'], 'dated bookings first, undated last');
    bn_assert_same('200000.00', $t['summary']['bookedTotal'] ?? null, 'booked total');
    bn_assert_same(2, $t['summary']['bookedCount'] ?? null, 'booked count');

    // Late flag: next month's deadline is the 15th of this month.
    $lateExpected = (int) date('j') > 15;
    bn_assert_same($lateExpected, $mine['late'], 'late flag follows the booking day');

    // Eligibility carries the same month list the server validates against.
    $e = bn_call('loan_eligibility_endpoint', $c->other, ['groupId' => $c->groupId], [], 200, 'eligibility');
    bn_assert_same($c->thisMonth, $e['bookingMonths'][0]['value'] ?? null, 'eligibility months start this month');
    bn_assert_same(15, $e['bookingDay'] ?? null, 'eligibility booking day');
});

bn_test('booking_cannot_be_approved_before_its_month', function () use ($bnBook) {
    $c = bn_book_ctx($bnBook);
    bn_call('approve_loan', $c->chair, [], ['loanId' => $c->bookedLoan], 409, 'approve before the month refused');
    $row = bn_row('SELECT status FROM loans WHERE loanId = :l', [':l' => $c->bookedLoan]);
    bn_assert_same('pending', $row['status'], 'still pending');
    bn_assert_same(0, (int) bn_row('SELECT COUNT(*) AS n FROM loan_repayment_schedule WHERE loanId = :l',
        [':l' => $c->bookedLoan])['n'], 'no schedule written');

    // Once the booked month is this month, approval works (scoped UPDATE on the test loan).
    bn_pdo()->prepare('UPDATE loans SET targetMonth = :m WHERE loanId = :l AND groupId = :g')
        ->execute([':m' => $c->thisMonth, ':l' => $c->bookedLoan, ':g' => $c->groupId]);
    bn_call('approve_loan', $c->chair, [], ['loanId' => $c->bookedLoan], 200, 'approve in the booked month');

    // The undated booking (older form) is refused normally and leaves the list too.
    bn_call('reject_loan', $c->chair, [], ['loanId' => $c->otherLoan, 'rejectionReason' => '[TEST] no'], 200, 'reject');

    $t = bn_call('group_loan_transparency', $c->other, ['groupId' => $c->groupId], [], 200, 'reads again');
    bn_assert_same(0, count($t['bookings']), 'approved and rejected loans leave the bookings list');
    bn_assert_same('0.00', $t['summary']['bookedTotal'], 'booked total back to 0');
});
