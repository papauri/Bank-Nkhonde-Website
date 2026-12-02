<?php
/**
 * Manual cleanup after a crashed DB test run: php tests/cleanup.php
 *
 * Deletes ONLY rows tied to the ids in tests/.ledger.json (same code path as
 * the runner), on the guarded test DB. It never deletes by name pattern; it
 * only REPORTS any '[TEST]%' groups left that the ledger does not know about.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require __DIR__ . '/bootstrap.php';

$pdo = bn_db_guard();

try {
    $counts = bn_cleanup();
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}

$deleted = array_filter($counts);
echo $deleted === [] ? "Ledger empty: nothing to delete.\n" : "Deleted: " . json_encode($deleted) . "\n";

$left = (int) $pdo->query("SELECT COUNT(*) FROM `groups` WHERE groupName LIKE '[TEST]%'")->fetchColumn();
echo "Groups named '[TEST]%' remaining (read-only count): {$left}\n";
exit(0);
