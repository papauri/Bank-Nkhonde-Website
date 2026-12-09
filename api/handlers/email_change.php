<?php
/**
 * Changing a person's sign-in email (MEMBER_EDIT_PLAN E1 + E2, owner 2026-12-09).
 *
 *   members.changeEmail   POST {groupId, uid, email}           admin / senior_admin of that group.
 *                         Immediate; alerts go to the OLD and the NEW address.
 *   profile.changeEmail   POST {currentPassword, newEmail}     the signed-in user, own account only.
 *                         Stores a pending request; the confirm link goes to the NEW address,
 *                         an alert to the OLD one.
 *   profile.confirmEmail  POST {token}                         NO session (like email.verify.confirm):
 *                         spends the token once and swaps the address.
 *
 * Email is the login and the address password resets go to, so it is changed
 * ONLY here, never through member_update_contacts_core (S3: sheet.php calls the
 * core directly and would skip these checks and alerts).
 *
 * Tokens copy password_reset.php: random_bytes(32), only the sha256 is stored,
 * single use through a guarded UPDATE, one generic error. Mail goes through
 * send_mail (project SMTP); a send failure is an error response, never "sent".
 *
 * Every swap (account_email_swap) runs in ONE transaction and also updates
 * members.email and group_admins.email, clears the old email-verify token,
 * retires open password resets and other pending email changes, and sets
 * passwordChangedAt = NOW(), which ends every session of that person (their
 * session email would otherwise go stale; S6).
 *
 * Limits on profile.changeEmail (S7): 3 rows per user per 15 minutes in
 * email_change_requests. A wrong current password is stored as a row too
 * (random tokenHash, usedAt = createdAt, so it can never be confirmed): it
 * counts toward the same limit.
 */

require_once __DIR__ . '/../lib/http.php';
require_once __DIR__ . '/../lib/session.php';
require_once __DIR__ . '/../lib/password.php';
require_once __DIR__ . '/../lib/mailer.php';
require_once __DIR__ . '/../lib/email_template.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/payments.php';        // payment_write_audit
require_once __DIR__ . '/password_reset.php';  // password_reset_base_url, password_reset_mask_email

if (!function_exists('email_change_normalise')) {
    /** Lowercased, trimmed address (auth.php stores and looks up lowercase), or null when not valid. */
    function email_change_normalise($raw): ?string
    {
        $email = strtolower(trim((string) $raw));
        if ($email === '' || strlen($email) > 255 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return null;
        }
        return $email;
    }
}

if (!function_exists('email_change_is_duplicate')) {
    /** True for MySQL 1062 (uq_users_email). */
    function email_change_is_duplicate(Throwable $e): bool
    {
        return $e instanceof PDOException && (int) ($e->errorInfo[1] ?? 0) === 1062;
    }
}

if (!function_exists('email_change_taken')) {
    /** Another account already uses this address (uq_users_email is case-insensitive). */
    function email_change_taken(PDO $pdo, string $email, string $uid): bool
    {
        $stmt = $pdo->prepare('SELECT 1 FROM users WHERE email = :email AND uid <> :uid LIMIT 1');
        $stmt->execute([':email' => $email, ':uid' => $uid]);
        return $stmt->fetch() !== false;
    }
}

if (!function_exists('account_email_swap')) {
    /**
     * Swap users.email from $oldEmail to $newEmail and everything that copies it
     * (S2). Never begins, commits or rolls back: the caller holds the transaction.
     * A duplicate address throws the PDOException (1062) for the caller to map.
     *
     * @return bool false when users.email is no longer $oldEmail (nothing written).
     */
    function account_email_swap(PDO $pdo, string $uid, string $oldEmail, string $newEmail, bool $markVerified): bool
    {
        $swap = $pdo->prepare(
            'UPDATE users SET email = :newEmail, emailVerifyTokenHash = NULL, emailVerifyExpiresAt = NULL, '
            . ($markVerified ? 'emailVerified = 1, ' : '')
            . 'passwordChangedAt = NOW(), updatedAt = NOW() WHERE uid = :uid AND email = :oldEmail'
        );
        $swap->execute([':newEmail' => $newEmail, ':uid' => $uid, ':oldEmail' => $oldEmail]);
        if ($swap->rowCount() !== 1) {
            return false;
        }

        $pdo->prepare('UPDATE members SET email = :email, updatedAt = NOW() WHERE uid = :uid')
            ->execute([':email' => $newEmail, ':uid' => $uid]);
        $pdo->prepare('UPDATE group_admins SET email = :email WHERE uid = :uid')
            ->execute([':email' => $newEmail, ':uid' => $uid]);
        $pdo->prepare('UPDATE password_resets SET usedAt = NOW() WHERE uid = :uid AND usedAt IS NULL')
            ->execute([':uid' => $uid]);
        $pdo->prepare('UPDATE email_change_requests SET usedAt = NOW() WHERE uid = :uid AND usedAt IS NULL')
            ->execute([':uid' => $uid]);

        return true;
    }
}

if (!function_exists('email_change_admin_refusal')) {
    /**
     * S5: an admin may change the email only of a plain member of THIS group
     * alone. Otherwise one group's admin could change the address and then send
     * a password reset to it, taking over an account used elsewhere.
     *
     * @return string|null the plain refusal, or null when allowed
     */
    function email_change_admin_refusal(PDO $pdo, string $groupId, string $uid): ?string
    {
        $stmt = $pdo->prepare('SELECT isPlatformAdmin FROM users WHERE uid = :uid LIMIT 1');
        $stmt->execute([':uid' => $uid]);
        $isPlatformAdmin = (int) $stmt->fetchColumn() === 1;

        $stmt = $pdo->prepare(
            "SELECT COUNT(*) FROM members WHERE uid = :uid "
            . "AND (role IN ('admin', 'senior_admin', 'treasurer') OR groupId <> :groupId)"
        );
        $stmt->execute([':uid' => $uid, ':groupId' => $groupId]);
        $elsewhere = (int) $stmt->fetchColumn() > 0;

        $stmt = $pdo->prepare('SELECT COUNT(*) FROM group_admins WHERE uid = :uid');
        $stmt->execute([':uid' => $uid]);
        $runsAGroup = (int) $stmt->fetchColumn() > 0;

        if ($isPlatformAdmin || $elsewhere || $runsAGroup) {
            return 'An admin cannot change this email: the person is an admin, treasurer or chair, or is in '
                . 'another group. They can change it themselves in Settings.';
        }
        return null;
    }
}

if (!function_exists('email_change_send')) {
    /** One rendered mail through send_mail. @throws Throwable on any failure. */
    function email_change_send(string $to, string $name, string $subject, string $heading, array $paragraphs,
        ?array $button = null): void
    {
        $m = ['heading' => $heading, 'greetingName' => $name, 'paragraphs' => $paragraphs];
        if ($button !== null) {
            $m['button'] = $button;
        }
        $mail = bn_email_render($m);
        send_mail($to, $name, $subject, $mail['text'], $mail['html']);
    }
}

if (!function_exists('change_member_email')) {
    /**
     * POST members.changeEmail {groupId, uid, email}: owner decision 1, the
     * change happens at once and both addresses get an alert.
     */
    function change_member_email(): void
    {
        $body = read_json_body();
        $groupId = (string) ($body['groupId'] ?? '');
        $uid = (string) ($body['uid'] ?? '');

        if ($groupId === '') {
            json_error('groupId is required.', 422);
        }
        if ($uid === '') {
            json_error('uid is required.', 422);
        }

        // Admin and senior admin only (not treasurer).
        $caller = require_role($groupId, ['admin', 'senior_admin']);

        $newEmail = email_change_normalise($body['email'] ?? '');
        if ($newEmail === null) {
            json_error('Enter a valid email address.', 422);
        }

        $pdo = getDbConnection();

        $stmt = $pdo->prepare(
            'SELECT u.uid, u.email, u.fullName, g.groupName FROM members m JOIN users u ON u.uid = m.uid '
            . 'JOIN `groups` g ON g.groupId = m.groupId WHERE m.groupId = :groupId AND m.uid = :uid LIMIT 1'
        );
        $stmt->execute([':groupId' => $groupId, ':uid' => $uid]);
        $target = $stmt->fetch();
        if ($target === false) {
            json_error('Member not found.', 404);
        }

        $refusal = email_change_admin_refusal($pdo, $groupId, $uid);
        if ($refusal !== null) {
            json_error($refusal, 403);
        }

        $oldEmail = (string) $target['email'];
        if ($newEmail === strtolower($oldEmail)) {
            json_error("That is already this member's email address.", 422);
        }
        if (email_change_taken($pdo, $newEmail, $uid)) {
            json_error('That email address is already used by another account.', 409);
        }
        // Both alerts are part of the owner's decision: no silent change.
        if (!mail_is_configured()) {
            json_error('Email is not set up, so the email address was not changed.', 503);
        }

        $pdo->beginTransaction();
        try {
            $lock = $pdo->prepare('SELECT email FROM users WHERE uid = :uid LIMIT 1 FOR UPDATE');
            $lock->execute([':uid' => $uid]);
            $lock->fetch();

            // Re-check under the lock: a role may have been granted meanwhile.
            $refusal = email_change_admin_refusal($pdo, $groupId, $uid);
            if ($refusal !== null) {
                $pdo->rollBack();
                json_error($refusal, 403);
            }

            if (!account_email_swap($pdo, $uid, $oldEmail, $newEmail, false)) {
                $pdo->rollBack();
                json_error("This member's email changed meanwhile. Reload and try again.", 409);
            }

            payment_write_audit($pdo, $caller, $groupId, 'email-chg:' . bin2hex(random_bytes(16)),
                'members.emailChanged', 'user', $uid, null, ['fields' => ['email'], 'fieldsText' => 'Email']);

            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if (email_change_is_duplicate($e)) {
                json_error('That email address is already used by another account.', 409);
            }
            throw $e;
        }

        $name = (string) $target['fullName'];
        $group = (string) $target['groupName'];
        $failed = false;
        try {
            email_change_send($oldEmail, $name, 'Your Bank Nkhonde email address was changed',
                'Your email address was changed', [
                    'An admin of ' . $group . ' changed the email address on your Bank Nkhonde account to '
                        . password_reset_mask_email($newEmail) . '.',
                    'From now on, sign in with the new address. Emails from Bank Nkhonde now go there.',
                    'If this is wrong, speak to your group admin.',
                ]);
        } catch (Throwable $e) {
            $failed = true;
            error_log('[members.changeEmail] old-address alert failed: ' . $e->getMessage());
        }
        try {
            email_change_send($newEmail, $name, 'This is now your Bank Nkhonde email address',
                'Your email address was changed', [
                    'An admin of ' . $group . ' set this address as the email for your Bank Nkhonde account.',
                    'From now on, sign in with this address.',
                    'If this is wrong, speak to your group admin.',
                ]);
        } catch (Throwable $e) {
            $failed = true;
            error_log('[members.changeEmail] new-address alert failed: ' . $e->getMessage());
        }

        if ($failed) {
            json_error('The email address was changed, but the alert email could not be sent to the old or the new '
                . 'address. Tell the member yourself.', 502);
        }

        json_response(['changed' => true, 'alertsSent' => true, 'email' => $newEmail]);
    }
}

if (!function_exists('profile_change_email')) {
    /**
     * POST profile.changeEmail {currentPassword, newEmail}: owner decision 2.
     * The signed-in user only (no uid parameter).
     */
    function profile_change_email(): void
    {
        $user = require_auth();
        $uid = (string) $user['uid'];
        $body = read_json_body();

        $pdo = getDbConnection();

        $recent = $pdo->prepare(
            'SELECT COUNT(*) FROM email_change_requests WHERE uid = :uid AND createdAt > (NOW() - INTERVAL 15 MINUTE)'
        );
        $recent->execute([':uid' => $uid]);
        if ((int) $recent->fetchColumn() >= 3) {
            json_error('You have tried 3 times in the last 15 minutes. Try again later.', 429);
        }

        $currentPassword = (string) ($body['currentPassword'] ?? '');
        if ($currentPassword === '') {
            json_error('Your current password is required.', 422);
        }
        $newEmail = email_change_normalise($body['newEmail'] ?? '');
        if ($newEmail === null) {
            json_error('Enter a valid email address.', 422);
        }

        $stmt = $pdo->prepare('SELECT email, fullName, passwordHash FROM users WHERE uid = :uid LIMIT 1');
        $stmt->execute([':uid' => $uid]);
        $row = $stmt->fetch();
        if ($row === false) {
            json_error('Authentication required.', 401);
        }
        $oldEmail = (string) $row['email'];
        $ip = isset($_SERVER['REMOTE_ADDR']) ? substr((string) $_SERVER['REMOTE_ADDR'], 0, 45) : null;

        $hash = is_string($row['passwordHash']) ? $row['passwordHash'] : '';
        if ($hash === '' || !verify_password($currentPassword, $hash)) {
            // A failed try counts toward the limit; its random token can never be confirmed.
            $pdo->prepare(
                'INSERT INTO email_change_requests (uid, oldEmail, newEmail, tokenHash, expiresAt, usedAt, requestedIp, createdAt) '
                . 'VALUES (:uid, :oldEmail, :newEmail, :tokenHash, NOW(), NOW(), :ip, NOW())'
            )->execute([
                ':uid' => $uid,
                ':oldEmail' => $oldEmail,
                ':newEmail' => $newEmail,
                ':tokenHash' => hash('sha256', bin2hex(random_bytes(32))),
                ':ip' => $ip,
            ]);
            json_error('Your current password is incorrect.', 403);
        }

        if ($newEmail === strtolower($oldEmail)) {
            json_error('That is already your email address.', 422);
        }
        if (email_change_taken($pdo, $newEmail, $uid)) {
            json_error('That email address is already used by another account.', 409);
        }
        if (!mail_is_configured()) {
            json_error('Email is not set up, so the confirmation email could not be sent.', 503);
        }
        try {
            $base = password_reset_base_url();
        } catch (RuntimeException $e) {
            error_log('[profile.changeEmail] ' . $e->getMessage());
            json_error('Email is not set up, so the confirmation email could not be sent.', 503);
        }

        // random_bytes ONLY; only the sha256 is stored.
        $token = bin2hex(random_bytes(32));

        $pdo->beginTransaction();
        try {
            // Only the newest link works.
            $pdo->prepare('UPDATE email_change_requests SET usedAt = NOW() WHERE uid = :uid AND usedAt IS NULL')
                ->execute([':uid' => $uid]);
            $pdo->prepare(
                'INSERT INTO email_change_requests (uid, oldEmail, newEmail, tokenHash, expiresAt, requestedIp, createdAt) '
                . 'VALUES (:uid, :oldEmail, :newEmail, :tokenHash, (NOW() + INTERVAL 24 HOUR), :ip, NOW())'
            )->execute([
                ':uid' => $uid,
                ':oldEmail' => $oldEmail,
                ':newEmail' => $newEmail,
                ':tokenHash' => hash('sha256', $token),
                ':ip' => $ip,
            ]);
            $requestId = (int) $pdo->lastInsertId();
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        $name = (string) $row['fullName'];
        try {
            email_change_send($newEmail, $name, 'Confirm your new Bank Nkhonde email address',
                'Confirm your new email address', [
                    'You asked to use this address for your Bank Nkhonde account.',
                    'Use the button below to confirm it. The link expires in 24 hours. Your email does not '
                        . 'change until you confirm.',
                    'If you did not ask for this, you can ignore this email.',
                ], [
                    'label' => 'Confirm my new email',
                    'url' => $base . '/pages/verify_email.html?mode=email-change&token=' . $token,
                ]);
            email_change_send($oldEmail, $name, 'A change of your Bank Nkhonde email address was requested',
                'Email change requested', [
                    'Someone signed in to your Bank Nkhonde account asked to change its email address to '
                        . password_reset_mask_email($newEmail) . '.',
                    'Nothing changes until the link sent to the new address is used.',
                    'If this was not you, change your password now and speak to your group admin.',
                ]);
        } catch (Throwable $e) {
            error_log('[profile.changeEmail] send failed: ' . $e->getMessage());
            // The link (if it went out) must not work when the old address was not told.
            $pdo->prepare('UPDATE email_change_requests SET usedAt = NOW() WHERE requestId = :id AND usedAt IS NULL')
                ->execute([':id' => $requestId]);
            json_error('The confirmation email could not be sent. Try again later.', 502);
        }

        json_response(['sent' => true, 'sentTo' => password_reset_mask_email($newEmail)]);
    }
}

if (!function_exists('profile_confirm_email')) {
    /**
     * POST profile.confirmEmail {token}. Unauthenticated (the link may be opened
     * on another device); never opens a session. The swap happens only while the
     * account still has the address the request was made from.
     */
    function profile_confirm_email(): void
    {
        $body = read_json_body();
        $token = (string) ($body['token'] ?? '');

        // One generic error for unknown, expired, used, or an address changed since.
        $genericInvalid = 'This confirmation link is invalid or has expired.';
        if ($token === '') {
            json_error($genericInvalid, 400);
        }

        $pdo = getDbConnection();
        $stmt = $pdo->prepare(
            'SELECT requestId, uid, oldEmail, newEmail FROM email_change_requests '
            . 'WHERE tokenHash = :tokenHash AND usedAt IS NULL AND expiresAt > NOW() LIMIT 1'
        );
        $stmt->execute([':tokenHash' => hash('sha256', $token)]);
        $req = $stmt->fetch();
        if ($req === false) {
            json_error($genericInvalid, 400);
        }
        $uid = (string) $req['uid'];
        $oldEmail = (string) $req['oldEmail'];
        $newEmail = (string) $req['newEmail'];

        $pdo->beginTransaction();
        try {
            $spend = $pdo->prepare(
                'UPDATE email_change_requests SET usedAt = NOW() WHERE requestId = :id AND usedAt IS NULL'
            );
            $spend->execute([':id' => (int) $req['requestId']]);
            if ($spend->rowCount() !== 1 || !account_email_swap($pdo, $uid, $oldEmail, $newEmail, true)) {
                $pdo->rollBack();
                json_error($genericInvalid, 400);
            }

            // S9: one audit row per group the person is in (audit_logs.groupId is NOT NULL).
            $groups = $pdo->prepare('SELECT groupId, role FROM members WHERE uid = :uid');
            $groups->execute([':uid' => $uid]);
            foreach ($groups->fetchAll() as $g) {
                payment_write_audit($pdo, ['uid' => $uid, 'role' => (string) $g['role']], (string) $g['groupId'],
                    'email-chg:' . bin2hex(random_bytes(16)), 'profile.emailChanged', 'user', $uid, null,
                    ['fields' => ['email'], 'fieldsText' => 'Email']);
            }

            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if (email_change_is_duplicate($e)) {
                json_error('That email address is now used by another account.', 409);
            }
            throw $e;
        }

        // The old address is told the change is done. Logged on failure: the change stands.
        try {
            if (mail_is_configured()) {
                $n = $pdo->prepare('SELECT fullName FROM users WHERE uid = :uid LIMIT 1');
                $n->execute([':uid' => $uid]);
                $name = (string) ($n->fetchColumn() ?: '');
                email_change_send($oldEmail, $name, 'Your Bank Nkhonde email address was changed',
                    'Your email address was changed', [
                        'The email address on your Bank Nkhonde account is now '
                            . password_reset_mask_email($newEmail) . '.',
                        'If this was not you, speak to your group admin straight away.',
                    ]);
            }
        } catch (Throwable $e) {
            error_log('[profile.confirmEmail] notice failed: ' . $e->getMessage());
        }

        json_response(['success' => true, 'emailChanged' => true]);
    }
}
