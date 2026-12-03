<?php
/**
 * EMAIL_PLAN T6 + T7: invitations.create mails a tokened link (only the sha256
 * stored, one pending per address, throttled); invitations.preview and
 * invitations.accept let a newcomer create a verified account and join, let an
 * existing user join, and keep the 402 read-only gate. Mail goes to the
 * bootstrap double only; nothing is sent.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require_once __DIR__ . '/../lib/scenario.php';

const BN_INV_LINK = 'https://bank.example.invalid/app/pages/accept_invitation.html?invite=';

function bn_inv_email(): string
{
    return 'inv_' . bin2hex(random_bytes(6)) . '@example.invalid';
}

function bn_inv_token(array $mail): string
{
    $re = '/' . preg_quote(BN_INV_LINK, '/') . '([0-9a-f]{64})/';
    if (preg_match($re, $mail['text'], $mt) !== 1 || preg_match($re, $mail['html'], $mh) !== 1 || $mt[1] !== $mh[1]) {
        throw new BnAssertFail('invite link missing from the mail text or html');
    }
    return $mt[1];
}

/** Invite $email into $groupId as $chair; returns [data, token]. */
function bn_inv_create(string $chair, string $groupId, string $email): array
{
    $d = bn_call('create_invitation', $chair, [], ['groupId' => $groupId, 'invitedEmail' => $email], 201,
        'invitations.create');
    bn_assert_same(1, count($GLOBALS['__bn_outbox']), 'one invite mail');
    return [$d, bn_inv_token($GLOBALS['__bn_outbox'][0])];
}

/** invitations.accept, keeping the uid of a created account in the ledger. */
function bn_inv_accept(?string $uid, array $body, int $expect, string $label): array
{
    $d = bn_quiet_session(fn () => bn_call('accept_invitation', $uid, [], $body, $expect, $label));
    if (!empty($d['accountCreated']) && !empty($d['uid'])) {
        bn_ledger_add('users', (string) $d['uid']);
    }
    return $d;
}

function bn_inv_set_group(string $groupId, string $set, array $params = []): void
{
    bn_assert_test_group($groupId);
    bn_pdo()->prepare("UPDATE `groups` SET {$set} WHERE groupId = :g AND groupName LIKE '[TEST]%'")
        ->execute(array_merge($params, [':g' => $groupId]));
}

function bn_inv_age_invites(string $groupId): void
{
    bn_assert_test_group($groupId);
    bn_pdo()->prepare('UPDATE invitations SET sentAt = NOW() - INTERVAL 3 MINUTE WHERE groupId = :g')
        ->execute([':g' => $groupId]);
}

$bnInv = new stdClass();

function bn_inv_ctx(stdClass $c): stdClass
{
    if (!isset($c->groupId)) {
        $c->chair = bn_fixture_user('Invite chair');
        $c->groupId = bn_fixture_group($c->chair, 'Invite <b>group</b>');
    }
    return $c;
}

bn_test('invite_create_mails_a_branded_link_and_stores_only_the_hash', function () use ($bnInv) {
    bn_with_env(bn_mail_env(), function () use ($bnInv) {
        $c = bn_inv_ctx($bnInv);
        bn_inv_set_group($c->groupId, 'logoUrl = :l', [':l' => '/app/uploads/logos/inv.png']);
        $email = bn_inv_email();
        [$d, $token] = bn_inv_create($c->chair, $c->groupId, strtoupper($email));

        bn_assert_same(true, $d['mailSent'], 'mailSent');
        bn_assert_same($email, $d['invitedEmail'], 'stored lower-case');
        bn_assert_true(!array_key_exists('tokenHash', $d) && !array_key_exists('tokenExpiresAt', $d), 'no token columns');
        $m = $GLOBALS['__bn_outbox'][0];
        bn_assert_same($email, $m['to'], 'mail to the invited address');
        bn_assert_true(strpos($m['html'], '<img src="https://bank.example.invalid/app/uploads/logos/inv.png"') !== false,
            'group logo in the mail');
        bn_assert_true(strpos($m['html'], '<b>group</b>') === false, 'group name escaped');
        bn_assert_true(strpos($m['text'], '[TEST] Invite chair invited you') !== false, 'inviter named');

        $row = bn_row('SELECT tokenHash, TIMESTAMPDIFF(HOUR, NOW(), tokenExpiresAt) AS h, sentAt FROM invitations '
            . 'WHERE invitationId = :i', [':i' => $d['invitationId']]);
        bn_assert_same(hash('sha256', $token), $row['tokenHash'], 'sha256 stored');
        bn_assert_true(strpos(json_encode(bn_rows('SELECT * FROM invitations WHERE groupId = :g',
            [':g' => $c->groupId])), $token) === false, 'raw token nowhere in the table');
        bn_assert_true((int) $row['h'] >= 14 * 24 - 1 && (int) $row['h'] <= 14 * 24, 'expires in 14 days');

        $list = bn_call('list_invitations', $c->chair, ['groupId' => $c->groupId], [], 200, 'invitations.list');
        foreach ($list['invitations'] as $inv) {
            bn_assert_true(!array_key_exists('tokenHash', $inv) && !array_key_exists('tokenExpiresAt', $inv),
                'list has no token columns');
        }
        bn_inv_set_group($c->groupId, 'logoUrl = NULL');
    });
});

bn_test('invite_repeat_refreshes_one_row_and_is_throttled', function () use ($bnInv) {
    bn_with_env(bn_mail_env(), function () use ($bnInv) {
        $c = bn_inv_ctx($bnInv);
        $email = bn_inv_email();
        [$d1, $t1] = bn_inv_create($c->chair, $c->groupId, $email);

        $e = bn_call('create_invitation', $c->chair, [], ['groupId' => $c->groupId, 'invitedEmail' => $email], 429,
            'repeat within 2 minutes');
        bn_assert_same(0, count($GLOBALS['__bn_outbox']), 'no mail for the too-soon repeat');

        bn_inv_age_invites($c->groupId);
        [$d2, $t2] = bn_inv_create($c->chair, $c->groupId, ucfirst($email));
        bn_assert_same($d1['invitationId'], $d2['invitationId'], 'the same row is refreshed');
        bn_assert_true($t1 !== $t2, 'a new token');
        $n = bn_row("SELECT COUNT(*) AS n FROM invitations WHERE groupId = :g AND LOWER(invitedEmail) = :e",
            [':g' => $c->groupId, ':e' => $email]);
        bn_assert_same(1, (int) $n['n'], 'one row for the address');
        bn_call('preview_invitation', null, ['invite' => $t1], [], 404, 'the old link no longer previews');
        bn_call('preview_invitation', null, ['invite' => $t2], [], 200, 'the new link previews');
    });
});

bn_test('invite_group_limit_30_per_hour', function () {
    bn_with_env(bn_mail_env(), function () {
        $chair = bn_fixture_user('Invite limit chair');
        $groupId = bn_fixture_group($chair, 'Invite limit');
        bn_assert_test_group($groupId);
        $ins = bn_pdo()->prepare('INSERT INTO invitations (invitationId, invitedEmail, invitedBy, groupId, status, '
            . "sentAt, createdAt) VALUES (:i, :e, :b, :g, 'pending', NOW(), NOW())");
        for ($k = 0; $k < 30; $k++) {
            $ins->execute([':i' => bin2hex(random_bytes(16)), ':e' => bn_inv_email(), ':b' => $chair, ':g' => $groupId]);
        }
        bn_call('create_invitation', $chair, [], ['groupId' => $groupId, 'invitedEmail' => bn_inv_email()], 429,
            '31st invite in an hour');
        bn_assert_same(0, count($GLOBALS['__bn_outbox']), 'no mail');
        $n = bn_row('SELECT COUNT(*) AS n FROM invitations WHERE groupId = :g', [':g' => $groupId]);
        bn_assert_same(30, (int) $n['n'], 'no row written');
    });
});

bn_test('invite_without_mail_config_is_created_with_mailSent_false', function () use ($bnInv) {
    bn_with_env(bn_mail_env(false), function () use ($bnInv) {
        bn_assert_same(false, mail_is_configured(), 'SMTP_HOST blank: mail not configured');
        $c = bn_inv_ctx($bnInv);
        $d = bn_call('create_invitation', $c->chair, [], ['groupId' => $c->groupId, 'invitedEmail' => bn_inv_email()],
            201, 'invitations.create');
        bn_assert_same(false, $d['mailSent'], 'mailSent false');
        bn_assert_same(0, count($GLOBALS['__bn_outbox']), 'no mail');
    });
});

bn_test('invite_accept_by_a_newcomer_creates_a_verified_member_once', function () use ($bnInv) {
    bn_with_env(bn_mail_env(), function () use ($bnInv) {
        $c = bn_inv_ctx($bnInv);
        $email = bn_inv_email();
        [$inv, $token] = bn_inv_create($c->chair, $c->groupId, $email);

        $p = bn_call('preview_invitation', null, ['invite' => $token], [], 200, 'preview');
        bn_assert_same('[TEST] Invite <b>group</b>', $p['groupName'], 'preview groupName');
        bn_assert_same($email, $p['invitedEmail'], 'preview invitedEmail');
        bn_assert_same(false, $p['accountExists'], 'no account yet');

        $d = bn_inv_accept(null, ['invite' => $token, 'fullName' => '[TEST] Newcomer', 'password' => 'newcomer-pw-1', // allow-secret (test-account password)
            'email' => 'ignored-for-invites@example.invalid'], 200, 'accept as a newcomer');
        bn_assert_same(true, $d['accountCreated'], 'account created');
        bn_assert_same(true, $d['emailVerified'], 'verified by the invite');
        bn_assert_same($d['uid'], $_SESSION['uid'] ?? null, 'session opened for the new account');
        bn_assert_true((int) ($_SESSION['authAt'] ?? 0) > 0, 'session stamped');
        bn_assert_same(0, count($GLOBALS['__bn_outbox']), 'no verify mail for an invite');

        $u = bn_row('SELECT email, emailVerified, passwordChangedAt FROM users WHERE uid = :u', [':u' => $d['uid']]);
        bn_assert_same($email, $u['email'], 'account uses the invited address');
        bn_assert_same(1, (int) $u['emailVerified'], 'emailVerified');
        bn_assert_same(null, $u['passwordChangedAt'], 'new account: passwordChangedAt stays NULL');
        $m = bn_row('SELECT role, invitedBy FROM members WHERE groupId = :g AND uid = :u',
            [':g' => $c->groupId, ':u' => $d['uid']]);
        bn_assert_same('member', $m['role'], 'joined as member');
        bn_assert_same($c->chair, $m['invitedBy'], 'invitedBy');
        $i = bn_row('SELECT status, tokenHash FROM invitations WHERE invitationId = :i', [':i' => $inv['invitationId']]);
        bn_assert_same('accepted', $i['status'], 'invite accepted');
        bn_assert_same(null, $i['tokenHash'], 'token cleared');

        $e = bn_inv_accept(null, ['invite' => $token, 'fullName' => '[TEST] Again', 'password' => 'newcomer-pw-1'], // allow-secret (test-account password)
            404, 'token reuse');
        bn_assert_same('This invitation link is invalid or has expired.', $e['error'], 'generic error');
        bn_call('preview_invitation', null, ['invite' => $token], [], 404, 'spent link does not preview');
    });
});

bn_test('invite_accept_existing_account_wrong_email_and_unverified_owner', function () use ($bnInv) {
    bn_with_env(bn_mail_env(), function () use ($bnInv) {
        $c = bn_inv_ctx($bnInv);
        $owner = bn_fixture_user('Invite owner');
        bn_fixture_set_verified($owner, 0);
        $ownerEmail = $owner . '@example.invalid';
        $other = bn_fixture_user('Invite other');
        [$inv, $token] = bn_inv_create($c->chair, $c->groupId, strtoupper($ownerEmail));

        $p = bn_call('preview_invitation', null, ['invite' => $token], [], 200, 'preview');
        bn_assert_same(true, $p['accountExists'], 'account exists');

        bn_inv_accept(null, ['invite' => $token, 'fullName' => '[TEST] Squatter', 'password' => 'squatter-pw-1'], // allow-secret (test-account password)
            409, 'newcomer form on an existing address');
        bn_inv_accept($other, ['invite' => $token], 403, 'signed in with a different email');
        bn_assert_same('pending', bn_row('SELECT status FROM invitations WHERE invitationId = :i',
            [':i' => $inv['invitationId']])['status'], 'still pending after refusals');

        $d = bn_inv_accept($owner, ['invite' => $token], 200, 'the invited (unverified) user accepts');
        bn_assert_same(false, $d['accountCreated'], 'no new account');
        bn_assert_same(true, $d['emailVerified'], 'now verified');
        $u = bn_row('SELECT emailVerified, UNIX_TIMESTAMP(passwordChangedAt) AS pca FROM users WHERE uid = :u',
            [':u' => $owner]);
        bn_assert_same(1, (int) $u['emailVerified'], 'emailVerified in the DB');
        bn_assert_true($u['pca'] !== null, 'passwordChangedAt set (correction 7)');
        bn_assert_true((int) ($_SESSION['authAt'] ?? 0) >= (int) $u['pca'], 'this session re-stamped');
        bn_assert_true(current_user() !== null, 'this session survives');
        bn_call('session_status_handler', $owner, [], [], 401, 'an older session on the account is refused');
        $m = bn_row('SELECT COUNT(*) AS n FROM members WHERE groupId = :g AND uid = :u',
            [':g' => $c->groupId, ':u' => $owner]);
        bn_assert_same(1, (int) $m['n'], 'joined');
    });
});

bn_test('invite_accept_into_a_lapsed_group_is_402_and_writes_nothing', function () {
    bn_with_env(bn_mail_env(), function () {
        $chair = bn_fixture_user('Invite lapsed chair');
        $groupId = bn_fixture_group($chair, 'Invite lapsed');
        $email = bn_inv_email();
        [$inv, $token] = bn_inv_create($chair, $groupId, $email);
        bn_inv_set_group($groupId, "trialEndsAt = :t, paidUntil = NULL, subscriptionStatus = 'auto'",
            [':t' => substr(bn_day(-1), 0, 10)]);

        bn_inv_accept(null, ['invite' => $token, 'fullName' => '[TEST] Late', 'password' => 'late-pw-123'], 402, // allow-secret (test-account password)
            'accept into a lapsed group');
        bn_assert_same(null, bn_row('SELECT uid FROM users WHERE email = :e', [':e' => $email]), 'no account created');
        bn_assert_same('pending', bn_row('SELECT status FROM invitations WHERE invitationId = :i',
            [':i' => $inv['invitationId']])['status'], 'invite still pending');
    });
});

bn_test('code_accept_by_a_newcomer_is_unverified_with_one_verify_mail', function () use ($bnInv) {
    bn_with_env(bn_mail_env(), function () use ($bnInv) {
        $c = bn_inv_ctx($bnInv);
        $code = bn_call('create_invitation_code', $c->chair, [], ['groupId' => $c->groupId], 201, 'codes.create');

        $p = bn_call('preview_invitation', null, ['code' => $code['code']], [], 200, 'code preview');
        bn_assert_same('code', $p['kind'], 'kind');
        bn_assert_true(!array_key_exists('invitedEmail', $p), 'no invitedEmail for a code');

        bn_inv_accept(null, ['code' => $code['code'], 'fullName' => '[TEST] Coder', 'password' => 'coder-pw-12', // allow-secret (test-account password)
            'email' => 'not an email'], 422, 'code needs a valid email');
        $email = bn_inv_email();
        $d = bn_inv_accept(null, ['code' => $code['code'], 'fullName' => '[TEST] Coder', 'password' => 'coder-pw-12', // allow-secret (test-account password)
            'email' => strtoupper($email)], 200, 'code accept as a newcomer');
        bn_assert_same(true, $d['accountCreated'], 'account created');
        bn_assert_same(false, $d['emailVerified'], 'unverified');
        bn_assert_same(true, $d['verifyMailSent'], 'verify mail sent');
        bn_assert_same($d['uid'], $_SESSION['uid'] ?? null, 'session opened');
        bn_assert_same(1, count($GLOBALS['__bn_outbox']), 'one mail');
        bn_assert_same($email, $GLOBALS['__bn_outbox'][0]['to'], 'verify mail to the given address');
        bn_assert_true(strpos($GLOBALS['__bn_outbox'][0]['text'], '/pages/verify_email.html?token=') !== false,
            'verify link');

        $u = bn_row('SELECT emailVerified, emailVerifyTokenHash FROM users WHERE uid = :u', [':u' => $d['uid']]);
        bn_assert_same(0, (int) $u['emailVerified'], 'emailVerified 0');
        bn_assert_true($u['emailVerifyTokenHash'] !== null, 'verify token stored');
        $codeRow = bn_row('SELECT usedCount FROM invitation_codes WHERE codeId = :c', [':c' => $code['codeId']]);
        bn_assert_same(1, (int) $codeRow['usedCount'], 'code use counted');
        $m = bn_row('SELECT COUNT(*) AS n FROM members WHERE groupId = :g AND uid = :u',
            [':g' => $c->groupId, ':u' => $d['uid']]);
        bn_assert_same(1, (int) $m['n'], 'joined');
    });
});

bn_test('invite_preview_bad_links_are_one_generic_404', function () {
    foreach ([
        'garbage invite' => ['invite' => str_repeat('c', 64)],
        'garbage code' => ['code' => 'ZZZZZZZZ'],
        'nothing' => [],
    ] as $label => $get) {
        $e = bn_call('preview_invitation', null, $get, [], 404, $label);
        bn_assert_same('This invitation link is invalid or has expired.', $e['error'], "{$label}: generic error");
    }
    bn_inv_accept(null, [], 404, 'accept with nothing');
});
