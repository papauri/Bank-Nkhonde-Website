<?php
/**
 * Group endpoints: list my groups, get one group, create a group, update a group.
 * Every group-scoped action re-checks the caller's role server-side via
 * require_role() against the members table — a client-supplied role is never
 * trusted. All queries are prepared statements.
 */

require_once __DIR__ . '/../lib/http.php';
require_once __DIR__ . '/../lib/session.php';
require_once __DIR__ . '/../lib/subscription.php';
require_once __DIR__ . '/../lib/uploads.php';
require_once __DIR__ . '/../lib/mailer.php';
require_once __DIR__ . '/../lib/email_template.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/rules.php';

if (!function_exists('list_my_groups')) {
    function list_my_groups(): void
    {
        $user = require_auth();

        $pdo = getDbConnection();
        $stmt = $pdo->prepare(
            'SELECT g.groupId, g.groupName, g.description, g.status, g.createdBy, '
            . 'g.createdAt, g.updatedAt, g.maxMembers, g.customRoleTitles, '
            . 'm.role AS myRole, m.status AS myMemberStatus '
            . 'FROM `groups` g '
            . 'JOIN members m ON m.groupId = g.groupId '
            . 'WHERE m.uid = :uid '
            . 'ORDER BY g.createdAt DESC'
        );
        $stmt->execute([':uid' => $user['uid']]);
        $groups = $stmt->fetchAll();

        json_response(['groups' => $groups]);
    }
}

if (!function_exists('get_group')) {
    function get_group(): void
    {
        $groupId = (string) ($_GET['groupId'] ?? '');
        if ($groupId === '') {
            json_error('groupId is required.', 422);
        }

        $user = require_role($groupId, ['member', 'admin', 'senior_admin', 'treasurer']);

        $pdo = getDbConnection();
        $stmt = $pdo->prepare(
            'SELECT groupId, groupName, description, status, createdBy, createdAt, updatedAt, '
            // Governance docs (migration 010) — any member may READ the rules they
            // are bound by; only an admin may write them (update_group).
            . 'governanceRulesText, rulesDocumentUrl, rulesDocumentName, '
            // Group limits (migration 011)
            . 'maxMembers, customRoleTitles, '
            // Group logo (EMAIL_PLAN T10): server-written path, or NULL.
            . 'logoUrl, '
            // Subscription (LAUNCH_PLAN P3-4): returned as one nested block.
            . 'subscriptionStatus, trialEndsAt, paidUntil '
            . 'FROM `groups` WHERE groupId = :groupId LIMIT 1'
        );
        $stmt->execute([':groupId' => $groupId]);
        $group = $stmt->fetch();

        if ($group === false) {
            json_error('Group not found.', 404);
        }

        $sub = group_subscription_state($group, subscription_today());
        $group['subscription'] = [
            'state' => $sub['state'],
            'daysLeft' => $sub['daysLeft'],
            'trialEndsAt' => $group['trialEndsAt'],
            'paidUntil' => $group['paidUntil'],
        ];
        unset($group['subscriptionStatus'], $group['trialEndsAt'], $group['paidUntil']);

        $group['myRole'] = $user['role'];

        json_response($group);
    }
}

if (!function_exists('group_signup_notify_owner')) {
    /**
     * Mail OWNER_NOTIFY_EMAIL (env) about a new group. An empty or invalid
     * address skips. $trialEndsAt null = a repeat chair with no free trial.
     * The recipient comes from env only, never from the request.
     */
    function group_signup_notify_owner(string $groupName, array $userRow, ?string $trialEndsAt): void
    {
        $to = trim((string) getenv('OWNER_NOTIFY_EMAIL'));
        if ($to === '' || filter_var($to, FILTER_VALIDATE_EMAIL) === false) {
            return;
        }

        $chairName = (string) ($userRow['fullName'] ?? '');
        $chairEmail = (string) ($userRow['email'] ?? '');
        $trialLine = $trialEndsAt === null ? 'no trial: existing chair' : $trialEndsAt;

        // Branded layout (EMAIL_PLAN T3); create_group calls this inside its try block.
        $mail = bn_email_render([
            'heading' => 'New group signup',
            'paragraphs' => [
                'A new group signed up on Bank Nkhonde.',
                'Group: ' . $groupName . "\n"
                    . 'Chair: ' . $chairName . ' <' . $chairEmail . ">\n"
                    . 'Trial ends: ' . $trialLine,
            ],
            'footer' => 'You received this email because you are the Bank Nkhonde platform owner.',
        ]);

        send_mail($to, '', 'New group signup: ' . $groupName, $mail['text'], $mail['html']);
    }
}

if (!function_exists('create_group')) {
    function create_group(): void
    {
        $user = require_auth();

        $body = read_json_body();
        $groupName = trim((string) ($body['groupName'] ?? ''));
        $description = array_key_exists('description', $body)
            ? trim((string) $body['description'])
            : null;

        if ($groupName === '') {
            json_error('groupName is required.', 422);
        }

        $pdo = getDbConnection();

        // Look up the caller's profile for the denormalised member fields —
        // never trust client-supplied fullName/email for this insert.
        $userStmt = $pdo->prepare('SELECT email, fullName, emailVerified FROM users WHERE uid = :uid LIMIT 1');
        $userStmt->execute([':uid' => $user['uid']]);
        $userRow = $userStmt->fetch();

        if ($userRow === false) {
            json_error('User profile not found.', 404);
        }

        // EMAIL_PLAN T5: the one hard email gate, before the D5 trial logic.
        // Only when mail is configured, so a server without SMTP never locks
        // anyone out of creating a group.
        if (mail_is_configured() && (int) $userRow['emailVerified'] !== 1) {
            json_error('Confirm your email address before creating a group.', 403);
        }

        $groupId = bin2hex(random_bytes(16));

        // Free trial (LAUNCH_PLAN P3-5). TRIAL_DAYS from env: an int >= 1,
        // anything else means 30. "Today" is the app time zone, never MySQL's.
        $trialDays = filter_var(getenv('TRIAL_DAYS'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($trialDays === false) {
            $trialDays = 30;
        }
        $today = new DateTimeImmutable('today');

        $pdo->beginTransaction();
        try {
            // D5: one free trial per chair account. Lock the caller's user row
            // so two simultaneous creates cannot both see "no earlier group".
            $lockUser = $pdo->prepare('SELECT uid FROM users WHERE uid = :uid FOR UPDATE');
            $lockUser->execute([':uid' => $user['uid']]);
            $lockUser->closeCursor();
            $priorStmt = $pdo->prepare('SELECT COUNT(*) FROM `groups` WHERE createdBy = :uid');
            $priorStmt->execute([':uid' => $user['uid']]);
            $isRepeatChair = (int) $priorStmt->fetchColumn() > 0;
            $priorStmt->closeCursor();

            // A repeat chair gets trialEndsAt = today: writable today only,
            // read-only from tomorrow until the platform admin sets paidUntil.
            $trialEndsAt = $isRepeatChair
                ? $today->format('Y-m-d')
                : $today->modify('+' . $trialDays . ' day')->format('Y-m-d');

            $insertGroup = $pdo->prepare(
                'INSERT INTO `groups` (groupId, groupName, description, status, createdBy, maxMembers, trialEndsAt, createdAt, updatedAt) '
                . 'VALUES (:groupId, :groupName, :description, :status, :createdBy, :maxMembers, :trialEndsAt, NOW(), NOW())'
            );
            $maxMembers = isset($body['maxMembers']) ? (int) $body['maxMembers'] : null;
            $insertGroup->execute([
                ':groupId' => $groupId,
                ':groupName' => $groupName,
                ':description' => $description,
                ':status' => 'active',
                ':createdBy' => $user['uid'],
                ':maxMembers' => $maxMembers,
                ':trialEndsAt' => $trialEndsAt,
            ]);

            $insertMember = $pdo->prepare(
                'INSERT INTO members '
                . '(groupId, uid, fullName, email, role, status, joinedAt, createdAt, updatedAt) '
                . 'VALUES (:groupId, :uid, :fullName, :email, :role, :status, NOW(), NOW(), NOW())'
            );
            $insertMember->execute([
                ':groupId' => $groupId,
                ':uid' => $user['uid'],
                ':fullName' => $userRow['fullName'],
                ':email' => $userRow['email'],
                ':role' => 'senior_admin',
                ':status' => 'active',
            ]);

            // Every group needs its group_rules row from birth — rules.update
            // only UPDATEs an existing row, it never creates one. Without this
            // call a new group could never have its money rules set at all.
            // Shared with get_rules()/update_rules() (api/handlers/rules.php)
            // so a group created before this existed can self-heal the same
            // way — see rules_ensure_row() for the full rationale on the
            // column defaults and the 'fixed'/'fixed' override.
            rules_ensure_row($pdo, $groupId);

            /* GUARANTORS AT CREATION (owner rule, 2026-08-09).
               The rules row is born with guarantors OPTIONAL and the cap already
               at 2, so a group that never thinks about it behaves exactly as
               before. A founder who knows their group requires guarantors can
               say so here rather than having to open the settings screen after
               creating the group.
               Only the boolean is accepted: the count is capped at 2 by
               GUARANTOR_HARD_CAP, and offering a number at creation would imply
               a choice that does not exist. */
            if (array_key_exists('guarantorsRequired', $body)) {
                $wants = filter_var($body['guarantorsRequired'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
                if ($wants === null) {
                    json_error('guarantorsRequired must be a boolean value.', 422);
                }
                if ($wants) {
                    $gStmt = $pdo->prepare(
                        'UPDATE group_rules SET guarantorsRequired = 1, guarantorsMinCount = 1, '
                        . 'guarantorsMaxCount = :cap, updatedAt = NOW() WHERE groupId = :groupId'
                    );
                    $gStmt->execute([':cap' => GUARANTOR_HARD_CAP, ':groupId' => $groupId]);
                }
            }

            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }

        // Tell the platform owner about the signup (P3-5). The group already
        // exists: a mail failure is logged and never blocks the response.
        try {
            group_signup_notify_owner($groupName, $userRow, $isRepeatChair ? null : $trialEndsAt);
        } catch (Throwable $e) {
            error_log('[groups.create] owner notify mail failed: ' . $e->getMessage());
        }

        json_response([
            'groupId' => $groupId,
            'groupName' => $groupName,
            'description' => $description,
            'status' => 'active',
            'createdBy' => $user['uid'],
            'myRole' => 'senior_admin',
        ], 201);
    }
}

if (!function_exists('update_group')) {
    function update_group(): void
    {
        $body = read_json_body();
        $groupId = (string) ($body['groupId'] ?? '');

        if ($groupId === '') {
            json_error('groupId is required.', 422);
        }

        require_role($groupId, ['admin', 'senior_admin', 'treasurer']);

        // Explicit whitelist of updatable columns — never build the SET clause
        // from raw client keys.
        $allowedStatuses = ['active', 'inactive', 'completed'];
        $updates = [];
        $params = [':groupId' => $groupId];

        if (array_key_exists('groupName', $body)) {
            $groupName = trim((string) $body['groupName']);
            if ($groupName === '') {
                json_error('groupName cannot be empty.', 422);
            }
            $updates[] = 'groupName = :groupName';
            $params[':groupName'] = $groupName;
        }

        if (array_key_exists('description', $body)) {
            $updates[] = 'description = :description';
            $params[':description'] = trim((string) $body['description']);
        }

        if (array_key_exists('status', $body)) {
            $status = (string) $body['status'];
            if (!in_array($status, $allowedStatuses, true)) {
                json_error('Invalid status value.', 422);
            }
            $updates[] = 'status = :status';
            $params[':status'] = $status;
        }

        // Governance documents (migration 010): the group's written rules, as free
        // text and/or an uploaded PDF. An empty string clears the field to NULL —
        // "no rules document" is a real state, distinct from "unchanged" (a key
        // that is absent is simply not touched).
        if (array_key_exists('governanceRulesText', $body)) {
            $text = trim((string) $body['governanceRulesText']);
            $updates[] = 'governanceRulesText = :governanceRulesText';
            $params[':governanceRulesText'] = $text === '' ? null : $text;
        }

        if (array_key_exists('rulesDocumentUrl', $body)) {
            $url = trim((string) $body['rulesDocumentUrl']);
            // Only a path this server itself minted (files.upload returns
            // /uploads/proofs/<random>.pdf). Refuse an arbitrary absolute URL so a
            // group's "rules document" cannot be pointed at an attacker's site.
            if ($url !== '' && strpos($url, upload_web_url()) !== 0) {
                json_error('A rules document must be a file uploaded to this site.', 422);
            }
            $updates[] = 'rulesDocumentUrl = :rulesDocumentUrl';
            $params[':rulesDocumentUrl'] = $url === '' ? null : $url;
        }

        if (array_key_exists('rulesDocumentName', $body)) {
            $name = trim((string) $body['rulesDocumentName']);
            $updates[] = 'rulesDocumentName = :rulesDocumentName';
            $params[':rulesDocumentName'] = $name === '' ? null : $name;
        }

        // Group limits (migration 011)
        if (array_key_exists('maxMembers', $body)) {
            $maxMembers = $body['maxMembers'];
            if ($maxMembers !== null) {
                $maxMembers = (int) $maxMembers;
                if ($maxMembers < 1) {
                    json_error('maxMembers must be at least 1.', 422);
                }
            }
            $updates[] = 'maxMembers = :maxMembers';
            $params[':maxMembers'] = $maxMembers;
        }

        if (array_key_exists('customRoleTitles', $body)) {
            $titles = $body['customRoleTitles'];
            if ($titles !== null && !is_array($titles)) {
                json_error('customRoleTitles must be an object.', 422);
            }
            $updates[] = 'customRoleTitles = :customRoleTitles';
            $params[':customRoleTitles'] = $titles === null ? null : json_encode($titles);
        }

        if (empty($updates)) {
            json_error('No updatable fields provided.', 422);
        }

        $updates[] = 'updatedAt = NOW()';

        $pdo = getDbConnection();
        $sql = 'UPDATE `groups` SET ' . implode(', ', $updates) . ' WHERE groupId = :groupId';
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);

        $selectStmt = $pdo->prepare(
            'SELECT groupId, groupName, description, status, createdBy, createdAt, updatedAt, '
            . 'governanceRulesText, rulesDocumentUrl, rulesDocumentName, '
            . 'maxMembers, customRoleTitles '
            . 'FROM `groups` WHERE groupId = :groupId LIMIT 1'
        );
        $selectStmt->execute([':groupId' => $groupId]);
        $group = $selectStmt->fetch();

        if ($group === false) {
            json_error('Group not found.', 404);
        }

        json_response($group);
    }
}

if (!function_exists('upload_group_logo')) {
    /**
     * POST action=groups.logo (multipart/form-data, EMAIL_PLAN T10).
     * Fields: groupId, file (PNG/JPG, max 1 MB) or remove=1 to clear the logo.
     * The server writes groups.logoUrl itself; a client never sends a URL.
     * A replaced or removed file stays on disk (LATER: sweep orphans).
     */
    function upload_group_logo(): void
    {
        // Refuse an oversize body before any session or DB work (as files.upload),
        // with a small multipart overhead allowance.
        $declaredLength = isset($_SERVER['CONTENT_LENGTH']) ? (int) $_SERVER['CONTENT_LENGTH'] : 0;
        if ($declaredLength > IMAGE_UPLOAD_MAX_BYTES + (64 * 1024)) {
            json_error('The image is too large. Maximum size is 1 MB.', 413);
        }

        require_auth();

        $groupId = isset($_POST['groupId']) ? trim((string) $_POST['groupId']) : '';
        if ($groupId === '') {
            json_error('A group is required.', 422);
        }

        // Same roles that may edit the group (update_group).
        require_role($groupId, ['admin', 'senior_admin', 'treasurer']);

        $pdo = getDbConnection();
        $save = $pdo->prepare('UPDATE `groups` SET logoUrl = :logoUrl, updatedAt = NOW() WHERE groupId = :groupId');

        if ((string) ($_POST['remove'] ?? '') === '1') {
            $save->execute([':logoUrl' => null, ':groupId' => $groupId]);
            json_response(['logoUrl' => null]);
        }

        if (!isset($_FILES['file']) || !is_array($_FILES['file'])) {
            json_error('No file was provided.', 422);
        }

        try {
            $stored = store_image_upload($_FILES['file'], 'logos', upload_logo_mimes(), IMAGE_UPLOAD_MAX_BYTES);
        } catch (RuntimeException $e) {
            json_error($e->getMessage(), 422);
        }

        try {
            $save->execute([':logoUrl' => $stored['url'], ':groupId' => $groupId]);
        } catch (Throwable $e) {
            @unlink($stored['path']); // no row points at it: do not leave it behind
            throw $e;
        }

        json_response(['logoUrl' => $stored['url']]);
    }
}
