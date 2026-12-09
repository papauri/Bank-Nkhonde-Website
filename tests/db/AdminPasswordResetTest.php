<?php
/**
 * SECURITY_PLAN A5 (owner 2026-12-09): an admin emails a member a password reset
 * link (members.sendPasswordReset) through the SAME token helper as "Forgot
 * password"; "your password was changed" goes out after any password change.
 * Mail goes to the bootstrap double only; nothing is sent.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require_once __DIR__ . '/../lib/scenario.php';

const BN_APR_GENERIC = ['success' => true, 'message' => 'If that email is registered, a reset link has been sent.'];

/** The reset token in a captured mail (text and html must agree). */
function bn_apr_token(array $mail): string
{
    $re = '/' . preg_quote('https://bank.example.invalid/app/pages/reset_password.html?token=', '/') . '([0-9a-f]{64})/';
    if (preg_match($re, $mail['text'], $mt) !== 1 || preg_match($re, $mail['html'], $mh) !== 1 || $mt[1] !== $mh[1]) {
        throw new BnAssertFail('reset link missing from the mail text or html');
    }
    return $mt[1];
}

function bn_apr_resets(string $uid): array
{
    return bn_rows('SELECT tokenHash, usedAt FROM password_resets WHERE uid = :u ORDER BY resetId', [':u' => $uid]);
}

/** Activity "what" lines the caller sees for the group. */
function bn_apr_activity(string $groupId, string $uid): array
{
    $d = bn_call('activity_list', $uid, ['groupId' => $groupId, 'perPage' => 'all'], [], 200, 'activity.list');
    return array_map(fn ($r) => $r['what'] . '|' . ($r['forName'] ?? ''), $d['rows']);
}

/** A group with chair, admin, treasurer, two members. */
function bn_apr_group(string $label): array
{
    $chair = bn_fixture_user($label . ' chair');
    $g = bn_fixture_group($chair, $label);
    return [
        'g' => $g,
        'chair' => $chair,
        'admin' => bn_fixture_member($g, 'admin', $label . ' admin'),
        'treasurer' => bn_fixture_member($g, 'treasurer', $label . ' treasurer'),
        'target' => bn_fixture_member($g, 'member', $label . ' target'),
        'other' => bn_fixture_member($g, 'member', $label . ' other'),
    ];
}

bn_test('admin_reset_mails_the_stored_address_once_hash_only_and_shows_in_own_activity', function () {
    bn_with_env(bn_mail_env(), function () {
        $f = bn_apr_group('APR send');
        $stored = $f['target'] . '@example.invalid';

        // members.email differs from users.email: the mail must use users.email.
        bn_assert_test_group($f['g']);
        $up = bn_pdo()->prepare('UPDATE members SET email = :e WHERE groupId = :g AND uid = :u');
        $up->execute([':e' => 'decoy_' . bin2hex(random_bytes(4)) . '@example.invalid', ':g' => $f['g'], ':u' => $f['target']]);
        bn_assert_same(1, $up->rowCount(), 'members.email changed (one row)');

        $d = bn_call('send_member_password_reset', $f['admin'], [], ['groupId' => $f['g'], 'uid' => $f['target']],
            200, 'admin sends reset');
        bn_assert_same(true, $d['sent'], 'sent');
        bn_assert_same('t***@example.invalid', $d['sentTo'], 'masked address');

        $out = $GLOBALS['__bn_outbox'];
        bn_assert_same(1, count($out), 'one mail');
        bn_assert_same($stored, $out[0]['to'], 'to the stored users.email');
        $token = bn_apr_token($out[0]);
        bn_assert_true(strpos(json_encode($d), $token) === false, 'token not in the response');

        $rows = bn_apr_resets($f['target']);
        bn_assert_same(1, count($rows), 'one password_resets row');
        bn_assert_same(hash('sha256', $token), $rows[0]['tokenHash'], 'sha256 stored');
        bn_assert_true($rows[0]['tokenHash'] !== $token, 'raw token not stored');

        $audit = bn_rows("SELECT performedBy, entityId, changesAfterJson FROM audit_logs "
            . "WHERE groupId = :g AND action = 'members.passwordResetSent'", [':g' => $f['g']]);
        bn_assert_same(1, count($audit), 'one audit row');
        bn_assert_same($f['admin'], $audit[0]['performedBy'], 'audit: who');
        bn_assert_same($f['target'], $audit[0]['entityId'], 'audit: whom');
        bn_assert_true(strpos((string) $audit[0]['changesAfterJson'], $token) === false, 'token not in the audit');

        $line = 'Password reset email sent|[TEST] APR send target';
        bn_assert_true(in_array($line, bn_apr_activity($f['g'], $f['target']), true), 'target sees it');
        bn_assert_true(in_array($line, bn_apr_activity($f['g'], $f['admin']), true), 'admin sees it');
        bn_assert_true(!in_array($line, bn_apr_activity($f['g'], $f['other']), true), 'another member does not');

        // The member uses the link: password set + "your password was changed" to the stored address.
        bn_call('perform_password_reset', null, [], ['token' => $token, 'password' => 'brand-new-pass-1'], 200, // allow-secret (test-account password)
            'perform reset');
        $n = $GLOBALS['__bn_outbox'];
        bn_assert_same(1, count($n), 'one notice');
        bn_assert_same($stored, $n[0]['to'], 'notice to the stored address');
        bn_assert_same('Your Bank Nkhonde password was changed', $n[0]['subject'], 'notice subject');
        bn_assert_true(strpos($n[0]['text'], 'If this was not you, use Forgot password on the login page or contact your group admin.') !== false,
            'notice text');
        bn_assert_true(strpos($n[0]['text'], 'reset_password.html') === false, 'notice carries no reset link');
    });
});

bn_test('admin_reset_roles_and_group_scope', function () {
    bn_with_env(bn_mail_env(), function () {
        $f = bn_apr_group('APR scope');
        $body = ['groupId' => $f['g'], 'uid' => $f['target']];

        bn_call('send_member_password_reset', $f['other'], [], $body, 403, 'member caller');
        bn_call('send_member_password_reset', null, [], $body, 401, 'anonymous');
        bn_assert_same(0, count(bn_apr_resets($f['target'])), 'refused callers created no token');
        bn_assert_same(0, count($GLOBALS['__bn_outbox']), 'no mail');

        $chair2 = bn_fixture_user('APR other chair');
        bn_fixture_group($chair2, 'APR other group');
        bn_call('send_member_password_reset', $f['admin'], [], ['groupId' => $f['g'], 'uid' => $chair2], 404,
            'uid in another group');
        bn_call('send_member_password_reset', $f['admin'], [], ['groupId' => $f['g'], 'uid' => 'test_nobody'], 404,
            'unknown uid');
        bn_assert_same(0, count(bn_apr_resets($chair2)), 'no token for the outsider');
        bn_call('send_member_password_reset', $f['admin'], [], ['groupId' => $f['g']], 422, 'uid missing');

        bn_call('send_member_password_reset', $f['treasurer'], [], $body, 200, 'treasurer may send');
        bn_call('send_member_password_reset', $f['chair'], [], $body, 200, 'senior admin may send');
        bn_assert_true(bn_route_is_exempt('members.sendPasswordReset'), 'exempt from the read-only write gate');
    });
});

bn_test('admin_reset_fourth_send_in_15_minutes_is_429_and_only_the_newest_link_works', function () {
    bn_with_env(bn_mail_env(), function () {
        $f = bn_apr_group('APR limit');
        $body = ['groupId' => $f['g'], 'uid' => $f['target']];
        $tokens = [];
        for ($i = 1; $i <= 3; $i++) {
            bn_call('send_member_password_reset', $f['admin'], [], $body, 200, "send {$i}");
            $tokens[] = bn_apr_token($GLOBALS['__bn_outbox'][0]);
        }
        $e = bn_call('send_member_password_reset', $f['admin'], [], $body, 429, 'send 4');
        bn_assert_true(!isset($e['sent']), 'no sent flag on 429');
        bn_assert_same(0, count($GLOBALS['__bn_outbox']), 'no mail on 429');
        bn_assert_same(3, count(bn_apr_resets($f['target'])), 'no 4th token row');
        bn_assert_same(3, (int) bn_row("SELECT COUNT(*) AS n FROM audit_logs WHERE groupId = :g "
            . "AND action = 'members.passwordResetSent' AND entityId = :u", [':g' => $f['g'], ':u' => $f['target']])['n'],
            'three audit rows (one per real send, none for the 429)');

        // The public path shares the limit and still answers byte-identically.
        $pub = bn_call('request_password_reset', null, [], ['email' => $f['target'] . '@example.invalid'], 200,
            'public request while limited');
        bn_assert_same(BN_APR_GENERIC, $pub, 'generic response');
        bn_assert_same(0, count($GLOBALS['__bn_outbox']), 'no public mail while limited');

        bn_call('perform_password_reset', null, [], ['token' => $tokens[0], 'password' => 'brand-new-pass-2'], 400, // allow-secret (test-account password)
            'older link retired');
        bn_call('perform_password_reset', null, [], ['token' => $tokens[2], 'password' => 'brand-new-pass-2'], 200, // allow-secret (test-account password)
            'newest link works');
    });
});

bn_test('admin_reset_without_mail_configured_is_an_error_never_sent', function () {
    bn_with_env(bn_mail_env(false), function () {
        $f = bn_apr_group('APR nomail');
        $e = bn_call('send_member_password_reset', $f['admin'], [], ['groupId' => $f['g'], 'uid' => $f['target']], 503,
            'mail not configured');
        bn_assert_true(!isset($e['sent']), 'no sent flag');
        bn_assert_same(false, $e['ok'], 'error envelope');
        bn_assert_same(0, count(bn_apr_resets($f['target'])), 'no token row');
        bn_assert_same(0, count($GLOBALS['__bn_outbox']), 'no mail');
    });
});

bn_test('public_reset_request_response_is_unchanged_for_hit_miss_and_malformed', function () {
    bn_with_env(bn_mail_env(), function () {
        $uid = bn_fixture_user('APR public');
        $hit = bn_call('request_password_reset', null, [], ['email' => $uid . '@example.invalid'], 200, 'known');
        bn_assert_same(BN_APR_GENERIC, $hit, 'known: generic');
        bn_assert_same(1, count($GLOBALS['__bn_outbox']), 'known: one mail');
        $miss = bn_call('request_password_reset', null, [], ['email' => 'nobody_' . bin2hex(random_bytes(4)) . '@example.invalid'],
            200, 'unknown');
        bn_assert_same(BN_APR_GENERIC, $miss, 'unknown: generic');
        bn_assert_same(0, count($GLOBALS['__bn_outbox']), 'unknown: no mail');
        $bad = bn_call('request_password_reset', null, [], ['email' => 'not-an-email'], 200, 'malformed');
        bn_assert_same(BN_APR_GENERIC, $bad, 'malformed: generic');
    });
});

bn_test('profile_password_change_sends_the_changed_notice_and_a_mail_failure_never_blocks', function () {
    $uid = bn_fixture_user('APR change');
    $set = bn_pdo()->prepare("UPDATE users SET passwordHash = :h WHERE uid = :u AND email LIKE '%@example.invalid'");
    $set->execute([':h' => hash_password('old-password-9'), ':u' => $uid]); // allow-secret (test-account password)
    bn_assert_same(1, $set->rowCount(), 'hash set (one row)');

    bn_with_env(bn_mail_env(), function () use ($uid) {
        bn_call('change_password', $uid, [], ['currentPassword' => 'old-password-9', 'newPassword' => 'new-password-9'], // allow-secret (test-account password)
            200, 'profile.password');
        $out = $GLOBALS['__bn_outbox'];
        bn_assert_same(1, count($out), 'one notice');
        bn_assert_same($uid . '@example.invalid', $out[0]['to'], 'to the stored users.email');
        bn_assert_same('Your Bank Nkhonde password was changed', $out[0]['subject'], 'subject');
    });

    // Mail not configured: the change still succeeds, nothing is sent. A second
    // user (the first change ended $uid's older sessions, as designed).
    $uid = bn_fixture_user('APR change nomail');
    $set->execute([':h' => hash_password('new-password-9'), ':u' => $uid]); // allow-secret (test-account password)
    bn_assert_same(1, $set->rowCount(), 'hash set for the second user (one row)');
    bn_with_env(bn_mail_env(false), function () use ($uid) {
        bn_call('change_password', $uid, [], ['currentPassword' => 'new-password-9', 'newPassword' => 'newer-password-9'], // allow-secret (test-account password)
            200, 'profile.password without mail');
        bn_assert_same(0, count($GLOBALS['__bn_outbox']), 'no notice');
        $h = (string) bn_row('SELECT passwordHash FROM users WHERE uid = :u', [':u' => $uid])['passwordHash'];
        bn_assert_true(verify_password('newer-password-9', $h), 'password changed anyway'); // allow-secret (test-account password)
    });
});
