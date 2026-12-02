<?php
/**
 * P4-2: the licence client's status (api/lib/licence.php). Pure: no database, no network.
 * The test key reaches the code only through the explicit parameters of bn_licence_status_with() /
 * bn_licence_evaluate(); production calls bn_licence_status(), which reads the empty code constant.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require_once BN_TEST_DIR . '/lib/licence_fixture.php';

/** Status from a stored record, with the test key, this tenant and domain. */
function bn_lic_status(array $stored, int $now = 0): array
{
    return bn_licence_status_with(bn_lic_pub(), BN_LIC_TENANT, 'https://' . BN_LIC_DOMAIN . '/', 'Owner 0999', function () use ($stored) {
        return $stored + ['token' => '', 'last_issued_at' => 0, 'last_check_at' => 0, 'last_error' => ''];
    }, $now ?: bn_lic_now());
}

bn_test('licence_status_unconfigured_is_inert', function () {
    // Key without tenant, tenant without key: still off, and the store is never read.
    $read = false;
    $reader = function () use (&$read) {
        $read = true;
        return ['token' => '', 'last_issued_at' => 0];
    };
    bn_assert_same('unconfigured', bn_licence_status_with('', BN_LIC_TENANT, BN_LIC_DOMAIN, '', $reader, bn_lic_now())['status'], 'no key');
    bn_assert_same('unconfigured', bn_licence_status_with(bn_lic_pub(), '  ', BN_LIC_DOMAIN, '', $reader, bn_lic_now())['status'], 'blank tenant');
    bn_assert_same(false, $read, 'store never read while unconfigured');

    // Shipped state: the constant is empty, so the real entry point answers 'unconfigured'.
    if (BN_LICENCE_PUBLIC_KEY !== '') {
        bn_skip('public key pasted: the shipped-inert check no longer applies');
    }
    $s = bn_licence_status();
    bn_assert_same('unconfigured', $s['status'], 'bn_licence_status()');
    bn_assert_same(false, $s['configured'], 'not configured');
    bn_assert_same(['ok' => false, 'reason' => 'unconfigured'], bn_licence_accept_answer(bn_lic_token(bn_lic_payload())), 'accept is inert');
});

bn_test('licence_status_valid_token_active_and_trial', function () {
    $s = bn_lic_status(['token' => bn_lic_token(bn_lic_payload()), 'last_issued_at' => 0]);
    bn_assert_same('active', $s['status'], 'valid token');
    bn_assert_same('ok', $s['reason'], 'reason');
    bn_assert_same(true, $s['configured'], 'configured');
    bn_assert_same('2027-01-31', $s['paid_until'], 'paid_until');
    bn_assert_same(null, $s['trial_until'], 'no trial');
    bn_assert_same('Owner 0999', $s['contact'], 'contact');

    $trial = bn_lic_payload(['trial' => true, 'trial_until' => '2027-01-14', 'paid_until' => '2027-01-14']);
    $s = bn_lic_status(['token' => bn_lic_token($trial)]);
    bn_assert_same('trial', $s['status'], 'trial token');
    bn_assert_same('2027-01-14', $s['trial_until'], 'trial_until');

    // Trial over: the schedule's grace wins and the status says so (trial_until still reported).
    $s = bn_lic_status(['token' => bn_lic_token($trial)], gmmktime(12, 0, 0, 1, 16, 2027));
    bn_assert_same('grace', $s['status'], 'after trial_until');

    // Only trial === true with a valid date counts.
    bn_assert_same('active', bn_lic_status(['token' => bn_lic_token(bn_lic_payload(['trial' => 'yes', 'trial_until' => '2027-01-14']))])['status'], 'trial not boolean');
    bn_assert_same('active', bn_lic_status(['token' => bn_lic_token(bn_lic_payload(['trial' => true, 'trial_until' => '2027-02-30']))])['status'], 'bad trial date');

    // The verifier's read_only is reported in this app's word.
    bn_assert_same('readonly', bn_lic_status(['token' => bn_lic_token(bn_lic_payload(['status' => 'read_only']))])['status'], 'read_only -> readonly');
    bn_assert_same('suspended', bn_lic_status(['token' => bn_lic_token(bn_lic_payload(['status' => 'suspended']))])['status'], 'suspended');
});

bn_test('licence_status_tampered_or_missing_is_grace', function () {
    $t = json_decode(bn_lic_token(bn_lic_payload(['status' => 'suspended'])), true);
    $t['payload'] = bn_lic_b64(json_encode(bn_lic_payload(), JSON_UNESCAPED_SLASHES));   // suspended edited to active
    $s = bn_lic_status(['token' => json_encode($t), 'last_issued_at' => 0]);
    bn_assert_same('grace', $s['status'], 'tampered stored token');
    bn_assert_same('bad_signature', $s['reason'], 'reason');

    $s = bn_lic_status(['token' => '', 'last_issued_at' => 1700000000]);
    bn_assert_same('grace', $s['status'], 'token deleted after one was accepted');
    bn_assert_same('token_missing', $s['reason'], 'reason');

    $s = bn_lic_status(['token' => bn_lic_token(bn_lic_payload(['domain' => 'other.example']))]);
    bn_assert_same('grace', $s['status'], 'token for another site');

    // A newer token was accepted before: an older stored one does not count.
    $p = bn_lic_payload();
    bn_assert_same('grace', bn_lic_status(['token' => bn_lic_token($p), 'last_issued_at' => $p['issued_at'] + 1])['status'], 'replayed stored token');

    // Never received anything: runs normally (a panel outage never locks a new install).
    bn_assert_same('active', bn_lic_status(['token' => '', 'last_issued_at' => 0])['status'], 'nothing stored yet');
});

bn_test('licence_status_internal_fault_is_active', function () {
    $s = bn_licence_status_with(bn_lic_pub(), BN_LIC_TENANT, BN_LIC_DOMAIN, '', function () {
        throw new RuntimeException('database down');
    }, bn_lic_now());
    bn_assert_same('active', $s['status'], 'reader throws');
    bn_assert_same('error', $s['reason'], 'reason');
});

bn_test('licence_status_never_exposes_token_or_key', function () {
    $token = bn_lic_token(bn_lic_payload());
    $s = bn_lic_status(['token' => $token, 'last_issued_at' => 0, 'last_check_at' => 123, 'last_error' => '']);
    $keys = array_keys($s);
    sort($keys);
    bn_assert_same(['configured', 'contact', 'issued_at', 'last_check_at', 'last_error', 'paid_until', 'reason', 'status', 'trial_until'], $keys, 'whitelisted keys only');
    $json = json_encode($s);
    $t = json_decode($token, true);
    bn_assert_true(strpos($json, $t['sig']) === false, 'no signature in output');
    bn_assert_true(strpos($json, $t['payload']) === false, 'no payload in output');
    bn_assert_true(strpos($json, 'BEGIN PUBLIC KEY') === false, 'no key in output');
    bn_assert_same(123, $s['last_check_at'], 'last_check_at passes through');

    $keys = array_keys(bn_licence_status());
    sort($keys);
    bn_assert_same(['configured', 'contact', 'issued_at', 'last_check_at', 'last_error', 'paid_until', 'reason', 'status', 'trial_until'], $keys, 'unconfigured has the same keys');
});

bn_test('licence_route_is_platform_admin_get', function () {
    bn_assert_same(['GET', 'platform_licence_status'], ROUTES['platform.licence'] ?? null, 'route');
    $r = new ReflectionFunction('platform_licence_status');
    $lines = file($r->getFileName());
    $src = implode('', array_slice($lines, $r->getStartLine() - 1, $r->getEndLine() - $r->getStartLine() + 1));
    $gate = strpos($src, 'require_platform_admin(');
    $read = strpos($src, 'bn_licence_status(');
    bn_assert_true($gate !== false && $read !== false && $gate < $read, 'platform-admin gate runs before the status read');
});
