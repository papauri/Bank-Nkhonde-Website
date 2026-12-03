<?php
/**
 * Email confirmation (EMAIL_PLAN T4).
 *
 *   email.verify.confirm  POST {token}  NO session: spends the token once.
 *   email.verify.resend   POST          require_auth: a fresh link, 1 per 2 minutes.
 *
 * Tokens copy password_reset.php: random_bytes(32), only the sha256 is stored
 * (users.emailVerifyTokenHash), single use through a guarded UPDATE, one
 * generic error, and the recipient is always the address stored on the user
 * row, never the request body. The link lives 24 hours.
 *
 * Confirming also sets passwordChangedAt = NOW() (correction 7): any session
 * opened before the owner proved the address, e.g. by someone who signed up
 * with another person's email, ends at that moment.
 */

require_once __DIR__ . '/../lib/http.php';
require_once __DIR__ . '/../lib/session.php';
require_once __DIR__ . '/../lib/mailer.php';
require_once __DIR__ . '/../lib/email_template.php';
require_once __DIR__ . '/../../config/database.php';

if (!function_exists('email_verify_send')) {
    /**
     * Mail the confirmation link for a raw token to the stored address.
     *
     * @throws RuntimeException when APP_BASE_URL is unset; anything send_mail throws.
     */
    function email_verify_send(string $email, string $fullName, string $token): void
    {
        $base = rtrim(trim((string) getenv('APP_BASE_URL')), '/');
        if ($base === '') {
            throw new RuntimeException('Missing required environment variable: APP_BASE_URL.');
        }
        $mail = bn_email_render([
            'heading' => 'Confirm your email address',
            'greetingName' => $fullName,
            'paragraphs' => [
                'Thank you for creating a Bank Nkhonde account.',
                'Please confirm that this is your email address. The link expires in 24 hours.',
                'If you did not create an account, you can ignore this email.',
            ],
            'button' => [
                'label' => 'Confirm my email',
                'url' => $base . '/pages/verify_email.html?token=' . $token,
            ],
        ]);
        send_mail($email, $fullName, 'Confirm your Bank Nkhonde email address', $mail['text'], $mail['html']);
    }
}

if (!function_exists('email_verify_confirm')) {
    /**
     * POST ?action=email.verify.confirm  body {token}
     * Unauthenticated; never opens a session.
     */
    function email_verify_confirm(): void
    {
        $body = read_json_body();
        $token = (string) ($body['token'] ?? '');

        // One generic error for every failure: unknown, expired, already used.
        $genericInvalid = 'This confirmation link is invalid or has expired.';

        if ($token === '') {
            json_error($genericInvalid, 400);
        }

        $pdo = getDbConnection();

        // Guarded single-use spend: only an unexpired hash on a not-yet-verified
        // user matches, and the same statement clears it.
        $stmt = $pdo->prepare(
            'UPDATE users SET emailVerified = 1, emailVerifyTokenHash = NULL, emailVerifyExpiresAt = NULL, '
            . 'passwordChangedAt = NOW(), updatedAt = NOW() '
            . 'WHERE emailVerifyTokenHash = :tokenHash AND emailVerifyExpiresAt > NOW() AND emailVerified = 0 '
            . 'LIMIT 1'
        );
        $stmt->execute([':tokenHash' => hash('sha256', $token)]);

        if ($stmt->rowCount() !== 1) {
            json_error($genericInvalid, 400);
        }

        json_response(['success' => true, 'emailVerified' => true]);
    }
}

if (!function_exists('email_verify_resend')) {
    /**
     * POST ?action=email.verify.resend
     * Always 200 with the same shape. mailSent says whether a mail went out, so
     * the page can tell the user when it did not.
     */
    function email_verify_resend(): void
    {
        $user = require_auth();
        $pdo = getDbConnection();

        $stmt = $pdo->prepare('SELECT email, fullName, emailVerified FROM users WHERE uid = :uid LIMIT 1');
        $stmt->execute([':uid' => $user['uid']]);
        $row = $stmt->fetch();

        $result = ['success' => true, 'mailSent' => false, 'emailVerified' => false, 'throttled' => false];

        if ($row === false) {
            json_error('Authentication required.', 401);
        }
        if ((int) $row['emailVerified'] === 1) {
            $result['emailVerified'] = true;
            json_response($result);
        }
        if (!mail_is_configured()) {
            json_response($result);
        }

        // Throttle and rotate in ONE guarded UPDATE: at most one link per
        // 2 minutes, and only the newest link works.
        $token = bin2hex(random_bytes(32));
        $upd = $pdo->prepare(
            'UPDATE users SET emailVerifyTokenHash = :tokenHash, emailVerifyExpiresAt = NOW() + INTERVAL 24 HOUR, '
            . 'emailVerifySentAt = NOW(), updatedAt = NOW() '
            . 'WHERE uid = :uid AND emailVerified = 0 '
            . 'AND (emailVerifySentAt IS NULL OR emailVerifySentAt <= NOW() - INTERVAL 2 MINUTE)'
        );
        $upd->execute([':tokenHash' => hash('sha256', $token), ':uid' => $user['uid']]);

        if ($upd->rowCount() !== 1) {
            $result['throttled'] = true;
            json_response($result);
        }

        try {
            email_verify_send((string) $row['email'], (string) $row['fullName'], $token);
            $result['mailSent'] = true;
        } catch (Throwable $e) {
            error_log('[email.verify.resend] send failed: ' . $e->getMessage());
        }

        json_response($result);
    }
}
