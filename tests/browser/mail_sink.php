<?php
/**
 * Mail sink for local browser/curl proofs (EMAIL_PLAN T2b). NEVER sends mail.
 *
 *   php -d auto_prepend_file=tests/browser/mail_sink.php -S 127.0.0.1:8000
 *   (set BN_SINK_NO_SMTP=1 in the environment to simulate "mail not configured")
 *
 * Runs before every PHP script of the built-in server and defines send_mail()
 * first, so api/lib/mailer.php's function_exists() guard skips the real SMTP
 * client (same trick as the tests/bootstrap.php double). Each mail is written as
 * JSON {to, name, subject, text, html, at} to tests/out/outbox/; no socket is
 * ever opened. Every response carries "X-BN-Mail-Sink: 1": a proof aborts unless
 * it sees that header.
 */

if (PHP_SAPI !== 'cli-server') {
    // Anywhere else (Apache, FPM, CLI) the sink must not load, and must not
    // silently fall through to the real mailer either.
    if (PHP_SAPI !== 'cli') {
        http_response_code(403);
    }
    echo "mail_sink.php runs only under the PHP built-in server (php -S).\n";
    exit(1);
}

// .env first (loadEnv putenv()s every line), THEN the optional SMTP blanking, so
// the blank wins (EMAIL_PLAN T0-3). mailer.php's require_once of the same file
// does not reload it.
require_once __DIR__ . '/../../config/env.php';

if (getenv('BN_SINK_NO_SMTP') === '1') {
    putenv('SMTP_HOST=');
    $_ENV['SMTP_HOST'] = '';
}

// send_mail below is a top-level declaration, so PHP binds it when this file is
// compiled, before any app code runs; a second definition would be a fatal
// "cannot redeclare", never a silent fallback to real SMTP.
header('X-BN-Mail-Sink: 1');

function send_mail(
    string $toEmail,
    string $toName,
    string $subject,
    string $textBody,
    string $htmlBody
): void {
    // Same contract as the real send_mail: it throws when SMTP is not configured
    // (smtp_config) or the recipient is not an address. Nothing is sent either way.
    if (function_exists('smtp_config')) {
        smtp_config();
    }
    if (!filter_var(trim($toEmail), FILTER_VALIDATE_EMAIL)) {
        throw new RuntimeException('send_mail: recipient is not a valid email address.');
    }

    $dir = __DIR__ . '/../out/outbox';
    if (!is_dir($dir) && !mkdir($dir, 0777, true) && !is_dir($dir)) {
        throw new RuntimeException('mail sink: cannot create the outbox folder.');
    }

    $json = json_encode([
        'to' => $toEmail,
        'name' => $toName,
        'subject' => $subject,
        'text' => $textBody,
        'html' => $htmlBody,
        'at' => date('c'),
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);

    $t = microtime(true);
    $file = sprintf('%s/%s-%06d-%s.json', $dir, date('Ymd-His', (int) $t), (int) (($t - floor($t)) * 1e6), bin2hex(random_bytes(4)));
    if ($json === false || file_put_contents($file, $json, LOCK_EX) === false) {
        throw new RuntimeException('mail sink: cannot write the outbox file.');
    }
}
