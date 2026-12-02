<?php
/**
 * P3-5: a new group gets a free trial (TRIAL_DAYS, default 30) and the
 * platform owner gets one mail (OWNER_NOTIFY_EMAIL). D5: a chair's second
 * group gets no trial (trialEndsAt = today). Mail goes to the test double
 * outbox only; nothing is sent.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require_once __DIR__ . '/../lib/scenario.php';

/**
 * Run $fn with env vars set (null = unset), restoring the previous values.
 */
function bn_su_with_env(array $vars, callable $fn)
{
    $saved = [];
    foreach ($vars as $k => $v) {
        $saved[$k] = getenv($k);
        putenv($v === null ? $k : $k . '=' . $v);
    }
    try {
        return $fn();
    } finally {
        foreach ($saved as $k => $old) {
            putenv($old === false ? $k : $k . '=' . $old);
        }
    }
}

function bn_su_trial(string $groupId): ?string
{
    $row = bn_row('SELECT trialEndsAt, paidUntil, subscriptionStatus FROM `groups` WHERE groupId = :g',
        [':g' => $groupId]);
    bn_assert_same(null, $row['paidUntil'], 'new group paidUntil');
    bn_assert_same('auto', $row['subscriptionStatus'], 'new group subscriptionStatus');
    return $row['trialEndsAt'] === null ? null : substr((string) $row['trialEndsAt'], 0, 10);
}

function bn_su_ymd(int $offsetDays): string
{
    return substr(bn_day($offsetDays), 0, 10);
}

bn_test('signup_default_trial_30_days_and_one_owner_mail', function () {
    bn_su_with_env(['TRIAL_DAYS' => null, 'OWNER_NOTIFY_EMAIL' => 'owner-notify@example.invalid'], function () {
        $chair = bn_fixture_user('Signup chair');
        $groupId = bn_fixture_group($chair, 'Signup <b>& co</b>');
        bn_assert_same(bn_su_ymd(30), bn_su_trial($groupId), 'trialEndsAt = today + 30');

        $out = $GLOBALS['__bn_fixture_group_outbox'];
        bn_assert_same(1, count($out), 'outbox count');
        bn_assert_same('owner-notify@example.invalid', $out[0]['to'], 'mail recipient');
        bn_assert_true(strpos($out[0]['subject'], '[TEST] Signup') !== false, 'subject has the group name');
        bn_assert_true(strpos($out[0]['text'], '[TEST] Signup chair') !== false, 'text has the chair name');
        bn_assert_true(strpos($out[0]['text'], $chair . '@example.invalid') !== false, 'text has the chair email');
        bn_assert_true(strpos($out[0]['text'], bn_su_ymd(30)) !== false, 'text has the trial end');
        bn_assert_true(strpos($out[0]['html'], '<b>') === false, 'html escapes the group name');

        $g = bn_call('get_group', $chair, ['groupId' => $groupId], [], 200, 'groups.get');
        bn_assert_same('trial', $g['subscription']['state'], 'subscription.state');
        bn_assert_same(30, $g['subscription']['daysLeft'], 'subscription.daysLeft');
    });
});

bn_test('signup_empty_owner_address_sends_nothing', function () {
    bn_su_with_env(['TRIAL_DAYS' => null, 'OWNER_NOTIFY_EMAIL' => ''], function () {
        $chair = bn_fixture_user('Signup quiet chair');
        $groupId = bn_fixture_group($chair, 'Signup quiet');
        bn_assert_same(0, count($GLOBALS['__bn_fixture_group_outbox']), 'outbox count');
        bn_assert_same(bn_su_ymd(30), bn_su_trial($groupId), 'trial still set');
    });
    bn_su_with_env(['TRIAL_DAYS' => null, 'OWNER_NOTIFY_EMAIL' => null], function () {
        $chair = bn_fixture_user('Signup unset chair');
        bn_fixture_group($chair, 'Signup unset');
        bn_assert_same(0, count($GLOBALS['__bn_fixture_group_outbox']), 'outbox count with the key unset');
    });
});

bn_test('signup_trial_days_env_validation', function () {
    $cases = ['7' => 7, '0' => 30, '-5' => 30, 'abc' => 30, '30abc' => 30, '1' => 1];
    foreach ($cases as $env => $days) {
        bn_su_with_env(['TRIAL_DAYS' => (string) $env, 'OWNER_NOTIFY_EMAIL' => ''], function () use ($env, $days) {
            $chair = bn_fixture_user('Signup days chair');
            $groupId = bn_fixture_group($chair, 'Signup days');
            bn_assert_same(bn_su_ymd($days), bn_su_trial($groupId), "TRIAL_DAYS='{$env}'");
        });
    }
});

bn_test('signup_second_group_of_same_chair_gets_no_trial_d5', function () {
    bn_su_with_env(['TRIAL_DAYS' => null, 'OWNER_NOTIFY_EMAIL' => 'owner-notify@example.invalid'], function () {
        $chair = bn_fixture_user('Signup repeat chair');
        $first = bn_fixture_group($chair, 'Signup first');
        bn_assert_same(bn_su_ymd(30), bn_su_trial($first), 'first group trial');

        $second = bn_fixture_group($chair, 'Signup second');
        bn_assert_same(bn_su_ymd(0), bn_su_trial($second), 'second group trialEndsAt = today');
        $out = $GLOBALS['__bn_fixture_group_outbox'];
        bn_assert_same(1, count($out), 'outbox count');
        bn_assert_true(strpos($out[0]['text'], 'no trial: existing chair') !== false, 'mail says no trial');

        // Writable today (the last trial day), and the first group keeps its trial.
        bn_call('update_rules', $chair, [], ['groupId' => $second, 'seedMoneyAmount' => '1000.00'], 200,
            'second group writable today');
        bn_assert_same(bn_su_ymd(30), bn_su_trial($first), 'first group trial unchanged');
    });
});
