<?php
/**
 * EMAIL_PLAN T4 + correction 7: register sends one confirmation mail, the link
 * works once and expires, resend is throttled, nothing happens when mail is
 * not configured, and a session older than passwordChangedAt is refused.
 * Mail goes to the bootstrap double only; nothing is sent.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require_once __DIR__ . '/../lib/scenario.php';

/** Register through the handler; the new uid goes straight into the ledger. */
function bn_ev_register(string $label): array
{
    $email = 'ev_' . bin2hex(random_bytes(6)) . '@example.invalid';
    [$code, $env] = call_handler('register', null, [], [
        'email' => $email, 'fullName' => '[TEST] ' . $label, 'password' => 'correct-horse-1', // allow-secret (test-account password)
    ]);
    $uid = (string) ($env['data']['uid'] ?? '');
    if ($uid !== '') {
        bn_ledger_add('users', $uid);
    }
    if ($code !== 201 || $uid === '') {
        throw new BnAssertFail('register: expected 201, got ' . $code . ' ' . json_encode($env));
    }
    return ['uid' => $uid, 'email' => $email, 'data' => $env['data'], 'outbox' => $GLOBALS['__bn_outbox']];
}

/** Scoped UPDATE of one ledger test user. */
function bn_ev_update(string $uid, string $set, array $params = []): void
{
    if (!in_array($uid, bn_ledger_load()['users'], true)) {
        throw new LogicException('bn_ev_update: not a ledger test user.');
    }
    $stmt = bn_pdo()->prepare("UPDATE users SET {$set} WHERE uid = :uid AND email LIKE '%@example.invalid'");
    $stmt->execute(array_merge($params, [':uid' => $uid]));
    if ($stmt->rowCount() > 1) {
        throw new LogicException('bn_ev_update touched more than one row.');
    }
}

function bn_ev_token(array $mail): string
{
    $re = '/' . preg_quote('https://bank.example.invalid/app/pages/verify_email.html?token=', '/') . '([0-9a-f]{64})/';
    if (preg_match($re, $mail['text'], $mt) !== 1 || preg_match($re, $mail['html'], $mh) !== 1 || $mt[1] !== $mh[1]) {
        throw new BnAssertFail('verify link missing from the mail text or html');
    }
    return $mt[1];
}

function bn_ev_user(string $uid): array
{
    return bn_row('SELECT emailVerified, emailVerifyTokenHash, emailVerifySentAt, passwordChangedAt, '
        . 'TIMESTAMPDIFF(MINUTE, NOW(), emailVerifyExpiresAt) AS minsLeft FROM users WHERE uid = :u', [':u' => $uid]);
}

bn_test('email_verify_register_mail_confirm_once_and_old_session_dies', function () {
    bn_with_env(bn_mail_env(), function () {
        bn_assert_same(true, mail_is_configured(), 'mail configured');
        $r = bn_ev_register('Verify one');
        bn_assert_same(true, $r['data']['emailVerificationRequired'], 'register says verification required');
        bn_assert_same(1, count($r['outbox']), 'one mail');
        bn_assert_same($r['email'], $r['outbox'][0]['to'], 'mail to the registered address');
        $token = bn_ev_token($r['outbox'][0]);

        $u = bn_ev_user($r['uid']);
        bn_assert_same(hash('sha256', $token), $u['emailVerifyTokenHash'], 'sha256 stored');
        bn_assert_true($u['emailVerifyTokenHash'] !== $token, 'raw token not stored');
        bn_assert_true((int) $u['minsLeft'] > 23 * 60 && (int) $u['minsLeft'] <= 24 * 60, 'expires in 24 h');

        $s = bn_call('session_status_handler', $r['uid'], [], [], 200, 'session before confirm');
        bn_assert_same(false, $s['emailVerified'], 'session emailVerified');
        bn_assert_same(true, $s['emailVerificationRequired'], 'session emailVerificationRequired');

        // Register stamped emailVerifySentAt: an immediate resend is throttled.
        $rs = bn_call('email_verify_resend', $r['uid'], [], [], 200, 'resend right after register');
        bn_assert_same(false, $rs['mailSent'], 'throttled resend sends nothing');
        bn_assert_same(true, $rs['throttled'], 'throttled flag');
        bn_assert_same(0, count($GLOBALS['__bn_outbox']), 'no mail');
        bn_assert_same(hash('sha256', $token), bn_ev_user($r['uid'])['emailVerifyTokenHash'], 'token unchanged');

        bn_call('email_verify_confirm', null, [], ['token' => $token], 200, 'confirm');
        bn_assert_same([], $_SESSION, 'confirm opens no session');
        $u = bn_ev_user($r['uid']);
        bn_assert_same(1, (int) $u['emailVerified'], 'verified');
        bn_assert_same(null, $u['emailVerifyTokenHash'], 'hash cleared');
        bn_assert_true($u['passwordChangedAt'] !== null, 'passwordChangedAt set (correction 7)');

        $again = bn_call('email_verify_confirm', null, [], ['token' => $token], 400, 'confirm reuse');
        bn_assert_same('This confirmation link is invalid or has expired.', $again['error'], 'generic error');

        // The session opened before the confirmation (no authAt) is refused.
        bn_call('session_status_handler', $r['uid'], [], [], 401, 'session from before the confirm');
    });
});

bn_test('email_verify_expired_empty_and_wrong_tokens_fail_generically', function () {
    bn_with_env(bn_mail_env(), function () {
        $r = bn_ev_register('Verify expired');
        $token = bn_ev_token($r['outbox'][0]);
        bn_ev_update($r['uid'], 'emailVerifyExpiresAt = NOW() - INTERVAL 1 MINUTE');

        foreach (['expired' => $token, 'empty' => '', 'wrong' => str_repeat('a', 64)] as $label => $t) {
            $e = bn_call('email_verify_confirm', null, [], ['token' => $t], 400, "confirm {$label}");
            bn_assert_same('This confirmation link is invalid or has expired.', $e['error'], "{$label}: generic error");
        }
        $u = bn_ev_user($r['uid']);
        bn_assert_same(0, (int) $u['emailVerified'], 'still unverified');
        bn_assert_same(null, $u['passwordChangedAt'], 'passwordChangedAt untouched');
    });
});

bn_test('email_verify_resend_after_two_minutes_rotates_the_link', function () {
    bn_with_env(bn_mail_env(), function () {
        $r = bn_ev_register('Verify resend');
        $old = bn_ev_token($r['outbox'][0]);
        bn_ev_update($r['uid'], 'emailVerifySentAt = NOW() - INTERVAL 121 SECOND');

        $rs = bn_call('email_verify_resend', $r['uid'], [], [], 200, 'resend after 2 minutes');
        bn_assert_same(true, $rs['mailSent'], 'mailSent');
        bn_assert_same(1, count($GLOBALS['__bn_outbox']), 'one mail');
        bn_assert_same($r['email'], $GLOBALS['__bn_outbox'][0]['to'], 'to the stored address');
        $new = bn_ev_token($GLOBALS['__bn_outbox'][0]);
        bn_assert_true($new !== $old, 'a new token');

        $rs2 = bn_call('email_verify_resend', $r['uid'], [], [], 200, 'second resend');
        bn_assert_same(false, $rs2['mailSent'], 'second resend throttled');

        bn_call('email_verify_confirm', null, [], ['token' => $old], 400, 'the old link no longer works');
        bn_call('email_verify_confirm', null, [], ['token' => $new], 200, 'the new link works');
    });
});

bn_test('email_verify_not_configured_sends_nothing_and_requires_nothing', function () {
    bn_with_env(bn_mail_env(false), function () {
        bn_assert_same(false, mail_is_configured(), 'SMTP_HOST blank: mail not configured');
        $r = bn_ev_register('Verify unconfigured');
        bn_assert_same(false, $r['data']['emailVerificationRequired'], 'register: not required');
        bn_assert_same(0, count($r['outbox']), 'no mail');
        $u = bn_ev_user($r['uid']);
        bn_assert_same(null, $u['emailVerifyTokenHash'], 'no token');
        bn_assert_same(null, $u['emailVerifySentAt'], 'no sentAt');

        $s = bn_call('session_status_handler', $r['uid'], [], [], 200, 'session');
        bn_assert_same(false, $s['emailVerificationRequired'], 'session: not required');
        $rs = bn_call('email_verify_resend', $r['uid'], [], [], 200, 'resend');
        bn_assert_same(false, $rs['mailSent'], 'resend: mailSent false');
        bn_assert_same(false, $rs['throttled'], 'resend: not throttled');
        bn_assert_same(0, count($GLOBALS['__bn_outbox']), 'resend: no mail');
    });
});

bn_test('email_verify_resend_for_a_verified_user_is_a_quiet_200', function () {
    bn_with_env(bn_mail_env(), function () {
        $uid = bn_fixture_user('Verify already');
        $rs = bn_call('email_verify_resend', $uid, [], [], 200, 'resend verified');
        bn_assert_same(true, $rs['emailVerified'], 'emailVerified');
        bn_assert_same(false, $rs['mailSent'], 'no mail');
        bn_assert_same(0, count($GLOBALS['__bn_outbox']), 'outbox empty');
        bn_call('email_verify_resend', null, [], [], 401, 'resend needs a session');
    });
});

bn_test('session_older_than_a_password_reset_is_refused', function () {
    bn_with_env(bn_mail_env(), function () {
        $uid = bn_fixture_user('Squat reset');
        $email = $uid . '@example.invalid';
        bn_call('session_status_handler', $uid, [], [], 200, 'session before the reset');

        bn_call('request_password_reset', null, [], ['email' => $email], 200, 'reset request');
        $re = '/reset_password\.html\?token=([0-9a-f]{64})/';
        bn_assert_true(preg_match($re, $GLOBALS['__bn_outbox'][0]['text'], $m) === 1, 'reset token mailed');
        bn_call('perform_password_reset', null, [], ['token' => $m[1], 'password' => 'new-password-1'], 200, 'reset'); // allow-secret (test-account password)

        $pca = (int) bn_row('SELECT UNIX_TIMESTAMP(passwordChangedAt) AS t FROM users WHERE uid = :u', [':u' => $uid])['t'];
        bn_assert_true($pca > 0, 'passwordChangedAt set');
        bn_call('session_status_handler', $uid, [], [], 401, 'session from before the reset');

        $_SESSION = ['uid' => $uid, 'authAt' => $pca - 1];
        bn_assert_same(null, current_user(), 'authAt one second before the reset is refused');
        $_SESSION = ['uid' => $uid, 'authAt' => $pca];
        bn_assert_true(current_user() !== null, 'authAt at the reset second is accepted');

        // A fresh login stamps authAt from the DB clock and is accepted.
        bn_quiet_session(fn () => bn_call('login', null, [], ['email' => $email, 'password' => 'new-password-1'], // allow-secret (test-account password)
            200, 'login'));
        bn_assert_same($uid, $_SESSION['uid'] ?? null, 'login session uid');
        bn_assert_true((int) ($_SESSION['authAt'] ?? 0) >= $pca, 'login authAt >= passwordChangedAt');
        bn_assert_true(current_user() !== null, 'the new session is accepted');
    });
});

bn_test('profile_password_keeps_this_session_and_ends_the_others', function () {
    $uid = bn_fixture_user('Squat change');
    bn_ev_update($uid, 'passwordHash = :h', [':h' => hash_password('old-password-1')]);

    bn_call('change_password', $uid, [], ['currentPassword' => 'old-password-1', 'newPassword' => 'new-password-2'],
        200, 'profile.password');
    bn_assert_true(isset($_SESSION['authAt']), 'this session re-stamped');
    bn_assert_true(current_user() !== null, 'this session survives');
    bn_assert_true(bn_ev_user($uid)['passwordChangedAt'] !== null, 'passwordChangedAt set');
    bn_call('session_status_handler', $uid, [], [], 401, 'another, older session is refused');
});
