<?php
/**
 * Grant the platform-admin flag (users.isPlatformAdmin = 1) by email
 * (LAUNCH_PLAN P3-6, assumption A2). CLI only.
 *
 * Usage:
 *   php tools/make_platform_admin.php --email=someone@example.com
 *   php tools/make_platform_admin.php --email=someone@example.com --i-know-this-is-prod
 *
 * Refuses unless the database is the declared test DB (same checks as the test
 * DB guard: DB_NAME, not in .claude/LIVE_TARGETS, connected schema) OR the
 * --i-know-this-is-prod flag is given. Prints only the affected row count.
 * Reverse: UPDATE users SET isPlatformAdmin = 0 WHERE email = '<that email>'.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only\n");
}

const EXPECTED_DB = 'p601229_bank_nkhonde_website';

require_once __DIR__ . '/../config/database.php';

$email = null;
$prodOk = false;
foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--i-know-this-is-prod') {
        $prodOk = true;
    } elseif (strncmp($arg, '--email=', 8) === 0) {
        $email = trim(substr($arg, 8));
    } else {
        fwrite(STDERR, "Unknown option.\n");
        exit(1);
    }
}

if ($email === null || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
    fwrite(STDERR, "Usage: php tools/make_platform_admin.php --email=<address> [--i-know-this-is-prod]\n");
    exit(1);
}

/** Exact-token match against .claude/LIVE_TARGETS (absent file = nothing listed). */
function mpa_live_listed(string $name): bool
{
    $file = __DIR__ . '/../.claude/LIVE_TARGETS';
    if (!is_file($file)) {
        return false;
    }
    $tokens = preg_split('/[^A-Za-z0-9_$-]+/', (string) file_get_contents($file), -1, PREG_SPLIT_NO_EMPTY);
    return in_array($name, $tokens, true);
}

if (!$prodOk) {
    $envName = getenv('DB_NAME');
    if ($envName !== EXPECTED_DB || mpa_live_listed((string) $envName)) {
        fwrite(STDERR, "Refused: not the declared test database. Pass --i-know-this-is-prod to run on another database.\n");
        exit(2);
    }
}

$pdo = getDbConnection();

if (!$prodOk) {
    $current = $pdo->query('SELECT DATABASE()')->fetchColumn();
    if ($current !== EXPECTED_DB) {
        fwrite(STDERR, "Refused: connected schema is not the declared test database.\n");
        exit(2);
    }
}

$stmt = $pdo->prepare('UPDATE users SET isPlatformAdmin = 1 WHERE email = :email');
$stmt->execute([':email' => $email]);

echo 'Rows affected: ', $stmt->rowCount(), "\n";
exit(0);
