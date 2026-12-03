<?php
/**
 * EMAIL_PLAN T16b: send ONE real sample of each Bank Nkhonde email to ONE address.
 *
 *   php tests/send_sample_emails.php <recipient-email> --yes-send-real-mail
 *
 * REAL MAIL: this uses the project's normal send_mail() (api/lib/mailer.php) and the .env SMTP
 * settings, so six messages really leave the mailbox. It refuses unless both arguments are given
 * and mail_is_configured(). Every subject starts with "[TEST] ". Sample data only (group "Test
 * Savings Group", person "Test Member"), links carry a dummy token. It writes NOTHING to the
 * database and never opens a connection. It deliberately does NOT load tests/bootstrap.php, which
 * would swap send_mail for the do-nothing double. Prints one line per send: type + OK/FAILED.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

$usage = "Usage: php tests/send_sample_emails.php <recipient-email> --yes-send-real-mail\n"
    . "Sends 6 REAL sample emails (verify, invite, invite_with_logo, reset, reminder, owner_notify)\n"
    . "to <recipient-email> through the .env SMTP settings.\n";

$args = array_slice($argv, 1);
if (count($args) !== 2 || $args[1] !== '--yes-send-real-mail'
    || filter_var($args[0], FILTER_VALIDATE_EMAIL) === false) {
    fwrite(STDERR, $usage);
    exit(2);
}
$to = $args[0];

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../api/lib/mailer.php';
require_once __DIR__ . '/../api/lib/email_template.php';

if (!mail_is_configured()) {
    fwrite(STDERR, "Mail is not configured (the SMTP_* settings and APP_BASE_URL must all be set in .env). Nothing sent.\n");
    exit(2);
}

$base = rtrim(trim((string) getenv('APP_BASE_URL')), '/');
$basePath = rtrim((string) (parse_url($base, PHP_URL_PATH) ?? ''), '/');
$token = 'SAMPLE-DUMMY-TOKEN';
$group = 'Test Savings Group';
$person = 'Test Member';
$logo = $basePath . '/assets/favicon.png';   // a committed asset, as an upload path would be

$inviteBase = [
    'heading' => 'You are invited to join ' . $group,
    'paragraphs' => [
        $person . ' invited you to join ' . $group . ' on Bank Nkhonde, where the group keeps its '
            . 'savings, contributions and loans.',
        'Use the button below to accept. If you do not have a Bank Nkhonde account yet, you can create '
            . 'one from the same link. The link works for 14 days.',
        'If you were not expecting this invitation, you can ignore this email.',
    ],
    'button' => [
        'label' => 'Accept the invitation',
        'url' => $base . '/pages/accept_invitation.html?invite=' . $token,
    ],
    'groupName' => $group,
    'footer' => 'You received this email because a member of ' . $group . ' invited this address to Bank Nkhonde.',
];
$inviteSubject = 'Invitation to join ' . $group . ' on Bank Nkhonde';

$samples = [
    'verify' => ['Confirm your Bank Nkhonde email address', [
        'heading' => 'Confirm your email address',
        'greetingName' => $person,
        'paragraphs' => [
            'Thank you for creating a Bank Nkhonde account.',
            'Please confirm that this is your email address. The link expires in 24 hours.',
            'If you did not create an account, you can ignore this email.',
        ],
        'button' => ['label' => 'Confirm my email', 'url' => $base . '/pages/verify_email.html?token=' . $token],
    ]],
    'invite' => [$inviteSubject, $inviteBase],
    'invite_with_logo' => [$inviteSubject, $inviteBase + ['groupLogoUrl' => $logo]],
    'reset' => ['Reset your Bank Nkhonde password', [
        'heading' => 'Reset your password',
        'greetingName' => $person,
        'paragraphs' => [
            'We received a request to reset your Bank Nkhonde password.',
            'Use the button below to choose a new password. The link expires in 1 hour.',
            'If you did not request this, you can ignore this email. Your password will not change.',
        ],
        'button' => ['label' => 'Reset my password', 'url' => $base . '/pages/reset_password.html?token=' . $token],
    ]],
    'reminder' => ['Contribution due on 5 March', [
        'heading' => 'Contribution due on 5 March',
        'greetingName' => $person,
        'paragraphs' => [
            "Dear members,\nThe monthly contribution of MWK 50,000 is due by 5 March. "
                . "Please pay <b>before</b> the meeting & bring your book.\nThank you.",
        ],
        'groupName' => $group,
        'groupLogoUrl' => $logo,
        'footer' => 'You received this email because you are a member of ' . $group . ' on Bank Nkhonde.',
    ]],
    'owner_notify' => ['New group signup: ' . $group, [
        'heading' => 'New group signup',
        'paragraphs' => [
            'A new group signed up on Bank Nkhonde.',
            'Group: ' . $group . "\n"
                . 'Chair: ' . $person . ' <' . $to . ">\n"
                . 'Trial ends: 2027-01-01',
        ],
        'footer' => 'You received this email because you are the Bank Nkhonde platform owner.',
    ]],
];

$failed = 0;
foreach ($samples as $type => [$subject, $content]) {
    try {
        $mail = bn_email_render($content);
        send_mail($to, '', '[TEST] ' . $subject, $mail['text'], $mail['html']);
        echo str_pad($type, 18) . " OK\n";
    } catch (Throwable $e) {
        // The reason is not printed: SMTP errors can name the server.
        echo str_pad($type, 18) . " FAILED\n";
        $failed++;
    }
}

echo ($failed === 0 ? 'All 6 sent.' : "{$failed} of 6 FAILED.") . "\n";
exit($failed === 0 ? 0 : 1);
