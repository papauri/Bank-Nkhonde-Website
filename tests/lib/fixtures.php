<?php
/**
 * DB guard, ledger, fixtures and ledger-scoped cleanup.
 *
 * SAFETY:
 *  - bn_db_guard() must pass before ANY query. It refuses (exit 2) unless the
 *    configured DB is the declared test DB, the live connection reports that
 *    same DB, and the name is not listed in .claude/LIVE_TARGETS.
 *  - Every id a test creates goes into tests/.ledger.json BEFORE (users) or
 *    immediately after (groups) the write, so a crashed run is cleaned next time.
 *  - Cleanup deletes ONLY rows tied to ledger ids, child tables first, in one
 *    transaction. On any failure it rolls back and keeps the ledger.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

const BN_TEST_DB_NAME = 'p601229_bank_nkhonde_website';

function bn_ledger_path(): string
{
    return BN_TEST_DIR . '/.ledger.json';
}

function bn_guard_fail(string $why): void
{
    fwrite(STDERR, "DB GUARD REFUSED: {$why}\n");
    exit(2);
}

/**
 * Is $name listed in .claude/LIVE_TARGETS? Exact token match; when the file is
 * absent nothing is listed.
 */
function bn_live_targets_list(string $name): bool
{
    $file = BN_TEST_ROOT . '/.claude/LIVE_TARGETS';
    if (!is_file($file)) {
        return false;
    }
    $text = (string) file_get_contents($file);
    $tokens = preg_split('/[^A-Za-z0-9_$-]+/', $text, -1, PREG_SPLIT_NO_EMPTY);
    return in_array($name, $tokens, true);
}

/**
 * The DB guard. Checks 1 and 3 run BEFORE any connection is opened.
 */
function bn_db_guard(): PDO
{
    $envName = getenv('DB_NAME');
    if ($envName !== BN_TEST_DB_NAME) {
        bn_guard_fail("DB_NAME is '" . (string) $envName . "', only '" . BN_TEST_DB_NAME . "' is allowed.");
    }
    if (bn_live_targets_list($envName)) {
        bn_guard_fail("'{$envName}' is listed in .claude/LIVE_TARGETS.");
    }

    $pdo = getDbConnection();
    $actual = $pdo->query('SELECT DATABASE()')->fetchColumn();
    if ($actual !== BN_TEST_DB_NAME) {
        bn_guard_fail("connected database is '" . (string) $actual . "', not '" . BN_TEST_DB_NAME . "'.");
    }

    $GLOBALS['__bn_guard_ok'] = true;
    return $pdo;
}

/**
 * The guarded connection. Refuses if the guard has not passed.
 */
function bn_pdo(): PDO
{
    if (empty($GLOBALS['__bn_guard_ok'])) {
        throw new LogicException('DB access before the DB guard passed.');
    }
    return getDbConnection();
}

/* ------------------------------------------------------------------ ledger */

function bn_ledger_load(): array
{
    $ledger = ['users' => [], 'groups' => []];
    $file = bn_ledger_path();
    if (is_file($file)) {
        $data = json_decode((string) file_get_contents($file), true);
        if (!is_array($data)) {
            throw new RuntimeException('tests/.ledger.json is unreadable; fix it by hand before running DB tests.');
        }
        foreach (['users', 'groups'] as $k) {
            if (isset($data[$k]) && is_array($data[$k])) {
                $ledger[$k] = array_values(array_unique(array_map('strval', $data[$k])));
            }
        }
    }
    return $ledger;
}

function bn_ledger_add(string $kind, string $id): void
{
    if (!in_array($kind, ['users', 'groups'], true) || $id === '') {
        throw new LogicException("Bad ledger entry {$kind}:{$id}");
    }
    $ledger = bn_ledger_load();
    if (!in_array($id, $ledger[$kind], true)) {
        $ledger[$kind][] = $id;
    }
    if (file_put_contents(bn_ledger_path(), json_encode($ledger, JSON_PRETTY_PRINT), LOCK_EX) === false) {
        throw new RuntimeException('Could not write tests/.ledger.json');
    }
}

/* ---------------------------------------------------------------- fixtures */

/**
 * A test user: uid 'test_' + random hex, email @example.invalid, email already
 * confirmed (emailVerified = 1, EMAIL_PLAN T5). The uid is put in the ledger
 * BEFORE the insert.
 */
function bn_fixture_user(string $label = 'User'): string
{
    $pdo = bn_pdo();
    $uid = 'test_' . bin2hex(random_bytes(8));
    bn_ledger_add('users', $uid);

    $stmt = $pdo->prepare(
        'INSERT INTO users (uid, email, fullName, emailVerified, createdAt, updatedAt) '
        . 'VALUES (:uid, :email, :fullName, 1, NOW(), NOW())'
    );
    $stmt->execute([
        ':uid' => $uid,
        ':email' => $uid . '@example.invalid',
        ':fullName' => '[TEST] ' . $label,
    ]);
    return $uid;
}

/**
 * A test group created through create_group, in-process, as $chairUid (who
 * becomes senior_admin; group_rules is born with it). Name starts '[TEST] '.
 */
function bn_fixture_group(string $chairUid, string $label = 'Group', array $extra = []): string
{
    $body = array_merge($extra, ['groupName' => '[TEST] ' . $label]);
    [$code, $env] = call_handler('create_group', $chairUid, [], $body);
    $GLOBALS['__bn_fixture_group_outbox'] = $GLOBALS['__bn_outbox'];
    $groupId = (string) ($env['data']['groupId'] ?? '');
    if ($groupId !== '') {
        bn_ledger_add('groups', $groupId);
    }
    if ($code !== 201 || $groupId === '') {
        throw new RuntimeException('create_group fixture failed with ' . $code . ': ' . json_encode($env));
    }
    return $groupId;
}

/**
 * An extra active member (new test user) of a test group, via scoped INSERT.
 */
function bn_fixture_member(string $groupId, string $role = 'member', string $label = 'Member'): string
{
    $ledger = bn_ledger_load();
    if (!in_array($groupId, $ledger['groups'], true)) {
        throw new LogicException('bn_fixture_member: group is not a ledger test group.');
    }
    $uid = bn_fixture_user($label);
    $stmt = bn_pdo()->prepare(
        'INSERT INTO members (groupId, uid, fullName, email, role, status, joinedAt, createdAt, updatedAt) '
        . 'VALUES (:groupId, :uid, :fullName, :email, :role, :status, NOW(), NOW(), NOW())'
    );
    $stmt->execute([
        ':groupId' => $groupId,
        ':uid' => $uid,
        ':fullName' => '[TEST] ' . $label,
        ':email' => $uid . '@example.invalid',
        ':role' => $role,
        ':status' => 'active',
    ]);
    return $uid;
}

/**
 * Set emailVerified on a ledger test user (scoped: ledger uid + @example.invalid).
 */
function bn_fixture_set_verified(string $uid, int $verified): void
{
    if (!in_array($uid, bn_ledger_load()['users'], true)) {
        throw new LogicException('bn_fixture_set_verified: not a ledger test user.');
    }
    $stmt = bn_pdo()->prepare(
        "UPDATE users SET emailVerified = :v WHERE uid = :u AND email LIKE '%@example.invalid'"
    );
    $stmt->execute([':v' => $verified, ':u' => $uid]);
    if ($stmt->rowCount() > 1) {
        throw new LogicException('bn_fixture_set_verified touched more than one row.');
    }
}

/**
 * Run $fn with env vars set (null = unset), restoring the previous values.
 */
function bn_with_env(array $vars, callable $fn)
{
    $saved = [];
    foreach ($vars as $k => $v) {
        $saved[$k] = getenv($k);
        putenv($v === null ? $k : $k . '=' . $v);
    }
    try {
        return $fn();
    } finally {
        foreach ($saved as $k => $old) {
            putenv($old === false ? $k : $k . '=' . $old);
        }
    }
}

/**
 * Env for mail tests: fake SMTP values (the bootstrap send_mail double still
 * catches every send) and a fixed APP_BASE_URL. $configured = false blanks
 * SMTP_HOST, so mail_is_configured() is false.
 */
function bn_mail_env(bool $configured = true): array
{
    return [
        'SMTP_HOST' => $configured ? 'smtp.example.invalid' : '',
        'SMTP_PORT' => '587',
        'SMTP_SECURE' => 'tls',
        'SMTP_USER' => 'sender@example.invalid',
        'SMTP_PASSWORD' => 'not-a-real-value', // allow-secret
        'SMTP_FROM' => 'sender@example.invalid',
        'SMTP_FROM_NAME' => 'Bank Nkhonde Test',
        'APP_BASE_URL' => 'https://bank.example.invalid/app',
    ];
}

/**
 * Run $fn with PHP's session_* warnings silenced. Under the CLI harness output
 * has already started, so a handler's session_start()/session_regenerate_id()
 * only warns; $_SESSION is still a plain array the test can read. Every other
 * warning is reported as usual.
 */
function bn_quiet_session(callable $fn)
{
    set_error_handler(static function (int $no, string $msg): bool {
        return strncmp($msg, 'session_', 8) === 0;
    }, E_WARNING);
    try {
        return $fn();
    } finally {
        restore_error_handler();
    }
}

/* ----------------------------------------------------------------- cleanup */

/**
 * "col IN (:p0, :p1...)" with its params, or null for an empty list
 * (an empty IN () is a SQL error, and an empty list matches nothing).
 */
function bn_in(string $col, array $ids, string $prefix, array &$params): ?string
{
    if ($ids === []) {
        return null;
    }
    $ph = [];
    foreach (array_values($ids) as $i => $id) {
        $key = ':' . $prefix . $i;
        $ph[] = $key;
        $params[$key] = $id;
    }
    return $col . ' IN (' . implode(', ', $ph) . ')';
}

/**
 * Delete every row tied to the ledger's groups and users, child tables first
 * (order verified against the FK list, plan 1A/1B). One transaction; the
 * ledger file is removed only after commit. Returns rows deleted per table.
 */
function bn_cleanup(): array
{
    $ledger = bn_ledger_load();
    $G = $ledger['groups'];
    $U = $ledger['users'];
    if ($G === [] && $U === []) {
        if (is_file(bn_ledger_path())) {
            unlink(bn_ledger_path());
        }
        return [];
    }

    $pdo = bn_pdo();
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    // [table, groupId column or null, uid column or null]
    // Rows match when they belong to a ledger group OR a ledger user.
    $plan = [
        ['penalty_settlements', 'groupId', 'uid'],
        ['loan_payments', 'groupId', 'uid'],
        ['loan_repayment_schedule', null, null],      // via the test loans
        ['notifications', 'groupId', 'userId'],
        // C2b: FKs to groups/users are RESTRICT, so before both.
        ['money_reversals', 'groupId', 'reversedBy'],
        // C3: group_expenses FKs to groups/users are RESTRICT, so before both.
        ['group_expenses', 'groupId', 'recordedBy'],
        ['audit_logs', 'groupId', 'performedBy'],
        // SECURITY_PLAN B1: FKs to groups/users are RESTRICT, so these go before both.
        ['group_bank_details', 'groupId', 'updatedBy'],
        ['bank_detail_changes', 'groupId', 'requestedBy'],
        ['bank_detail_pw_failures', 'groupId', 'uid'],
        ['transactions', 'groupId', 'uid'],
        ['cycle_payouts', 'groupId', 'uid'],
        ['payments', 'groupId', 'uid'],
        ['loans', 'groupId', 'borrowerId'],
        ['invitation_code_uses', null, 'uid'],         // + via the test codes
        ['invitation_codes', 'groupId', null],
        ['invitations', 'groupId', null],
        ['message_replies', 'groupId', 'uid'],
        ['messages', 'groupId', null],
        ['broadcasts', 'groupId', null],
        ['system_settings', 'groupId', null],
        ['group_admins', 'groupId', 'uid'],
        ['group_rules', 'groupId', null],
        ['group_statistics', 'groupId', null],
        ['member_financial_summary', 'groupId', 'uid'],
        ['monthly_reports', 'groupId', null],
        ['members', 'groupId', 'uid'],
        ['groups', 'groupId', null],
        ['password_resets', null, 'uid'],
        ['users', null, 'uid'],
    ];

    $counts = [];
    $pdo->beginTransaction();
    try {
        foreach ($plan as [$table, $gCol, $uCol]) {
            $params = [];
            $or = [];

            if ($table === 'loan_repayment_schedule') {
                $sub = [];
                if (($c = bn_in('groupId', $G, 'g', $params)) !== null) {
                    $sub[] = $c;
                }
                if (($c = bn_in('borrowerId', $U, 'u', $params)) !== null) {
                    $sub[] = $c;
                }
                $or[] = 'loanId IN (SELECT loanId FROM loans WHERE ' . implode(' OR ', $sub) . ')';
            } else {
                if ($table === 'invitation_code_uses' && $G !== []) {
                    $or[] = 'codeId IN (SELECT codeId FROM invitation_codes WHERE '
                        . bn_in('groupId', $G, 'cg', $params) . ')';
                }
                if ($gCol !== null && ($c = bn_in($gCol, $G, 'g', $params)) !== null) {
                    $or[] = $c;
                }
                if ($uCol !== null && ($c = bn_in($uCol, $U, 'u', $params)) !== null) {
                    $or[] = $c;
                }
            }

            if ($or === []) {
                $counts[$table] = 0;
                continue;
            }

            $where = '(' . implode(' OR ', $or) . ')';
            if ($table === 'groups') {
                $where .= " AND groupName LIKE '[TEST]%'";
            } elseif ($table === 'users') {
                $where .= " AND email LIKE '%@example.invalid'";
            }

            $stmt = $pdo->prepare('DELETE FROM `' . $table . '` WHERE ' . $where);
            $stmt->execute($params);
            $counts[$table] = $stmt->rowCount();
        }

        // Re-check before commit: every ledger group and user must be gone.
        $params = [];
        $left = 0;
        if (($c = bn_in('groupId', $G, 'g', $params)) !== null) {
            $s = $pdo->prepare('SELECT COUNT(*) FROM `groups` WHERE ' . $c);
            $s->execute($params);
            $left += (int) $s->fetchColumn();
        }
        $params = [];
        if (($c = bn_in('uid', $U, 'u', $params)) !== null) {
            $s = $pdo->prepare('SELECT COUNT(*) FROM users WHERE ' . $c);
            $s->execute($params);
            $left += (int) $s->fetchColumn();
        }
        if ($left !== 0) {
            throw new RuntimeException("cleanup left {$left} ledger group/user rows (a filter excluded them).");
        }

        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw new RuntimeException('Test cleanup failed and was rolled back; ledger kept: ' . $e->getMessage(), 0, $e);
    }

    unlink(bn_ledger_path());
    return $counts;
}

/**
 * Shutdown hook (registered by the runner only after the guard passed).
 */
function bn_shutdown_cleanup(): void
{
    try {
        $pdo = getDbConnection();
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        bn_cleanup();
    } catch (Throwable $e) {
        fwrite(STDERR, 'CLEANUP FAILED: ' . $e->getMessage() . "\n");
        exit(1);
    }
}
