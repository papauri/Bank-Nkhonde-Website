<?php
/**
 * Test runner. Plain PHP CLI, no framework.
 *
 *   php tests/run.php                   all suites (unit, static, db)
 *   php tests/run.php --unit            pure tests, NO database connection
 *   php tests/run.php --static          source checks, NO database connection
 *   php tests/run.php --db              DB scenarios on the test DB only (guarded)
 *   php tests/run.php --selftest-guard  prove the DB guard refuses a wrong DB (exits 2)
 *
 * Exit code: 0 all passed, 1 any failure, 2 DB guard refused.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require __DIR__ . '/bootstrap.php';

// config.php may silence errors; tests must see every warning.
error_reporting(E_ALL);
ini_set('display_errors', 'stderr');

$args = array_slice($argv, 1);

if (in_array('--selftest-guard', $args, true)) {
    // Point the config at a wrong DB name, then run the real guard. It must
    // refuse on the name check, before any connection is opened.
    putenv('DB_NAME=p601229_not_the_test_db');
    $_ENV['DB_NAME'] = 'p601229_not_the_test_db';
    bn_db_guard();
    fwrite(STDERR, "SELFTEST FAILED: the DB guard accepted a wrong DB name.\n");
    exit(1);
}

$known = ['--unit', '--static', '--db'];
foreach ($args as $a) {
    if (!in_array($a, $known, true)) {
        fwrite(STDERR, "Unknown option {$a}\n");
        exit(1);
    }
}
$suites = [];
foreach (['unit', 'static', 'db'] as $s) {
    if ($args === [] || in_array('--' . $s, $args, true)) {
        $suites[] = $s;
    }
}

$totals = [0, 0, 0];

foreach ($suites as $suite) {
    echo "[{$suite}]\n";

    if ($suite === 'db') {
        bn_db_guard();                       // exits 2 unless this is the test DB
        // One DB run at a time: two runs share tests/.ledger.json and deadlock on
        // the same rows. A second run waits here until the first releases the lock
        // (released by the OS when the process exits, even after a crash).
        $GLOBALS['__bn_db_lock'] = fopen(__DIR__ . '/.db-run.lock', 'c');
        if ($GLOBALS['__bn_db_lock'] === false || !flock($GLOBALS['__bn_db_lock'], LOCK_EX | LOCK_NB)) {
            echo "  another --db run is in progress: waiting for it to finish...\n";
            if ($GLOBALS['__bn_db_lock'] === false || !flock($GLOBALS['__bn_db_lock'], LOCK_EX)) {
                echo "  could not take the DB run lock\n";
                exit(2);
            }
        }
        bn_cleanup();                        // clear a crashed earlier run's ledger
        register_shutdown_function('bn_shutdown_cleanup');
    }

    $GLOBALS['__bn_suite'] = $suite;
    $files = glob(__DIR__ . '/' . $suite . '/*Test.php') ?: [];
    sort($files);
    foreach ($files as $file) {
        require $file;
    }

    [$p, $f, $s] = bn_run_suite($suite);
    $totals[0] += $p;
    $totals[1] += $f;
    $totals[2] += $s;

    if ($suite === 'db') {
        try {
            bn_cleanup();
        } catch (Throwable $e) {
            $totals[1]++;
            echo '  FAIL cleanup: ' . $e->getMessage() . "\n";
        }
    }
}

echo "{$totals[0]} passed, {$totals[1]} failed, {$totals[2]} skipped\n";
exit($totals[1] === 0 ? 0 : 1);
