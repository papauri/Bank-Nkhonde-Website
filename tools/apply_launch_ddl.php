<?php
/**
 * Launch-feature DDL (LAUNCH_PLAN.md section 3C, 2026-12-03). Additive and idempotent.
 *
 * Usage (CLI only, TEST DB only):
 *   php tools/apply_launch_ddl.php                         add missing columns/index
 *   php tools/apply_launch_ddl.php --blank-raw-passwords   also NULL users.rawPassword
 *
 * Every column is guarded by an INFORMATION_SCHEMA.COLUMNS lookup, so a second run
 * prints "already present" for each. No DROP, no MODIFY. Reverse: none (it would be
 * DROP COLUMN, which the rules forbid; the defaults preserve current behaviour).
 * The rawPassword blanking is irreversible by design (owner-approved 2026-12-03).
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only\n");
}

const EXPECTED_DB = 'p601229_bank_nkhonde_website';

require_once __DIR__ . '/../config/database.php';

if (getenv('DB_NAME') !== EXPECTED_DB) {
    fwrite(STDERR, "Refused: DB_NAME is not the declared test database.\n");
    exit(1);
}

$blankRaw = in_array('--blank-raw-passwords', array_slice($argv, 1), true);

$pdo = getDbConnection();

$current = $pdo->query('SELECT DATABASE()')->fetchColumn();
if ($current !== EXPECTED_DB) {
    fwrite(STDERR, "Refused: connected schema does not match the declared test database.\n");
    exit(1);
}

echo 'Schema: ', $current, ' | server: ', $pdo->query('SELECT VERSION()')->fetchColumn(), "\n";

// Fail fast rather than queue behind another session's metadata lock.
$pdo->exec('SET SESSION lock_wait_timeout = 15');

$columns = [
    'groups' => [
        'trialEndsAt'        => 'DATE NULL',
        'paidUntil'          => 'DATE NULL',
        'subscriptionStatus' => "ENUM('auto','exempt','suspended') NOT NULL DEFAULT 'auto'",
    ],
    'users' => [
        'isPlatformAdmin' => 'TINYINT(1) NOT NULL DEFAULT 0',
    ],
    'system_settings' => [
        'settingKey'   => 'VARCHAR(64) NULL',
        'settingValue' => 'MEDIUMTEXT NULL',
    ],
    'group_rules' => [
        'exitPayoutPolicy'       => "ENUM('principal_only','principal_plus_share','none') NOT NULL DEFAULT 'principal_only'",
        'overdueLoanPolicy'      => "ENUM('keep_on_loan','rollover') NOT NULL DEFAULT 'keep_on_loan'",
        'loansEnabled'           => 'TINYINT(1) NOT NULL DEFAULT 1',
        'loanMaxSavingsMultiple' => 'DECIMAL(6,2) NULL DEFAULT NULL',
    ],
    'loans' => [
        'overduePolicy'  => "ENUM('keep_on_loan','rollover') NOT NULL DEFAULT 'keep_on_loan'",
        'overdueRatePct' => 'DECIMAL(6,2) NULL DEFAULT NULL',
    ],
    // F2 (2026-12-03): the verified amountPaid a row held before a top-up claim
    // turned it pending, so rejecting the top-up restores it. NULL = no top-up
    // pending on a verified row (current behaviour).
    'payments' => [
        'priorVerifiedAmount' => 'DECIMAL(15,2) NULL DEFAULT NULL',
    ],
    // D3 (2026-12-03): a resigned member's loan balance deducted from their
    // GROSS payoutAmount at cycle settle (recorded as an approved loan
    // repayment). NULL = no offset; the cash handed over is payoutAmount - this.
    'cycle_payouts' => [
        'loanOffsetAmount' => 'DECIMAL(15,2) NULL DEFAULT NULL',
    ],
];

$colExists = $pdo->prepare(
    'SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
      WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?'
);

$failed = false;
foreach ($columns as $table => $defs) {
    foreach ($defs as $col => $def) {
        $colExists->execute([$table, $col]);
        $n = (int) $colExists->fetchColumn();
        $colExists->closeCursor();
        if ($n > 0) {
            echo "  {$table}.{$col}: already present\n";
            continue;
        }
        $sql = "ALTER TABLE `{$table}` ADD COLUMN `{$col}` {$def}";
        try {
            $pdo->exec($sql);
            echo "  {$table}.{$col}: ADDED  ({$sql})\n";
        } catch (PDOException $e) {
            $failed = true;
            echo "  {$table}.{$col}: FAILED (", $e->getMessage(), ")\n";
        }
    }
}

// UNIQUE index on system_settings.settingKey: only if the column exists, the index
// does not, and there are no duplicate non-NULL keys.
$colExists->execute(['system_settings', 'settingKey']);
$hasKeyCol = (int) $colExists->fetchColumn() > 0;
$colExists->closeCursor();
if (!$hasKeyCol) {
    echo "  system_settings uniq_system_settings_settingKey: skipped (settingKey missing)\n";
    $failed = true;
} else {
    $idx = $pdo->prepare(
        'SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS
          WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? AND NON_UNIQUE = 0'
    );
    $idx->execute(['system_settings', 'settingKey']);
    $hasIdx = (int) $idx->fetchColumn() > 0;
    $idx->closeCursor();
    if ($hasIdx) {
        echo "  system_settings UNIQUE(settingKey): already present\n";
    } else {
        $dups = (int) $pdo->query(
            'SELECT COUNT(*) FROM (SELECT settingKey FROM system_settings
              WHERE settingKey IS NOT NULL GROUP BY settingKey HAVING COUNT(*) > 1) d'
        )->fetchColumn();
        if ($dups > 0) {
            echo "  system_settings UNIQUE(settingKey): SKIPPED, {$dups} duplicate key(s) exist\n";
            $failed = true;
        } else {
            $sql = 'ALTER TABLE `system_settings` ADD UNIQUE KEY `uniq_system_settings_settingKey` (`settingKey`)';
            try {
                $pdo->exec($sql);
                echo "  system_settings UNIQUE(settingKey): ADDED  ({$sql})\n";
            } catch (PDOException $e) {
                $failed = true;
                echo "  system_settings UNIQUE(settingKey): FAILED (", $e->getMessage(), ")\n";
            }
        }
    }
}

if ($blankRaw) {
    $rawExists = $pdo->prepare(
        'SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
          WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?'
    );
    $rawExists->execute(['users', 'rawPassword']);
    if ((int) $rawExists->fetchColumn() === 0) {
        echo "  users.rawPassword: column absent, nothing to blank\n";
    } else {
        $n = $pdo->exec('UPDATE users SET rawPassword = NULL WHERE rawPassword IS NOT NULL');
        echo "  users.rawPassword blanked: {$n} row(s) affected\n";
    }
    $rawExists->closeCursor();
}

// Read-only proof.
echo "Proof (SHOW COLUMNS):\n";
foreach ($columns as $table => $defs) {
    foreach (array_keys($defs) as $col) {
        $st = $pdo->query("SHOW COLUMNS FROM `{$table}` LIKE " . $pdo->quote($col));
        $r = $st->fetch();
        $st->closeCursor();
        if ($r) {
            echo "  {$table}.{$r['Field']} {$r['Type']} null={$r['Null']} default=",
                var_export($r['Default'], true), "\n";
        } else {
            echo "  {$table}.{$col} MISSING\n";
            $failed = true;
        }
    }
}
foreach ($pdo->query("SHOW INDEX FROM system_settings WHERE Column_name = 'settingKey'") as $r) {
    echo "  system_settings index {$r['Key_name']} non_unique={$r['Non_unique']}\n";
}
echo '  users WHERE rawPassword IS NOT NULL: ',
    $pdo->query('SELECT COUNT(*) FROM users WHERE rawPassword IS NOT NULL')->fetchColumn(), "\n";

exit($failed ? 2 : 0);
