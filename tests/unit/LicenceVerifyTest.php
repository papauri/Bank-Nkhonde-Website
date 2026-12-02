<?php
/**
 * P4-1: the ported licence verifier (api/lib/licence-verify.php). Pure: no database, no network.
 * A throwaway EC P-256 keypair is generated in-process (tests/lib/licence_fixture.php).
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require_once BN_TEST_DIR . '/lib/licence_fixture.php';

function bn_lic_check(string $token, int $last = 0, string $tenant = BN_LIC_TENANT, string $domain = BN_LIC_DOMAIN, string $slot = 'main'): array
{
    return bn_lv_check_token($token, bn_lic_pub($slot), $tenant, $domain, $last, bn_lic_now());
}

/** Swap one field of the token JSON (payload or sig) for $value. */
function bn_lic_swap(string $token, string $field, string $value): string
{
    $t = json_decode($token, true);
    $t[$field] = $value;
    return json_encode($t);
}

bn_test('licence_verify_good_token', function () {
    $c = bn_lic_check(bn_lic_token(bn_lic_payload()));
    bn_assert_same(true, $c['ok'], 'good token accepted');
    bn_assert_same('ok', $c['reason'], 'reason');
    bn_assert_same(BN_LIC_TENANT, $c['payload']['tenant'], 'payload tenant');

    $r = bn_lv_evaluate(bn_lic_token(bn_lic_payload()), bn_lic_pub(), BN_LIC_TENANT, BN_LIC_DOMAIN, 0, bn_lic_now());
    bn_assert_same('active', $r['status'], 'evaluate status');
    bn_assert_same('server', $r['source'], 'evaluate source');

    // The array form verifies the same way as the JSON string.
    $c2 = bn_lv_check_token(json_decode(bn_lic_token(bn_lic_payload()), true), bn_lic_pub(), BN_LIC_TENANT, BN_LIC_DOMAIN, 0, bn_lic_now());
    bn_assert_same(true, $c2['ok'], 'array token accepted');
});

bn_test('licence_verify_tampered_signature', function () {
    $token = bn_lic_token(bn_lic_payload());
    $t = json_decode($token, true);

    // One flipped byte inside the DER signature.
    $sig = base64_decode(strtr($t['sig'], '-_', '+/') . str_repeat('=', (4 - strlen($t['sig']) % 4) % 4));
    $i = intdiv(strlen($sig), 2);
    $sig[$i] = chr(ord($sig[$i]) ^ 0x01);
    bn_assert_same('bad_signature', bn_lic_check(bn_lic_swap($token, 'sig', bn_lic_b64($sig)))['reason'], 'flipped sig byte');

    // A payload changed after signing (moving paid_until out is the attack) keeps the old signature: refused.
    $forged = bn_lic_b64(json_encode(bn_lic_payload(['paid_until' => '2099-12-31']), JSON_UNESCAPED_SLASHES));
    bn_assert_same('bad_signature', bn_lic_check(bn_lic_swap($token, 'payload', $forged))['reason'], 'edited payload');

    // Signed by a different key.
    bn_assert_same('bad_signature', bn_lic_check(bn_lic_token(bn_lic_payload(), 'other'))['reason'], 'foreign key');

    // No usable public key, and broken token shapes.
    bn_assert_same('bad_public_key', bn_lv_check_token($token, '', BN_LIC_TENANT, BN_LIC_DOMAIN, 0, bn_lic_now())['reason'], 'empty public key');
    bn_assert_same('malformed', bn_lic_check('not json')['reason'], 'not json');
    bn_assert_same('malformed', bn_lic_check(bn_lic_swap($token, 'sig', $t['sig'] . '=='))['reason'], 'padded base64');

    // A tampered token never evaluates to a status of its own: the caller's fallback applies.
    $r = bn_lv_evaluate(bn_lic_swap($token, 'payload', $forged), bn_lic_pub(), BN_LIC_TENANT, BN_LIC_DOMAIN, 0, bn_lic_now(), 'grace');
    bn_assert_same('grace', $r['status'], 'tampered evaluates to fallback');
    bn_assert_same('fallback', $r['source'], 'tampered source');
});

bn_test('licence_verify_wrong_tenant', function () {
    $token = bn_lic_token(bn_lic_payload());
    bn_assert_same('tenant_mismatch', bn_lic_check($token, 0, 'another-tenant')['reason'], 'other tenant');
    bn_assert_same('tenant_mismatch', bn_lic_check($token, 0, '')['reason'], 'empty tenant');
    bn_assert_same(true, bn_lic_check($token, 0, 'BN-TEST')['ok'], 'tenant compare ignores case');
});

bn_test('licence_verify_wrong_domain', function () {
    $token = bn_lic_token(bn_lic_payload());
    bn_assert_same('domain_mismatch', bn_lic_check($token, 0, BN_LIC_TENANT, 'evil.example')['reason'], 'other domain');
    bn_assert_same('domain_mismatch', bn_lic_check($token, 0, BN_LIC_TENANT, 'banknkhonde.example.evil.example')['reason'], 'suffix trick');
    bn_assert_same('domain_mismatch', bn_lic_check($token, 0, BN_LIC_TENANT, '')['reason'], 'no APP_BASE_URL');
    // APP_BASE_URL is a full URL: scheme, www., port, path and case are normalised away.
    bn_assert_same(true, bn_lic_check($token, 0, BN_LIC_TENANT, 'https://www.BankNkhonde.example:443/app/')['ok'], 'normalised URL');
});

bn_test('licence_verify_replay', function () {
    $issued = bn_lic_payload()['issued_at'];
    $token = bn_lic_token(bn_lic_payload());
    bn_assert_same('replayed', bn_lic_check($token, $issued + 1)['reason'], 'older than last accepted');
    bn_assert_same(true, bn_lic_check($token, $issued)['ok'], 'equal issued_at is accepted (same answer re-read)');
    bn_assert_same(true, bn_lic_check($token, $issued - 1)['ok'], 'newer is accepted');
});

bn_test('licence_verify_date_schedule', function () {
    // paid_until 2026-12-31, 7 grace days, 14 read-only days. Every boundary day.
    $s = function (string $today) {
        return bn_lv_schedule_status('2026-12-31', 7, 14, $today);
    };
    bn_assert_same('active', $s('2026-12-31'), 'paid_until itself');
    bn_assert_same('grace', $s('2027-01-01'), 'paid_until + 1');
    bn_assert_same('grace', $s('2027-01-07'), 'grace end');
    bn_assert_same('read_only', $s('2027-01-08'), 'grace end + 1');
    bn_assert_same('read_only', $s('2027-01-21'), 'read-only end');
    bn_assert_same('suspended', $s('2027-01-22'), 'read-only end + 1');
    bn_assert_same('grace', bn_lv_schedule_status('2028-02-28', 1, 0, '2028-02-29'), 'leap day');

    // A current token: the stricter of the server status and the schedule wins.
    $late = bn_lic_payload(['paid_until' => '2026-12-10']);           // now = 2026-12-15, inside 7 grace days
    $r = bn_lv_evaluate(bn_lic_token($late), bn_lic_pub(), BN_LIC_TENANT, BN_LIC_DOMAIN, 0, bn_lic_now());
    bn_assert_same('grace', $r['status'], 'server says active, schedule says grace');

    // An aged-out token (site offline): the schedule alone keeps stepping down.
    $later = bn_lic_now() + 30 * 86400;                               // 2027-01-14
    $r = bn_lv_evaluate(bn_lic_token(bn_lic_payload(['paid_until' => '2026-12-31'])), bn_lic_pub(), BN_LIC_TENANT, BN_LIC_DOMAIN, 0, $later);
    bn_assert_same('read_only', $r['status'], 'stale token steps down');
    bn_assert_same('schedule', $r['source'], 'stale token source');

    // Override: a forced suspension stays while current, and never lapses to a friendlier schedule.
    $forced = bn_lic_payload(['status' => 'suspended', 'override' => true]);
    $r = bn_lv_evaluate(bn_lic_token($forced), bn_lic_pub(), BN_LIC_TENANT, BN_LIC_DOMAIN, 0, $later);
    bn_assert_same('suspended', $r['status'], 'forced suspension after expiry');

    // A clock set back cannot loosen the status: time never runs earlier than the last accepted issued_at.
    $p = bn_lic_payload(['paid_until' => '2026-12-31']);
    $lastSeen = gmmktime(12, 0, 0, 1, 14, 2027);
    $p['issued_at'] = $lastSeen;
    $p['valid_until'] = $lastSeen + 86400;
    $r = bn_lv_evaluate(bn_lic_token($p), bn_lic_pub(), BN_LIC_TENANT, BN_LIC_DOMAIN, $lastSeen, gmmktime(12, 0, 0, 12, 1, 2026));
    bn_assert_same('read_only', $r['status'], 'clock set back to Dec 1 still sees Jan 14');
});

bn_test('licence_verify_bad_payload', function () {
    bn_assert_same('bad_payload', bn_lic_check(bn_lic_token(bn_lic_payload(['v' => 2])))['reason'], 'version');
    bn_assert_same('bad_payload', bn_lic_check(bn_lic_token(bn_lic_payload(['status' => 'free'])))['reason'], 'unknown status');
    bn_assert_same('bad_payload', bn_lic_check(bn_lic_token(bn_lic_payload(['paid_until' => '2026-02-30'])))['reason'], 'impossible date');
    bn_assert_same('bad_payload', bn_lic_check(bn_lic_token(bn_lic_payload(['grace_days' => -1])))['reason'], 'negative grace');
    bn_assert_same('bad_payload', bn_lic_check(bn_lic_token(bn_lic_payload(['tenant' => null])))['reason'], 'no tenant');
    $p = bn_lic_payload();
    bn_assert_same('bad_payload', bn_lic_check(bn_lic_token(bn_lic_payload(['valid_until' => $p['issued_at']])))['reason'], 'valid_until not after issued_at');
});
