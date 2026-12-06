<?php
/**
 * Reset the Bank Nkhonde TEST database to one realistic demo group.
 *
 * Owner request, 2026-12-04: remove every past group, its data and every user
 * account (johnpaulchirwa@gmail.com included), then create a fresh admin
 * account admin@banknkhonde.promanaged-it.com that chairs one demo group with
 * realistic data. A full JSON backup is written first.
 *
 *   php tools/reset_demo_data.php             DRY RUN (default): guard, delete
 *                                             plan with per-table counts, and a
 *                                             backup file. Nothing is deleted.
 *   php tools/reset_demo_data.php --execute   backup + delete everything (one
 *                                             transaction) + seed the demo group
 *                                             + self-check + print the passwords.
 *   php tools/reset_demo_data.php --rehearse  seed a THROWAWAY copy of the demo
 *                                             group ([TEST] group name, users
 *                                             @example.invalid), self-check it,
 *                                             then delete exactly its own rows.
 *                                             Deletes nothing else and leaves
 *                                             tests/.ledger.json alone.
 *
 * SAFETY
 *  - The test harness's DB guard (tests/lib/fixtures.php bn_db_guard) runs
 *    before any query: DB_NAME must be p601229_bank_nkhonde_website, it must not
 *    be listed in .claude/LIVE_TARGETS, and SELECT DATABASE() must agree.
 *  - Every DELETE carries an explicit WHERE on the group ids / uids (and the
 *    loan / payment / code / message ids under them) read at the start. No
 *    TRUNCATE, no DROP. The migrations table is never touched.
 *  - --execute takes tests/.db-run.lock (no DB test run at the same time),
 *    reads every row it will delete with a locking read, writes the backup,
 *    deletes, and commits ONLY when each table lost exactly the rows that are
 *    in the backup and every table except migrations is empty.
 *  - The backup goes to MSP/_env-backups (outside the repo). It holds people's
 *    data: never copy it into the repo.
 *  - No mail: tests/bootstrap.php replaces send_mail() with an in-memory
 *    double, and the SMTP settings are blanked for this process so
 *    mail_is_configured() is false. Nothing can reach an SMTP server.
 *  - Passwords are random, printed once at the end of --execute, never written
 *    to a file.
 *
 * HOW THE DEMO IS BUILT
 *  Through the app's own handlers, in-process (tests/lib/call.php):
 *  register, create_group, update_rules (the Money Masters preset read from
 *  scripts/rule_presets.js, with the demo's edits on top, as the wizard does),
 *  add_member, change_member_role, record_payment / approve_payment /
 *  reject_payment, request_loan / approve_loan, record_repayment /
 *  approve_repayment, then the group is marked paid for 12 months (the
 *  same write platform.setSubscription makes). Contributions are backdated by freezing the MySQL clock
 *  for this connection (SET timestamp, as tests/db/ClockTest.php does); the
 *  late payment and both loans run at the real time, because the penalty
 *  engine and the loan schedule use PHP's own clock.
 *  The only direct writes are the email confirmation columns (the same set
 *  email_verify_confirm writes), scoped to the uids this run created.
 *
 * RECOVERY: if seeding fails after the delete committed, re-run --execute. It
 * wipes the partial demo data (with a new backup) and seeds again; the first
 * backup still holds the original data.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require dirname(__DIR__) . '/tests/bootstrap.php';
require_once dirname(__DIR__) . '/tests/lib/scenario.php';

error_reporting(E_ALL);
ini_set('display_errors', 'stderr');

const RD_ADMIN_EMAIL = 'admin@banknkhonde.promanaged-it.com';
const RD_ADMIN_NAME = 'Bank Nkhonde Admin';
const RD_GROUP_NAME = 'Demo Savings Group';
const RD_YEAR = 2026;
const RD_CYCLE_START = '2026-06-01';
const RD_EARLIEST_RUN_DAY = '2026-12-02';

/** Demo people: key => [full name, demo email local part]. Order matters only for display. */
const RD_MEMBERS = [
    'chikondi' => 'Chikondi Banda',
    'thokozani' => 'Thokozani Phiri',
    'mphatso' => 'Mphatso Mwale',
    'chisomo' => 'Chisomo Tembo',
    'kondwani' => 'Kondwani Nyirenda',
    'tiyamike' => 'Tiyamike Kumwenda',
    'limbani' => 'Limbani Gondwe',
];
const RD_TREASURER = 'chikondi';

/**
 * Delete plan, child tables first (checked against the FK list of the test
 * DB, 2026-12-04). table => [[column, id list], ...]; a row is deleted when
 * ANY listed column holds an id from its list.
 *   G groups, U users, L loans, P payments, C invitation codes, M messages
 * (L, P, C, M are the rows under G or U, read at the start.)
 *   O loan ids that schedule rows point at but that no longer exist in
 *     loans (orphans found on the test DB 2026-12-04: 6 rows under 2 deleted
 *     loans). Read at the start, deleted by that explicit list. The rehearsal
 *     cleanup never uses O.
 */
const RD_PLAN = [
    'penalty_settlements' => [['groupId', 'G'], ['uid', 'U'], ['settledBy', 'U'], ['loanId', 'L'], ['paymentId', 'P']],
    'loan_payments' => [['groupId', 'G'], ['uid', 'U'], ['loanId', 'L']],
    'loan_repayment_schedule' => [['loanId', 'L'], ['loanId', 'O']],
    'notifications' => [['groupId', 'G'], ['userId', 'U'], ['senderId', 'U'], ['loanId', 'L'], ['paymentId', 'P']],
    'audit_logs' => [['groupId', 'G'], ['performedBy', 'U']],
    'transactions' => [['groupId', 'G'], ['uid', 'U']],
    'cycle_payouts' => [['groupId', 'G'], ['uid', 'U'], ['settledBy', 'U']],
    'payments' => [['paymentId', 'P']],
    'loans' => [['loanId', 'L']],
    'invitation_code_uses' => [['codeId', 'C'], ['uid', 'U']],
    'invitation_codes' => [['codeId', 'C']],
    'invitations' => [['groupId', 'G'], ['invitedBy', 'U']],
    'message_replies' => [['messageId', 'M'], ['groupId', 'G'], ['uid', 'U']],
    'messages' => [['messageId', 'M']],
    'broadcasts' => [['groupId', 'G'], ['createdBy', 'U']],
    'system_settings' => [['groupId', 'G']],
    'group_admins' => [['groupId', 'G'], ['uid', 'U']],
    'group_rules' => [['groupId', 'G']],
    'group_statistics' => [['groupId', 'G']],
    'member_financial_summary' => [['groupId', 'G'], ['uid', 'U']],
    'monthly_reports' => [['groupId', 'G']],
    'members' => [['groupId', 'G'], ['uid', 'U']],
    'groups' => [['groupId', 'G']],
    'password_resets' => [['uid', 'U']],
    'users' => [['uid', 'U']],
];
const RD_KEEP_TABLES = ['migrations'];

/* ------------------------------------------------------------------ helpers */

function rd_out(string $line = ''): void
{
    fwrite(STDOUT, $line . "\n");
}

function rd_fail(string $why, int $code = 1): void
{
    fwrite(STDERR, 'REFUSED: ' . $why . "\n");
    exit($code);
}

/** Money string -> minor units; throws on anything that is not an exact amount. */
function rd_minor($value): int
{
    return money_to_minor(trim((string) $value));
}

function rd_mwk(int $minor): string
{
    $s = money_from_minor($minor);
    [$whole, $frac] = explode('.', ltrim($s, '-'));
    return ($minor < 0 ? '-' : '') . number_format((int) $whole) . '.' . $frac;
}

/** A random password: 20 characters, at least one of each class. */
function rd_password(string $prefix = ''): string
{
    $sets = ['ABCDEFGHJKLMNPQRSTUVWXYZ', 'abcdefghijkmnopqrstuvwxyz', '23456789', '#%+=?@'];
    $all = implode('', $sets);
    $chars = [];
    foreach ($sets as $set) {
        $chars[] = $set[random_int(0, strlen($set) - 1)];
    }
    while (count($chars) < 20) {
        $chars[] = $all[random_int(0, strlen($all) - 1)];
    }
    for ($i = count($chars) - 1; $i > 0; $i--) {
        $j = random_int(0, $i);
        [$chars[$i], $chars[$j]] = [$chars[$j], $chars[$i]];
    }
    return $prefix . implode('', $chars);
}

/** Blank the SMTP settings for this process only, so mail_is_configured() is false. */
function rd_mail_off(): void
{
    foreach (['SMTP_HOST', 'SMTP_USER', 'SMTP_PASSWORD', 'SMTP_FROM', 'APP_BASE_URL'] as $key) {
        putenv($key . '=');
        $_ENV[$key] = '';
    }
    if (mail_is_configured()) {
        rd_fail('mail is still configured after blanking the SMTP settings.');
    }
}

/** One DB run at a time: the same lock tests/run.php --db takes. */
function rd_take_run_lock(): void
{
    $GLOBALS['__rd_lock'] = fopen(BN_TEST_DIR . '/.db-run.lock', 'c');
    if ($GLOBALS['__rd_lock'] === false || !flock($GLOBALS['__rd_lock'], LOCK_EX | LOCK_NB)) {
        rd_fail('a DB test run holds tests/.db-run.lock; try again when it has finished.');
    }
}

/** The run must not be earlier than the last backdated demo stamp. */
function rd_require_run_day(): void
{
    if (date('Y-m-d') < RD_EARLIEST_RUN_DAY) {
        rd_fail('the demo timeline needs today to be ' . RD_EARLIEST_RUN_DAY . ' or later.');
    }
}

/** Run $fn with this connection's MySQL NOW() frozen at local $at. Always reset. */
function rd_clock(string $at, callable $fn)
{
    $epoch = (new DateTimeImmutable($at, new DateTimeZone('Africa/Blantyre')))->getTimestamp();
    $pdo = bn_pdo();
    $pdo->exec('SET timestamp = ' . (int) $epoch);
    try {
        return $fn();
    } finally {
        $pdo->exec('SET timestamp = DEFAULT');
    }
}

/**
 * Call one routed handler in-process as $uid; anything but $expect throws.
 * Counts every mail the send_mail double caught (none can be sent).
 */
function rd_call(string $fn, ?string $uid, array $get, array $body, int $expect, string $label): array
{
    [$code, $env] = bn_quiet_session(static function () use ($fn, $uid, $get, $body) {
        return call_handler($fn, $uid, $get, $body);
    });
    $GLOBALS['__rd_mail_caught'] = ($GLOBALS['__rd_mail_caught'] ?? 0) + count($GLOBALS['__bn_outbox'] ?? []);
    if ($code !== $expect) {
        $why = is_array($env) ? (string) ($env['error'] ?? json_encode($env)) : 'no response';
        $exc = $GLOBALS['__bn_last_exception'] ?? null;
        throw new RuntimeException("{$label}: expected HTTP {$expect}, got {$code} ({$why})"
            . ($exc ? " [exception: {$exc}]" : ''));
    }
    return is_array($env) ? (array) ($env['data'] ?? []) : [];
}

/* -------------------------------------------------------------- delete plan */

/** Every base table of the test DB with its row count and engine. */
function rd_tables(PDO $pdo): array
{
    $rows = $pdo->query(
        "SELECT TABLE_NAME, ENGINE FROM information_schema.TABLES "
        . "WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE' ORDER BY TABLE_NAME"
    )->fetchAll();
    $out = [];
    foreach ($rows as $r) {
        $name = (string) $r['TABLE_NAME'];
        if (!preg_match('/^[A-Za-z0-9_]+$/', $name)) {
            rd_fail("unexpected table name '{$name}'.");
        }
        $out[$name] = [
            'engine' => (string) $r['ENGINE'],
            'count' => (int) $pdo->query('SELECT COUNT(*) FROM `' . $name . '`')->fetchColumn(),
        ];
    }
    return $out;
}

/**
 * Refuse unless every table except migrations is in RD_PLAN, every planned
 * column exists, and every table that holds rows is InnoDB (transactional).
 */
function rd_check_plan(PDO $pdo, array $tables): void
{
    foreach ($tables as $name => $info) {
        if (in_array($name, RD_KEEP_TABLES, true)) {
            continue;
        }
        if (!array_key_exists($name, RD_PLAN)) {
            rd_fail("table '{$name}' is not in the delete plan; add it to RD_PLAN first.");
        }
        if ($info['count'] > 0 && strcasecmp($info['engine'], 'InnoDB') !== 0) {
            rd_fail("table '{$name}' holds rows but is {$info['engine']}, not InnoDB (no transaction).");
        }
    }
    $cols = [];
    foreach ($pdo->query(
        'SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()'
    ) as $r) {
        $cols[(string) $r['TABLE_NAME']][(string) $r['COLUMN_NAME']] = true;
    }
    foreach (RD_PLAN as $table => $preds) {
        if (!isset($tables[$table])) {
            continue; // planned but absent in this schema: nothing to delete
        }
        foreach ($preds as [$col]) {
            if (empty($cols[$table][$col])) {
                rd_fail("planned column {$table}.{$col} does not exist; fix RD_PLAN.");
            }
        }
    }
}

/** A column of every row of a query, as strings. */
function rd_col(PDO $pdo, string $sql, array $params = []): array
{
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return array_values(array_unique(array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN))));
}

/**
 * The id lists the deletes are scoped to. G and U are every group and user,
 * or exactly $groups / $users when given (the rehearsal's own rows).
 */
function rd_ids(PDO $pdo, ?array $groups = null, ?array $users = null): array
{
    $ids = [];
    $ids['G'] = $groups === null ? rd_col($pdo, 'SELECT groupId FROM `groups`') : array_values(array_map('strval', $groups));
    $ids['U'] = $users === null ? rd_col($pdo, 'SELECT uid FROM users') : array_values(array_map('strval', $users));
    $sub = static function (string $sql, array $parts) use ($pdo, &$ids): array {
        $params = [];
        $or = [];
        foreach ($parts as [$col, $key]) {
            if (($c = bn_in($col, $ids[$key], 'x' . $key . count($or), $params)) !== null) {
                $or[] = $c;
            }
        }
        return $or === [] ? [] : rd_col($pdo, $sql . ' WHERE ' . implode(' OR ', $or), $params);
    };
    $ids['L'] = $sub('SELECT loanId FROM loans', [['groupId', 'G'], ['borrowerId', 'U']]);
    $ids['P'] = $sub('SELECT paymentId FROM payments', [['groupId', 'G'], ['uid', 'U']]);
    $ids['C'] = $sub('SELECT codeId FROM invitation_codes', [['groupId', 'G'], ['createdBy', 'U']]);
    $ids['M'] = $sub('SELECT messageId FROM messages', [['groupId', 'G'], ['createdBy', 'U']]);
    // Orphaned schedule rows: only in the full wipe, never in a scoped cleanup.
    $ids['O'] = ($groups === null && $users === null)
        ? rd_col($pdo, 'SELECT DISTINCT s.loanId FROM loan_repayment_schedule s '
            . 'LEFT JOIN loans l ON l.loanId = s.loanId WHERE l.loanId IS NULL')
        : [];
    return $ids;
}

/** "(a IN (...) OR b IN (...))" for one table, or null when every list is empty. */
function rd_where(string $table, array $ids, array &$params): ?string
{
    $or = [];
    foreach (RD_PLAN[$table] as $i => [$col, $key]) {
        if (($c = bn_in('`' . $col . '`', $ids[$key], 'p' . $i . $key, $params)) !== null) {
            $or[] = $c;
        }
    }
    return $or === [] ? null : '(' . implode(' OR ', $or) . ')';
}

/** Rows the plan's WHERE matches in $table. */
function rd_matched(PDO $pdo, string $table, array $ids): int
{
    $params = [];
    $where = rd_where($table, $ids, $params);
    if ($where === null) {
        return 0;
    }
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM `' . $table . '` WHERE ' . $where);
    $stmt->execute($params);
    return (int) $stmt->fetchColumn();
}

/**
 * Print the plan: per table, rows now, rows the WHERE matches, engine. Returns
 * true when every row of every non-kept table is covered.
 */
function rd_print_plan(PDO $pdo, array $tables, array $ids): bool
{
    rd_out(sprintf('  %-26s %8s %8s  %s', 'table (delete order)', 'rows', 'matched', 'engine'));
    $ok = true;
    foreach (array_keys(RD_PLAN) as $table) {
        if (!isset($tables[$table])) {
            rd_out(sprintf('  %-26s %8s %8s  %s', $table, '-', '-', 'absent'));
            continue;
        }
        $matched = rd_matched($pdo, $table, $ids);
        $flag = $matched === $tables[$table]['count'] ? '' : '  <-- NOT COVERED';
        if ($flag !== '') {
            $ok = false;
        }
        rd_out(sprintf('  %-26s %8d %8d  %s%s', $table, $tables[$table]['count'], $matched, $tables[$table]['engine'], $flag));
    }
    foreach (RD_KEEP_TABLES as $keep) {
        if (isset($tables[$keep])) {
            rd_out(sprintf('  %-26s %8d %8s  %s', $keep, $tables[$keep]['count'], 'KEPT', $tables[$keep]['engine']));
        }
    }
    rd_out(sprintf('  ids: %d groups, %d users, %d loans, %d payments, %d codes, %d messages, %d orphaned schedule loan ids',
        count($ids['G']), count($ids['U']), count($ids['L']), count($ids['P']), count($ids['C']), count($ids['M']), count($ids['O'])));
    return $ok;
}

/**
 * Table counts, id lists and the plan print from ONE consistent read
 * snapshot, so rows another session adds or removes meanwhile cannot show up
 * as false "NOT COVERED" lines. Returns [tables, ids, covered].
 */
function rd_snapshot_plan(PDO $pdo): array
{
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    $pdo->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY');
    try {
        $tables = rd_tables($pdo);
        rd_check_plan($pdo, $tables);
        $ids = rd_ids($pdo);
        $covered = rd_print_plan($pdo, $tables, $ids);
        $pdo->exec('COMMIT');
    } catch (Throwable $e) {
        $pdo->exec('ROLLBACK');
        throw $e;
    }
    return [$tables, $ids, $covered];
}

/**
 * Rehearsal cleanup: delete exactly the rehearsal's own group and users (and
 * the rows under them), with the same plan and order as the wipe, in one
 * transaction. Refuses unless every group is a '[TEST] ' group and every user
 * an @example.invalid address. Does not touch tests/.ledger.json (another
 * session may be using it).
 */
function rd_delete_scoped(PDO $pdo, array $groups, array $users): int
{
    $params = [];
    $checks = [];
    if (($c = bn_in('groupId', $groups, 'sg', $params)) !== null) {
        $checks[] = "SELECT COUNT(*) FROM `groups` WHERE {$c} AND groupName NOT LIKE '[TEST] %'";
    }
    $uParams = [];
    if (($c = bn_in('uid', $users, 'su', $uParams)) !== null) {
        $checks[] = "SELECT COUNT(*) FROM users WHERE {$c} AND email NOT LIKE '%@example.invalid'";
    }
    foreach ($checks as $i => $sql) {
        $stmt = $pdo->prepare($sql);
        $stmt->execute(strpos($sql, '`groups`') !== false ? $params : $uParams);
        if ((int) $stmt->fetchColumn() !== 0) {
            throw new RuntimeException('rehearsal cleanup refused: a row is not a [TEST] group / @example.invalid user');
        }
    }
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    $pdo->beginTransaction();
    try {
        $ids = rd_ids($pdo, $groups, $users);
        $total = 0;
        foreach (array_keys(RD_PLAN) as $table) {
            $p = [];
            $where = rd_where($table, $ids, $p);
            if ($where === null) {
                continue;
            }
            $stmt = $pdo->prepare('DELETE FROM `' . $table . '` WHERE ' . $where);
            $stmt->execute($p);
            $total += $stmt->rowCount();
        }
        foreach (['groups' => 'G', 'users' => 'U'] as $table => $key) {
            if (rd_matched($pdo, $table, $ids) !== 0) {
                throw new RuntimeException("rehearsal rows left in {$table}");
            }
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
    return $total;
}

/* ------------------------------------------------------------------- backup */

function rd_backup_dir(): string
{
    $dir = dirname(BN_TEST_ROOT) . DIRECTORY_SEPARATOR . '_env-backups';
    $real = realpath($dir);
    $root = realpath(BN_TEST_ROOT);
    if ($real === false || !is_dir($real) || !is_writable($real)) {
        rd_fail('backup folder ' . $dir . ' is missing or not writable.');
    }
    if ($root !== false && stripos($real . DIRECTORY_SEPARATOR, $root . DIRECTORY_SEPARATOR) === 0) {
        rd_fail('backup folder is inside the repo; refusing.');
    }
    return $real;
}

/** A JSON-safe value: non-UTF-8 bytes are kept as base64. */
function rd_json_value($v)
{
    if (is_string($v) && !mb_check_encoding($v, 'UTF-8')) {
        return ['__base64' => base64_encode($v)];
    }
    return $v;
}

/**
 * Every row of every non-empty table except migrations. $locking = a
 * locking read (inside the --execute transaction): the rows cannot change
 * or gain neighbours until commit.
 */
function rd_read_all(PDO $pdo, array $tables, bool $locking): array
{
    $data = [];
    foreach ($tables as $name => $info) {
        if (in_array($name, RD_KEEP_TABLES, true)) {
            continue;
        }
        $rows = $pdo->query('SELECT * FROM `' . $name . '`' . ($locking ? ' LOCK IN SHARE MODE' : ''))
            ->fetchAll(PDO::FETCH_ASSOC);
        if ($rows === []) {
            continue;
        }
        foreach ($rows as &$row) {
            $row = array_map('rd_json_value', $row);
        }
        unset($row);
        $data[$name] = $rows;
    }
    return $data;
}

/** Write the backup and read it back; returns the path. */
function rd_write_backup(array $data, string $mode): string
{
    $path = rd_backup_dir() . DIRECTORY_SEPARATOR . 'bank-nkhonde-db-backup-' . date('Ymd-His') . '.json';
    $counts = array_map('count', $data);
    $doc = [
        'meta' => [
            'database' => BN_TEST_DB_NAME,
            'takenAt' => date('c'),
            'mode' => $mode,
            'tool' => 'tools/reset_demo_data.php',
            'note' => 'Holds people\'s data. Never copy into the repo.',
            'counts' => $counts,
        ],
        'tables' => $data,
    ];
    $json = json_encode($doc, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    if (file_exists($path)) {
        rd_fail('backup file already exists: ' . $path);
    }
    if (file_put_contents($path, $json, LOCK_EX) !== strlen($json)) {
        rd_fail('could not write the backup file ' . $path);
    }
    $check = json_decode((string) file_get_contents($path), true);
    if (!is_array($check) || array_map('count', $check['tables'] ?? []) !== $counts) {
        rd_fail('the backup file did not read back intact: ' . $path);
    }
    return $path;
}

/* -------------------------------------------------------------------- wipe */

/**
 * --execute: one transaction. Locking read of every row, backup, scoped
 * deletes, then commit only if each table lost exactly its backed-up rows and
 * everything except migrations is empty.
 */
function rd_wipe(PDO $pdo, array $tables): array
{
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    $pdo->beginTransaction();
    try {
        $data = rd_read_all($pdo, $tables, true);
        $backupPath = rd_write_backup($data, 'execute');
        rd_out('  backup written: ' . $backupPath);

        $ids = rd_ids($pdo);
        $deleted = [];
        foreach (array_keys(RD_PLAN) as $table) {
            if (!isset($tables[$table])) {
                continue;
            }
            $params = [];
            $where = rd_where($table, $ids, $params);
            if ($where === null) {
                $deleted[$table] = 0;
                continue;
            }
            $stmt = $pdo->prepare('DELETE FROM `' . $table . '` WHERE ' . $where);
            $stmt->execute($params);
            $deleted[$table] = $stmt->rowCount();
        }

        $problems = [];
        foreach ($tables as $name => $info) {
            if (in_array($name, RD_KEEP_TABLES, true)) {
                continue;
            }
            $backedUp = count($data[$name] ?? []);
            if (($deleted[$name] ?? 0) !== $backedUp) {
                $problems[] = "{$name}: deleted " . ($deleted[$name] ?? 0) . ", backed up {$backedUp}";
            }
            $left = (int) $pdo->query('SELECT COUNT(*) FROM `' . $name . '`')->fetchColumn();
            if ($left !== 0) {
                $problems[] = "{$name}: {$left} rows left";
            }
        }
        if ($problems !== []) {
            throw new RuntimeException('delete check failed: ' . implode('; ', $problems));
        }

        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        rd_fail('wipe rolled back, nothing deleted: ' . $e->getMessage());
    }
    return ['deleted' => $deleted, 'backup' => $backupPath];
}

/* ---------------------------------------------------------------- the demo */

/** The Money Masters preset payload, read from the real JS module with node. */
function rd_preset(): array
{
    $path = realpath(BN_TEST_ROOT . '/scripts/rule_presets.js');
    if ($path === false) {
        throw new RuntimeException('scripts/rule_presets.js not found');
    }
    $parts = explode('/', str_replace('\\', '/', $path));
    $first = array_shift($parts);
    $url = 'file:///' . $first . '/' . implode('/', array_map('rawurlencode', $parts));
    $js = "import(process.argv[1]).then((m) => { process.stdout.write(JSON.stringify({"
        . "rules: m.presetRulesPayload('money_masters'), group: m.PRESETS.money_masters.groupFields})); })"
        . ".catch((e) => { process.stderr.write(String(e && e.stack || e)); process.exit(1); });";
    $proc = proc_open(['node', '-e', $js, $url], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($proc)) {
        throw new RuntimeException('could not start node to read the preset');
    }
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    if (proc_close($proc) !== 0 || !is_string($out) || $out === '') {
        throw new RuntimeException('node could not read the preset: ' . trim((string) $err));
    }
    $decoded = json_decode($out, true);
    if (!is_array($decoded) || !is_array($decoded['rules'] ?? null)) {
        throw new RuntimeException('the preset payload is not JSON');
    }
    return $decoded;
}

/**
 * The demo's edits on top of the preset (the wizard's {...preset, ...edits}).
 * The preset has no monthly contribution or service fee and no contribution
 * penalty; the demo needs all three, and a cycle that started 2026-06-01.
 */
function rd_rule_edits(): array
{
    return [
        'seedMoneyDueDate' => '2026-06-05',
        'cycleDurationStartDate' => RD_CYCLE_START,
        'cycleDurationEndDate' => '2027-04-10',
        'monthlyContributionRequired' => true,
        'monthlyContributionAmount' => '50000.00',
        'monthlyContributionDayOfMonth' => 5,
        'serviceFeeRequired' => true,
        'serviceFeeAmount' => '20000.00',
        'contributionPenaltyEnabled' => true,
        'contributionPenaltyType' => 'fixed',
        'contributionPenaltyPeriod' => 'month',
        'contributionPenaltyMonthlyAmount' => '5000.00',
        'contributionPenaltyGracePeriodDays' => 5,
    ];
}

/**
 * The contribution ledger, before the real-time steps. Each entry:
 * [who, type, month|null, amount, record day, outcome, method]
 *   outcome: approved | pending | rejected
 * Dates are the day the member paid; approval follows the same day.
 */
function rd_contribution_plan(): array
{
    $months = ['June' => '06', 'July' => '07', 'August' => '08', 'September' => '09',
        'October' => '10', 'November' => '11', 'December' => '12'];
    $plan = [];
    $people = array_merge(['admin'], array_keys(RD_MEMBERS));

    // Seed money (due 2026-06-05): all but Limbani; Tiyamike part only.
    foreach ($people as $who) {
        if ($who === 'limbani') {
            continue;
        }
        $plan[] = [$who, 'seed_money', null, $who === 'tiyamike' ? '600000.00' : '1000000.00', '2026-06-03', 'approved', 'bank_transfer'];
    }
    // Service fee: all but Kondwani and Limbani.
    foreach ($people as $who) {
        if (in_array($who, ['kondwani', 'limbani'], true)) {
            continue;
        }
        $plan[] = [$who, 'service_fee', null, '20000.00', '2026-06-04', 'approved', 'mobile_money'];
    }
    // Monthly contributions, paid on the 3rd (Dec on the 2nd).
    foreach ($people as $who) {
        foreach ($months as $month => $mm) {
            $day = '2026-' . $mm . ($month === 'December' ? '-01' : '-03');
            $amount = '50000.00';
            $outcome = 'approved';
            if ($who === 'thokozani' && $month === 'November') {
                $amount = '30000.00';                       // partial
            } elseif ($who === 'thokozani' && $month === 'December') {
                $outcome = 'pending';                       // approve in the UI
            } elseif ($who === 'mphatso' && $month === 'September') {
                continue;                                   // paid late, at the real time
            } elseif ($who === 'chisomo' && $month === 'October') {
                $amount = '25000.00';                       // partial
            } elseif ($who === 'chisomo' && $month === 'November') {
                $outcome = 'pending';                       // approve in the UI
            } elseif ($who === 'chisomo' && $month === 'December') {
                continue;                                   // not paid yet
            } elseif ($who === 'kondwani' && $month === 'December') {
                $outcome = 'rejected';                      // receipt did not match
            } elseif ($who === 'limbani' && $month === 'December') {
                continue;                                   // not paid yet
            }
            $plan[] = [$who, 'monthly_contribution', $month, $amount, $day, $outcome, 'mobile_money'];
        }
    }
    usort($plan, static function ($a, $b) {
        return strcmp($a[4], $b[4]);
    });
    return $plan;
}

/** Seed everything. $naming: groupName, emailFor(callable), rehearse(bool). */
function rd_seed(PDO $pdo, array $naming): array
{
    $emailFor = $naming['emailFor'];
    $adminPassword = rd_password();
    $memberPassword = rd_password('Demo-');

    $uids = [];
    $names = ['admin' => RD_ADMIN_NAME] + RD_MEMBERS;
    $preset = rd_preset();

    // 1. Accounts, through register. The SMTP settings are blank, so no
    //    confirmation token is issued and no mail is attempted.
    rd_clock('2026-05-20 09:00:00', function () use (&$uids, $names, $emailFor, $adminPassword, $memberPassword) {
        foreach ($names as $key => $name) {
            $data = rd_call('register', null, [], [
                'email' => $emailFor($key),
                'fullName' => $name,
                'password' => $key === 'admin' ? $adminPassword : $memberPassword,
            ], 201, "register {$key}");
            $uid = (string) ($data['uid'] ?? '');
            if ($uid === '') {
                throw new RuntimeException("register {$key}: no uid");
            }
            $GLOBALS['__rd_created']['U'][] = $uid;
            $uids[$key] = $uid;
        }
    });
    // Email proven (step 1 of 2): emailVerified only, so the create_group
    // gate passes even if mail were configured. The full confirm set
    // (passwordChangedAt included) is written after the last handler call,
    // since it ends every earlier session.
    rd_set_verified($pdo, $uids, false);
    rd_out('  accounts: ' . count($uids) . ' registered');

    // 2. The group, as the chair; then the preset rules with the demo's edits.
    $groupId = rd_clock('2026-05-20 10:00:00', function () use ($uids, $naming, $preset) {
        $g = rd_call('create_group', $uids['admin'], [], [
            'groupName' => $naming['groupName'],
            'description' => 'Demo group for trying the app: monthly savings, seed money and short loans.',
            'maxMembers' => (int) ($preset['group']['maxMembers'] ?? 30),
        ], 201, 'create_group');
        $groupId = (string) ($g['groupId'] ?? '');
        if ($groupId === '') {
            throw new RuntimeException('create_group: no groupId');
        }
        $GLOBALS['__rd_created']['G'][] = $groupId;
        $rules = array_merge($preset['rules'], rd_rule_edits(), ['groupId' => $groupId]);
        rd_call('update_rules', $uids['admin'], [], $rules, 200, 'update_rules (Money Masters + demo edits)');
        return $groupId;
    });
    $stored = payment_fetch_rules($pdo, $groupId);
    $expectMonths = ['June', 'July', 'August', 'September', 'October', 'November', 'December'];
    $cycleMonths = payment_cycle_months_to_date($stored, RD_YEAR);
    if ($cycleMonths !== $expectMonths) {
        throw new RuntimeException('cycle months for ' . RD_YEAR . ' are ' . implode(',', $cycleMonths) . ', expected Jun-Dec');
    }
    $readBack = rd_call('get_rules', $uids['admin'], ['groupId' => $groupId], [], 200, 'get_rules');
    rd_out('  group created; rules saved (seed ' . ($stored['seedMoneyAmount'] ?? '?')
        . ', monthly ' . ($stored['monthlyContributionAmount'] ?? '?')
        . ', fee ' . ($stored['serviceFeeAmount'] ?? '?')
        . ', late fine ' . ($stored['contributionPenaltyMonthlyAmount'] ?? '?') . '/month'
        . ', cycle ' . implode('-', [reset($cycleMonths), end($cycleMonths)]) . ')');
    unset($readBack);

    // 3. Members join, then the treasurer is appointed.
    rd_clock('2026-05-22 18:00:00', function () use ($uids, $groupId, $emailFor) {
        foreach (array_keys(RD_MEMBERS) as $key) {
            rd_call('add_member', $uids['admin'], [], ['groupId' => $groupId, 'email' => $emailFor($key)], 201, "add_member {$key}");
        }
        rd_call('change_member_role', $uids['admin'], [], [
            'groupId' => $groupId, 'uid' => $uids[RD_TREASURER], 'role' => 'treasurer',
        ], 200, 'change_member_role treasurer');
    });
    rd_out('  members: ' . count(RD_MEMBERS) . ' added, treasurer ' . RD_MEMBERS[RD_TREASURER]);

    // 4. Contributions, backdated. The member records it (mobile money / bank),
    //    the treasurer approves it (the chair approves the treasurer's own).
    $plan = rd_contribution_plan();
    $counts = ['approved' => 0, 'pending' => 0, 'rejected' => 0];
    $paymentIds = [];
    foreach ($plan as $i => [$who, $type, $month, $amount, $day, $outcome, $method]) {
        $at = $day . ' ' . sprintf('%02d:%02d:00', 8 + intdiv($i % 40, 4), ($i % 4) * 15);
        $label = "{$who} {$type} " . ($month ?? '');
        $paymentIds[] = rd_clock($at, function () use ($uids, $groupId, $who, $type, $month, $amount, $method, $label) {
            $body = ['groupId' => $groupId, 'paymentType' => $type, 'paymentMethod' => $method,
                'amount' => $amount, 'year' => RD_YEAR];
            if ($month !== null) {
                $body['month'] = $month;
            }
            $p = rd_call('record_payment', $uids[$who], [], $body, 201, 'record ' . $label);
            return (string) $p['payment']['paymentId'];
        });
        $approver = $who === RD_TREASURER ? $uids['admin'] : $uids[RD_TREASURER];
        $pid = end($paymentIds);
        if ($outcome === 'approved') {
            rd_clock($day . ' 19:00:00', function () use ($approver, $pid, $who, $type) {
                rd_call('approve_payment', $approver, [], ['paymentId' => $pid], 200, "approve {$who} {$type}");
            });
        } elseif ($outcome === 'rejected') {
            rd_clock($day . ' 19:00:00', function () use ($approver, $pid, $who) {
                rd_call('reject_payment', $approver, [], ['paymentId' => $pid,
                    'rejectionReason' => 'The mobile money reference does not match any transfer we received.'],
                    200, "reject {$who}");
            });
        }
        $counts[$outcome]++;
    }
    rd_out(sprintf('  contributions: %d recorded (%d approved, %d pending, %d rejected), Jun-Dec %d',
        count($plan), $counts['approved'], $counts['pending'], $counts['rejected'], RD_YEAR));

    // 5. REAL TIME from here: the penalty engine and loan schedules use PHP's clock.
    //    Mphatso pays September late, with the fine the engine charges today.
    $rules = payment_fetch_rules($pdo, $groupId);
    $feeMinor = payment_rule_amount_minor($rules, 'monthly_contribution');
    $penalty = compute_contribution_penalty(
        $rules,
        payment_penalty_due_date($rules, 'monthly_contribution', 'September', RD_YEAR),
        $feeMinor,
        $feeMinor,
        null
    );
    $penaltyMinor = rd_minor($penalty['amountOutstanding']);
    $late = ['groupId' => $groupId, 'targetUid' => $uids['mphatso'], 'paymentType' => 'monthly_contribution',
        'month' => 'September', 'year' => RD_YEAR, 'paymentMethod' => 'cash', 'amount' => '50000.00',
        'notes' => 'Paid late in cash at the meeting, with the late fine.'];
    if ($penaltyMinor > 0) {
        $late['penaltyAmount'] = money_from_minor($penaltyMinor);
    }
    $lp = rd_call('record_payment', $uids[RD_TREASURER], [], $late, 201, 'record late September (mphatso)');
    $ap = rd_call('approve_payment', $uids['admin'], [], ['paymentId' => (string) $lp['payment']['paymentId']], 200, 'approve late September');
    rd_out('  late payment: September for ' . RD_MEMBERS['mphatso'] . ', fine settled '
        . rd_mwk(rd_minor($ap['penaltySettled'] ?? '0.00')) . ' (' . $penalty['periodsCharged'] . ' month(s) late)');
    if ($penaltyMinor <= 0) {
        rd_out('  NOTE: the engine charged no fine today for September; the late payment carries none.');
    }

    // 6. Loans, at the real time. One fully repaid, one active with 2 repayments.
    $loans = [];
    $loans['repaid'] = rd_seed_loan($uids, $groupId, 'kondwani', '300000', 2, 'School fees for the new term',
        'Bicycle', 'Chisomo Tembo', 1);
    $loans['active'] = rd_seed_loan($uids, $groupId, 'mphatso', '600000', 3, 'Stock for the grocery shop',
        'Fridge and shop shelving', 'Chikondi Banda', 2);
    // Pay off the first loan in full: the figure comes from loan_balance.
    $bal = rd_call('loan_balance', $uids['kondwani'], ['loanId' => $loans['repaid']], [], 200, 'loan_balance repaid loan');
    if (rd_minor($bal['penalty']['amountOutstanding'] ?? '0.00') !== 0 || rd_minor($bal['rollover']['amountOutstanding'] ?? '0.00') !== 0) {
        throw new RuntimeException('the repaid loan shows a penalty or rollover; refusing to guess the pay-off');
    }
    rd_repay($uids, $loans['repaid'], 'kondwani', money_from_minor(rd_minor($bal['loan']['remainingBalance'])), 'pay-off');
    rd_out('  loans: ' . RD_MEMBERS['kondwani'] . ' 300,000 (repaid in full), '
        . RD_MEMBERS['mphatso'] . ' 600,000 (active, 2 repayments)');

    // 7. Paid for 12 months from today, so the demo never drops to read-only.
    $sub = rd_activate_paid($pdo, $groupId);
    rd_out('  subscription: ' . $sub['state'] . ' until ' . $sub['paidUntil'] . ' (status ' . $sub['subscriptionStatus'] . ')');

    return [
        'groupId' => $groupId,
        'uids' => $uids,
        'names' => $names,
        'plan' => $plan,
        'lateUid' => $uids['mphatso'],
        'lateMinor' => rd_minor('50000.00'),
        'loans' => $loans,
        'adminPassword' => $adminPassword,
        'memberPassword' => $memberPassword,
    ];
}

/**
 * Mark the group paid until today + 12 months: the exact write
 * platform_set_subscription (api/handlers/platform.php) makes for
 * {paidUntil: Y-m-d, subscriptionStatus: 'auto'} (an explicit date, status
 * 'auto', updatedAt = NOW(), under a FOR UPDATE lock). It is not called as a
 * handler because the demo admin is deliberately not a platform admin.
 */
function rd_activate_paid(PDO $pdo, string $groupId): array
{
    $paidUntil = (new DateTimeImmutable('today'))->modify('+12 months')->format('Y-m-d');
    $pdo->beginTransaction();
    try {
        $lock = $pdo->prepare('SELECT groupId, paidUntil FROM `groups` WHERE groupId = :groupId LIMIT 1 FOR UPDATE');
        $lock->execute([':groupId' => $groupId]);
        if ($lock->fetch() === false) {
            throw new RuntimeException('subscription: group not found');
        }
        $lock->closeCursor();
        $upd = $pdo->prepare(
            'UPDATE `groups` SET paidUntil = :paidUntil, subscriptionStatus = :subscriptionStatus, updatedAt = NOW() '
            . 'WHERE groupId = :groupId'
        );
        $upd->execute([':paidUntil' => $paidUntil, ':subscriptionStatus' => 'auto', ':groupId' => $groupId]);
        if ($upd->rowCount() !== 1) {
            throw new RuntimeException('subscription update touched ' . $upd->rowCount() . ' rows');
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
    $row = bn_row('SELECT subscriptionStatus, trialEndsAt, paidUntil FROM `groups` WHERE groupId = :g', [':g' => $groupId]);
    $state = group_subscription_state($row, subscription_today());
    return ['state' => $state['state'], 'daysLeft' => $state['daysLeft'],
        'paidUntil' => substr((string) $row['paidUntil'], 0, 10), 'subscriptionStatus' => (string) $row['subscriptionStatus']];
}

/** request_loan (borrower) + approve_loan (chair) + $repayments monthly repayments. */
function rd_seed_loan(array $uids, string $groupId, string $who, string $principal, int $months, string $purpose,
                      string $collateral, string $guarantor, int $repayments): string
{
    $l = rd_call('request_loan', $uids[$who], [], [
        'groupId' => $groupId,
        'principalAmount' => $principal,
        'repaymentPeriod' => $months,
        'purpose' => $purpose,
        'collateral' => $collateral,
        'guarantorName' => $guarantor,
        'guarantorPhone' => '0999000000',
        'guarantorRelationship' => 'Fellow group member',
    ], 201, "request_loan {$who}");
    $loanId = (string) $l['loan']['loanId'];
    $a = rd_call('approve_loan', $uids['admin'], [], ['loanId' => $loanId], 200, "approve_loan {$who}");
    $schedule = $a['schedule'] ?? [];
    if (count($schedule) <= $repayments) {
        throw new RuntimeException("approve_loan {$who}: schedule has " . count($schedule) . " rows, need more than {$repayments}");
    }
    for ($i = 0; $i < $repayments; $i++) {
        rd_repay($uids, $loanId, $who, (string) $schedule[$i]['totalDue'], 'instalment ' . ($i + 1));
    }
    return $loanId;
}

/** record_repayment (borrower) + approve_repayment (treasurer). */
function rd_repay(array $uids, string $loanId, string $who, string $amount, string $label): void
{
    $r = rd_call('record_repayment', $uids[$who], [], ['loanId' => $loanId, 'amount' => $amount,
        'paymentMethod' => 'mobile_money'], 201, "record_repayment {$who} {$label}");
    rd_call('approve_repayment', $uids[RD_TREASURER], [], ['paymentId' => (string) $r['payment']['paymentId']],
        200, "approve_repayment {$who} {$label}");
}

/**
 * Email confirmation, scoped to this run's uids. $full = the whole set
 * email_verify_confirm writes (passwordChangedAt ends earlier sessions, so it
 * runs after the last handler call).
 */
function rd_set_verified(PDO $pdo, array $uids, bool $full): void
{
    $params = [];
    $in = bn_in('uid', array_values($uids), 'v', $params);
    $sql = $full
        ? 'UPDATE users SET emailVerified = 1, emailVerifyTokenHash = NULL, emailVerifyExpiresAt = NULL, '
            . 'passwordChangedAt = NOW(), updatedAt = NOW() WHERE ' . $in
        : 'UPDATE users SET emailVerified = 1 WHERE ' . $in;
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    if ($stmt->rowCount() > count($uids)) {
        throw new LogicException('email confirmation touched more rows than this run created');
    }
}

/* -------------------------------------------------------------- self-check */

/**
 * Three-way money check per member: the seed plan, the raw payments rows
 * (approved/completed, minor units) and my_obligations (year 2026). Then the
 * group figures against accounting summary and the harness's money oracle,
 * and each loan's balance against its schedule.
 */
function rd_self_check(PDO $pdo, array $seed): array
{
    $g = $seed['groupId'];
    $admin = $seed['uids']['admin'];
    $failures = [];

    $expected = array_fill_keys(array_keys($seed['uids']), 0);
    foreach ($seed['plan'] as [$who, , , $amount, , $outcome]) {
        if ($outcome === 'approved') {
            $expected[$who] += rd_minor($amount);
        }
    }
    $expected['mphatso'] += $seed['lateMinor'];

    rd_out(sprintf('  %-20s %-12s %14s %14s %14s %12s', 'member', 'role', 'paid (plan)', 'paid (rows)', 'contributed', 'arrears'));
    $groupRows = 0;
    foreach ($seed['uids'] as $key => $uid) {
        $rows = bn_rows("SELECT amountPaid FROM payments WHERE groupId = :g AND uid = :u AND year = :y "
            . "AND approvalStatus IN ('approved','completed')", [':g' => $g, ':u' => $uid, ':y' => RD_YEAR]);
        $raw = bn_sum_rows_minor($rows, 'amountPaid');
        $groupRows += $raw;
        $ob = rd_call('my_obligations', $admin, ['groupId' => $g, 'uid' => $uid, 'year' => (string) RD_YEAR], [], 200, "my_obligations {$key}");
        $contributed = rd_minor($ob['summary']['contributed']);
        $role = (string) (bn_row('SELECT role FROM members WHERE groupId = :g AND uid = :u', [':g' => $g, ':u' => $uid])['role'] ?? '?');
        rd_out(sprintf('  %-20s %-12s %14s %14s %14s %12s', $seed['names'][$key], $role, rd_mwk($expected[$key]),
            rd_mwk($raw), rd_mwk($contributed), rd_mwk(rd_minor($ob['summary']['arrears']))));
        if ($expected[$key] !== $raw || $raw !== $contributed) {
            $failures[] = "{$key}: plan " . rd_mwk($expected[$key]) . ', rows ' . rd_mwk($raw) . ', my_obligations ' . rd_mwk($contributed);
        }
    }

    $acc = rd_call('group_accounting_summary', $admin, ['groupId' => $g], [], 200, 'group_accounting_summary');
    $oracle = bn_money_oracle($g);
    rd_out('  group: contributed ' . rd_mwk(rd_minor($acc['totalContributed'])) . ' (rows ' . rd_mwk($groupRows) . ')'
        . ', lent ' . rd_mwk(rd_minor($acc['totalDisbursed']))
        . ', loan repayments ' . rd_mwk(rd_minor($acc['loanRepaymentsReceived']))
        . ', interest ' . rd_mwk(rd_minor($acc['interestEarned']))
        . ', fines collected ' . rd_mwk(rd_minor($acc['penaltiesCollected']))
        . ', fines outstanding ' . rd_mwk(rd_minor($acc['penaltiesOutstanding'])) . ' (changes daily)'
        . ', cash ' . rd_mwk(rd_minor($acc['cashPosition'])) . ' (oracle ' . rd_mwk($oracle['cash']) . ')');
    if (rd_minor($acc['totalContributed']) !== $groupRows) {
        $failures[] = 'accounting totalContributed ' . $acc['totalContributed'] . ' != rows ' . money_from_minor($groupRows);
    }
    if (rd_minor($acc['cashPosition']) !== $oracle['cash']) {
        $failures[] = 'accounting cashPosition ' . $acc['cashPosition'] . ' != oracle ' . money_from_minor($oracle['cash']);
    }

    foreach ($seed['loans'] as $kind => $loanId) {
        $loan = bn_row('SELECT status, remainingBalance, approvedAmount FROM loans WHERE loanId = :l', [':l' => $loanId]);
        $sched = bn_sum_rows_minor(bn_rows('SELECT balance FROM loan_repayment_schedule WHERE loanId = :l', [':l' => $loanId]), 'balance');
        $repaid = count(bn_rows("SELECT paymentId FROM loan_payments WHERE loanId = :l AND status = 'approved'", [':l' => $loanId]));
        rd_out("  loan {$kind}: status {$loan['status']}, remaining " . rd_mwk(rd_minor($loan['remainingBalance']))
            . ' (schedule ' . rd_mwk($sched) . "), {$repaid} approved repayments");
        if (rd_minor($loan['remainingBalance']) !== $sched) {
            $failures[] = "loan {$kind}: remainingBalance != schedule balance";
        }
        $wantStatus = $kind === 'repaid' ? 'completed' : 'approved';
        if ((string) $loan['status'] !== $wantStatus || $repaid !== 2) {
            $failures[] = "loan {$kind}: status {$loan['status']} with {$repaid} repayments, expected {$wantStatus} with 2";
        }
    }

    $grp = bn_row('SELECT subscriptionStatus, trialEndsAt, paidUntil FROM `groups` WHERE groupId = :g', [':g' => $g]);
    $subState = group_subscription_state($grp, subscription_today());
    $wantPaid = (new DateTimeImmutable('today'))->modify('+12 months')->format('Y-m-d');
    $writable = group_is_writable($pdo, $g);
    rd_out('  subscription: state ' . $subState['state'] . ', paidUntil ' . substr((string) $grp['paidUntil'], 0, 10)
        . ', ' . $subState['daysLeft'] . ' days left, group_is_writable ' . ($writable ? 'true' : 'false'));
    if ($subState['state'] !== 'active' || substr((string) $grp['paidUntil'], 0, 10) !== $wantPaid || !$writable
        || (string) $grp['subscriptionStatus'] !== 'auto') {
        $failures[] = "subscription: expected active/auto until {$wantPaid} and writable";
    }

    $status = [];
    foreach (bn_rows('SELECT approvalStatus, COUNT(*) AS n FROM payments WHERE groupId = :g GROUP BY approvalStatus', [':g' => $g]) as $r) {
        $status[(string) $r['approvalStatus']] = (int) $r['n'];
    }
    rd_out('  payment rows by status: ' . json_encode($status));
    if (($status['pending'] ?? 0) !== 2 || ($status['rejected'] ?? 0) !== 1) {
        $failures[] = 'expected 2 pending and 1 rejected payment rows';
    }
    return $failures;
}

/* --------------------------------------------------------------------- main */

$args = array_slice($argv, 1);
foreach ($args as $a) {
    if (!in_array($a, ['--execute', '--rehearse'], true)) {
        rd_fail("unknown option {$a}. Use no option (dry run), --execute or --rehearse.");
    }
}
$mode = in_array('--execute', $args, true) ? 'execute' : (in_array('--rehearse', $args, true) ? 'rehearse' : 'dry-run');
if (count(array_unique($args)) > 1) {
    rd_fail('choose one of --execute or --rehearse.');
}

rd_out('reset_demo_data: mode ' . strtoupper($mode));
rd_mail_off();
$pdo = bn_db_guard();                         // exits 2 unless this is the test DB
rd_out('DB guard: passed (' . (string) $pdo->query('SELECT DATABASE()')->fetchColumn() . ')');
rd_out('mail: SMTP blanked for this process, send_mail is the in-memory test double');

if ($mode === 'dry-run') {
    rd_out('');
    rd_out('DELETE PLAN (nothing is deleted in a dry run; one consistent snapshot)');
    [$tables, $ids, $covered] = rd_snapshot_plan($pdo);
    $path = rd_write_backup(rd_read_all($pdo, $tables, false), 'dry-run');
    rd_out('  backup written: ' . $path);
    rd_out('');
    rd_out('SEED PLAN (--execute)');
    rd_out('  admin ' . RD_ADMIN_EMAIL . ' "' . RD_ADMIN_NAME . '", chair of "' . RD_GROUP_NAME . '", not a platform admin');
    rd_out('  members: ' . implode(', ', RD_MEMBERS) . ' (treasurer ' . RD_MEMBERS[RD_TREASURER] . ')');
    rd_out('  rules: Money Masters preset + monthly 50,000, service fee 20,000, late fine 5,000/month after 5 days, cycle from ' . RD_CYCLE_START);
    $plan = rd_contribution_plan();
    $by = [];
    foreach ($plan as $p) {
        $by[$p[5]] = ($by[$p[5]] ?? 0) + 1;
    }
    rd_out('  contributions: ' . count($plan) . ' backdated rows ' . json_encode($by) . ' + 1 late payment with its fine');
    rd_out('  loans: 300,000 repaid in full (2 repayments), 600,000 active (2 repayments)');
    rd_out('');
    if (!$covered) {
        rd_out('RESULT: some rows are NOT COVERED by the plan; --execute would refuse. Fix RD_PLAN.');
        exit(1);
    }
    rd_out('RESULT: dry run OK. Run with --execute to back up, delete and seed.');
    exit(0);
}

rd_take_run_lock();
rd_require_run_day();

if ($mode === 'execute') {
    rd_out('');
    rd_out('WIPE');
    [, , $covered] = rd_snapshot_plan($pdo);
    if (!$covered) {
        rd_fail('some rows are not covered by the delete plan; nothing deleted.');
    }
    $tables = rd_tables($pdo);
    $wipe = rd_wipe($pdo, $tables);
    rd_out('  deleted and committed: ' . array_sum($wipe['deleted']) . ' rows ' . json_encode(array_filter($wipe['deleted'])));
    $naming = [
        'rehearse' => false,
        'groupName' => RD_GROUP_NAME,
        'emailFor' => static function (string $key): string {
            return $key === 'admin' ? RD_ADMIN_EMAIL : 'demo.' . $key . '@example.invalid';
        },
    ];
} else {
    rd_check_plan($pdo, rd_tables($pdo));
    $tag = bin2hex(random_bytes(3));
    $naming = [
        'rehearse' => true,
        'groupName' => '[TEST] ' . RD_GROUP_NAME . ' (rehearsal)',
        'emailFor' => static function (string $key) use ($tag): string {
            return 'rehearsal.' . $key . '.' . $tag . '@example.invalid';
        },
    ];
}

rd_out('');
rd_out('SEED');
$seed = null;
$failures = [];
try {
    $seed = rd_seed($pdo, $naming);
    rd_out('');
    rd_out('SELF-CHECK');
    $failures = rd_self_check($pdo, $seed);
    rd_set_verified($pdo, $seed['uids'], true);
    $adminRow = bn_row('SELECT emailVerified, isPlatformAdmin FROM users WHERE uid = :u', [':u' => $seed['uids']['admin']]);
    if ((int) $adminRow['emailVerified'] !== 1 || (int) $adminRow['isPlatformAdmin'] !== 0) {
        $failures[] = 'admin account: emailVerified ' . $adminRow['emailVerified'] . ', isPlatformAdmin ' . $adminRow['isPlatformAdmin'];
    }
    rd_out('  mail: ' . (int) ($GLOBALS['__rd_mail_caught'] ?? 0) . ' message(s) caught by the test double, 0 sent');
} catch (Throwable $e) {
    $failures[] = 'seeding stopped: ' . $e->getMessage();
} finally {
    $pdo->exec('SET timestamp = DEFAULT');
    if ($mode === 'rehearse') {
        try {
            $created = $GLOBALS['__rd_created'] ?? ['G' => [], 'U' => []];
            $removed = rd_delete_scoped($pdo, $created['G'] ?? [], $created['U'] ?? []);
            rd_out('  rehearsal removed: ' . $removed . ' rows (its own group and users only)');
        } catch (Throwable $e) {
            $failures[] = 'rehearsal cleanup failed; the [TEST] rehearsal rows remain (the --execute wipe removes them): ' . $e->getMessage();
        }
    }
}

rd_out('');
if ($failures !== []) {
    rd_out('RESULT: FAILED');
    foreach ($failures as $f) {
        rd_out('  - ' . $f);
    }
    if ($mode === 'execute') {
        rd_out('  The old data is deleted and backed up in ' . $wipe['backup'] . '.');
        rd_out('  Re-running --execute wipes the partial demo data and seeds again.');
    }
    exit(1);
}

if ($mode === 'rehearse') {
    rd_out('RESULT: rehearsal passed and was removed. Passwords of a rehearsal are not shown.');
    exit(0);
}

rd_out('RESULT: demo data ready. Shown ONCE, not stored anywhere:');
rd_out('  admin   ' . RD_ADMIN_EMAIL . '   password: ' . $seed['adminPassword']);
rd_out('  members (all share one password: ' . $seed['memberPassword'] . ')');
foreach (array_keys(RD_MEMBERS) as $key) {
    rd_out('    ' . str_pad(RD_MEMBERS[$key], 20) . ' demo.' . $key . '@example.invalid'
        . ($key === RD_TREASURER ? '  (treasurer)' : ''));
}
exit(0);
