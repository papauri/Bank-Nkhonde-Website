<?php
/**
 * Platform-admin endpoints (LAUNCH_PLAN P3-6): list every group with its
 * subscription state, and set or extend a group's trial / paid period.
 *
 * The gate is users.isPlatformAdmin = 1, re-read from the database on every
 * call (never cached in the session). The flag is granted only by the CLI
 * tools/make_platform_admin.php. All queries are prepared statements.
 */

require_once __DIR__ . '/../lib/http.php';
require_once __DIR__ . '/../lib/session.php';
require_once __DIR__ . '/../lib/subscription.php';
require_once __DIR__ . '/../../config/database.php';

if (!function_exists('require_platform_admin')) {
    /**
     * 401 when not signed in, 403 unless users.isPlatformAdmin = 1 right now.
     */
    function require_platform_admin(): array
    {
        $user = require_auth();

        $pdo = getDbConnection();
        $stmt = $pdo->prepare('SELECT isPlatformAdmin FROM users WHERE uid = :uid LIMIT 1');
        $stmt->execute([':uid' => $user['uid']]);
        $flag = $stmt->fetchColumn();
        $stmt->closeCursor();

        if ($flag === false || (int) $flag !== 1) {
            json_error('You do not have permission to perform this action.', 403);
        }
        return $user;
    }
}

if (!function_exists('platform_list_groups')) {
    function platform_list_groups(): void
    {
        require_platform_admin();

        $pdo = getDbConnection();
        // memberCount = active members. The chair is the user who created the group.
        $stmt = $pdo->query(
            'SELECT g.groupId, g.groupName, g.status, g.createdAt, '
            . 'g.subscriptionStatus, g.trialEndsAt, g.paidUntil, '
            . 'u.fullName AS chairName, u.email AS chairEmail, '
            . "(SELECT COUNT(*) FROM members m WHERE m.groupId = g.groupId AND m.status = 'active') AS memberCount "
            . 'FROM `groups` g '
            . 'LEFT JOIN users u ON u.uid = g.createdBy '
            . 'ORDER BY g.createdAt DESC'
        );
        $rows = $stmt->fetchAll();

        $today = subscription_today();
        $groups = [];
        foreach ($rows as $r) {
            $sub = group_subscription_state($r, $today);
            $groups[] = [
                'groupId' => $r['groupId'],
                'groupName' => $r['groupName'],
                'status' => $r['status'],
                'memberCount' => (int) $r['memberCount'],
                'state' => $sub['state'],
                'daysLeft' => $sub['daysLeft'],
                'trialEndsAt' => $r['trialEndsAt'],
                'paidUntil' => $r['paidUntil'],
                'subscriptionStatus' => $r['subscriptionStatus'],
                'chairName' => $r['chairName'],
                'chairEmail' => $r['chairEmail'],
                'createdAt' => $r['createdAt'],
            ];
        }

        json_response(['groups' => $groups, 'today' => $today]);
    }
}

if (!function_exists('platform_valid_date')) {
    /** A strict Y-m-d calendar date (2026-02-30 is refused), or null. */
    function platform_valid_date($value): ?string
    {
        if (!is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            return null;
        }
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        if ($d === false || $d->format('Y-m-d') !== $value) {
            return null;
        }
        return $value;
    }
}

if (!function_exists('platform_set_subscription')) {
    /**
     * Body: {groupId, trialEndsAt?, paidUntil?, extendDays?, subscriptionStatus?}
     *   - trialEndsAt / paidUntil: Y-m-d only (null / '' refused, see below).
     *   - extendDays: integer 1..366, extends paidUntil from max(today, paidUntil).
     *     Not allowed together with paidUntil.
     *   - subscriptionStatus: auto | exempt | suspended.
     */
    function platform_set_subscription(): void
    {
        require_platform_admin();

        $body = read_json_body();
        $groupId = (string) ($body['groupId'] ?? '');
        if ($groupId === '') {
            json_error('groupId is required.', 422);
        }

        $set = [];

        foreach (['trialEndsAt', 'paidUntil'] as $field) {
            if (!array_key_exists($field, $body)) {
                continue;
            }
            // No clearing: both dates NULL would make the group 'unmanaged'
            // (writable forever). To end a period, set a past date.
            $date = platform_valid_date($body[$field]);
            if ($date === null) {
                json_error($field . ' must be a date in the form YYYY-MM-DD.', 422);
            }
            $set[$field] = $date;
        }

        $extendDays = null;
        if (array_key_exists('extendDays', $body)) {
            $raw = $body['extendDays'];
            $ok = is_int($raw) || (is_string($raw) && $raw !== '' && ctype_digit($raw));
            $n = $ok ? (int) $raw : 0;
            if (!$ok || $n < 1 || $n > 366) {
                json_error('extendDays must be a whole number from 1 to 366.', 422);
            }
            if (array_key_exists('paidUntil', $set)) {
                json_error('Send either paidUntil or extendDays, not both.', 422);
            }
            $extendDays = $n;
        }

        if (array_key_exists('subscriptionStatus', $body)) {
            $status = $body['subscriptionStatus'];
            if (!is_string($status) || !in_array($status, ['auto', 'exempt', 'suspended'], true)) {
                json_error('subscriptionStatus must be auto, exempt or suspended.', 422);
            }
            $set['subscriptionStatus'] = $status;
        }

        if ($set === [] && $extendDays === null) {
            json_error('Nothing to change.', 422);
        }

        $pdo = getDbConnection();
        $pdo->beginTransaction();
        try {
            $lock = $pdo->prepare(
                'SELECT groupId, paidUntil FROM `groups` WHERE groupId = :groupId LIMIT 1 FOR UPDATE'
            );
            $lock->execute([':groupId' => $groupId]);
            $row = $lock->fetch();
            $lock->closeCursor();

            if ($row === false) {
                $pdo->rollBack();
                json_error('Group not found.', 404);
            }

            if ($extendDays !== null) {
                $today = new DateTimeImmutable('today');
                $current = subscription_parse_date($row['paidUntil'] ?? null);
                $base = ($current !== null && $current > $today) ? $current : $today;
                $set['paidUntil'] = $base->modify('+' . $extendDays . ' day')->format('Y-m-d');
            }

            // Column names come from the fixed whitelist above, never the body.
            $assign = [];
            $params = [':groupId' => $groupId];
            foreach ($set as $col => $val) {
                $assign[] = $col . ' = :' . $col;
                $params[':' . $col] = $val;
            }
            $upd = $pdo->prepare(
                'UPDATE `groups` SET ' . implode(', ', $assign) . ', updatedAt = NOW() WHERE groupId = :groupId'
            );
            $upd->execute($params);

            $sel = $pdo->prepare(
                'SELECT groupId, subscriptionStatus, trialEndsAt, paidUntil FROM `groups` WHERE groupId = :groupId LIMIT 1'
            );
            $sel->execute([':groupId' => $groupId]);
            $after = $sel->fetch();
            $sel->closeCursor();

            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        $sub = group_subscription_state($after, subscription_today());
        json_response([
            'groupId' => $after['groupId'],
            'subscriptionStatus' => $after['subscriptionStatus'],
            'trialEndsAt' => $after['trialEndsAt'],
            'paidUntil' => $after['paidUntil'],
            'state' => $sub['state'],
            'daysLeft' => $sub['daysLeft'],
        ]);
    }
}

if (!function_exists('platform_verify_user')) {
    /**
     * POST ?action=platform.verifyUser  body {email} or {uid}
     * Lockout guard (EMAIL_PLAN correction 2): the platform admin marks a
     * user's email as confirmed when the confirmation mail cannot reach them.
     * Any outstanding confirmation link is cleared.
     */
    function platform_verify_user(): void
    {
        require_platform_admin();

        $body = read_json_body();
        $uid = trim((string) ($body['uid'] ?? ''));
        $email = strtolower(trim((string) ($body['email'] ?? '')));
        if ($uid === '' && $email === '') {
            json_error('email or uid is required.', 422);
        }

        $pdo = getDbConnection();
        $stmt = $uid !== ''
            ? $pdo->prepare('SELECT uid, email, emailVerified FROM users WHERE uid = :k LIMIT 1')
            : $pdo->prepare('SELECT uid, email, emailVerified FROM users WHERE email = :k LIMIT 1');
        $stmt->execute([':k' => $uid !== '' ? $uid : $email]);
        $row = $stmt->fetch();
        $stmt->closeCursor();

        if ($row === false) {
            json_error('User not found.', 404);
        }

        $pdo->prepare(
            'UPDATE users SET emailVerified = 1, emailVerifyTokenHash = NULL, emailVerifyExpiresAt = NULL, '
            . 'updatedAt = NOW() WHERE uid = :uid'
        )->execute([':uid' => $row['uid']]);

        json_response([
            'uid' => $row['uid'],
            'email' => $row['email'],
            'emailVerified' => true,
            'wasVerified' => (int) $row['emailVerified'] === 1,
        ]);
    }
}

if (!function_exists('platform_licence_status')) {
    /**
     * The app's licence status (LAUNCH_PLAN P4-2). bn_licence_status() returns only whitelisted fields: never the
     * token, signature, payload or LICENCE_KEY. 'unconfigured' until the public key and LICENCE_TENANT are set.
     */
    function platform_licence_status(): void
    {
        require_platform_admin();

        json_response(bn_licence_status());
    }
}
