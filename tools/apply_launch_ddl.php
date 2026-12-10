<?php
/**
 * Launch-feature DDL (LAUNCH_PLAN.md section 3C, 2026-12-03). Additive and idempotent.
 *
 * Usage (CLI only, TEST DB only):
 *   php tools/apply_launch_ddl.php                         add missing columns/index
 *   php tools/apply_launch_ddl.php --blank-raw-passwords   also NULL users.rawPassword
 *
 * Every column is guarded by an INFORMATION_SCHEMA.COLUMNS lookup, so a second run
 * prints "already present" for each. No DROP. Reverse: none (it would be
 * DROP COLUMN, which the rules forbid; the defaults preserve current behaviour).
 * The rawPassword blanking is irreversible by design (owner-approved 2026-12-03).
 *
 * SIMPLIFY_PLAN S1 item 14 (2026-12-08), reverse entries:
 *   - CREATE TABLE money_reversals (guarded by INFORMATION_SCHEMA.TABLES).
 *     Reverse: none (DROP TABLE is forbidden; an empty table changes nothing).
 *   - loan_payments.status and penalty_settlements.status: ENUM widened by
 *     appending 'reversed' (MODIFY, every other attribute kept). Each column is
 *     checked BEFORE any write: the old definition -> MODIFY, the new one ->
 *     "already present", anything else -> stop, exit 2, nothing written.
 *     Reverse: MODIFY back to the old ENUM, safe only while no row holds 'reversed'.
 *   - penalty_settlements.loanPaymentId VARCHAR(128) NULL + index.
 *
 * SIMPLIFY_PLAN S2 corrections item 6 (2026-12-08), group expenses (D1):
 *   - CREATE TABLE group_expenses (guarded by INFORMATION_SCHEMA.TABLES).
 *   - cycle_payouts.expenseShare + cycle_payouts.groupExpenses DECIMAL(15,2)
 *     NOT NULL DEFAULT '0.00' (old rows 0 -> still balance).
 *     Reverse: none (DROP TABLE / DROP COLUMN forbidden; an empty table and
 *     0.00 defaults change nothing).
 *
 * MEMBER_EDIT_PLAN S11 (2026-12-09), a member's own email change:
 *   - CREATE TABLE email_change_requests (guarded by INFORMATION_SCHEMA.TABLES).
 *     Reverse: none (DROP TABLE is forbidden; an empty table changes nothing).
 *
 * SECURITY_PLAN B1 + S2 (2026-12-09), group bank details changed with password + emailed code:
 *   - CREATE TABLE group_bank_details, bank_detail_changes, bank_detail_pw_failures
 *     (each guarded by INFORMATION_SCHEMA.TABLES).
 *     Reverse: none (DROP TABLE is forbidden; empty tables change nothing).
 *
 * LIMITS_PLAN S9 (2026-12-10), loan limits per member:
 *   - members.maxLoanAmount DECIMAL(15,2) NULL, members.maxActiveLoans INT NULL.
 *     NULL = the group's rule. Reverse: none (DROP COLUMN forbidden; NULL changes nothing).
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

// S1 item 14 pre-check: every ENUM widening is checked before ANY write (DDL
// auto-commits, so a stop halfway would leave the schema half-changed).
$enumWidenings = [
    // table, column, old COLUMN_TYPE, new COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT (null = none)
    ['loan_payments', 'status',
        "enum('pending','approved','rejected')",
        "enum('pending','approved','rejected','reversed')", 'NO', 'pending'],
    ['penalty_settlements', 'status',
        "enum('paid','waived','partial')",
        "enum('paid','waived','partial','reversed')", 'NO', null],
];
$enumState = [];
$colDef = $pdo->prepare(
    'SELECT COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, COLLATION_NAME, COLUMN_COMMENT, EXTRA
       FROM INFORMATION_SCHEMA.COLUMNS
      WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?'
);
foreach ($enumWidenings as [$table, $col, $oldType, $newType, $nullable, $default]) {
    $colDef->execute([$table, $col]);
    $d = $colDef->fetch(PDO::FETCH_ASSOC);
    $colDef->closeCursor();
    $actualDefault = ($d && $d['COLUMN_DEFAULT'] !== null) ? trim((string) $d['COLUMN_DEFAULT'], "'") : null;
    $rest = $d
        && $d['IS_NULLABLE'] === $nullable
        && $actualDefault === $default
        && $d['COLLATION_NAME'] === 'utf8mb4_unicode_ci'
        && $d['COLUMN_COMMENT'] === ''
        && $d['EXTRA'] === '';
    if ($rest && $d['COLUMN_TYPE'] === $oldType) {
        $enumState["{$table}.{$col}"] = 'modify';
    } elseif ($rest && $d['COLUMN_TYPE'] === $newType) {
        $enumState["{$table}.{$col}"] = 'present';
    } else {
        fwrite(STDERR, "STOP: {$table}.{$col} is not the expected definition; nothing written.\n");
        fwrite(STDERR, '  actual: ' . json_encode($d) . "\n");
        exit(2);
    }
}
echo "Pre-check: ", json_encode($enumState), "\n";
echo '  cycle_payouts rows before: ', $pdo->query('SELECT COUNT(*) FROM cycle_payouts')->fetchColumn(), "\n";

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
        // SHAREOUT_PLAN D4 (2026-12-07): members see the live dividend pool
        // (cycle.pool) unless the group admin switches it off. 1 = shown.
        'showDividendPool'       => 'TINYINT(1) NOT NULL DEFAULT 1',
    ],
    'loans' => [
        'overduePolicy'  => "ENUM('keep_on_loan','rollover') NOT NULL DEFAULT 'keep_on_loan'",
        'overdueRatePct' => 'DECIMAL(6,2) NULL DEFAULT NULL',
        // Loan bookings in advance (owner 2026-12-09): the month the member
        // needs the money, 'YYYY-MM'. NULL = no month given (every loan before).
        'targetMonth'    => 'CHAR(7) NULL DEFAULT NULL',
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
        // SHAREOUT_PLAN D8 (2026-12-07): when the owner adjusted payouts, the
        // gross the formula computed before the adjustment (every row of that
        // settle) and the reason (pinned rows). NULL = no adjustment.
        'payoutComputed'   => 'DECIMAL(15,2) NULL DEFAULT NULL',
        'adjustmentReason' => 'VARCHAR(255) NULL DEFAULT NULL',
        // SIMPLIFY_PLAN S2 item 6 (2026-12-08): this member's share of the
        // cycle's group expenses, and the cycle's expense total E. 0 = none.
        'expenseShare'     => "DECIMAL(15,2) NOT NULL DEFAULT '0.00'",
        'groupExpenses'    => "DECIMAL(15,2) NOT NULL DEFAULT '0.00'",
    ],
    // SHAREOUT final review (2026-12-07): the profit part of a deceased
    // member's estate payout (lifecycle.settle), taken off the cycle-end
    // pools so survivors never split it again. NULL = settled before this
    // was stored (the share-out refuses such an estate in its window).
    'members' => [
        'exitInterestShare' => 'DECIMAL(15,2) NULL DEFAULT NULL',
        'exitPenaltyShare'  => 'DECIMAL(15,2) NULL DEFAULT NULL',
        // LIMITS_PLAN S9 (2026-12-10): this member's own loan limits, set by an
        // admin. NULL = use the group's rule (every member before this).
        'maxLoanAmount'     => 'DECIMAL(15,2) NULL DEFAULT NULL',
        'maxActiveLoans'    => 'INT NULL DEFAULT NULL',
    ],
    // P3-12 (2026-12-03): the part of interestPortion that paid rollover
    // interest (charged past the term). NULL = none (every row before P3-12).
    'loan_payments' => [
        'rolloverInterestPortion' => 'DECIMAL(15,2) NULL DEFAULT NULL',
    ],
];
// EMAIL_PLAN T1 (2026-12-03): email verify link, password-change stamp (a session
// older than passwordChangedAt is refused), tokened invites, group logo. All NULL:
// NULL = no token / never sent / no logo (current behaviour).
$columns['users'] += [
    'emailVerifyTokenHash' => 'CHAR(64) NULL',
    'emailVerifyExpiresAt' => 'DATETIME NULL',
    'emailVerifySentAt'    => 'DATETIME NULL',
    'passwordChangedAt'    => 'DATETIME NULL',
];
$columns['invitations'] = [
    'tokenHash'      => 'CHAR(64) NULL',
    'tokenExpiresAt' => 'DATETIME NULL',
    'sentAt'         => 'DATETIME NULL',
];
$columns['groups'] += [
    'logoUrl' => 'VARCHAR(512) NULL',
];
// SIMPLIFY_PLAN S1 item 14 (2026-12-08): the loan repayment a penalty
// settlement was paid through, so reversing that repayment reverses it too.
// NULL = not tied to a repayment (every row before S1).
$columns['penalty_settlements'] = [
    'loanPaymentId' => 'VARCHAR(128) NULL DEFAULT NULL',
];

// Named non-unique token lookup indexes, guarded by INDEX_NAME (EMAIL_PLAN T0-5).
$namedIndexes = [
    ['users', 'idx_users_emailVerifyTokenHash', 'emailVerifyTokenHash'],
    ['invitations', 'idx_invitations_tokenHash', 'tokenHash'],
    ['penalty_settlements', 'idx_penalty_settlements_loanPaymentId', 'loanPaymentId'],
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

$idxByName = $pdo->prepare(
    'SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS
      WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ?'
);
foreach ($namedIndexes as [$table, $name, $col]) {
    $colExists->execute([$table, $col]);
    $hasCol = (int) $colExists->fetchColumn() > 0;
    $colExists->closeCursor();
    if (!$hasCol) {
        echo "  {$table} {$name}: skipped ({$col} missing)\n";
        $failed = true;
        continue;
    }
    $idxByName->execute([$table, $name]);
    $hasIdx = (int) $idxByName->fetchColumn() > 0;
    $idxByName->closeCursor();
    if ($hasIdx) {
        echo "  {$table} {$name}: already present\n";
        continue;
    }
    $sql = "ALTER TABLE `{$table}` ADD INDEX `{$name}` (`{$col}`)";
    try {
        $pdo->exec($sql);
        echo "  {$table} {$name}: ADDED  ({$sql})\n";
    } catch (PDOException $e) {
        $failed = true;
        echo "  {$table} {$name}: FAILED (", $e->getMessage(), ")\n";
    }
}

// S1 item 14: money_reversals (one row per reversed money entry).
$tblExists = $pdo->prepare(
    'SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?'
);
$tblExists->execute(['money_reversals']);
$hasReversals = (int) $tblExists->fetchColumn() > 0;
$tblExists->closeCursor();
if ($hasReversals) {
    echo "  money_reversals: already present\n";
} else {
    $sql = "CREATE TABLE IF NOT EXISTS `money_reversals` (
  `reversalId` VARCHAR(128) COLLATE utf8mb4_unicode_ci NOT NULL,
  `groupId` VARCHAR(128) COLLATE utf8mb4_unicode_ci NOT NULL,
  `kind` ENUM('payment','repayment') COLLATE utf8mb4_unicode_ci NOT NULL,
  `paymentId` VARCHAR(128) COLLATE utf8mb4_unicode_ci NULL DEFAULT NULL,
  `loanPaymentId` VARCHAR(128) COLLATE utf8mb4_unicode_ci NULL DEFAULT NULL,
  `entryLogId` VARCHAR(128) COLLATE utf8mb4_unicode_ci NOT NULL,
  `uid` VARCHAR(128) COLLATE utf8mb4_unicode_ci NOT NULL,
  `amount` DECIMAL(15,2) NOT NULL,
  `penaltyAmount` DECIMAL(15,2) NOT NULL DEFAULT '0.00',
  `reason` VARCHAR(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `reversedBy` VARCHAR(128) COLLATE utf8mb4_unicode_ci NOT NULL,
  `reversedAt` DATETIME NOT NULL,
  `batchLogId` VARCHAR(128) COLLATE utf8mb4_unicode_ci NULL DEFAULT NULL,
  `beforeJson` JSON NULL,
  PRIMARY KEY (`reversalId`),
  UNIQUE KEY `uq_money_reversals_entry` (`entryLogId`),
  KEY `idx_money_reversals_group_reversedAt` (`groupId`,`reversedAt`),
  KEY `idx_money_reversals_reversedBy` (`reversedBy`),
  CONSTRAINT `fk_money_reversals_groupId` FOREIGN KEY (`groupId`) REFERENCES `groups` (`groupId`) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_money_reversals_reversedBy` FOREIGN KEY (`reversedBy`) REFERENCES `users` (`uid`) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
    try {
        $pdo->exec($sql);
        echo "  money_reversals: CREATED  (", preg_replace('/\s+/', ' ', $sql), ")\n";
    } catch (PDOException $e) {
        $failed = true;
        echo "  money_reversals: FAILED (", $e->getMessage(), ")\n";
    }
}

// S2 item 6: group_expenses (one row per bank charge / transfer fee / other cost).
$tblExists->execute(['group_expenses']);
$hasExpenses = (int) $tblExists->fetchColumn() > 0;
$tblExists->closeCursor();
if ($hasExpenses) {
    echo "  group_expenses: already present\n";
} else {
    $sql = "CREATE TABLE IF NOT EXISTS `group_expenses` (
  `expenseId` VARCHAR(128) COLLATE utf8mb4_unicode_ci NOT NULL,
  `groupId` VARCHAR(128) COLLATE utf8mb4_unicode_ci NOT NULL,
  `expenseDate` DATE NOT NULL,
  `amount` DECIMAL(15,2) NOT NULL,
  `category` ENUM('bank_charge','transfer_fee','other') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'other',
  `note` VARCHAR(255) COLLATE utf8mb4_unicode_ci NULL DEFAULT NULL,
  `recordedBy` VARCHAR(128) COLLATE utf8mb4_unicode_ci NOT NULL,
  `createdAt` DATETIME NOT NULL,
  `idempotencyKey` VARCHAR(64) COLLATE utf8mb4_unicode_ci NULL DEFAULT NULL,
  `voidedAt` DATETIME NULL DEFAULT NULL,
  `voidedBy` VARCHAR(128) COLLATE utf8mb4_unicode_ci NULL DEFAULT NULL,
  `voidReason` VARCHAR(255) COLLATE utf8mb4_unicode_ci NULL DEFAULT NULL,
  PRIMARY KEY (`expenseId`),
  UNIQUE KEY `uq_group_expenses_idem` (`groupId`,`idempotencyKey`),
  KEY `idx_group_expenses_group_date` (`groupId`,`expenseDate`),
  KEY `idx_group_expenses_recordedBy` (`recordedBy`),
  KEY `idx_group_expenses_voidedBy` (`voidedBy`),
  CONSTRAINT `fk_group_expenses_groupId` FOREIGN KEY (`groupId`) REFERENCES `groups` (`groupId`) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_group_expenses_recordedBy` FOREIGN KEY (`recordedBy`) REFERENCES `users` (`uid`) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_group_expenses_voidedBy` FOREIGN KEY (`voidedBy`) REFERENCES `users` (`uid`) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
    try {
        $pdo->exec($sql);
        echo "  group_expenses: CREATED  (", preg_replace('/\s+/', ' ', $sql), ")\n";
    } catch (PDOException $e) {
        $failed = true;
        echo "  group_expenses: FAILED (", $e->getMessage(), ")\n";
    }
}

// MEMBER_EDIT_PLAN S11: email_change_requests (one row per own-email change request or failed password try).
$tblExists->execute(['email_change_requests']);
$hasEmailChange = (int) $tblExists->fetchColumn() > 0;
$tblExists->closeCursor();
if ($hasEmailChange) {
    echo "  email_change_requests: already present\n";
} else {
    $sql = "CREATE TABLE IF NOT EXISTS `email_change_requests` (
  `requestId` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `uid` VARCHAR(128) COLLATE utf8mb4_unicode_ci NOT NULL,
  `oldEmail` VARCHAR(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `newEmail` VARCHAR(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `tokenHash` CHAR(64) COLLATE utf8mb4_unicode_ci NOT NULL,
  `expiresAt` DATETIME NOT NULL,
  `usedAt` DATETIME NULL DEFAULT NULL,
  `requestedIp` VARCHAR(45) COLLATE utf8mb4_unicode_ci NULL DEFAULT NULL,
  `createdAt` DATETIME NOT NULL,
  PRIMARY KEY (`requestId`),
  UNIQUE KEY `uq_email_change_requests_tokenHash` (`tokenHash`),
  KEY `idx_email_change_requests_uid_createdAt` (`uid`,`createdAt`),
  CONSTRAINT `fk_email_change_requests_uid` FOREIGN KEY (`uid`) REFERENCES `users` (`uid`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
    try {
        $pdo->exec($sql);
        echo "  email_change_requests: CREATED  (", preg_replace('/\s+/', ' ', $sql), ")\n";
    } catch (PDOException $e) {
        $failed = true;
        echo "  email_change_requests: FAILED (", $e->getMessage(), ")\n";
    }
}

// SECURITY_PLAN B1 + S2 (2026-12-09): group bank details, pending changes (emailed code), password failures.
$bankTables = [
    'group_bank_details' => "CREATE TABLE IF NOT EXISTS `group_bank_details` (
  `groupId` VARCHAR(128) COLLATE utf8mb4_unicode_ci NOT NULL,
  `bankName` VARCHAR(100) COLLATE utf8mb4_unicode_ci NULL DEFAULT NULL,
  `accountName` VARCHAR(100) COLLATE utf8mb4_unicode_ci NULL DEFAULT NULL,
  `accountNumber` VARCHAR(40) COLLATE utf8mb4_unicode_ci NULL DEFAULT NULL,
  `branch` VARCHAR(100) COLLATE utf8mb4_unicode_ci NULL DEFAULT NULL,
  `mobileMoneyProvider` VARCHAR(50) COLLATE utf8mb4_unicode_ci NULL DEFAULT NULL,
  `mobileMoneyName` VARCHAR(100) COLLATE utf8mb4_unicode_ci NULL DEFAULT NULL,
  `mobileMoneyNumber` VARCHAR(20) COLLATE utf8mb4_unicode_ci NULL DEFAULT NULL,
  `notes` VARCHAR(200) COLLATE utf8mb4_unicode_ci NULL DEFAULT NULL,
  `updatedBy` VARCHAR(128) COLLATE utf8mb4_unicode_ci NOT NULL,
  `updatedAt` DATETIME NOT NULL,
  PRIMARY KEY (`groupId`),
  KEY `idx_group_bank_details_updatedBy` (`updatedBy`),
  CONSTRAINT `fk_group_bank_details_groupId` FOREIGN KEY (`groupId`) REFERENCES `groups` (`groupId`) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_group_bank_details_updatedBy` FOREIGN KEY (`updatedBy`) REFERENCES `users` (`uid`) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    'bank_detail_changes' => "CREATE TABLE IF NOT EXISTS `bank_detail_changes` (
  `changeId` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `groupId` VARCHAR(128) COLLATE utf8mb4_unicode_ci NOT NULL,
  `requestedBy` VARCHAR(128) COLLATE utf8mb4_unicode_ci NOT NULL,
  `oldJson` JSON NULL,
  `newJson` JSON NOT NULL,
  `codeHash` CHAR(64) COLLATE utf8mb4_unicode_ci NOT NULL,
  `attempts` TINYINT UNSIGNED NOT NULL DEFAULT 0,
  `expiresAt` DATETIME NOT NULL,
  `confirmedAt` DATETIME NULL DEFAULT NULL,
  `cancelledAt` DATETIME NULL DEFAULT NULL,
  `createdAt` DATETIME NOT NULL,
  PRIMARY KEY (`changeId`),
  KEY `idx_bank_detail_changes_group_createdAt` (`groupId`,`createdAt`),
  KEY `idx_bank_detail_changes_requestedBy` (`requestedBy`),
  CONSTRAINT `fk_bank_detail_changes_groupId` FOREIGN KEY (`groupId`) REFERENCES `groups` (`groupId`) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_bank_detail_changes_requestedBy` FOREIGN KEY (`requestedBy`) REFERENCES `users` (`uid`) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    'bank_detail_pw_failures' => "CREATE TABLE IF NOT EXISTS `bank_detail_pw_failures` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `groupId` VARCHAR(128) COLLATE utf8mb4_unicode_ci NOT NULL,
  `uid` VARCHAR(128) COLLATE utf8mb4_unicode_ci NOT NULL,
  `createdAt` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_bank_detail_pw_failures_uid_createdAt` (`uid`,`createdAt`),
  KEY `idx_bank_detail_pw_failures_groupId` (`groupId`),
  CONSTRAINT `fk_bank_detail_pw_failures_groupId` FOREIGN KEY (`groupId`) REFERENCES `groups` (`groupId`) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_bank_detail_pw_failures_uid` FOREIGN KEY (`uid`) REFERENCES `users` (`uid`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
];
foreach ($bankTables as $bankTable => $sql) {
    $tblExists->execute([$bankTable]);
    $has = (int) $tblExists->fetchColumn() > 0;
    $tblExists->closeCursor();
    if ($has) {
        echo "  {$bankTable}: already present\n";
        continue;
    }
    try {
        $pdo->exec($sql);
        echo "  {$bankTable}: CREATED  (", preg_replace('/\s+/', ' ', $sql), ")\n";
    } catch (PDOException $e) {
        $failed = true;
        echo "  {$bankTable}: FAILED (", $e->getMessage(), ")\n";
    }
}

// S1 item 14: append 'reversed' to the two status ENUMs (state from the pre-check).
foreach ($enumWidenings as [$table, $col, $oldType, $newType, $nullable, $default]) {
    if ($enumState["{$table}.{$col}"] === 'present') {
        echo "  {$table}.{$col} 'reversed': already present\n";
        continue;
    }
    $sql = "ALTER TABLE `{$table}` MODIFY `{$col}` " . strtoupper(substr($newType, 0, 4)) . substr($newType, 4)
        . ' COLLATE utf8mb4_unicode_ci ' . ($nullable === 'NO' ? 'NOT NULL' : 'NULL')
        . ($default !== null ? " DEFAULT '{$default}'" : '');
    try {
        $pdo->exec($sql);
        echo "  {$table}.{$col} 'reversed': MODIFIED  ({$sql})\n";
    } catch (PDOException $e) {
        $failed = true;
        echo "  {$table}.{$col} 'reversed': FAILED (", $e->getMessage(), ")\n";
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
foreach ($namedIndexes as [$table, $name, $col]) {
    $st = $pdo->query("SHOW INDEX FROM `{$table}` WHERE Key_name = " . $pdo->quote($name));
    $r = $st->fetch();
    $st->closeCursor();
    if ($r) {
        echo "  {$table} index {$r['Key_name']} ({$r['Column_name']}) non_unique={$r['Non_unique']}\n";
    } else {
        echo "  {$table} index {$name} MISSING\n";
        $failed = true;
    }
}
foreach ($enumWidenings as [$table, $col]) {
    $st = $pdo->query("SHOW COLUMNS FROM `{$table}` LIKE " . $pdo->quote($col));
    $r = $st->fetch();
    $st->closeCursor();
    echo "  {$table}.{$r['Field']} {$r['Type']} null={$r['Null']} default=", var_export($r['Default'], true), "\n";
    $counts = [];
    foreach ($pdo->query("SELECT `{$col}` s, COUNT(*) n FROM `{$table}` GROUP BY `{$col}` ORDER BY `{$col}`") as $c) {
        $counts[] = "{$c['s']}={$c['n']}";
    }
    echo "    rows by {$col}: ", ($counts ? implode(' ', $counts) : 'none'), "\n";
}
$tblExists->execute(['money_reversals']);
if ((int) $tblExists->fetchColumn() > 0) {
    $tblExists->closeCursor();
    $cols = [];
    foreach ($pdo->query('SHOW COLUMNS FROM `money_reversals`') as $r) {
        $cols[] = "{$r['Field']} {$r['Type']}" . ($r['Null'] === 'YES' ? ' null' : '')
            . ($r['Default'] !== null ? " default={$r['Default']}" : '');
    }
    echo "  money_reversals columns: ", implode('; ', $cols), "\n";
    $keys = [];
    foreach ($pdo->query('SHOW INDEX FROM `money_reversals`') as $r) {
        $keys[$r['Key_name']][] = $r['Column_name'] . ($r['Non_unique'] ? '' : '!');
    }
    foreach ($keys as $k => $c) {
        echo "  money_reversals key {$k} (", implode(',', $c), ")\n";
    }
    foreach ($pdo->query(
        "SELECT CONSTRAINT_NAME, COLUMN_NAME, REFERENCED_TABLE_NAME, REFERENCED_COLUMN_NAME
           FROM INFORMATION_SCHEMA.KEY_COLUMN_USAGE
          WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'money_reversals' AND REFERENCED_TABLE_NAME IS NOT NULL"
    ) as $r) {
        echo "  money_reversals fk {$r['CONSTRAINT_NAME']} {$r['COLUMN_NAME']} -> {$r['REFERENCED_TABLE_NAME']}.{$r['REFERENCED_COLUMN_NAME']}\n";
    }
    echo '  money_reversals rows: ', $pdo->query('SELECT COUNT(*) FROM money_reversals')->fetchColumn(), "\n";
} else {
    $tblExists->closeCursor();
    echo "  money_reversals MISSING\n";
    $failed = true;
}
$tblExists->execute(['group_expenses']);
if ((int) $tblExists->fetchColumn() > 0) {
    $tblExists->closeCursor();
    $cols = [];
    foreach ($pdo->query('SHOW FULL COLUMNS FROM `group_expenses`') as $r) {
        $cols[] = "{$r['Field']} {$r['Type']}" . ($r['Null'] === 'YES' ? ' null' : '')
            . ($r['Default'] !== null ? " default={$r['Default']}" : '')
            . ($r['Collation'] !== null ? " {$r['Collation']}" : '');
    }
    echo "  group_expenses columns: ", implode('; ', $cols), "\n";
    $keys = [];
    foreach ($pdo->query('SHOW INDEX FROM `group_expenses`') as $r) {
        $keys[$r['Key_name']][] = $r['Column_name'] . ($r['Non_unique'] ? '' : '!');
    }
    foreach ($keys as $k => $c) {
        echo "  group_expenses key {$k} (", implode(',', $c), ")\n";
    }
    foreach ($pdo->query(
        "SELECT k.CONSTRAINT_NAME, k.COLUMN_NAME, k.REFERENCED_TABLE_NAME, k.REFERENCED_COLUMN_NAME, r.DELETE_RULE, r.UPDATE_RULE
           FROM INFORMATION_SCHEMA.KEY_COLUMN_USAGE k
           JOIN INFORMATION_SCHEMA.REFERENTIAL_CONSTRAINTS r
             ON r.CONSTRAINT_SCHEMA = k.TABLE_SCHEMA AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME
          WHERE k.TABLE_SCHEMA = DATABASE() AND k.TABLE_NAME = 'group_expenses' AND k.REFERENCED_TABLE_NAME IS NOT NULL"
    ) as $r) {
        echo "  group_expenses fk {$r['CONSTRAINT_NAME']} {$r['COLUMN_NAME']} -> {$r['REFERENCED_TABLE_NAME']}.{$r['REFERENCED_COLUMN_NAME']}",
            " delete={$r['DELETE_RULE']} update={$r['UPDATE_RULE']}\n";
    }
    echo '  group_expenses rows: ', $pdo->query('SELECT COUNT(*) FROM group_expenses')->fetchColumn(), "\n";
} else {
    $tblExists->closeCursor();
    echo "  group_expenses MISSING\n";
    $failed = true;
}
$tblExists->execute(['email_change_requests']);
if ((int) $tblExists->fetchColumn() > 0) {
    $tblExists->closeCursor();
    $cols = [];
    foreach ($pdo->query('SHOW COLUMNS FROM `email_change_requests`') as $r) {
        $cols[] = "{$r['Field']} {$r['Type']}" . ($r['Null'] === 'YES' ? ' null' : '');
    }
    echo "  email_change_requests columns: ", implode('; ', $cols), "\n";
    echo '  email_change_requests rows: ', $pdo->query('SELECT COUNT(*) FROM email_change_requests')->fetchColumn(), "\n";
} else {
    $tblExists->closeCursor();
    echo "  email_change_requests MISSING\n";
    $failed = true;
}
foreach (array_keys($bankTables) as $bankTable) {
    $tblExists->execute([$bankTable]);
    $has = (int) $tblExists->fetchColumn() > 0;
    $tblExists->closeCursor();
    if (!$has) {
        echo "  {$bankTable} MISSING\n";
        $failed = true;
        continue;
    }
    $cols = [];
    foreach ($pdo->query("SHOW COLUMNS FROM `{$bankTable}`") as $r) {
        $cols[] = "{$r['Field']} {$r['Type']}" . ($r['Null'] === 'YES' ? ' null' : '');
    }
    echo "  {$bankTable} columns: ", implode('; ', $cols), "\n";
    echo "  {$bankTable} rows: ", $pdo->query("SELECT COUNT(*) FROM `{$bankTable}`")->fetchColumn(), "\n";
}
echo '  cycle_payouts rows after: ', $pdo->query('SELECT COUNT(*) FROM cycle_payouts')->fetchColumn(), "\n";
$st = $pdo->query(
    'SELECT COUNT(*) n, COALESCE(SUM(expenseShare <> 0), 0) es, COALESCE(SUM(groupExpenses <> 0), 0) ge FROM cycle_payouts'
);
$r = $st->fetch();
$st->closeCursor();
echo "  cycle_payouts rows with expenseShare<>0: {$r['es']}, groupExpenses<>0: {$r['ge']}\n";
echo '  users WHERE rawPassword IS NOT NULL: ',
    $pdo->query('SELECT COUNT(*) FROM users WHERE rawPassword IS NOT NULL')->fetchColumn(), "\n";

exit($failed ? 2 : 0);
