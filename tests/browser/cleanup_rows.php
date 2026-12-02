<?php
/**
 * Removes the rows a browser pass created: php tests/browser/cleanup_rows.php <test_bp_...@example.invalid>
 * The chair's uid and every '[TEST]' group it created go into the harness ledger, then the normal
 * ledger-scoped cleanup deletes them (child tables first), under the DB run lock. Test DB only.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}
require __DIR__ . '/../bootstrap.php';
$pdo = bn_db_guard();
$email = (string) ($argv[1] ?? '');
if (!preg_match('/^test_bp_[a-z0-9]+@example\.invalid$/', $email)) {
    fwrite(STDERR, "refused: not a browser-pass test email\n");
    exit(2);
}
$lock = fopen(__DIR__ . '/../.db-run.lock', 'c');
flock($lock, LOCK_EX);
$st = $pdo->prepare('SELECT uid FROM users WHERE email = ? LIMIT 1');
$st->execute([$email]);
$uid = $st->fetchColumn();
if ($uid === false) {
    echo "nothing to remove; left: 0\n";
    exit(0);
}
$g = $pdo->prepare("SELECT groupId FROM `groups` WHERE createdBy = ? AND groupName LIKE '[TEST]%'");
$g->execute([$uid]);
foreach ($g->fetchAll(PDO::FETCH_COLUMN) as $gid) {
    bn_ledger_add('groups', (string) $gid);
}
bn_ledger_add('users', (string) $uid);
$deleted = array_filter(bn_cleanup());
$left = $pdo->prepare('SELECT COUNT(*) FROM users WHERE email = ?');
$left->execute([$email]);
echo 'deleted ' . json_encode($deleted) . '; left: ' . (int) $left->fetchColumn() . "\n";
