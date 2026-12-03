<?php
/**
 * EMAIL_PLAN T16: render every Bank Nkhonde email to a file, for looking at.
 *
 *   php tests/render_emails.php
 *
 * Runs the REAL handlers in-process on the TEST DB with [TEST] fixtures, and
 * captures what they hand to send_mail. The bootstrap's send_mail DOUBLE is
 * active, so nothing is ever sent. Writes tests/out/emails/<type>.html and
 * <type>.txt for: verify, invite, invite_with_logo, reset, reminder,
 * owner_notify. The fixture rows are removed through the ledger at the end.
 *
 * APP_BASE_URL is set to http://127.0.0.1:8039 for this process only, so the
 * logo <img> resolves when tests/browser/email_shots.mjs serves the project
 * root on that port.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/lib/scenario.php';

error_reporting(E_ALL);
ini_set('display_errors', 'stderr');

const BN_RENDER_BASE = 'http://127.0.0.1:8039';
const BN_RENDER_LOGO = '/assets/favicon.png';

bn_db_guard();   // exits 2 unless this is the test DB

// One DB run at a time: share the lock (and the ledger) with tests/run.php --db.
$GLOBALS['__bn_db_lock'] = fopen(__DIR__ . '/.db-run.lock', 'c');
if ($GLOBALS['__bn_db_lock'] === false || !flock($GLOBALS['__bn_db_lock'], LOCK_EX)) {
    fwrite(STDERR, "Could not take the DB run lock.\n");
    exit(2);
}
bn_cleanup();                              // clear a crashed earlier run's ledger
register_shutdown_function('bn_shutdown_cleanup');

$outDir = __DIR__ . '/out/emails';
if (!is_dir($outDir) && !mkdir($outDir, 0777, true) && !is_dir($outDir)) {
    fwrite(STDERR, "Could not create {$outDir}\n");
    exit(1);
}

$env = bn_mail_env();
$env['APP_BASE_URL'] = BN_RENDER_BASE;
$env['OWNER_NOTIFY_EMAIL'] = 'owner-notify@example.invalid';

$mails = [];
$failed = false;

try {
    bn_with_env($env, function () use (&$mails) {
        $chair = bn_fixture_user('Test Chair');

        // owner_notify: create_group mails OWNER_NOTIFY_EMAIL.
        $groupId = bn_fixture_group($chair, 'Test Savings Group');
        $mails['owner_notify'] = $GLOBALS['__bn_fixture_group_outbox'][0] ?? null;

        // verify: resend for a not-yet-confirmed user.
        $unverified = bn_fixture_user('Test Member');
        bn_fixture_set_verified($unverified, 0);
        bn_call('email_verify_resend', $unverified, [], [], 200, 'email.verify.resend');
        $mails['verify'] = $GLOBALS['__bn_outbox'][0] ?? null;

        // reset: password reset request for that user's stored address.
        bn_call('request_password_reset', null, [], ['email' => $unverified . '@example.invalid'], 200,
            'password.reset.request');
        $mails['reset'] = $GLOBALS['__bn_outbox'][0] ?? null;

        // invite, group has no logo yet.
        bn_call('create_invitation', $chair, [],
            ['groupId' => $groupId, 'invitedEmail' => 'invite_' . bin2hex(random_bytes(4)) . '@example.invalid'],
            201, 'invitations.create');
        $mails['invite'] = $GLOBALS['__bn_outbox'][0] ?? null;

        // reminder, still no logo. Includes characters that must be escaped.
        bn_call('send_reminders', $chair, [], [
            'groupId' => $groupId,
            'recipient' => 'all',
            'subject' => 'Contribution due on 5 March',
            'message' => "Dear members,\nThe monthly contribution of MWK 50,000 is due by 5 March. "
                . "Please pay <b>before</b> the meeting & bring your book.\nThank you.",
        ], 200, 'reminders.send');
        $mails['reminder'] = $GLOBALS['__bn_outbox'][0] ?? null;

        // invite_with_logo: the group now has a logo (a committed asset).
        bn_assert_test_group($groupId);
        bn_pdo()->prepare("UPDATE `groups` SET logoUrl = :l WHERE groupId = :g AND groupName LIKE '[TEST]%'")
            ->execute([':l' => BN_RENDER_LOGO, ':g' => $groupId]);
        bn_call('create_invitation', $chair, [],
            ['groupId' => $groupId, 'invitedEmail' => 'invite_' . bin2hex(random_bytes(4)) . '@example.invalid'],
            201, 'invitations.create with logo');
        $mails['invite_with_logo'] = $GLOBALS['__bn_outbox'][0] ?? null;
    });
} catch (Throwable $e) {
    fwrite(STDERR, 'RENDER FAILED: ' . $e->getMessage() . "\n");
    $failed = true;
}

try {
    bn_cleanup();
} catch (Throwable $e) {
    fwrite(STDERR, 'CLEANUP FAILED: ' . $e->getMessage() . "\n");
    $failed = true;
}

$types = ['verify', 'invite', 'invite_with_logo', 'reset', 'reminder', 'owner_notify'];
$written = 0;
foreach ($types as $type) {
    $m = $mails[$type] ?? null;
    if (!is_array($m)) {
        fwrite(STDERR, "No mail captured for {$type}\n");
        $failed = true;
        continue;
    }
    file_put_contents("{$outDir}/{$type}.html", (string) $m['html']);
    file_put_contents("{$outDir}/{$type}.txt", (string) $m['text']);
    $written++;
    echo str_pad($type, 18) . ' ' . $m['subject'] . "\n";
}

echo "{$written} emails written to tests/out/emails (" . ($written * 2) . " files)\n";
exit($failed ? 1 : 0);
