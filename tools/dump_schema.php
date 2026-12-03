<?php
/**
 * Schema-only launch snapshot (LAUNCH_PLAN P5-1, owner-approved 2026-12-03).
 *
 * Usage (CLI only, TEST DB only, READ-ONLY):
 *   php tools/dump_schema.php        writes database/schema.sql
 *
 * Reads SHOW CREATE TABLE / SHOW CREATE VIEW from the declared test DB inside a
 * READ ONLY transaction and writes a file to load into an EMPTY production DB:
 *   - no data rows at all, no destructive statement, plain CREATE (a non-empty
 *     target fails loudly instead of being merged into)
 *   - AUTO_INCREMENT=N table options stripped (the column attribute stays)
 *   - DEFINER clauses stripped from views
 *   - users.rawPassword omitted, with any key naming it (owner Q2: "drop from prod")
 * The file is checked before it is written; any check failing = exit 1, no file.
 * Reverse: none needed (it only writes database/schema.sql; regenerate to undo).
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only\n");
}

const EXPECTED_DB = 'p601229_bank_nkhonde_website';
const OMIT_COLUMNS = ['users' => ['rawPassword']];

require_once __DIR__ . '/../config/database.php';

/** Exact-token match against .claude/LIVE_TARGETS (absent file = nothing listed). */
function ds_live_listed(string $name): bool
{
    $file = __DIR__ . '/../.claude/LIVE_TARGETS';
    if (!is_file($file)) {
        return false;
    }
    $tokens = preg_split('/[^A-Za-z0-9_$-]+/', (string) file_get_contents($file), -1, PREG_SPLIT_NO_EMPTY);
    return in_array($name, $tokens, true);
}

function ds_fail(string $msg): void
{
    fwrite(STDERR, $msg . "\n");
    exit(1);
}

/**
 * Remove every line of a CREATE TABLE that names one of $columns (the column
 * itself and any KEY/CONSTRAINT using it), then fix the comma on the last
 * definition line before the closing ") ENGINE=...".
 */
function ds_omit_columns(string $sql, array $columns): string
{
    $lines = explode("\n", $sql);
    $kept = [];
    foreach ($lines as $line) {
        foreach ($columns as $col) {
            if (strpos($line, '`' . $col . '`') !== false) {
                continue 2;
            }
        }
        $kept[] = $line;
    }
    $last = count($kept) - 1;                      // the ") ENGINE=..." line
    if ($last < 1 || strpos(ltrim($kept[$last]), ')') !== 0) {
        ds_fail('Unexpected CREATE TABLE layout while omitting columns.');
    }
    $kept[$last - 1] = rtrim($kept[$last - 1], ',');
    return implode("\n", $kept);
}

$envName = getenv('DB_NAME');
if ($envName !== EXPECTED_DB || ds_live_listed((string) $envName)) {
    ds_fail('Refused: DB_NAME is not the declared test database.');
}

$pdo = getDbConnection();

$current = $pdo->query('SELECT DATABASE()')->fetchColumn();
if ($current !== EXPECTED_DB) {
    ds_fail('Refused: connected schema does not match the declared test database.');
}

$pdo->exec('SET SESSION lock_wait_timeout = 15');
$pdo->exec('START TRANSACTION READ ONLY');

// Routines, triggers and events are not covered by this dump: refuse rather
// than ship a schema that silently lacks them.
foreach ([
    'routines' => 'SELECT COUNT(*) FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA = DATABASE()',
    'triggers' => 'SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE()',
    'events'   => 'SELECT COUNT(*) FROM information_schema.EVENTS WHERE EVENT_SCHEMA = DATABASE()',
] as $what => $q) {
    $n = (int) $pdo->query($q)->fetchColumn();
    if ($n !== 0) {
        ds_fail("Refused: the DB has {$n} {$what}; this dump only covers tables and views. Extend it first.");
    }
}

$objects = $pdo->query(
    'SELECT TABLE_NAME, TABLE_TYPE FROM information_schema.TABLES '
    . 'WHERE TABLE_SCHEMA = DATABASE() ORDER BY TABLE_NAME'
)->fetchAll(PDO::FETCH_ASSOC);

$tables = [];
$views = [];
foreach ($objects as $o) {
    if ($o['TABLE_TYPE'] === 'BASE TABLE') {
        $tables[] = $o['TABLE_NAME'];
    } elseif ($o['TABLE_TYPE'] === 'VIEW') {
        $views[] = $o['TABLE_NAME'];
    } else {
        ds_fail('Unexpected table type ' . $o['TABLE_TYPE'] . ' for ' . $o['TABLE_NAME']);
    }
}
if ($tables === []) {
    ds_fail('No base tables found.');
}

$q = static fn (string $name): string => '`' . str_replace('`', '``', $name) . '`';

$tableSql = [];
foreach ($tables as $t) {
    $row = $pdo->query('SHOW CREATE TABLE ' . $q($t))->fetch(PDO::FETCH_NUM);
    $sql = (string) $row[1];
    $sql = preg_replace('/\s+AUTO_INCREMENT=\d+/', '', $sql);
    if (isset(OMIT_COLUMNS[$t])) {
        $sql = ds_omit_columns($sql, OMIT_COLUMNS[$t]);
        foreach (OMIT_COLUMNS[$t] as $col) {
            if (strpos($sql, $col) !== false) {
                ds_fail("Omitted column {$t}.{$col} is still in the output.");
            }
        }
    }
    $tableSql[] = $sql . ";\n";
}

$viewSql = [];
foreach ($views as $v) {
    $row = $pdo->query('SHOW CREATE VIEW ' . $q($v))->fetch(PDO::FETCH_NUM);
    $sql = (string) $row[1];
    $sql = preg_replace('/\s+DEFINER=`(?:[^`]|``)*`@`(?:[^`]|``)*`/', '', $sql);
    $viewSql[] = $sql . ";\n";
}

$pdo->exec('COMMIT');

date_default_timezone_set('Africa/Blantyre');
$out = "-- Bank Nkhonde schema, generated " . date('Y-m-d') . " from the test DB by tools/dump_schema.php.\n"
    . "-- Load into an EMPTY database.\n"
    . "-- Owner-approved launch snapshot (2026-12-03), the exception to CLAUDE.md's no-.sql-files rule.\n"
    . "-- Structure only: " . count($tables) . " tables, " . count($views) . " views, no rows.\n"
    . "-- The legacy plaintext password column is omitted (owner Q2, 2026-12-03).\n\n"
    . "SET NAMES utf8mb4;\n"
    . "SET FOREIGN_KEY_CHECKS=0;\n\n"
    . implode("\n", $tableSql)
    . ($viewSql === [] ? '' : "\n" . implode("\n", $viewSql))
    . "\nSET FOREIGN_KEY_CHECKS=1;\n";

// Self-check before anything is written.
$createCount = preg_match_all('/^CREATE TABLE /m', $out);
$checks = [
    'CREATE TABLE count equals base tables' => $createCount === count($tables),
    'no INSERT'                             => stripos($out, 'INSERT') === false,
    'no AUTO_INCREMENT='                    => strpos($out, 'AUTO_INCREMENT=') === false,
    'no rawPassword'                        => strpos($out, 'rawPassword') === false,
    'no DROP'                               => stripos($out, 'DROP ') === false,
    // Statement-start only: FK clauses legitimately say "ON DELETE CASCADE".
    'no TRUNCATE / DELETE / UPDATE'         => !preg_match('/^\s*(TRUNCATE|DELETE|UPDATE)\b/im', $out),
    'no DEFINER='                           => stripos($out, 'DEFINER=') === false,
];
foreach ($checks as $label => $ok) {
    if (!$ok) {
        ds_fail("Self-check failed: {$label}. Nothing written.");
    }
}

$dir = __DIR__ . '/../database';
if (!is_dir($dir) && !mkdir($dir, 0775, true)) {
    ds_fail('Could not create database/.');
}
$target = $dir . '/schema.sql';
$tmp = $target . '.part';
if (file_put_contents($tmp, $out) === false || !rename($tmp, $target)) {
    ds_fail('Could not write database/schema.sql.');
}

echo 'Wrote database/schema.sql: ', count($tables), ' tables, ', count($views), " views.\n";
exit(0);
