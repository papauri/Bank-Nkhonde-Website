<?php
/**
 * MEMBER_EDIT_PLAN E1-E3 (owner 2026-12-09): an admin edits a member's personal
 * details and email; a member changes their own email with password + confirm
 * link. Mail goes to the bootstrap double only; nothing is sent.
 *
 * A user whose email is swapped gets passwordChangedAt = NOW(), which ends their
 * sessions; the harness session has no authAt, so such a user makes no further
 * authenticated call in a test.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require_once __DIR__ . '/../lib/scenario.php';

const BN_ME_LINK = 'https://bank.example.invalid/app/pages/verify_email.html?mode=email-change&token=';

/** Group with chair, admin, treasurer, target, other. */
function bn_me_group(string $label): array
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

/** An extra membership row for an existing ledger user in a ledger test group. */
function bn_me_add_membership(string $groupId, string $uid, string $role): void
{
    bn_assert_test_group($groupId);
    if (!in_array($uid, bn_ledger_load()['users'], true)) {
        throw new LogicException('bn_me_add_membership: not a ledger test user.');
    }
    bn_pdo()->prepare(
        'INSERT INTO members (groupId, uid, fullName, email, role, status, joinedAt, createdAt, updatedAt) '
        . "VALUES (:g, :u, '[TEST] extra', :e, :r, 'active', NOW(), NOW(), NOW())"
    )->execute([':g' => $groupId, ':u' => $uid, ':e' => $uid . '@example.invalid', ':r' => $role]);
}

/** Scoped UPDATE of one ledger test user's row. */
function bn_me_set_user(string $uid, string $setSql, array $params): void
{
    if (!in_array($uid, bn_ledger_load()['users'], true)) {
        throw new LogicException('bn_me_set_user: not a ledger test user.');
    }
    $stmt = bn_pdo()->prepare("UPDATE users SET {$setSql} WHERE uid = :uid AND email LIKE '%@example.invalid'");
    $stmt->execute(array_merge($params, [':uid' => $uid]));
    if ($stmt->rowCount() !== 1) {
        throw new LogicException('bn_me_set_user: expected one row.');
    }
}

function bn_me_user(string $uid): array
{
    return bn_row('SELECT email, emailVerified, emailVerifyTokenHash, passwordChangedAt, phone, address, nationality, '
        . 'occupation, dateOfBirth, idNumber FROM users WHERE uid = :u', [':u' => $uid]);
}

function bn_me_token(array $mail): string
{
    // The html carries the link HTML-escaped (&amp;), the text as is.
    $re = '/' . str_replace('&', '(?:&|&amp;)', preg_quote(BN_ME_LINK, '/')) . '([0-9a-f]{64})/';
    if (preg_match($re, $mail['text'], $mt) !== 1 || preg_match($re, $mail['html'], $mh) !== 1 || $mt[1] !== $mh[1]) {
        throw new BnAssertFail('confirm link missing from the mail text or html');
    }
    return $mt[1];
}

function bn_me_activity(string $groupId, string $asUid, string $forUid = ''): array
{
    $get = ['groupId' => $groupId, 'perPage' => 'all'];
    if ($forUid !== '') {
        $get['uid'] = $forUid;
    }
    $d = bn_call('activity_list', $asUid, $get, [], 200, 'activity.list');
    return array_map(fn ($r) => $r['what'] . '|' . ($r['forName'] ?? ''), $d['rows']);
}

function bn_me_new_email(string $tag): string
{
    return 'me_' . $tag . '_' . bin2hex(random_bytes(5)) . '@example.invalid';
}

/* ------------------------------------------------------------------ E3 */

bn_test('admin_edits_all_personal_details_with_audit_names_only_and_a_notice', function () {
    bn_with_env(bn_mail_env(), function () {
        $f = bn_me_group('ME edit');
        $body = ['groupId' => $f['g'], 'uid' => $f['target'], 'phone' => ' 0991 222 333 ', 'address' => 'Plot 9, Area 47',
            'nationality' => 'Malawian', 'occupation' => 'Teacher', 'dateOfBirth' => '1990-05-01', 'idNumber' => 'ID-SECRET-9'];
        $d = bn_call('update_member', $f['admin'], [], $body, 200, 'admin edits details');
        bn_assert_same($f['target'], $d['uid'], 'returns the members row');
        bn_assert_same('0991222333', $d['phone'], 'members.phone (stored compact)');

        $u = bn_me_user($f['target']);
        bn_assert_same(['0991222333', 'Plot 9, Area 47', 'Malawian', 'Teacher', '1990-05-01 00:00:00', 'ID-SECRET-9'],
            [$u['phone'], $u['address'], $u['nationality'], $u['occupation'], $u['dateOfBirth'], $u['idNumber']],
            'users row (phone mirrored, users-only fields stored)');

        $audit = bn_rows("SELECT performedBy, entityId, changesAfterJson FROM audit_logs WHERE groupId = :g "
            . "AND action = 'members.detailsChanged'", [':g' => $f['g']]);
        bn_assert_same(1, count($audit), 'one audit row');
        bn_assert_same([$f['admin'], $f['target']], [$audit[0]['performedBy'], $audit[0]['entityId']], 'who / whom');
        $after = json_decode((string) $audit[0]['changesAfterJson'], true);
        bn_assert_same(['phone', 'address', 'nationality', 'occupation', 'dateOfBirth', 'idNumber'], $after['fields'],
            'field names');
        foreach (['0991', 'Plot 9', 'Malawian', 'Teacher', '1990', 'ID-SECRET'] as $value) {
            bn_assert_true(strpos((string) $audit[0]['changesAfterJson'], $value) === false, "no value in audit: {$value}");
        }

        $out = $GLOBALS['__bn_outbox'];
        bn_assert_same(1, count($out), 'one notice');
        bn_assert_same($f['target'] . '@example.invalid', $out[0]['to'], 'notice to the member');
        bn_assert_same('Your Bank Nkhonde details were changed', $out[0]['subject'], 'notice subject');
        bn_assert_true(strpos($out[0]['text'], 'Phone, Address, Nationality, Occupation, Date of birth, ID number') !== false,
            'notice names the fields');
        bn_assert_true(strpos($out[0]['text'], 'ID-SECRET') === false && strpos($out[0]['text'], 'Plot 9') === false,
            'notice carries no values');

        $line = 'Details changed: Phone, Address, Nationality, Occupation, Date of birth, ID number|[TEST] ME edit target';
        bn_assert_true(in_array($line, bn_me_activity($f['g'], $f['target']), true), 'member sees it');
        bn_assert_true(in_array($line, bn_me_activity($f['g'], $f['admin']), true), 'admin sees it');
        bn_assert_true(!in_array($line, bn_me_activity($f['g'], $f['other']), true), 'another member does not');

        // members.list (admin) returns the four users-only fields.
        $list = bn_call('list_members', $f['admin'], ['groupId' => $f['g']], [], 200, 'members.list');
        $row = null;
        foreach ($list['members'] as $m) {
            if ($m['uid'] === $f['target']) {
                $row = $m;
            }
        }
        bn_assert_same(['Plot 9, Area 47', 'Malawian', 'Teacher', '1990-05-01 00:00:00'],
            [$row['address'], $row['nationality'], $row['occupation'], $row['dateOfBirth']], 'members.list fields');

        // S10: a users-only body is accepted; a blank clears to NULL.
        bn_call('update_member', $f['admin'], [], ['groupId' => $f['g'], 'uid' => $f['target'], 'address' => '',
            'dateOfBirth' => ''], 200, 'users-only body');
        $u = bn_me_user($f['target']);
        bn_assert_same([null, null], [$u['address'], $u['dateOfBirth']], 'cleared');

        bn_call('update_member', $f['admin'], [], ['groupId' => $f['g'], 'uid' => $f['target'],
            'dateOfBirth' => '1990-02-31'], 422, 'impossible date');
        bn_call('update_member', $f['admin'], [], ['groupId' => $f['g'], 'uid' => $f['target'],
            'nationality' => str_repeat('n', 101)], 422, 'over-long nationality');
        $e = bn_call('update_member', $f['admin'], [], ['groupId' => $f['g'], 'uid' => $f['target'],
            'email' => 'x@example.invalid'], 422, 'email is not reachable through members.update');
        bn_assert_same('No updatable fields provided.', $e['error'], 'email-only body refused');
        bn_assert_same($f['target'] . '@example.invalid', bn_me_user($f['target'])['email'], 'email unchanged');
    });
});

bn_test('admin_edit_gates_member_403_and_plain_admin_cannot_edit_the_chair', function () {
    $f = bn_me_group('ME gates');
    $body = ['groupId' => $f['g'], 'uid' => $f['target'], 'address' => 'Nowhere'];
    bn_call('update_member', $f['other'], [], $body, 403, 'plain member');
    bn_call('update_member', null, [], $body, 401, 'anonymous');
    bn_assert_same(null, bn_me_user($f['target'])['address'], 'nothing written');

    $chairBody = ['groupId' => $f['g'], 'uid' => $f['chair'], 'phone' => '0888123456'];
    $e = bn_call('update_member', $f['admin'], [], $chairBody, 403, 'admin edits the chair');
    bn_assert_same("Only the chair can change a chair's details.", $e['error'], 'plain message');
    bn_call('update_member', $f['treasurer'], [], $chairBody, 403, 'treasurer edits the chair');
    bn_call('update_member', $f['chair'], [], $chairBody, 200, 'the chair edits the chair');
    bn_call('update_member', $f['treasurer'], [], $body, 200, 'treasurer edits a member (unchanged rule)');
    bn_assert_same(0, (int) bn_row("SELECT COUNT(*) AS n FROM audit_logs WHERE groupId = :g AND entityId = :u "
        . "AND action = 'members.detailsChanged' AND performedBy = :p", [':g' => $f['g'], ':u' => $f['chair'],
        ':p' => $f['admin']])['n'], 'no audit row for the refused edit');
});

/* ------------------------------------------------------------------ E1 */

bn_test('admin_email_change_swaps_everything_in_one_go_and_alerts_both_addresses', function () {
    bn_with_env(bn_mail_env(), function () {
        $f = bn_me_group('ME admin email');
        $t = $f['target'];
        $old = $t . '@example.invalid';

        // Open reset token, stale verify token and a pending own-change request.
        bn_call('request_password_reset', null, [], ['email' => $old], 200, 'open reset link');
        bn_me_set_user($t, 'emailVerifyTokenHash = :h, emailVerifyExpiresAt = NOW() + INTERVAL 1 DAY',
            [':h' => hash('sha256', 'stale')]);
        bn_pdo()->prepare('INSERT INTO email_change_requests (uid, oldEmail, newEmail, tokenHash, expiresAt, createdAt) '
            . 'VALUES (:u, :o, :n, :h, NOW() + INTERVAL 1 DAY, NOW() - INTERVAL 1 HOUR)')
            ->execute([':u' => $t, ':o' => $old, ':n' => bn_me_new_email('pending'), ':h' => hash('sha256', random_bytes(8))]);

        $new = bn_me_new_email('admin');
        $mixed = strtoupper(substr($new, 0, 6)) . substr($new, 6, -strlen('@example.invalid')) . '@EXAMPLE.Invalid';
        $d = bn_call('change_member_email', $f['admin'], [], ['groupId' => $f['g'], 'uid' => $t, 'email' => ' ' . $mixed . ' '],
            200, 'admin changes the email');
        bn_assert_same([true, true, $new], [$d['changed'], $d['alertsSent'], $d['email']], 'response');

        $u = bn_me_user($t);
        bn_assert_same($new, $u['email'], 'users.email lowercased');
        bn_assert_same(null, $u['emailVerifyTokenHash'], 'verify token cleared');
        bn_assert_true($u['passwordChangedAt'] !== null, "target's sessions ended");
        bn_assert_same(null, bn_me_user($f['admin'])['passwordChangedAt'], 'the acting admin is not signed out');
        bn_assert_same($new, bn_row('SELECT email FROM members WHERE groupId = :g AND uid = :u',
            [':g' => $f['g'], ':u' => $t])['email'], 'members.email');
        bn_assert_same(0, (int) bn_row('SELECT COUNT(*) AS n FROM password_resets WHERE uid = :u AND usedAt IS NULL',
            [':u' => $t])['n'], 'open resets retired');
        bn_assert_same(0, (int) bn_row('SELECT COUNT(*) AS n FROM email_change_requests WHERE uid = :u AND usedAt IS NULL',
            [':u' => $t])['n'], 'pending own change retired');

        $out = $GLOBALS['__bn_outbox'];
        bn_assert_same(2, count($out), 'two alerts');
        bn_assert_same([$old, $new], [$out[0]['to'], $out[1]['to']], 'old and new address');
        bn_assert_true(strpos($out[0]['text'], 'm***@example.invalid') !== false, 'old address sees the new one masked');
        bn_assert_true(strpos($out[0]['text'], $new) === false, 'not the full new address');

        $audit = bn_rows("SELECT performedBy, entityId, changesAfterJson FROM audit_logs WHERE groupId = :g "
            . "AND action = 'members.emailChanged'", [':g' => $f['g']]);
        bn_assert_same(1, count($audit), 'one audit row');
        bn_assert_same([$f['admin'], $t], [$audit[0]['performedBy'], $audit[0]['entityId']], 'who / whom');
        bn_assert_true(strpos((string) $audit[0]['changesAfterJson'], '@') === false, 'no address in the audit');
        bn_assert_true(in_array('Email changed by an admin|[TEST] ME admin email target',
            bn_me_activity($f['g'], $f['admin'], $t), true), 'in Activity');
    });
});

bn_test('admin_email_change_refusals', function () {
    bn_with_env(bn_mail_env(), function () {
        $f = bn_me_group('ME refuse');
        $g = $f['g'];
        $send = fn (string $caller, string $uid, string $email, int $code, string $label) =>
            bn_call('change_member_email', $caller, [], ['groupId' => $g, 'uid' => $uid, 'email' => $email], $code, $label);
        $guard = 'An admin cannot change this email: the person is an admin, treasurer or chair, or is in another group. '
            . 'They can change it themselves in Settings.';

        $send($f['other'], $f['target'], bn_me_new_email('x'), 403, 'plain member caller');
        $send($f['treasurer'], $f['target'], bn_me_new_email('x'), 403, 'treasurer caller (admin and chair only)');

        $e = $send($f['admin'], $f['treasurer'], bn_me_new_email('x'), 403, 'target is treasurer here');
        bn_assert_same($guard, $e['error'], 'plain message');
        $send($f['chair'], $f['admin'], bn_me_new_email('x'), 403, 'target is an admin here');

        $chair2 = bn_fixture_user('ME refuse chair2');
        $g2 = bn_fixture_group($chair2, 'ME refuse g2');
        $adminElsewhere = bn_fixture_member($g, 'member', 'ME refuse admin elsewhere');
        bn_me_add_membership($g2, $adminElsewhere, 'admin');
        $send($f['admin'], $adminElsewhere, bn_me_new_email('x'), 403, 'admin in another group');
        $memberElsewhere = bn_fixture_member($g, 'member', 'ME refuse member elsewhere');
        bn_me_add_membership($g2, $memberElsewhere, 'member');
        $send($f['admin'], $memberElsewhere, bn_me_new_email('x'), 403, 'plain member of another group too');
        $platform = bn_fixture_member($g, 'member', 'ME refuse platform');
        bn_me_set_user($platform, 'isPlatformAdmin = 1', []);
        $send($f['admin'], $platform, bn_me_new_email('x'), 403, 'platform admin');

        $send($f['admin'], $chair2, bn_me_new_email('x'), 404, 'not in this group');
        $send($f['admin'], $f['target'], 'not-an-email', 422, 'malformed');
        $send($f['admin'], $f['target'], strtoupper($f['target']) . '@example.invalid', 422, 'same address (any case)');
        $e = $send($f['admin'], $f['target'], strtoupper($f['other']) . '@Example.Invalid', 409, 'duplicate (any case)');
        bn_assert_same('That email address is already used by another account.', $e['error'], '409 message');

        foreach ([$f['target'], $f['treasurer'], $adminElsewhere, $memberElsewhere, $platform] as $uid) {
            bn_assert_same($uid . '@example.invalid', bn_me_user($uid)['email'], "unchanged: {$uid}");
        }
        bn_assert_same(0, count($GLOBALS['__bn_outbox']), 'no mail on a refusal');
        bn_assert_same(0, (int) bn_row("SELECT COUNT(*) AS n FROM audit_logs WHERE groupId = :g "
            . "AND action = 'members.emailChanged'", [':g' => $g])['n'], 'no audit row');
    });

    bn_with_env(bn_mail_env(false), function () {
        $f = bn_me_group('ME refuse nomail');
        $e = bn_call('change_member_email', $f['admin'], [], ['groupId' => $f['g'], 'uid' => $f['target'],
            'email' => bn_me_new_email('x')], 503, 'mail not configured');
        bn_assert_true(!isset($e['changed']), 'no changed flag');
        bn_assert_same($f['target'] . '@example.invalid', bn_me_user($f['target'])['email'], 'not changed without alerts');
    });
});

/* ------------------------------------------------------------------ E2 */

bn_test('own_email_change_password_link_alert_and_single_use_confirm', function () {
    bn_with_env(bn_mail_env(), function () {
        // The chair of one group, also a member of a second: the swap reaches every copy.
        $f = bn_me_group('ME own');
        $u = $f['chair'];
        $old = $u . '@example.invalid';
        $g2chair = bn_fixture_user('ME own g2 chair');
        $g2 = bn_fixture_group($g2chair, 'ME own g2');
        bn_me_add_membership($g2, $u, 'member');
        bn_pdo()->prepare("INSERT INTO group_admins (groupId, uid, email, name, role, addedAt) "
            . "VALUES (:g, :u, :e, '[TEST] chair', 'senior_admin', NOW())")->execute([':g' => $f['g'], ':u' => $u, ':e' => $old]);
        bn_me_set_user($u, 'passwordHash = :h', [':h' => hash_password('own-pass-123')]); // allow-secret (test-account password)

        $new = bn_me_new_email('own');
        $mixed = strtoupper($new);
        $e = bn_call('profile_change_email', $u, [], ['currentPassword' => 'wrong-pass-1', 'newEmail' => $new], 403, // allow-secret (test-account password)
            'wrong password');
        bn_assert_same('Your current password is incorrect.', $e['error'], '403 message');
        bn_assert_same(0, count($GLOBALS['__bn_outbox']), 'no mail on a wrong password');

        $d = bn_call('profile_change_email', $u, [], ['currentPassword' => 'own-pass-123', 'newEmail' => $mixed], 200, // allow-secret (test-account password)
            'own change requested');
        bn_assert_same([true, 'm***@example.invalid'], [$d['sent'], $d['sentTo']], 'response');
        $out = $GLOBALS['__bn_outbox'];
        bn_assert_same(2, count($out), 'confirm link + alert');
        bn_assert_same([$new, $old], [$out[0]['to'], $out[1]['to']], 'link to the NEW address, alert to the OLD');
        $token = bn_me_token($out[0]);
        bn_assert_true(strpos($out[1]['text'], 'verify_email.html') === false, 'the alert carries no link');
        bn_assert_true(strpos(json_encode($d), $token) === false, 'token not in the response');

        $rows = bn_rows('SELECT newEmail, tokenHash, usedAt, TIMESTAMPDIFF(MINUTE, createdAt, expiresAt) AS life '
            . 'FROM email_change_requests WHERE uid = :u AND usedAt IS NULL', [':u' => $u]);
        bn_assert_same(1, count($rows), 'one pending request');
        bn_assert_same([$new, hash('sha256', $token), 1440], [$rows[0]['newEmail'], $rows[0]['tokenHash'],
            (int) $rows[0]['life']], 'lowercased, sha256 only, 24 hours');
        bn_assert_same($old, bn_me_user($u)['email'], 'nothing changes before the link is used');

        bn_me_set_user($u, 'emailVerified = 0', []);
        $c = bn_call('profile_confirm_email', null, [], ['token' => $token], 200, 'confirm (no session)');
        bn_assert_same(true, $c['emailChanged'], 'confirmed');
        $row = bn_me_user($u);
        bn_assert_same([$new, 1, null], [$row['email'], (int) $row['emailVerified'], $row['emailVerifyTokenHash']],
            'swapped, proven, verify token cleared');
        bn_assert_true($row['passwordChangedAt'] !== null, 'older sessions ended');
        bn_assert_same(2, (int) bn_row('SELECT COUNT(*) AS n FROM members WHERE uid = :u AND email = :e',
            [':u' => $u, ':e' => $new])['n'], 'members.email in both groups');
        bn_assert_same($new, bn_row('SELECT email FROM group_admins WHERE uid = :u', [':u' => $u])['email'],
            'group_admins.email');
        bn_assert_same(2, (int) bn_row("SELECT COUNT(*) AS n FROM audit_logs WHERE entityId = :u "
            . "AND action = 'profile.emailChanged'", [':u' => $u])['n'], 'one audit row per group');

        $n = $GLOBALS['__bn_outbox'];
        bn_assert_same(1, count($n), 'one notice after the change');
        bn_assert_same($old, $n[0]['to'], 'notice to the OLD address');

        bn_call('profile_confirm_email', null, [], ['token' => $token], 400, 'the link works once');
        bn_assert_true(in_array('Email changed|[TEST] ME own chair', bn_me_activity($f['g'], $f['admin'], $u), true),
            'in Activity');
    });
});

bn_test('own_email_change_limits_expiry_newest_link_and_stale_address', function () {
    bn_with_env(bn_mail_env(), function () {
        $f = bn_me_group('ME own limits');
        $pw = 'limit-pass-123'; // allow-secret (test-account password)

        // Wrong password 3 times, then even the right one is limited.
        $a = $f['target'];
        bn_me_set_user($a, 'passwordHash = :h', [':h' => hash_password($pw)]);
        for ($i = 1; $i <= 3; $i++) {
            bn_call('profile_change_email', $a, [], ['currentPassword' => 'nope-' . $i, 'newEmail' => bn_me_new_email('l')], // allow-secret (test-account password)
                403, "wrong password {$i}");
        }
        $e = bn_call('profile_change_email', $a, [], ['currentPassword' => $pw, 'newEmail' => bn_me_new_email('l')], 429,
            'fourth try in 15 minutes');
        bn_assert_same('You have tried 3 times in the last 15 minutes. Try again later.', $e['error'], '429 message');
        bn_assert_same(0, count($GLOBALS['__bn_outbox']), 'no mail when limited');
        bn_assert_same(3, (int) bn_row('SELECT COUNT(*) AS n FROM email_change_requests WHERE uid = :u AND usedAt IS NOT NULL',
            [':u' => $a])['n'], 'three spent failure rows, none confirmable');

        // Only the newest link works; an expired link fails.
        $b = $f['other'];
        bn_me_set_user($b, 'passwordHash = :h', [':h' => hash_password($pw)]);
        bn_call('profile_change_email', $b, [], ['currentPassword' => $pw, 'newEmail' => bn_me_new_email('first')], 200, 'first');
        $first = bn_me_token($GLOBALS['__bn_outbox'][0]);
        bn_call('profile_change_email', $b, [], ['currentPassword' => $pw, 'newEmail' => bn_me_new_email('second')], 200, 'second');
        $second = bn_me_token($GLOBALS['__bn_outbox'][0]);
        bn_call('profile_confirm_email', null, [], ['token' => $first], 400, 'older link retired');
        bn_pdo()->prepare('UPDATE email_change_requests SET expiresAt = NOW() - INTERVAL 1 SECOND '
            . 'WHERE uid = :u AND tokenHash = :h')->execute([':u' => $b, ':h' => hash('sha256', $second)]);
        bn_call('profile_confirm_email', null, [], ['token' => $second], 400, 'expired link');
        bn_assert_same($b . '@example.invalid', bn_me_user($b)['email'], 'unchanged');

        // The address changed after the request: the link must not swap.
        $c = $f['admin'];
        bn_me_set_user($c, 'passwordHash = :h', [':h' => hash_password($pw)]);
        bn_call('profile_change_email', $c, [], ['currentPassword' => $pw, 'newEmail' => bn_me_new_email('stale')], 200,
            'request before a move');
        $stale = bn_me_token($GLOBALS['__bn_outbox'][0]);
        $moved = bn_me_new_email('moved');
        bn_me_set_user($c, 'email = :e', [':e' => $moved]);
        bn_call('profile_confirm_email', null, [], ['token' => $stale], 400, 'email no longer the old one');
        bn_assert_same($moved, bn_me_user($c)['email'], 'the later address stays');

        // The new address was taken between request and confirm: 409, nothing swapped.
        $d = $f['treasurer'];
        bn_me_set_user($d, 'passwordHash = :h', [':h' => hash_password($pw)]);
        $wanted = bn_me_new_email('taken');
        bn_call('profile_change_email', $d, [], ['currentPassword' => $pw, 'newEmail' => $wanted], 200, 'request');
        $tok = bn_me_token($GLOBALS['__bn_outbox'][0]);
        $squatter = bn_fixture_user('ME squatter');
        bn_me_set_user($squatter, 'email = :e', [':e' => $wanted]);
        bn_call('profile_confirm_email', null, [], ['token' => $tok], 409, 'taken meanwhile');
        bn_assert_same($d . '@example.invalid', bn_me_user($d)['email'], 'not swapped');

        // Request-time refusals.
        $e2 = bn_fixture_member($f['g'], 'member', 'ME own e2');
        bn_me_set_user($e2, 'passwordHash = :h', [':h' => hash_password($pw)]);
        bn_call('profile_change_email', $e2, [], ['currentPassword' => $pw, 'newEmail' => strtoupper($e2) . '@example.invalid'],
            422, 'same address');
        bn_call('profile_change_email', $e2, [], ['currentPassword' => $pw, 'newEmail' => $wanted], 409, 'taken');
        bn_call('profile_change_email', $e2, [], ['currentPassword' => $pw, 'newEmail' => 'bad'], 422, 'malformed');
        bn_call('profile_change_email', null, [], ['currentPassword' => $pw, 'newEmail' => bn_me_new_email('x')], 401,
            'anonymous');
        bn_assert_same(0, count($GLOBALS['__bn_outbox']), 'no mail');
    });

    bn_with_env(bn_mail_env(false), function () {
        $u = bn_fixture_user('ME own nomail');
        bn_me_set_user($u, 'passwordHash = :h', [':h' => hash_password('nomail-pass-1')]); // allow-secret (test-account password)
        bn_call('profile_change_email', $u, [], ['currentPassword' => 'nomail-pass-1', 'newEmail' => bn_me_new_email('n')], // allow-secret (test-account password)
            503, 'mail not configured');
        bn_assert_same(0, (int) bn_row('SELECT COUNT(*) AS n FROM email_change_requests WHERE uid = :u', [':u' => $u])['n'],
            'no request stored');
    });
});

bn_test('admin_edit_of_a_person_in_two_groups_never_touches_the_shared_users_row', function () {
    $f = bn_me_group('ME shared');
    $chairB = bn_fixture_user('ME shared chair B');
    $gB = bn_fixture_group($chairB, 'ME shared B');
    $t = $f['target'];
    bn_me_add_membership($gB, $t, 'member');
    $usersBefore = bn_row('SELECT * FROM users WHERE uid = :u', [':u' => $t]);
    $rowA = fn () => bn_row('SELECT fullName, phone FROM members WHERE groupId = :g AND uid = :u', [':g' => $f['g'], ':u' => $t]);
    $aBefore = $rowA();

    // The repro: A's admin sets address + date of birth (and a phone) for a person also in B.
    $e = bn_call('update_member', $f['admin'], [], ['groupId' => $f['g'], 'uid' => $t, 'phone' => '0999123456',
        'address' => 'X', 'dateOfBirth' => '1990-01-01'], 409, 'users fields of a two-group person');
    bn_assert_same(MEMBER_SHARED_USERS_REFUSAL, $e['error'], 'plain message');
    bn_call('update_member', $f['admin'], [], ['groupId' => $f['g'], 'uid' => $t, 'nextOfKinName' => 'K'], 409,
        'KYC field of a two-group person');
    bn_assert_same($usersBefore, bn_row('SELECT * FROM users WHERE uid = :u', [':u' => $t]), 'users row untouched');
    bn_assert_same($aBefore, $rowA(), 'no partial save (the phone was not written either)');
    $listB = bn_call('list_members', $chairB, ['groupId' => $gB], [], 200, "B's list");
    foreach ($listB['members'] as $m) {
        if ($m['uid'] === $t) {
            bn_assert_same([null, null, null], [$m['address'], $m['dateOfBirth'], $m['nextOfKinName']], 'B sees nothing change');
        }
    }

    // The Sheet path goes through the same core guard.
    $caught = null;
    try {
        member_update_contacts_core(bn_pdo(), $f['g'], $t, ['nextOfKinPhone' => '0881123456']);
    } catch (Throwable $x) {
        $caught = $x;
    }
    bn_assert_true($caught instanceof BnRefusal && $caught->httpCode === 409, 'core refuses a shared users row');

    // Name / phone / WhatsApp change only A's members row.
    bn_call('update_member', $f['admin'], [], ['groupId' => $f['g'], 'uid' => $t, 'fullName' => 'Renamed in A',
        'phone' => '0991123456'], 200, 'name + phone for a two-group person');
    bn_assert_same(['Renamed in A', '0991123456'], array_values($rowA()), "A's members row");
    bn_assert_same('[TEST] extra', bn_row('SELECT fullName FROM members WHERE groupId = :g AND uid = :u',
        [':g' => $gB, ':u' => $t])['fullName'], "B's members row unchanged");
    $u = bn_row('SELECT fullName, phone FROM users WHERE uid = :u', [':u' => $t]);
    bn_assert_same([$usersBefore['fullName'], $usersBefore['phone']], [$u['fullName'], $u['phone']], 'users row unchanged');

    // A platform admin in one group only is refused too; a single-group member still saves.
    $p = bn_fixture_member($f['g'], 'member', 'ME shared platform');
    bn_me_set_user($p, 'isPlatformAdmin = 1', []);
    bn_call('update_member', $f['admin'], [], ['groupId' => $f['g'], 'uid' => $p, 'address' => 'X'], 409, 'platform admin');
    bn_call('update_member', $f['admin'], [], ['groupId' => $f['g'], 'uid' => $f['other'], 'address' => 'Area 3',
        'fullName' => 'Single'], 200, 'single-group member');
    $o = bn_row('SELECT address, fullName FROM users WHERE uid = :u', [':u' => $f['other']]);
    bn_assert_same(['Area 3', 'Single'], [$o['address'], $o['fullName']], 'single-group: users row follows');
});
