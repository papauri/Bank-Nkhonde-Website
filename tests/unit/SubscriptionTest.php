<?php
/**
 * P3-3: group_subscription_state() (api/lib/subscription.php). Pure: no database.
 * Every boundary day: the end date itself is writable, the day after is not.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

function bn_sub(?string $status, ?string $trial, ?string $paid, string $today): array
{
    $row = ['trialEndsAt' => $trial, 'paidUntil' => $paid];
    if ($status !== null) {
        $row['subscriptionStatus'] = $status;
    }
    return group_subscription_state($row, $today);
}

function bn_sub_expect(array $got, string $state, ?int $daysLeft, bool $writable, string $label): void
{
    bn_assert_same($state, $got['state'], $label . ' state');
    bn_assert_same($daysLeft, $got['daysLeft'], $label . ' daysLeft');
    bn_assert_same($writable, $got['writable'], $label . ' writable');
}

bn_test('subscription_trial_boundary_days', function () {
    bn_sub_expect(bn_sub('auto', '2026-12-10', null, '2026-12-09'), 'trial', 1, true, 'day before end');
    bn_sub_expect(bn_sub('auto', '2026-12-10', null, '2026-12-10'), 'trial', 0, true, 'today = trialEndsAt');
    bn_sub_expect(bn_sub('auto', '2026-12-10', null, '2026-12-11'), 'lapsed', 0, false, 'trialEndsAt + 1 day');
    bn_sub_expect(bn_sub('auto', '2027-01-02', null, '2026-12-03'), 'trial', 30, true, '30-day trial on day 1');
});

bn_test('subscription_paid_boundary_days', function () {
    bn_sub_expect(bn_sub('auto', null, '2026-12-10', '2026-12-10'), 'active', 0, true, 'today = paidUntil');
    bn_sub_expect(bn_sub('auto', null, '2026-12-10', '2026-12-11'), 'lapsed', 0, false, 'paidUntil + 1 day');
    // Month and year rollover.
    bn_sub_expect(bn_sub('auto', null, '2026-12-31', '2026-12-31'), 'active', 0, true, 'year end paid');
    bn_sub_expect(bn_sub('auto', null, '2026-12-31', '2027-01-01'), 'lapsed', 0, false, 'new year after paid');
    bn_sub_expect(bn_sub('auto', null, '2028-03-01', '2028-02-28'), 'active', 2, true, 'leap year Feb');
});

bn_test('subscription_paid_wins_over_trial', function () {
    bn_sub_expect(bn_sub('auto', '2026-12-31', '2026-12-05', '2026-12-03'), 'active', 2, true, 'both current: active');
    bn_sub_expect(bn_sub('auto', '2026-12-31', '2026-12-01', '2026-12-03'), 'trial', 28, true, 'paid past, trial current');
    bn_sub_expect(bn_sub('auto', '2026-12-01', '2026-12-02', '2026-12-03'), 'lapsed', 0, false, 'both past');
});

bn_test('subscription_status_overrides_dates', function () {
    // 1. suspended is never writable, even with a future paidUntil.
    bn_sub_expect(bn_sub('suspended', '2030-01-01', '2030-01-01', '2026-12-03'), 'suspended', null, false, 'suspended future');
    bn_sub_expect(bn_sub('suspended', null, null, '2026-12-03'), 'suspended', null, false, 'suspended no dates');
    // 2. exempt is always writable, even with past dates.
    bn_sub_expect(bn_sub('exempt', '2020-01-01', '2020-01-01', '2026-12-03'), 'exempt', null, true, 'exempt past');
    bn_sub_expect(bn_sub('exempt', null, null, '2026-12-03'), 'exempt', null, true, 'exempt no dates');
});

bn_test('subscription_unmanaged_existing_groups_stay_writable', function () {
    bn_sub_expect(bn_sub('auto', null, null, '2026-12-03'), 'unmanaged', null, true, 'auto + both NULL');
    bn_sub_expect(bn_sub(null, null, null, '2026-12-03'), 'unmanaged', null, true, 'missing status column value');
    bn_sub_expect(bn_sub('auto', '', '', '2026-12-03'), 'unmanaged', null, true, 'empty strings = NULL');
});

bn_test('subscription_bad_dates_fail_closed', function () {
    // A present but unreadable date never grants access and is not "unmanaged".
    bn_sub_expect(bn_sub('auto', '0000-00-00', null, '2026-12-03'), 'lapsed', 0, false, 'zero date');
    bn_sub_expect(bn_sub('auto', null, '2026-02-30', '2026-01-01'), 'lapsed', 0, false, 'impossible date');
    // DATETIME-shaped values are read by their date part.
    bn_sub_expect(bn_sub('auto', '2026-12-10 00:00:00', null, '2026-12-10'), 'trial', 0, true, 'datetime value');
    bn_assert_throws(InvalidArgumentException::class, function () {
        group_subscription_state(['trialEndsAt' => null, 'paidUntil' => null], '03/12/2026');
    }, 'bad today');
});
