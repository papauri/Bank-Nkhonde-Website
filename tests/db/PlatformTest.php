<?php
/**
 * P3-6: platform-admin API. Only users.isPlatformAdmin = 1 (re-read on every
 * call) may list groups or change a group's subscription; extending a lapsed
 * [TEST] group makes it writable again.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require_once __DIR__ . '/../lib/scenario.php';

function bn_pf_flag(string $uid, int $flag): void
{
    if (!in_array($uid, bn_ledger_load()['users'], true)) {
        throw new LogicException('bn_pf_flag: not a ledger test user.');
    }
    $stmt = bn_pdo()->prepare(
        "UPDATE users SET isPlatformAdmin = :f WHERE uid = :u AND email LIKE '%@example.invalid'"
    );
    $stmt->execute([':f' => $flag, ':u' => $uid]);
    if ($stmt->rowCount() > 1) {
        throw new LogicException('bn_pf_flag touched more than one row.');
    }
}

function bn_pf_ymd(int $offsetDays): string
{
    return substr(bn_day($offsetDays), 0, 10);
}

function bn_pf_lapse(string $groupId): void
{
    bn_assert_test_group($groupId);
    $stmt = bn_pdo()->prepare(
        "UPDATE `groups` SET trialEndsAt = :t, paidUntil = NULL, subscriptionStatus = 'auto' WHERE groupId = :g"
    );
    $stmt->execute([':t' => bn_pf_ymd(-1), ':g' => $groupId]);
}

$bnPf = new stdClass();

function bn_pf_ctx(stdClass $c): stdClass
{
    if (isset($c->groupId)) {
        return $c;
    }
    $c->chair = bn_fixture_user('Platform chair');
    $c->groupId = bn_fixture_group($c->chair, 'Platform');
    $c->admin = bn_fixture_user('Platform admin');
    bn_pf_flag($c->admin, 1);
    return $c;
}

bn_test('platform_non_admin_gets_403_and_anonymous_401', function () use ($bnPf) {
    $c = bn_pf_ctx($bnPf);
    // The group chair is NOT a platform admin.
    bn_call('platform_list_groups', $c->chair, [], [], 403, 'chair lists groups');
    bn_call('platform_set_subscription', $c->chair, [], ['groupId' => $c->groupId, 'extendDays' => 30], 403,
        'chair extends own group');
    bn_call('platform_list_groups', null, [], [], 401, 'anonymous list');
    bn_call('platform_set_subscription', null, [], ['groupId' => $c->groupId, 'extendDays' => 30], 401,
        'anonymous set');
    $row = bn_row('SELECT paidUntil FROM `groups` WHERE groupId = :g', [':g' => $c->groupId]);
    bn_assert_same(null, $row['paidUntil'], 'paidUntil unchanged after refused calls');
});

bn_test('platform_admin_lists_groups', function () use ($bnPf) {
    $c = bn_pf_ctx($bnPf);
    $d = bn_call('platform_list_groups', $c->admin, [], [], 200, 'admin lists groups');
    $mine = null;
    foreach ($d['groups'] as $g) {
        if ($g['groupId'] === $c->groupId) {
            $mine = $g;
        }
    }
    bn_assert_true($mine !== null, 'test group is listed');
    bn_assert_same('trial', $mine['state'], 'state');
    bn_assert_same(bn_pf_ymd(30), substr((string) $mine['trialEndsAt'], 0, 10), 'trialEndsAt');
    bn_assert_same(1, $mine['memberCount'], 'memberCount');
    bn_assert_same('[TEST] Platform chair', $mine['chairName'], 'chairName');
    bn_assert_same($c->chair . '@example.invalid', $mine['chairEmail'], 'chairEmail');
    bn_assert_same('auto', $mine['subscriptionStatus'], 'subscriptionStatus');
    bn_assert_true(isset($mine['createdAt']), 'createdAt');
});

bn_test('platform_extend_reopens_a_lapsed_group', function () use ($bnPf) {
    $c = bn_pf_ctx($bnPf);
    bn_pf_lapse($c->groupId);
    bn_call('update_rules', $c->chair, [], ['groupId' => $c->groupId, 'seedMoneyAmount' => '1000.00'], 402,
        'lapsed group refuses a write');

    // Lapsed: extend counts from today, not from the old date.
    $d = bn_call('platform_set_subscription', $c->admin, [], ['groupId' => $c->groupId, 'extendDays' => 30], 200,
        'extend 30 days');
    bn_assert_same(bn_pf_ymd(30), $d['paidUntil'], 'paidUntil = today + 30');
    bn_assert_same('active', $d['state'], 'state active');

    bn_call('update_rules', $c->chair, [], ['groupId' => $c->groupId, 'seedMoneyAmount' => '1000.00'], 200,
        'writable again');

    // Still paid: extend counts from paidUntil.
    $d = bn_call('platform_set_subscription', $c->admin, [], ['groupId' => $c->groupId, 'extendDays' => '5'], 200,
        'extend 5 more');
    bn_assert_same(bn_pf_ymd(35), $d['paidUntil'], 'paidUntil = old paidUntil + 5');
});

bn_test('platform_set_subscription_validates_input', function () use ($bnPf) {
    $c = bn_pf_ctx($bnPf);
    $g = $c->groupId;
    $bad = [
        'impossible date' => ['groupId' => $g, 'paidUntil' => '2026-02-30'],
        'wrong format' => ['groupId' => $g, 'trialEndsAt' => '03/12/2026'],
        'clear paidUntil (null)' => ['groupId' => $g, 'paidUntil' => null],
        'clear trialEndsAt (empty)' => ['groupId' => $g, 'trialEndsAt' => ''],
        'extendDays 0' => ['groupId' => $g, 'extendDays' => 0],
        'extendDays 367' => ['groupId' => $g, 'extendDays' => 367],
        'extendDays bool' => ['groupId' => $g, 'extendDays' => true],
        'extendDays decimal' => ['groupId' => $g, 'extendDays' => '1.5'],
        'paidUntil + extendDays' => ['groupId' => $g, 'paidUntil' => '2027-01-01', 'extendDays' => 5],
        'bad status' => ['groupId' => $g, 'subscriptionStatus' => 'free'],
        'nothing to change' => ['groupId' => $g],
        'no groupId' => ['extendDays' => 5],
    ];
    $before = bn_row('SELECT trialEndsAt, paidUntil, subscriptionStatus FROM `groups` WHERE groupId = :g', [':g' => $g]);
    foreach ($bad as $label => $body) {
        bn_call('platform_set_subscription', $c->admin, [], $body, 422, $label);
    }
    bn_call('platform_set_subscription', $c->admin, [], ['groupId' => 'no-such-group', 'extendDays' => 5], 404,
        'unknown group');
    $after = bn_row('SELECT trialEndsAt, paidUntil, subscriptionStatus FROM `groups` WHERE groupId = :g', [':g' => $g]);
    bn_assert_same($before, $after, 'refused calls changed nothing');
});

bn_test('platform_set_dates_status_and_flag_is_reread', function () use ($bnPf) {
    $c = bn_pf_ctx($bnPf);
    $d = bn_call('platform_set_subscription', $c->admin, [], ['groupId' => $c->groupId,
        'trialEndsAt' => bn_pf_ymd(10), 'paidUntil' => bn_pf_ymd(-1), 'subscriptionStatus' => 'suspended'], 200,
        'suspend');
    bn_assert_same('suspended', $d['state'], 'state suspended');
    bn_assert_same(bn_pf_ymd(10), $d['trialEndsAt'], 'trialEndsAt set');
    bn_assert_same(bn_pf_ymd(-1), $d['paidUntil'], 'paidUntil set to a past date');
    bn_call('update_rules', $c->chair, [], ['groupId' => $c->groupId, 'seedMoneyAmount' => '1000.00'], 402,
        'suspended group refuses a write');

    $d = bn_call('platform_set_subscription', $c->admin, [], ['groupId' => $c->groupId,
        'subscriptionStatus' => 'auto'], 200, 'unsuspend');
    bn_assert_same('trial', $d['state'], 'back on trial');

    // The flag is re-read from the DB on every call: revoking it takes effect at once.
    bn_pf_flag($c->admin, 0);
    bn_call('platform_list_groups', $c->admin, [], [], 403, 'revoked admin');
    bn_pf_flag($c->admin, 1);
});

bn_test('platform_verify_user_marks_email_confirmed_admin_only', function () {
    $admin = bn_fixture_user('Verify platform admin');
    bn_pf_flag($admin, 1);
    $target = bn_fixture_user('Verify target');
    bn_fixture_set_verified($target, 0);
    $stmt = bn_pdo()->prepare("UPDATE users SET emailVerifyTokenHash = :h, emailVerifyExpiresAt = NOW() + INTERVAL 1 DAY "
        . "WHERE uid = :u AND email LIKE '%@example.invalid'");
    $stmt->execute([':h' => str_repeat('b', 64), ':u' => $target]);

    bn_call('platform_verify_user', $target, [], ['uid' => $target], 403, 'a non-admin verifies itself');
    bn_call('platform_verify_user', null, [], ['uid' => $target], 401, 'anonymous');
    bn_assert_same(0, (int) bn_row('SELECT emailVerified FROM users WHERE uid = :u', [':u' => $target])['emailVerified'],
        'still unverified after refused calls');

    bn_call('platform_verify_user', $admin, [], [], 422, 'no key');
    bn_call('platform_verify_user', $admin, [], ['email' => 'nobody-' . bin2hex(random_bytes(4)) . '@example.invalid'],
        404, 'unknown email');

    $d = bn_call('platform_verify_user', $admin, [], ['email' => strtoupper($target . '@example.invalid')], 200,
        'verify by email (case-insensitive)');
    bn_assert_same($target, $d['uid'], 'uid');
    bn_assert_same(false, $d['wasVerified'], 'was not verified');
    $u = bn_row('SELECT emailVerified, emailVerifyTokenHash FROM users WHERE uid = :u', [':u' => $target]);
    bn_assert_same(1, (int) $u['emailVerified'], 'verified');
    bn_assert_same(null, $u['emailVerifyTokenHash'], 'link cleared');
    bn_assert_same(false, bn_route_is_write('platform.verifyUser', 'POST'), 'exempt under platform.*');
});
