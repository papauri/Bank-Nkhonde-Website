<?php
/**
 * Invitation endpoints: email invitations (invitations.*) and shareable join
 * codes (codes.*). Every group-scoped action re-checks the caller's role
 * server-side via require_role() against the members table — a
 * client-supplied role is never trusted. Identity (uid/email) always comes
 * from the session, never from the request body. All queries are prepared
 * statements.
 */

require_once __DIR__ . '/../lib/http.php';
require_once __DIR__ . '/../lib/session.php';
require_once __DIR__ . '/../lib/membership.php';
require_once __DIR__ . '/../lib/password.php';
require_once __DIR__ . '/../lib/mailer.php';
require_once __DIR__ . '/../lib/email_template.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/email_verify.php';

if (!function_exists('invitation_select_row')) {
    function invitation_select_row(PDO $pdo, string $invitationId): ?array
    {
        $stmt = $pdo->prepare(
            'SELECT invitationId, invitedEmail, invitedBy, groupId, status, createdAt, respondedAt '
            . 'FROM invitations WHERE invitationId = :invitationId LIMIT 1'
        );
        $stmt->execute([':invitationId' => $invitationId]);
        $row = $stmt->fetch();

        return $row === false ? null : $row;
    }
}

if (!function_exists('code_select_row')) {
    function code_select_row(PDO $pdo, string $codeId): ?array
    {
        $stmt = $pdo->prepare(
            'SELECT codeId, code, groupId, groupName, createdBy, createdAt, expiresAt, maxUses, usedCount, status '
            . 'FROM invitation_codes WHERE codeId = :codeId LIMIT 1'
        );
        $stmt->execute([':codeId' => $codeId]);
        $row = $stmt->fetch();

        return $row === false ? null : $row;
    }
}

if (!function_exists('insert_member_from_user')) {
    /**
     * Shared "join a group" insert — mirrors add_member's shape in
     * members.php exactly (fullName/email copied server-side from users,
     * role fixed to 'member', money/eligibility columns default to 0). A
     * PDOException with SQLSTATE 1062 (already a member) is treated as
     * success by the caller, so it is left to bubble up here.
     */
    function insert_member_from_user(PDO $pdo, string $groupId, array $userRow, ?string $invitedBy): void
    {
        // Money Masters rulebook: a group is capped at 30 members. Enforced on
        // every join path — here it covers both invite-accept and code-redeem.
        assert_group_has_capacity($pdo, $groupId);

        $insertStmt = $pdo->prepare(
            'INSERT INTO members '
            . '(groupId, uid, fullName, email, role, status, joinedAt, invitedBy, '
            . 'seedMoneyPaid, monthlyContributionsCurrent, eligibleForLoan, createdAt, updatedAt) '
            . 'VALUES (:groupId, :uid, :fullName, :email, :role, :status, NOW(), :invitedBy, '
            . ':seedMoneyPaid, :monthlyContributionsCurrent, :eligibleForLoan, NOW(), NOW())'
        );
        $insertStmt->execute([
            ':groupId' => $groupId,
            ':uid' => $userRow['uid'],
            ':fullName' => $userRow['fullName'],
            ':email' => $userRow['email'],
            ':role' => 'member',
            ':status' => 'active',
            ':invitedBy' => $invitedBy,
            ':seedMoneyPaid' => 0,
            ':monthlyContributionsCurrent' => 0,
            ':eligibleForLoan' => 0,
        ]);
    }
}

if (!function_exists('invitation_send_mail')) {
    /**
     * The branded invite mail (EMAIL_PLAN T6) with the 14-day accept link.
     * $group = ['groupName', 'logoUrl'] read by the caller; the recipient is
     * the invitation's stored address.
     *
     * @throws RuntimeException when APP_BASE_URL is unset; anything send_mail throws.
     */
    function invitation_send_mail(PDO $pdo, string $toEmail, string $inviterUid, array $group, string $token): void
    {
        $base = rtrim(trim((string) getenv('APP_BASE_URL')), '/');
        if ($base === '') {
            throw new RuntimeException('Missing required environment variable: APP_BASE_URL.');
        }

        $stmt = $pdo->prepare('SELECT fullName FROM users WHERE uid = :uid LIMIT 1');
        $stmt->execute([':uid' => $inviterUid]);
        $inviter = trim((string) $stmt->fetchColumn());
        $stmt->closeCursor();

        $groupName = (string) $group['groupName'];
        $who = $inviter !== '' ? $inviter : 'A group administrator';

        $mail = bn_email_render([
            'heading' => 'You are invited to join ' . $groupName,
            'paragraphs' => [
                $who . ' invited you to join ' . $groupName . ' on Bank Nkhonde, where the group keeps its '
                    . 'savings, contributions and loans.',
                'Use the button below to accept. If you do not have a Bank Nkhonde account yet, you can create '
                    . 'one from the same link. The link works for 14 days.',
                'If you were not expecting this invitation, you can ignore this email.',
            ],
            'button' => [
                'label' => 'Accept the invitation',
                'url' => $base . '/pages/accept_invitation.html?invite=' . $token,
            ],
            'groupName' => $groupName,
            'groupLogoUrl' => (string) ($group['logoUrl'] ?? ''),
            'footer' => 'You received this email because a member of ' . $groupName
                . ' invited this address to Bank Nkhonde.',
        ]);

        send_mail($toEmail, '', 'Invitation to join ' . $groupName . ' on Bank Nkhonde', $mail['text'], $mail['html']);
    }
}

if (!function_exists('create_invitation')) {
    function create_invitation(): void
    {
        $body = read_json_body();
        $groupId = (string) ($body['groupId'] ?? '');
        $invitedEmail = strtolower(trim((string) ($body['invitedEmail'] ?? '')));

        if ($groupId === '') {
            json_error('groupId is required.', 422);
        }
        if ($invitedEmail === '' || !filter_var($invitedEmail, FILTER_VALIDATE_EMAIL)) {
            json_error('A valid invitedEmail is required.', 422);
        }

        $caller = require_role($groupId, ['admin', 'senior_admin', 'treasurer']);

        $pdo = getDbConnection();

        // EMAIL_PLAN T6: a 14-day link token; only its sha256 is stored.
        $token = bin2hex(random_bytes(32));
        $tokenHash = hash('sha256', $token);

        $pdo->beginTransaction();
        try {
            // Lock the group row: the rate limit and the one-pending-per-email
            // rule are check-then-write, so concurrent invites must queue.
            $lock = $pdo->prepare('SELECT groupName, logoUrl FROM `groups` WHERE groupId = :groupId FOR UPDATE');
            $lock->execute([':groupId' => $groupId]);
            $group = $lock->fetch();
            $lock->closeCursor();
            if ($group === false) {
                $pdo->rollBack();
                json_error('Group not found.', 404);
            }

            // At most 30 invite mails per group per hour (a resend counts).
            $recent = $pdo->prepare(
                'SELECT COUNT(*) FROM invitations WHERE groupId = :groupId AND sentAt > NOW() - INTERVAL 1 HOUR'
            );
            $recent->execute([':groupId' => $groupId]);
            if ((int) $recent->fetchColumn() >= 30) {
                $pdo->rollBack();
                json_error('Too many invitations from this group in the last hour. Please try again later.', 429);
            }

            // One pending invite per (group, email): a repeat refreshes and resends it.
            // A resend of the same row does not raise the hourly count, so one
            // address gets at most one invite mail per 2 minutes.
            $existing = $pdo->prepare(
                "SELECT invitationId, (sentAt IS NOT NULL AND sentAt > NOW() - INTERVAL 2 MINUTE) AS tooSoon "
                . "FROM invitations WHERE groupId = :groupId AND LOWER(invitedEmail) = :email "
                . "AND status = 'pending' ORDER BY createdAt DESC LIMIT 1 FOR UPDATE"
            );
            $existing->execute([':groupId' => $groupId, ':email' => $invitedEmail]);
            $prior = $existing->fetch();
            $existing->closeCursor();

            if ($prior !== false && (int) $prior['tooSoon'] === 1) {
                $pdo->rollBack();
                json_error('An invitation was just sent to this address. Please wait a few minutes before sending it again.', 429);
            }

            if ($prior !== false) {
                $invitationId = (string) $prior['invitationId'];
                $pdo->prepare(
                    'UPDATE invitations SET invitedEmail = :invitedEmail, invitedBy = :invitedBy, tokenHash = :tokenHash, '
                    . 'tokenExpiresAt = NOW() + INTERVAL 14 DAY, sentAt = NOW() WHERE invitationId = :invitationId'
                )->execute([
                    ':invitedEmail' => $invitedEmail,
                    ':invitedBy' => $caller['uid'],
                    ':tokenHash' => $tokenHash,
                    ':invitationId' => $invitationId,
                ]);
            } else {
                $invitationId = bin2hex(random_bytes(16));
                $pdo->prepare(
                    'INSERT INTO invitations (invitationId, invitedEmail, invitedBy, groupId, status, '
                    . 'tokenHash, tokenExpiresAt, sentAt, createdAt) '
                    . 'VALUES (:invitationId, :invitedEmail, :invitedBy, :groupId, :status, '
                    . ':tokenHash, NOW() + INTERVAL 14 DAY, NOW(), NOW())'
                )->execute([
                    ':invitationId' => $invitationId,
                    ':invitedEmail' => $invitedEmail,
                    ':invitedBy' => $caller['uid'],
                    ':groupId' => $groupId,
                    ':status' => 'pending',
                    ':tokenHash' => $tokenHash,
                ]);
            }

            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        // AFTER commit: the invite stands even when the mail fails.
        $mailSent = false;
        if (mail_is_configured()) {
            try {
                invitation_send_mail($pdo, $invitedEmail, (string) $caller['uid'], $group, $token);
                $mailSent = true;
            } catch (Throwable $e) {
                error_log('[invitations.create] mail failed: ' . $e->getMessage());
            }
        }

        $row = invitation_select_row($pdo, $invitationId);
        $row['mailSent'] = $mailSent;
        json_response($row, 201);
    }
}

if (!function_exists('list_invitations')) {
    function list_invitations(): void
    {
        $groupId = (string) ($_GET['groupId'] ?? '');
        if ($groupId === '') {
            json_error('groupId is required.', 422);
        }

        require_role($groupId, ['admin', 'senior_admin', 'treasurer']);

        $pdo = getDbConnection();
        $stmt = $pdo->prepare(
            'SELECT invitationId, invitedEmail, invitedBy, groupId, status, createdAt, respondedAt '
            . 'FROM invitations WHERE groupId = :groupId ORDER BY createdAt DESC'
        );
        $stmt->execute([':groupId' => $groupId]);
        $invitations = $stmt->fetchAll();

        json_response(['invitations' => $invitations]);
    }
}

if (!function_exists('respond_invitation')) {
    function respond_invitation(): void
    {
        $user = require_auth();

        $body = read_json_body();
        $invitationId = (string) ($body['invitationId'] ?? '');
        $action = (string) ($body['action'] ?? '');

        if ($invitationId === '') {
            json_error('invitationId is required.', 422);
        }
        if (!in_array($action, ['accept', 'reject'], true)) {
            json_error('action must be accept or reject.', 422);
        }

        $pdo = getDbConnection();

        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare(
                'SELECT invitationId, invitedEmail, invitedBy, groupId, status '
                . 'FROM invitations WHERE invitationId = :invitationId LIMIT 1 FOR UPDATE'
            );
            $stmt->execute([':invitationId' => $invitationId]);
            $invitation = $stmt->fetch();

            if ($invitation === false) {
                $pdo->rollBack();
                json_error('Invitation not found.', 404);
            }

            // Identity comes from the session, never the body — the caller may
            // only respond to an invitation addressed to their own email.
            if (strcasecmp((string) $invitation['invitedEmail'], (string) $user['email']) !== 0) {
                $pdo->rollBack();
                json_error('You do not have permission to perform this action.', 403);
            }

            if ($invitation['status'] !== 'pending') {
                $pdo->rollBack();
                json_error('This invitation has already been responded to.', 409);
            }

            // Read-only gate (P3-4): this handler never reaches require_role(),
            // so joining a lapsed or suspended group is refused here, after
            // the row lock and before any write. Declining stays open.
            if ($action === 'accept' && !group_is_writable($pdo, (string) $invitation['groupId'])) {
                $pdo->rollBack();
                json_error('This group is read-only: its trial or subscription has ended. Data and exports are still available.', 402);
            }

            $newStatus = $action === 'accept' ? 'accepted' : 'rejected';

            $updateStmt = $pdo->prepare(
                'UPDATE invitations SET status = :status, respondedAt = NOW() '
                . 'WHERE invitationId = :invitationId'
            );
            $updateStmt->execute([
                ':status' => $newStatus,
                ':invitationId' => $invitationId,
            ]);

            if ($action === 'accept') {
                $userStmt = $pdo->prepare('SELECT uid, email, fullName FROM users WHERE uid = :uid LIMIT 1');
                $userStmt->execute([':uid' => $user['uid']]);
                $userRow = $userStmt->fetch();

                if ($userRow === false) {
                    $pdo->rollBack();
                    json_error('User profile not found.', 404);
                }

                try {
                    insert_member_from_user($pdo, $invitation['groupId'], $userRow, $invitation['invitedBy']);
                } catch (PDOException $e) {
                    if ((int) $e->errorInfo[1] !== 1062) {
                        throw $e;
                    }
                    // Already a member — the invitation is still marked accepted.
                }
            }

            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        json_response(invitation_select_row($pdo, $invitationId));
    }
}

if (!function_exists('invitation_link_invalid')) {
    /** The one generic answer for every bad invite/code link (no oracle). */
    function invitation_link_invalid(): void
    {
        json_error('This invitation link is invalid or has expired.', 404);
    }
}

if (!function_exists('preview_invitation')) {
    /**
     * GET ?action=invitations.preview&invite=RAW | &code=CODE  (no session)
     * EMAIL_PLAN T7: what the accept page shows before anyone signs in.
     */
    function preview_invitation(): void
    {
        $invite = trim((string) ($_GET['invite'] ?? ''));
        $code = trim((string) ($_GET['code'] ?? ''));
        $pdo = getDbConnection();

        if ($invite !== '') {
            $stmt = $pdo->prepare(
                'SELECT i.invitedEmail, g.groupName, g.logoUrl FROM invitations i '
                . 'JOIN `groups` g ON g.groupId = i.groupId '
                . "WHERE i.tokenHash = :tokenHash AND i.status = 'pending' AND i.tokenExpiresAt > NOW() LIMIT 1"
            );
            $stmt->execute([':tokenHash' => hash('sha256', $invite)]);
            $row = $stmt->fetch();
            $stmt->closeCursor();
            if ($row === false) {
                invitation_link_invalid();
            }

            $invitedEmail = strtolower(trim((string) $row['invitedEmail']));
            $exists = $pdo->prepare('SELECT 1 FROM users WHERE email = :email LIMIT 1');
            $exists->execute([':email' => $invitedEmail]);

            json_response([
                'kind' => 'invite',
                'groupName' => $row['groupName'],
                'logoUrl' => $row['logoUrl'] !== null && $row['logoUrl'] !== '' ? $row['logoUrl'] : null,
                'invitedEmail' => $invitedEmail,
                'accountExists' => $exists->fetchColumn() !== false,
            ]);
        }

        if ($code !== '') {
            $stmt = $pdo->prepare(
                'SELECT g.groupName, g.logoUrl FROM invitation_codes c '
                . 'JOIN `groups` g ON g.groupId = c.groupId '
                . "WHERE c.code = :code AND c.status = 'active' AND (c.expiresAt IS NULL OR c.expiresAt > NOW()) "
                . 'AND (c.maxUses IS NULL OR c.usedCount < c.maxUses) LIMIT 1'
            );
            $stmt->execute([':code' => $code]);
            $row = $stmt->fetch();
            $stmt->closeCursor();
            if ($row === false) {
                invitation_link_invalid();
            }

            json_response([
                'kind' => 'code',
                'groupName' => $row['groupName'],
                'logoUrl' => $row['logoUrl'] !== null && $row['logoUrl'] !== '' ? $row['logoUrl'] : null,
            ]);
        }

        invitation_link_invalid();
    }
}

if (!function_exists('accept_invitation')) {
    /**
     * POST ?action=invitations.accept  body {invite | code, fullName?, password?, email? (code only)}
     * EMAIL_PLAN T7 + corrections 4 and 7. ONE transaction with row locks:
     *  - signed in: an invite must be addressed to the session user's stored
     *    email (users.email by uid, case-insensitive), else 403. An invite
     *    proves the address: a not-yet-verified account is marked verified and
     *    passwordChangedAt = NOW(), so any earlier session on it ends.
     *  - not signed in + fullName + password: a new account (invite: the invited
     *    address, verified; code: the given address, unverified + a confirmation
     *    mail after commit). An existing address answers 409 (sign in instead);
     *    it is never attached to.
     *  - a lapsed or suspended group answers 402; the member cap holds.
     * The session opens (or is re-stamped) only AFTER commit.
     */
    function accept_invitation(): void
    {
        $body = read_json_body();
        $invite = trim((string) ($body['invite'] ?? ''));
        $code = $invite === '' ? trim((string) ($body['code'] ?? '')) : '';
        if ($invite === '' && $code === '') {
            invitation_link_invalid();
        }

        $pdo = getDbConnection();
        $sessionUser = current_user();

        // A new account: validate and hash BEFORE the transaction (Argon2id is slow).
        $newUser = null;
        if ($sessionUser === null) {
            $fullName = trim((string) ($body['fullName'] ?? ''));
            $password = (string) ($body['password'] ?? '');
            $email = '';
            if ($code !== '') {
                $email = strtolower(trim((string) ($body['email'] ?? '')));
                if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    json_error('A valid email is required.', 422);
                }
            }
            if ($fullName === '') {
                json_error('Full name is required.', 422);
            }
            if (strlen($password) < 8) {
                json_error('Password must be at least 8 characters.', 422);
            }
            $newUser = [
                'uid' => bin2hex(random_bytes(16)),
                'email' => $email,
                'fullName' => $fullName,
                'passwordHash' => hash_password($password),
            ];
        }

        $verifyToken = null;
        $restamp = false;
        $userRow = null;

        $pdo->beginTransaction();
        try {
            if ($invite !== '') {
                $stmt = $pdo->prepare(
                    'SELECT i.invitationId, i.invitedEmail, i.invitedBy, i.groupId, g.groupName FROM invitations i '
                    . 'JOIN `groups` g ON g.groupId = i.groupId '
                    . "WHERE i.tokenHash = :tokenHash AND i.status = 'pending' AND i.tokenExpiresAt > NOW() "
                    . 'LIMIT 1 FOR UPDATE'
                );
                $stmt->execute([':tokenHash' => hash('sha256', $invite)]);
            } else {
                $stmt = $pdo->prepare(
                    'SELECT c.codeId, c.groupId, g.groupName FROM invitation_codes c '
                    . 'JOIN `groups` g ON g.groupId = c.groupId '
                    . "WHERE c.code = :code AND c.status = 'active' AND (c.expiresAt IS NULL OR c.expiresAt > NOW()) "
                    . 'AND (c.maxUses IS NULL OR c.usedCount < c.maxUses) LIMIT 1 FOR UPDATE'
                );
                $stmt->execute([':code' => $code]);
            }
            $link = $stmt->fetch();
            $stmt->closeCursor();
            if ($link === false) {
                $pdo->rollBack();
                invitation_link_invalid();
            }
            $groupId = (string) $link['groupId'];

            // Read-only gate (P3-4): this handler never reaches require_role(),
            // so joining a lapsed or suspended group is refused here, after the
            // row lock and before any write.
            if (!group_is_writable($pdo, $groupId)) {
                $pdo->rollBack();
                json_error('This group is read-only: its trial or subscription has ended. Data and exports are still available.', 402);
            }

            if ($sessionUser !== null) {
                // Correction 4: the stored address of the session uid, never $_SESSION['email'].
                $uStmt = $pdo->prepare(
                    'SELECT uid, email, fullName, emailVerified FROM users WHERE uid = :uid LIMIT 1 FOR UPDATE'
                );
                $uStmt->execute([':uid' => $sessionUser['uid']]);
                $userRow = $uStmt->fetch();
                $uStmt->closeCursor();
                if ($userRow === false) {
                    $pdo->rollBack();
                    json_error('Authentication required.', 401);
                }

                if ($invite !== '') {
                    if (strcasecmp(trim((string) $userRow['email']), trim((string) $link['invitedEmail'])) !== 0) {
                        $pdo->rollBack();
                        json_error('This invitation was sent to a different email address. Sign in with that address to accept it.', 403);
                    }
                    if ((int) $userRow['emailVerified'] !== 1) {
                        $pdo->prepare(
                            'UPDATE users SET emailVerified = 1, emailVerifyTokenHash = NULL, emailVerifyExpiresAt = NULL, '
                            . 'passwordChangedAt = NOW(), updatedAt = NOW() WHERE uid = :uid'
                        )->execute([':uid' => $userRow['uid']]);
                        $restamp = true;
                    }
                }
            } else {
                $verified = $invite !== '' ? 1 : 0;
                if ($invite !== '') {
                    $newUser['email'] = strtolower(trim((string) $link['invitedEmail']));
                } elseif (mail_is_configured()) {
                    $verifyToken = bin2hex(random_bytes(32));
                }

                try {
                    $pdo->prepare(
                        'INSERT INTO users (uid, email, fullName, passwordHash, emailVerified, '
                        . 'emailVerifyTokenHash, emailVerifyExpiresAt, emailVerifySentAt, createdAt, updatedAt) '
                        . 'VALUES (:uid, :email, :fullName, :passwordHash, :verified, :tokenHash, '
                        . 'IF(:issued = 1, NOW() + INTERVAL 24 HOUR, NULL), IF(:issued2 = 1, NOW(), NULL), NOW(), NOW())'
                    )->execute([
                        ':uid' => $newUser['uid'],
                        ':email' => $newUser['email'],
                        ':fullName' => $newUser['fullName'],
                        ':passwordHash' => $newUser['passwordHash'],
                        ':verified' => $verified,
                        ':tokenHash' => $verifyToken === null ? null : hash('sha256', $verifyToken),
                        ':issued' => $verifyToken === null ? 0 : 1,
                        ':issued2' => $verifyToken === null ? 0 : 1,
                    ]);
                } catch (PDOException $e) {
                    if ((int) $e->errorInfo[1] === 1062) {
                        $pdo->rollBack();
                        json_error('An account with this email already exists. Sign in to accept the invitation.', 409);
                    }
                    throw $e;
                }
                $userRow = [
                    'uid' => $newUser['uid'],
                    'email' => $newUser['email'],
                    'fullName' => $newUser['fullName'],
                    'emailVerified' => $verified,
                ];
            }

            if ($invite !== '') {
                // Spend the invite once: a guarded UPDATE that also clears the token.
                $spend = $pdo->prepare(
                    "UPDATE invitations SET status = 'accepted', respondedAt = NOW(), tokenHash = NULL, "
                    . "tokenExpiresAt = NULL WHERE invitationId = :invitationId AND status = 'pending'"
                );
                $spend->execute([':invitationId' => $link['invitationId']]);
                if ($spend->rowCount() !== 1) {
                    $pdo->rollBack();
                    invitation_link_invalid();
                }
            } else {
                // Record the code use exactly as codes.redeem does.
                try {
                    $pdo->prepare(
                        'INSERT INTO invitation_code_uses (codeId, uid, usedAt) VALUES (:codeId, :uid, NOW())'
                    )->execute([':codeId' => $link['codeId'], ':uid' => $userRow['uid']]);
                } catch (PDOException $e) {
                    if ((int) $e->errorInfo[1] === 1062) {
                        $pdo->rollBack();
                        json_error('You have already used this code.', 409);
                    }
                    throw $e;
                }
                $pdo->prepare('UPDATE invitation_codes SET usedCount = usedCount + 1 WHERE codeId = :codeId')
                    ->execute([':codeId' => $link['codeId']]);
            }

            try {
                insert_member_from_user($pdo, $groupId, $userRow, $invite !== '' ? $link['invitedBy'] : null);
            } catch (PDOException $e) {
                if ((int) $e->errorInfo[1] !== 1062) {
                    throw $e;
                }
                // Already a member: the invite/code is still spent.
            }

            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        // AFTER commit: a new account gets its session (as login does); a
        // signed-in user whose accept set passwordChangedAt is re-stamped so
        // only sessions from BEFORE this proof end.
        if ($newUser !== null || $restamp) {
            start_secure_session();
            session_regenerate_id(true);
            $_SESSION['uid'] = $userRow['uid'];
            $_SESSION['email'] = $userRow['email'];
            $_SESSION['authAt'] = bn_auth_now($pdo);
        }

        $verifyMailSent = false;
        if ($verifyToken !== null) {
            try {
                email_verify_send((string) $userRow['email'], (string) $userRow['fullName'], $verifyToken);
                $verifyMailSent = true;
            } catch (Throwable $e) {
                error_log('[invitations.accept] verify mail failed: ' . $e->getMessage());
            }
        }

        json_response([
            'groupId' => $groupId,
            'groupName' => $link['groupName'],
            'uid' => $userRow['uid'],
            'accountCreated' => $newUser !== null,
            'emailVerified' => $restamp || (int) $userRow['emailVerified'] === 1,
            'verifyMailSent' => $verifyMailSent,
        ]);
    }
}

if (!function_exists('create_invitation_code')) {
    function create_invitation_code(): void
    {
        $body = read_json_body();
        $groupId = (string) ($body['groupId'] ?? '');

        if ($groupId === '') {
            json_error('groupId is required.', 422);
        }

        $caller = require_role($groupId, ['admin', 'senior_admin', 'treasurer']);

        $expiresAt = null;
        if (array_key_exists('expiresAt', $body) && $body['expiresAt'] !== null && $body['expiresAt'] !== '') {
            $expiresAt = (string) $body['expiresAt'];
            $timestamp = strtotime($expiresAt);
            if ($timestamp === false) {
                json_error('expiresAt must be a valid date.', 422);
            }
            $expiresAt = date('Y-m-d H:i:s', $timestamp);
        }

        $maxUses = null;
        if (array_key_exists('maxUses', $body) && $body['maxUses'] !== null && $body['maxUses'] !== '') {
            if (!is_numeric($body['maxUses']) || (int) $body['maxUses'] <= 0) {
                json_error('maxUses must be a positive integer.', 422);
            }
            $maxUses = (int) $body['maxUses'];
        }

        $pdo = getDbConnection();

        $groupStmt = $pdo->prepare('SELECT groupName FROM `groups` WHERE groupId = :groupId LIMIT 1');
        $groupStmt->execute([':groupId' => $groupId]);
        $groupRow = $groupStmt->fetch();

        if ($groupRow === false) {
            json_error('Group not found.', 404);
        }

        $codeId = bin2hex(random_bytes(16));
        $code = strtoupper(bin2hex(random_bytes(4)));

        $insertStmt = $pdo->prepare(
            'INSERT INTO invitation_codes '
            . '(codeId, code, groupId, groupName, createdBy, createdAt, expiresAt, maxUses, usedCount, status) '
            . 'VALUES (:codeId, :code, :groupId, :groupName, :createdBy, NOW(), :expiresAt, :maxUses, 0, :status)'
        );

        try {
            $insertStmt->execute([
                ':codeId' => $codeId,
                ':code' => $code,
                ':groupId' => $groupId,
                ':groupName' => $groupRow['groupName'],
                ':createdBy' => $caller['uid'],
                ':expiresAt' => $expiresAt,
                ':maxUses' => $maxUses,
                ':status' => 'active',
            ]);
        } catch (PDOException $e) {
            if ((int) $e->errorInfo[1] !== 1062) {
                throw $e;
            }
            // Code collision — regenerate once.
            $code = strtoupper(bin2hex(random_bytes(4)));
            try {
                $insertStmt->execute([
                    ':codeId' => $codeId,
                    ':code' => $code,
                    ':groupId' => $groupId,
                    ':groupName' => $groupRow['groupName'],
                    ':createdBy' => $caller['uid'],
                    ':expiresAt' => $expiresAt,
                    ':maxUses' => $maxUses,
                    ':status' => 'active',
                ]);
            } catch (PDOException $e2) {
                if ((int) $e2->errorInfo[1] === 1062) {
                    json_error('Could not generate a unique code, please try again.', 409);
                }
                throw $e2;
            }
        }

        json_response(code_select_row($pdo, $codeId), 201);
    }
}

if (!function_exists('list_invitation_codes')) {
    function list_invitation_codes(): void
    {
        $groupId = (string) ($_GET['groupId'] ?? '');
        if ($groupId === '') {
            json_error('groupId is required.', 422);
        }

        require_role($groupId, ['admin', 'senior_admin', 'treasurer']);

        $pdo = getDbConnection();
        $stmt = $pdo->prepare(
            'SELECT codeId, code, groupId, groupName, createdBy, createdAt, expiresAt, maxUses, usedCount, status '
            . 'FROM invitation_codes WHERE groupId = :groupId ORDER BY createdAt DESC'
        );
        $stmt->execute([':groupId' => $groupId]);
        $codes = $stmt->fetchAll();

        json_response(['codes' => $codes]);
    }
}

if (!function_exists('revoke_invitation_code')) {
    function revoke_invitation_code(): void
    {
        $body = read_json_body();
        $codeId = (string) ($body['codeId'] ?? '');

        if ($codeId === '') {
            json_error('codeId is required.', 422);
        }

        $pdo = getDbConnection();

        // groupId for the role check is derived from the code row, never the
        // body — the caller does not get to assert which group they administer.
        $codeRow = code_select_row($pdo, $codeId);
        if ($codeRow === null) {
            json_error('Code not found.', 404);
        }

        require_role($codeRow['groupId'], ['admin', 'senior_admin', 'treasurer']);

        $updateStmt = $pdo->prepare(
            "UPDATE invitation_codes SET status = 'revoked' WHERE codeId = :codeId"
        );
        $updateStmt->execute([':codeId' => $codeId]);

        json_response(code_select_row($pdo, $codeId));
    }
}

if (!function_exists('redeem_invitation_code')) {
    function redeem_invitation_code(): void
    {
        $user = require_auth();

        $body = read_json_body();
        $code = trim((string) ($body['code'] ?? ''));

        if ($code === '') {
            json_error('code is required.', 422);
        }

        $pdo = getDbConnection();
        $genericError = 'This code is invalid or expired.';

        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare(
                'SELECT codeId, code, groupId, groupName, expiresAt, maxUses, usedCount, status '
                . 'FROM invitation_codes WHERE code = :code LIMIT 1 FOR UPDATE'
            );
            $stmt->execute([':code' => $code]);
            $codeRow = $stmt->fetch();

            // No enumeration oracle — every rejection reason returns the same
            // generic message and status.
            if ($codeRow === false || $codeRow['status'] !== 'active') {
                $pdo->rollBack();
                json_error($genericError, 404);
            }

            if ($codeRow['expiresAt'] !== null && strtotime($codeRow['expiresAt']) < time()) {
                $pdo->rollBack();
                json_error($genericError, 409);
            }

            if ($codeRow['maxUses'] !== null && (int) $codeRow['usedCount'] >= (int) $codeRow['maxUses']) {
                $pdo->rollBack();
                json_error($genericError, 409);
            }

            // Read-only gate (P3-4): redeeming joins the group, and this
            // handler never reaches require_role(). Checked after the row
            // lock and before any write.
            if (!group_is_writable($pdo, (string) $codeRow['groupId'])) {
                $pdo->rollBack();
                json_error('This group is read-only: its trial or subscription has ended. Data and exports are still available.', 402);
            }

            try {
                $useStmt = $pdo->prepare(
                    'INSERT INTO invitation_code_uses (codeId, uid, usedAt) VALUES (:codeId, :uid, NOW())'
                );
                $useStmt->execute([
                    ':codeId' => $codeRow['codeId'],
                    ':uid' => $user['uid'],
                ]);
            } catch (PDOException $e) {
                if ((int) $e->errorInfo[1] === 1062) {
                    $pdo->rollBack();
                    json_error('You have already used this code.', 409);
                }
                throw $e;
            }

            $incrementStmt = $pdo->prepare(
                'UPDATE invitation_codes SET usedCount = usedCount + 1 WHERE codeId = :codeId'
            );
            $incrementStmt->execute([':codeId' => $codeRow['codeId']]);

            $userStmt = $pdo->prepare('SELECT uid, email, fullName FROM users WHERE uid = :uid LIMIT 1');
            $userStmt->execute([':uid' => $user['uid']]);
            $userRow = $userStmt->fetch();

            if ($userRow === false) {
                $pdo->rollBack();
                json_error('User profile not found.', 404);
            }

            try {
                insert_member_from_user($pdo, $codeRow['groupId'], $userRow, null);
            } catch (PDOException $e) {
                if ((int) $e->errorInfo[1] !== 1062) {
                    throw $e;
                }
                // Already a member — the code redemption still succeeds.
            }

            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        json_response([
            'groupId' => $codeRow['groupId'],
            'groupName' => $codeRow['groupName'],
        ]);
    }
}
