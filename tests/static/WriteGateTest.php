<?php
/**
 * P3-4: every POST route either reaches the read-only gate or is on the
 * reviewed exempt list. Source checks only, no database.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

function bn_handler_source(string $fn): string
{
    $r = new ReflectionFunction($fn);
    $lines = file($r->getFileName());
    return implode('', array_slice($lines, $r->getStartLine() - 1, $r->getEndLine() - $r->getStartLine() + 1));
}

bn_test('write_gate_every_post_route_is_gated_or_exempt', function () {
    $bad = [];
    $count = 0;
    foreach (ROUTES as $action => [$method, $fn]) {
        if ($method !== 'POST') {
            continue;
        }
        $count++;
        if (bn_route_is_exempt($action)) {
            continue;
        }
        $src = bn_handler_source($fn);
        if (strpos($src, 'require_role(') === false && strpos($src, 'group_is_writable(') === false) {
            $bad[] = $action . ' (' . $fn . ')';
        }
    }
    bn_assert_true($count > 0, 'found POST routes');
    bn_assert_same([], $bad, 'POST routes with no write gate');
});

bn_test('write_gate_exempt_list_is_pinned', function () {
    // Adding to this list opens a write on a lapsed group: it must be a
    // deliberate, reviewed change (LAUNCH_PLAN P3-4 + D4).
    bn_assert_same([
        'register', 'login', 'logout', 'password.reset.*',
        'members.sendPasswordReset',   // SECURITY_PLAN correction 8 (owner 2026-12-09): account security
        'email.verify.*', 'profile.*',
        'notifications.read', 'notifications.readAll', 'notifications.dismiss',
        'groups.create', 'platform.*', 'cycle.settle', 'cycle.payout.adjust', 'lifecycle.exit', 'lifecycle.settle',
    ], BN_WRITE_GATE_EXEMPT, 'BN_WRITE_GATE_EXEMPT');

    // Every entry matches at least one real route (no stale or misspelt entry).
    foreach (BN_WRITE_GATE_EXEMPT as $entry) {
        $hit = false;
        foreach (array_keys(ROUTES) as $action) {
            if ($action === $entry || (substr($entry, -2) === '.*' && strpos($action, substr($entry, 0, -1)) === 0)) {
                $hit = true;
                break;
            }
        }
        bn_assert_true($hit, "exempt entry '{$entry}' matches a route");
    }
});

bn_test('write_gate_flag_matching', function () {
    bn_assert_same(false, bn_route_is_write('cycle.settle', 'POST'), 'cycle.settle (D4)');
    bn_assert_same(false, bn_route_is_write('cycle.payout.adjust', 'POST'), 'cycle.payout.adjust (D4, preview only)');
    bn_assert_same(false, bn_route_is_write('lifecycle.exit', 'POST'), 'lifecycle.exit (D4)');
    bn_assert_same(false, bn_route_is_write('profile.update', 'POST'), 'profile.* wildcard');
    bn_assert_same(false, bn_route_is_write('password.reset.perform', 'POST'), 'password.reset.* wildcard');
    bn_assert_same(false, bn_route_is_write('email.verify.confirm', 'POST'), 'email.verify.* wildcard');
    bn_assert_same(true, bn_route_is_write('email.verifyX', 'POST'), 'email.verify prefix needs the dot');
    bn_assert_same(false, bn_route_is_write('platform.setSubscription', 'POST'), 'platform.* wildcard');
    bn_assert_same(true, bn_route_is_write('payments.record', 'POST'), 'payments.record');
    bn_assert_same(true, bn_route_is_write('codes.redeem', 'POST'), 'codes.redeem');
    bn_assert_same(true, bn_route_is_write('profileX', 'POST'), 'prefix needs the dot');
    bn_assert_same(true, bn_route_is_write('profile.', 'POST'), 'bare prefix is not an action');
    bn_assert_same(true, bn_route_is_write('platform', 'POST'), 'platform without dot');
    bn_assert_same(false, bn_route_is_write('payments.list', 'GET'), 'GET is never a write');
    // MEMBER_EDIT_PLAN: the member's own email change + confirm are account security (profile.*); the admin
    // edits (details and email) are group data and stay behind the read-only gate.
    bn_assert_same(false, bn_route_is_write('profile.changeEmail', 'POST'), 'profile.changeEmail (profile.*)');
    bn_assert_same(false, bn_route_is_write('profile.confirmEmail', 'POST'), 'profile.confirmEmail (profile.*)');
    bn_assert_same(true, bn_route_is_write('members.changeEmail', 'POST'), 'members.changeEmail is gated');
    bn_assert_same(true, bn_route_is_write('members.update', 'POST'), 'members.update is gated');
});

bn_test('write_gate_router_and_harness_use_the_shared_flag', function () {
    $index = (string) file_get_contents(BN_TEST_ROOT . '/api/index.php');
    bn_assert_true(strpos($index, 'bn_set_request_write(bn_route_is_write($action, $method))') !== false,
        'api/index.php sets the flag from bn_route_is_write');
    $call = (string) file_get_contents(BN_TEST_DIR . '/lib/call.php');
    bn_assert_true(strpos($call, 'bn_set_request_write(bn_route_is_write($action, $method))') !== false,
        'tests/lib/call.php mirrors the router');

    $rr = bn_handler_source('require_role');
    $member = strpos($rr, "json_error('You do not have permission to perform this action.', 403)");
    $gate = strpos($rr, 'group_is_writable(');
    bn_assert_true($member !== false && $gate !== false && $member < $gate,
        'require_role checks membership (403) before writability (402)');
});
