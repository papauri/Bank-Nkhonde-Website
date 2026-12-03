<?php
/**
 * EMAIL_PLAN T3: the three existing mail senders (password reset, owner
 * signup notice, reminders) use the branded template. Mail goes to the
 * bootstrap double only; nothing is sent.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require_once __DIR__ . '/../lib/scenario.php';

const BN_EM_WORDMARK = 'font-weight:bold;color:#FFFFFF;">Bank Nkhonde</td>';

bn_test('email_reset_mail_is_branded_with_the_pages_link', function () {
    bn_with_env(bn_mail_env(), function () {
        $uid = bn_fixture_user('Email reset');
        $email = $uid . '@example.invalid';
        bn_call('request_password_reset', null, [], ['email' => strtoupper($email)], 200, 'reset request');

        $out = $GLOBALS['__bn_outbox'];
        bn_assert_same(1, count($out), 'outbox count');
        bn_assert_same($email, $out[0]['to'], 'recipient is the stored address');
        bn_assert_true(strpos($out[0]['html'], BN_EM_WORDMARK) !== false, 'html has the wordmark');

        $prefix = 'https://bank.example.invalid/app/pages/reset_password.html?token=';
        $re = '/' . preg_quote($prefix, '/') . '([0-9a-f]{64})/';
        bn_assert_true(preg_match($re, $out[0]['text'], $mt) === 1, 'text has the reset link');
        bn_assert_true(preg_match($re, $out[0]['html'], $mh) === 1, 'html has the reset link');
        bn_assert_same($mt[1], $mh[1], 'same token in text and html');

        $row = bn_row('SELECT tokenHash FROM password_resets WHERE uid = :u AND usedAt IS NULL', [':u' => $uid]);
        bn_assert_same(hash('sha256', $mt[1]), $row['tokenHash'], 'only the sha256 is stored');
    });
});

bn_test('email_reset_without_base_url_is_still_generic_and_sends_nothing', function () {
    $env = bn_mail_env();
    $env['APP_BASE_URL'] = null;
    bn_with_env($env, function () {
        $uid = bn_fixture_user('Email reset no base');
        $data = bn_call('request_password_reset', null, [], ['email' => $uid . '@example.invalid'], 200,
            'reset request without APP_BASE_URL');
        bn_assert_same(true, $data['success'], 'generic success');
        bn_assert_same(0, count($GLOBALS['__bn_outbox']), 'no mail');
    });
});

bn_test('email_owner_notify_is_branded', function () {
    $env = bn_mail_env();
    $env['OWNER_NOTIFY_EMAIL'] = 'owner-notify@example.invalid';
    bn_with_env($env, function () {
        $chair = bn_fixture_user('Email owner chair');
        bn_fixture_group($chair, 'Email <i>owner</i>');
        $out = $GLOBALS['__bn_fixture_group_outbox'];
        bn_assert_same(1, count($out), 'outbox count');
        bn_assert_true(strpos($out[0]['html'], BN_EM_WORDMARK) !== false, 'html has the wordmark');
        bn_assert_true(strpos($out[0]['html'], '<i>') === false, 'group name escaped');
        bn_assert_true(strpos($out[0]['text'], 'Group: [TEST] Email <i>owner</i>') !== false, 'text has the group');
    });
});

bn_test('email_reminder_has_group_name_logo_and_escapes_the_message', function () {
    bn_with_env(bn_mail_env(), function () {
        $chair = bn_fixture_user('Email reminder chair');
        $groupId = bn_fixture_group($chair, 'Email reminders');
        bn_assert_test_group($groupId);
        bn_pdo()->prepare("UPDATE `groups` SET logoUrl = :l WHERE groupId = :g AND groupName LIKE '[TEST]%'")
            ->execute([':l' => '/app/uploads/logos/test.png', ':g' => $groupId]);

        $data = bn_call('send_reminders', $chair, [], ['groupId' => $groupId, 'recipient' => 'all',
            'subject' => 'Pay day', 'message' => "Line one <script>x</script>\nLine two"], 200, 'reminders.send');
        bn_assert_same(1, $data['emailed'], 'emailed');

        $m = $GLOBALS['__bn_outbox'][0];
        bn_assert_true(strpos($m['html'], BN_EM_WORDMARK) !== false, 'html has the wordmark');
        bn_assert_true(strpos($m['html'], '<img src="https://bank.example.invalid/uploads/logos/test.png"') === false
            && strpos($m['html'], '<img src="https://bank.example.invalid/app/uploads/logos/test.png"') !== false,
            'logo src is the origin + stored path');
        bn_assert_true(strpos($m['html'], 'alt="[TEST] Email reminders"') !== false, 'logo alt is the group name');
        bn_assert_true(strpos($m['html'], '<script>') === false, 'message escaped');
        bn_assert_true(strpos($m['text'], "Line one <script>x</script>\nLine two") !== false, 'text keeps the message');

        // No logo: no <img>.
        bn_pdo()->prepare("UPDATE `groups` SET logoUrl = NULL WHERE groupId = :g AND groupName LIKE '[TEST]%'")
            ->execute([':g' => $groupId]);
        bn_call('send_reminders', $chair, [], ['groupId' => $groupId, 'recipient' => 'all',
            'subject' => 'Pay day', 'message' => 'Hi'], 200, 'reminders.send without logo');
        bn_assert_true(strpos($GLOBALS['__bn_outbox'][0]['html'], '<img') === false, 'no img without a logo');
    });
});
