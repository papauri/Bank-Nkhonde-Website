<?php
/**
 * Session lifecycle and server-side authorization gates.
 * Sessions are the source of identity; group roles are re-checked against the
 * members table on every privileged call — a client-supplied role is never trusted.
 */

require_once __DIR__ . '/http.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/subscription.php';

if (!function_exists('start_secure_session')) {
    function start_secure_session(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }

        // Auto-detect HTTPS: check server vars and common proxy headers
        $isSecure = false;
        if (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== '' && $_SERVER['HTTPS'] !== 'off') {
            $isSecure = true;
        } elseif (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https') {
            $isSecure = true;
        } elseif (isset($_SERVER['HTTP_X_FORWARDED_SSL']) && $_SERVER['HTTP_X_FORWARDED_SSL'] === 'on') {
            $isSecure = true;
        } elseif (isset($_SERVER['SERVER_PORT']) && (int)$_SERVER['SERVER_PORT'] === 443) {
            $isSecure = true;
        }

        session_name('BNKSESSID');
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/',
            'httponly' => true,
            'samesite' => 'Lax',
            'secure' => $isSecure,
        ]);

        session_start();
    }
}

if (!function_exists('bn_set_request_write')) {
    /**
     * Record whether the current request is a write (state-changing) request.
     * Set ONLY by the router (api/index.php) from the route's HTTP method, and
     * mirrored by the test harness (tests/lib/call.php).
     */
    function bn_set_request_write(bool $isWrite): void
    {
        $GLOBALS['__bn_request_write'] = $isWrite;
    }
}

if (!function_exists('bn_request_is_write')) {
    /**
     * Whether the current request is a write. FAIL-CLOSED: when the flag was
     * never set, the request is treated as a write, so a gate built on this
     * cannot be bypassed by a code path that forgot to set it.
     */
    function bn_request_is_write(): bool
    {
        return ($GLOBALS['__bn_request_write'] ?? true) !== false;
    }
}

if (!function_exists('bn_auth_now')) {
    /**
     * The database clock as a Unix time. Sessions stamp authAt with it so the
     * comparison with users.passwordChangedAt (written with NOW()) uses ONE
     * clock, whatever the skew between the PHP host and the DB host.
     */
    function bn_auth_now(PDO $pdo): int
    {
        return (int) $pdo->query('SELECT UNIX_TIMESTAMP()')->fetchColumn();
    }
}

if (!function_exists('current_user')) {
    /**
     * The authenticated identity from the session, or null.
     *
     * A session that started before users.passwordChangedAt is refused
     * (EMAIL_PLAN correction 7): a password reset or change, or proof of the
     * email address, ends every earlier session. A session with no authAt
     * predates the stamp and counts as older than any change.
     */
    function current_user(): ?array
    {
        if (empty($_SESSION['uid'])) {
            return null;
        }

        $pdo = getDbConnection();
        $stmt = $pdo->prepare(
            'SELECT uid, UNIX_TIMESTAMP(passwordChangedAt) AS pwChangedAt FROM users WHERE uid = :uid LIMIT 1'
        );
        $stmt->execute([':uid' => $_SESSION['uid']]);
        $row = $stmt->fetch();

        if ($row === false) {
            session_unset();
            session_destroy();
            return null;
        }

        if ($row['pwChangedAt'] !== null && (int) ($_SESSION['authAt'] ?? 0) < (int) $row['pwChangedAt']) {
            $_SESSION = [];
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_destroy();
            }
            return null;
        }

        return [
            'uid' => $_SESSION['uid'],
            'email' => $_SESSION['email'] ?? null,
        ];
    }
}

if (!function_exists('require_auth')) {
    /**
     * Ensure a session exists; emit 401 JSON and exit otherwise.
     */
    function require_auth(): array
    {
        $user = current_user();
        if ($user === null) {
            json_error('Authentication required.', 401);
        }
        return $user;
    }
}

if (!function_exists('require_role')) {
    /**
     * Re-check the caller's role for a group SERVER-SIDE against the members
     * table. Emits 403 JSON and exits when the caller has no membership row or
     * a role that is not in $allowedRoles.
     *
     * Roles are 'member', 'admin', 'senior_admin' and 'treasurer'. A treasurer is
     * admin-equivalent (plus custody of the group's physical cash), so every gate
     * that admits 'admin' must also admit 'treasurer' — EXCEPT role changes and
     * cycle settlement, which are 'senior_admin' only. This function is
     * role-agnostic: it matches whatever the caller passes, so the gate lists at
     * the call sites are the authority.
     */
    function require_role(string $groupId, array $allowedRoles): array
    {
        $user = require_auth();

        $pdo = getDbConnection();
        $stmt = $pdo->prepare(
            'SELECT role FROM members WHERE groupId = :groupId AND uid = :uid LIMIT 1'
        );
        $stmt->execute([
            ':groupId' => $groupId,
            ':uid' => $user['uid'],
        ]);
        $row = $stmt->fetch();

        if ($row === false || !in_array($row['role'], $allowedRoles, true)) {
            json_error('You do not have permission to perform this action.', 403);
        }

        // Read-only gate (LAUNCH_PLAN P3-4): membership is checked first (403),
        // then a write to a lapsed or suspended group is refused (402). The
        // write flag is set by the router: POST and not in BN_WRITE_GATE_EXEMPT.
        if (bn_request_is_write() && !group_is_writable($pdo, $groupId)) {
            json_error('This group is read-only: its trial or subscription has ended. Data and exports are still available.', 402);
        }

        $user['role'] = $row['role'];
        $user['groupId'] = $groupId;
        return $user;
    }
}
