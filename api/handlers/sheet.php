<?php
/**
 * Admin Sheet view (SHEETS_PLAN tasks 5+): the group's contributions as one
 * grid, one row per member, one column per obligation.
 *
 * THIS FILE READS REAL MONEY. Every amount is an integer count of minor units
 * (api/lib/money.php); totals are summed here, on the server, never by the
 * client. The figures are the SAME ones payments.obligations gives each member
 * (payments.php::my_obligations): rule amounts from group_rules, verified money
 * = approved/completed rows only, seed money verified across all years.
 *
 * sheet_contribution_grid() is also the save-time SCOPE GATE (task 6): a bulk
 * save accepts a cell only when a fresh grid, built inside the save's
 * transaction, marks it editable. So the builder:
 *   - never emits a response (no json_*), never calls payment_penalty_or_501
 *     (penalties are not part of the grid at all) — SHEETS_PLAN SC5;
 *   - never begins, commits or rolls back: it is safe inside a caller's
 *     transaction and only reads.
 */

require_once __DIR__ . '/../lib/http.php';
require_once __DIR__ . '/../lib/session.php';
require_once __DIR__ . '/../lib/money.php';
require_once __DIR__ . '/payments.php';
// The Members tab writes through member_update_contacts_core (task 7).
require_once __DIR__ . '/members.php';
require_once __DIR__ . '/../../config/database.php';

// Why a cell cannot take money from the grid (SHEETS_PLAN D4). Codes are
// stable (the client and task 6 read them); labels are for display.
const SHEET_LOCK_REASONS = [
    'member_not_active' => 'Member is not active in this group.',
    'not_configured' => 'The group has not set an amount for this payment type.',
    'out_of_cycle' => 'This month is outside the group\'s cycle.',
    'pending' => 'A payment is awaiting approval. Approve or reject it in Payments first.',
    'paid' => 'Fully paid.',
];

if (!function_exists('sheet_contribution_grid')) {
    /**
     * The contributions grid for one group and one calendar year.
     *
     * Per cell (seed money, January..December, service fee):
     *   due         the rule amount (my_obligations totalAmount)
     *   verified    approved/completed money (my_obligations amountPaid);
     *               seed money across ALL years, the rest for $year
     *   arrears     max(0, due - verified)
     *   counts      whether the cell is owed to date (my_obligations `counts`;
     *               seed always, the fee when required)
     *   pending     amountPaid of the pending row(s) — the new total the claim
     *               would make once approved
     *   priorVerified  the verified amount a pending top-up row keeps aside
     *   status      that year's row approvalStatus, or 'unpaid'
     *   paymentId   that row's id; pendingPaymentId the pending row's id
     *   editable + lockReason (SHEET_LOCK_REASONS)
     *   advance     a monthly cell whose month has not started yet (SC8)
     *
     * Totals (rows, columns, grand) follow my_obligations' summary: due and
     * arrears over cells that count; verified over every seed/month cell plus
     * the fee when required (= summary.contributed); pending over every cell.
     *
     * Never emits, never begins/commits. Bad year -> BnRefusal(422).
     *
     * @throws BnRefusal
     */
    function sheet_contribution_grid(PDO $pdo, string $groupId, int $year): array
    {
        if ($groupId === '') {
            throw new BnRefusal('groupId is required.', 422);
        }
        if ($year < 2000 || $year > 2100) {
            throw new BnRefusal('Invalid year.', 422);
        }

        $rules = payment_fetch_rules($pdo, $groupId);
        $today = payment_day(date('Y-m-d'));

        $seedDueMinor = payment_rule_amount_minor($rules, 'seed_money');
        $monthlyDueMinor = payment_rule_amount_minor($rules, 'monthly_contribution');
        $feeRequired = (int) ($rules['serviceFeeRequired'] ?? 0) === 1;
        $feeDueMinor = $feeRequired ? payment_rule_amount_minor($rules, 'service_fee') : null;

        $windowMonths = payment_cycle_months_in_year($rules, $year);
        // STORY_PLAN S1: which owed cells are LATE (past their due date), by the
        // same rules as payments.memberBreakdown?figure=arrears, so the Sheet's
        // "BEHIND" and the dashboard's "Members who owe" agree.
        $seedLate = payment_one_off_is_late(payment_due_date($rules, 'seed_money', null, $year));
        $feeLate = $feeRequired && payment_one_off_is_late(payment_due_date($rules, 'service_fee', null, $year));
        // C2c: what is owed / closed at a settled share-out is judged per
        // member in the row loop (a member who joined after a share-out is
        // not closed by it).

        // --- Columns. ---
        $columns = [['key' => 'seed_money', 'paymentType' => 'seed_money', 'month' => null, 'label' => 'Seed money']];
        foreach (PAYMENT_MONTHS as $month) {
            $columns[] = [
                'key' => $month,
                'paymentType' => 'monthly_contribution',
                'month' => $month,
                'label' => $month,
            ];
        }
        $columns[] = ['key' => 'service_fee', 'paymentType' => 'service_fee', 'month' => null, 'label' => 'Service fee'];

        // --- Members: every row, whatever its status (an inactive member's
        // money still shows; their cells are locked). ---
        $stmt = $pdo->prepare(
            'SELECT uid, fullName, status, joinedAt FROM members WHERE groupId = :groupId ORDER BY fullName, uid'
        );
        $stmt->execute([':groupId' => $groupId]);
        $members = $stmt->fetchAll();

        // --- ONE payments query: the year, plus seed money of every year. ---
        $stmt = $pdo->prepare(
            'SELECT paymentId, uid, paymentType, year, month, amountPaid, approvalStatus, priorVerifiedAmount '
            . 'FROM payments WHERE groupId = :groupId '
            . "AND (year = :year OR paymentType = 'seed_money') "
            . 'ORDER BY paymentId'
        );
        $stmt->execute([':groupId' => $groupId, ':year' => $year]);

        // $acc[uid][key] = verified/pending sums + the year row + first pending row.
        $acc = [];
        foreach ($stmt->fetchAll() as $row) {
            $type = (string) $row['paymentType'];
            $rowYear = (int) $row['year'];
            $rowMonth = $row['month'] === null ? null : (string) $row['month'];

            if ($type === 'monthly_contribution') {
                if ($rowYear !== $year || $rowMonth === null || !in_array($rowMonth, PAYMENT_MONTHS, true)) {
                    continue;
                }
                $key = $rowMonth;
            } elseif ($type === 'service_fee') {
                if ($rowYear !== $year) {
                    continue;
                }
                $key = 'service_fee';
            } elseif ($type === 'seed_money') {
                $key = 'seed_money';
            } else {
                continue;
            }

            $uid = (string) $row['uid'];
            if (!isset($acc[$uid][$key])) {
                $acc[$uid][$key] = [
                    'verified' => 0,
                    'pending' => 0,
                    'priorVerified' => 0,
                    'yearRow' => null,
                    'pendingId' => null,
                ];
            }
            $cell = &$acc[$uid][$key];

            $status = (string) $row['approvalStatus'];
            $amountMinor = money_to_minor(trim((string) $row['amountPaid']));
            if (in_array($status, PAYMENT_SETTLED_STATUSES, true)) {
                $cell['verified'] += $amountMinor;
            } elseif ($status === 'pending') {
                $cell['pending'] += $amountMinor;
                $prior = $row['priorVerifiedAmount'];
                if ($prior !== null && trim((string) $prior) !== '') {
                    $cell['priorVerified'] += money_to_minor(trim((string) $prior));
                }
                if ($cell['pendingId'] === null) {
                    $cell['pendingId'] = (string) $row['paymentId'];
                }
            }

            // The status row is the one payment_fetch_row() reads: this year,
            // month NULL for seed money / the fee.
            $isYearRow = $rowYear === $year && ($type === 'monthly_contribution' || $rowMonth === null);
            if ($isYearRow && $cell['yearRow'] === null) {
                $cell['yearRow'] = $row;
            }
            unset($cell);
        }

        $zeroTotals = ['due' => 0, 'verified' => 0, 'pending' => 0, 'arrears' => 0];
        $columnTotals = [];
        foreach ($columns as $col) {
            $columnTotals[$col['key']] = $zeroTotals;
        }
        $grand = $zeroTotals;

        $rows = [];
        foreach ($members as $member) {
            $uid = (string) $member['uid'];
            $active = (string) $member['status'] === 'active';
            $rowTotals = $zeroTotals;
            $cells = [];
            // C2c: closed at share-out (owner 2026-12-08) - not owed, no late
            // fee - only for a window THIS member was in.
            $memberRules = payment_rules_for_member(
                $rules,
                $member['joinedAt'] === null ? null : (string) $member['joinedAt'],
                $uid
            );
            $owedMonths = payment_cycle_months_to_date($memberRules, $year);
            $seedClosed = payment_one_off_closed($memberRules, 'seed_money', $year);
            $feeClosed = payment_one_off_closed($memberRules, 'service_fee', $year);
            $overdueMonths = payment_overdue_months($memberRules, $year);
            $overdueMinor = 0;

            foreach ($columns as $col) {
                $key = $col['key'];
                $type = $col['paymentType'];
                $month = $col['month'];
                $a = $acc[$uid][$key] ?? null;

                if ($type === 'seed_money') {
                    $dueMinor = $seedDueMinor;
                    $configured = $seedDueMinor !== null && $seedDueMinor > 0;
                    $inWindow = true;
                    $counts = !$seedClosed;
                    $closed = $seedClosed;
                    $inTotals = true;
                    $advance = false;
                } elseif ($type === 'service_fee') {
                    // my_obligations has no fee at all unless it is required.
                    $dueMinor = $feeDueMinor;
                    $configured = $feeRequired && $feeDueMinor !== null && $feeDueMinor > 0;
                    $inWindow = true;
                    $counts = $feeRequired && !$feeClosed;
                    $closed = $feeRequired && $feeClosed;
                    $inTotals = $feeRequired;
                    $advance = false;
                } else {
                    $dueMinor = $monthlyDueMinor;
                    $configured = $monthlyDueMinor !== null && $monthlyDueMinor > 0;
                    $inWindow = in_array($month, $windowMonths, true);
                    $counts = in_array($month, $owedMonths, true);
                    $closed = payment_month_closed($memberRules, $month, $year);
                    $inTotals = true;
                    $monthIndex = (int) array_search($month, PAYMENT_MONTHS, true);
                    $advance = payment_day(sprintf('%04d-%02d-01', $year, $monthIndex + 1)) > $today;
                }

                $dueMinor = $dueMinor ?? 0;
                $verifiedMinor = $a === null ? 0 : $a['verified'];
                $pendingMinor = $a === null ? 0 : $a['pending'];
                $arrearsMinor = max(0, $dueMinor - $verifiedMinor);
                $hasPending = $a !== null && $a['pendingId'] !== null;
                $yearRow = $a === null ? null : $a['yearRow'];
                if ($active && (($type === 'seed_money' && !$seedClosed && $seedLate)
                    || ($type === 'service_fee' && !$feeClosed && $feeLate)
                    || ($type === 'monthly_contribution' && in_array($month, $overdueMonths, true)))) {
                    $overdueMinor += $arrearsMinor;
                }

                // Same order as payment_record_core's refusals, then the grid's
                // own cycle rule. The seed "paid" test uses ALL-years verified
                // money: stricter than the core's this-year-row check.
                $lockReason = null;
                if (!$active) {
                    $lockReason = 'member_not_active';
                } elseif (!$configured) {
                    $lockReason = 'not_configured';
                } elseif (!$inWindow) {
                    $lockReason = 'out_of_cycle';
                } elseif ($hasPending) {
                    $lockReason = 'pending';
                } elseif ($verifiedMinor >= $dueMinor) {
                    $lockReason = 'paid';
                }

                $cells[$key] = [
                    'paymentType' => $type,
                    'month' => $month,
                    'due' => money_from_minor($dueMinor),
                    'verified' => money_from_minor($verifiedMinor),
                    'arrears' => money_from_minor($arrearsMinor),
                    'counts' => $counts,
                    // C2c: closed at a settled share-out with money still unpaid
                    // (a fully paid cell keeps its status); counts is false.
                    'closed' => $closed && $verifiedMinor < $dueMinor,
                    'statusLabel' => $closed && $verifiedMinor < $dueMinor ? PAYMENT_CLOSED_LABEL : null,
                    'pending' => money_from_minor($pendingMinor),
                    'priorVerified' => money_from_minor($a === null ? 0 : $a['priorVerified']),
                    'status' => $yearRow === null ? 'unpaid' : (string) $yearRow['approvalStatus'],
                    'paymentId' => $yearRow === null ? null : (string) $yearRow['paymentId'],
                    'pendingPaymentId' => $hasPending ? $a['pendingId'] : null,
                    'editable' => $lockReason === null,
                    'lockReason' => $lockReason,
                    'advance' => $advance,
                ];

                $add = [
                    'due' => $counts ? $dueMinor : 0,
                    'verified' => $inTotals ? $verifiedMinor : 0,
                    'pending' => $pendingMinor,
                    'arrears' => $counts ? $arrearsMinor : 0,
                ];
                foreach ($add as $k => $v) {
                    $rowTotals[$k] += $v;
                    $columnTotals[$key][$k] += $v;
                    $grand[$k] += $v;
                }
            }

            $rows[] = [
                'uid' => $uid,
                'fullName' => (string) $member['fullName'],
                'status' => (string) $member['status'],
                'cells' => $cells,
                'totals' => array_map('money_from_minor', $rowTotals),
                // STORY_PLAN S1: the late part of this row's arrears (active members only).
                'overdue' => money_from_minor($overdueMinor),
            ];
        }

        $columnTotalsOut = [];
        foreach ($columnTotals as $key => $t) {
            $columnTotalsOut[$key] = array_map('money_from_minor', $t);
        }

        return [
            'groupId' => $groupId,
            'year' => $year,
            'configured' => [
                'seedMoney' => $seedDueMinor !== null && $seedDueMinor > 0,
                'monthlyContribution' => $monthlyDueMinor !== null && $monthlyDueMinor > 0,
                'serviceFee' => $feeRequired && $feeDueMinor !== null && $feeDueMinor > 0,
            ],
            'columns' => $columns,
            'rows' => $rows,
            'columnTotals' => $columnTotalsOut,
            'grandTotals' => array_map('money_from_minor', $grand),
            'lockReasons' => SHEET_LOCK_REASONS,
        ];
    }
}

if (!function_exists('sheet_contributions')) {
    /**
     * GET sheet.contributions?groupId&year — the grid, admins only. year
     * defaults to the current year; anything else must be a 4-digit year in
     * 2000-2100 (the range payment_record_core accepts).
     */
    function sheet_contributions(): void
    {
        $groupId = (string) ($_GET['groupId'] ?? '');
        if ($groupId === '') {
            json_error('groupId is required.', 422);
        }

        require_role($groupId, PAYMENT_ADMIN_ROLES);

        $year = (int) date('Y');
        $rawYear = $_GET['year'] ?? '';
        if ($rawYear !== '') {
            if (!is_string($rawYear) || preg_match('/^\d{4}$/', $rawYear) !== 1
                || (int) $rawYear < 2000 || (int) $rawYear > 2100) {
                json_error('Invalid year.', 422);
            }
            $year = (int) $rawYear;
        }

        try {
            $grid = sheet_contribution_grid(getDbConnection(), $groupId, $year);
        } catch (BnRefusal $e) {
            json_error($e->publicMessage, $e->httpCode);
        }

        // STORY_PLAN S1: read-only highlight fields per row (admin-gated above).
        // Added here, not in sheet_contribution_grid(), which is also the
        // save-time scope gate. behind = something past its due date.
        require_once __DIR__ . '/../lib/highlights.php';
        $highlights = bn_cycle_member_highlights(getDbConnection(), $groupId);
        foreach ($grid['rows'] as $i => $row) {
            $grid['rows'][$i]['behind'] = money_to_minor((string) $row['overdue']) > 0;
            $grid['rows'][$i] = array_merge($grid['rows'][$i], bn_highlight_for($highlights, (string) $row['uid']));
        }

        json_response($grid);
    }
}

// Bulk contribution save (SHEETS_PLAN task 6).
const SHEET_SAVE_MAX_CHANGES = 200;
// payments.notes is TEXT (database/schema.sql:286): 65,535 bytes.
const SHEET_SAVE_NOTES_MAX_BYTES = 65535;
const SHEET_SAVE_ACTION = 'sheet.saveContributions';
const SHEET_JSON_FLAGS = JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE;

if (!function_exists('sheet_save_amount_minor')) {
    /**
     * The amount in minor units, or null when it does not parse. Never throws:
     * an unparseable amount is left to payment_record_core, whose refusal
     * text is the one a hand entry gets.
     */
    function sheet_save_amount_minor($value): ?int
    {
        try {
            return money_to_minor(payment_money_input_to_string_or_refuse($value));
        } catch (BnRefusal $e) {
            return null;
        } catch (InvalidArgumentException $e) {
            return null;
        }
    }
}

if (!function_exists('sheet_save_contributions_in_tx')) {
    /**
     * Steps 5-9 of a bulk save, inside the handler's open transaction. Never
     * begins, commits or rolls back; the handler does that from the result.
     *
     * @param array $changes normalised: uid, paymentType, year, month|null, amount (raw)
     * @return array{code: int, body: array, commit: bool, logId: ?string}
     * @throws BnRefusal for a whole-batch refusal (404 group, 409 key reuse)
     */
    function sheet_save_contributions_in_tx(
        PDO $pdo,
        array $caller,
        string $groupId,
        string $mode,
        string $key,
        string $method,
        ?string $notes,
        int $year,
        array $changes
    ): array {
        // 5. Lock the group FIRST: bulk saves (and hand entries, which lock the
        //    same row in payment_record_core) on one group serialise here.
        $stmt = $pdo->prepare('SELECT groupId, groupName FROM `groups` WHERE groupId = :groupId FOR UPDATE');
        $stmt->execute([':groupId' => $groupId]);
        $group = $stmt->fetch();
        if ($group === false) {
            throw new BnRefusal('Group not found.', 404);
        }

        // 6. Save mode: the audit row first. Its primary key is the idempotency
        //    key, so a replay collides here (SC6, D8).
        $logId = null;
        if ($mode === 'save') {
            $canonical = [];
            foreach ($changes as $ch) {
                $minor = sheet_save_amount_minor($ch['amount']);
                $canonical[] = [
                    'uid' => $ch['uid'],
                    'paymentType' => $ch['paymentType'],
                    'year' => $ch['year'],
                    'month' => $ch['month'],
                    'amount' => $minor !== null ? money_from_minor($minor)
                        : (is_string($ch['amount']) ? $ch['amount'] : json_encode($ch['amount'], SHEET_JSON_FLAGS)),
                ];
            }
            usort($canonical, static function (array $a, array $b): int {
                return strcmp(
                    implode('|', [$a['uid'], $a['paymentType'], $a['year'], (string) $a['month']]),
                    implode('|', [$b['uid'], $b['paymentType'], $b['year'], (string) $b['month']])
                );
            });
            $payloadHash = hash('sha256', json_encode(
                ['paymentMethod' => $method, 'notes' => $notes, 'changes' => $canonical],
                SHEET_JSON_FLAGS
            ));
            $logId = 'sheet:' . hash('sha256', implode('|', [SHEET_SAVE_ACTION, $groupId, (string) $caller['uid'], $key]));

            $stmt = $pdo->prepare('SELECT fullName FROM users WHERE uid = :uid LIMIT 1');
            $stmt->execute([':uid' => (string) $caller['uid']]);
            $performedByName = (string) ($stmt->fetchColumn() ?: '');

            $insert = $pdo->prepare(
                'INSERT INTO audit_logs (logId, action, entityType, entityId, performedBy, performedByName, '
                . 'performedByRole, groupId, groupName, changesBeforeJson, changesAfterJson, ipAddress, '
                . 'userAgent, timestamp) VALUES (:logId, :action, :entityType, :entityId, :performedBy, '
                . ':performedByName, :performedByRole, :groupId, :groupName, :before, NULL, :ip, :ua, NOW())'
            );
            try {
                $insert->execute([
                    ':logId' => $logId,
                    ':action' => SHEET_SAVE_ACTION,
                    ':entityType' => 'group',
                    ':entityId' => $groupId,
                    ':performedBy' => (string) $caller['uid'],
                    ':performedByName' => $performedByName,
                    ':performedByRole' => (string) $caller['role'],
                    ':groupId' => $groupId,
                    ':groupName' => (string) $group['groupName'],
                    ':before' => json_encode([
                        'payloadHash' => $payloadHash,
                        'year' => $year,
                        'paymentMethod' => $method,
                        'changeCount' => count($changes),
                    ], SHEET_JSON_FLAGS),
                    ':ip' => isset($_SERVER['REMOTE_ADDR']) ? substr((string) $_SERVER['REMOTE_ADDR'], 0, 45) : null,
                    ':ua' => isset($_SERVER['HTTP_USER_AGENT']) ? (string) $_SERVER['HTTP_USER_AGENT'] : null,
                ]);
            } catch (PDOException $e) {
                if (($e->errorInfo[1] ?? null) !== 1062) {
                    throw $e;
                }
                // A replay. Only an exact replay gets the stored result.
                $stmt = $pdo->prepare(
                    'SELECT changesBeforeJson, changesAfterJson FROM audit_logs WHERE logId = :logId LIMIT 1'
                );
                $stmt->execute([':logId' => $logId]);
                $stored = $stmt->fetch();
                $before = $stored === false ? null : json_decode((string) $stored['changesBeforeJson'], true);
                if (!is_array($before) || !hash_equals((string) ($before['payloadHash'] ?? ''), $payloadHash)) {
                    throw new BnRefusal('This save key was already used for different changes.', 409);
                }
                $after = json_decode((string) $stored['changesAfterJson'], true);
                if (!is_array($after)) {
                    throw new RuntimeException('Stored sheet save result is unreadable.');
                }
                $after['replayed'] = true;
                return ['code' => 200, 'body' => $after, 'commit' => false, 'logId' => null];
            }
        }

        // 7. The scope gate: ONE grid for the batch's year, built inside this
        //    transaction before any row is written. Each cell is changed at
        //    most once per batch, so the pre-batch view is the right one.
        $grid = sheet_contribution_grid($pdo, $groupId, $year);
        $gridRows = [];
        foreach ($grid['rows'] as $row) {
            $gridRows[$row['uid']] = $row;
        }

        $rows = [];
        $okCount = 0;
        $refusedCount = 0;
        $addingMinor = 0;
        foreach ($changes as $ch) {
            $out = [
                'uid' => $ch['uid'],
                'paymentType' => $ch['paymentType'],
                'year' => $ch['year'],
                'month' => $ch['month'],
                'approvalStatus' => null,
                'paymentId' => null,
                'verifiedBefore' => null,
                // C2b: the entry a row that counted at once wrote (null while it waits); sheet.reverse uses it.
                'entryLogId' => null,
            ];
            try {
                $gridRow = $gridRows[$ch['uid']] ?? null;
                if ($gridRow === null) {
                    throw new BnRefusal('That member is not in this group.', 404);
                }
                $cell = $gridRow['cells'][$ch['paymentType'] === 'monthly_contribution' ? $ch['month'] : $ch['paymentType']];
                if (!$cell['editable']) {
                    throw new BnRefusal(SHEET_LOCK_REASONS[$cell['lockReason']], 409);
                }

                // The client always sends a string (D12): a JSON number could be
                // a float that the core would silently round to 2 dp.
                if (!is_string($ch['amount'])) {
                    throw new BnRefusal('amount must be a string like 1000.00', 422);
                }

                // 8. The all-years cap. The core only caps this year's row; the
                //    grid's seed `verified` is every year's approved seed money.
                $amountMinor = sheet_save_amount_minor($ch['amount']);
                if ($amountMinor !== null && $amountMinor > 0) {
                    $remainingMinor = max(
                        0,
                        money_to_minor($cell['due']) - money_to_minor($cell['verified']) - money_to_minor($cell['pending'])
                    );
                    if ($amountMinor > $remainingMinor) {
                        throw new BnRefusal(
                            'Payment exceeds the amount due. Outstanding on this obligation: '
                            . money_from_minor($remainingMinor) . '.',
                            422
                        );
                    }
                }

                // 9. The one money path. targetUid always (recordedManually
                //    follows SC7); the advance flag only for a month not yet
                //    started (SC8; the core re-derives it from the due date).
                $input = [
                    'paymentType' => $ch['paymentType'],
                    'paymentMethod' => $method,
                    'year' => $ch['year'],
                    'amount' => $ch['amount'],
                    'targetUid' => $ch['uid'],
                    'notes' => $notes,
                ];
                if ($ch['month'] !== null) {
                    $input['month'] = $ch['month'];
                }
                if (!empty($cell['advance'])) {
                    $input['isAdvancedPayment'] = true;
                }
                $result = payment_record_core($pdo, $caller, $groupId, $input);

                $okCount++;
                $addingMinor += money_to_minor($result['effect']['adding']);
                $out['status'] = 'ok';
                $out['reason'] = null;
                // C2 / S1 rule 7: the row's real status (an admin's row for another
                // member counts at once; their own row waits for another admin),
                // its id, and the core's own this-year verifiedBefore (the seed
                // effect below is overwritten with the all-years position).
                $out['approvalStatus'] = (string) $result['status'];
                $out['paymentId'] = (string) $result['payment']['paymentId'];
                $out['verifiedBefore'] = $result['effect']['verifiedBefore'];
                $out['entryLogId'] = $result['entryLogId'];
                $out['effect'] = [
                    'verified' => $result['effect']['verifiedBefore'],
                    'adding' => $result['effect']['adding'],
                    'newPendingTotal' => $result['effect']['newPendingTotal'],
                    'due' => $result['effect']['due'],
                ];
                // Seed money is owed once across ALL years: the core's figures
                // are this year's row only, so show the grid's all-years
                // position (the same one the cap above used).
                if ($ch['paymentType'] === 'seed_money') {
                    $out['effect']['verified'] = $cell['verified'];
                    $out['effect']['newPendingTotal'] = money_from_minor(
                        money_to_minor($cell['verified']) + money_to_minor($cell['pending'])
                        + money_to_minor($result['effect']['adding'])
                    );
                    $out['effect']['due'] = $cell['due'];
                }
            } catch (BnRefusal $e) {
                $refusedCount++;
                $out['status'] = 'refused';
                $out['reason'] = $e->publicMessage;
                $out['effect'] = null;
            }
            $rows[] = $out;
        }

        $commit = $mode === 'save' && $refusedCount === 0;
        foreach ($rows as &$r) {
            if ($r['status'] === 'ok' && $commit) {
                $r['status'] = 'saved';
            }
            $r['result'] = $r['status'] === 'refused' ? 'refused: ' . $r['reason'] : $r['status'];
        }
        unset($r);

        $body = [
            'saved' => $commit,
            'replayed' => false,
            'mode' => $mode,
            'groupId' => $groupId,
            'year' => $year,
            'paymentMethod' => $method,
            'rows' => $rows,
            'totals' => [
                'count' => count($rows),
                'ok' => $okCount,
                'refused' => $refusedCount,
                'adding' => money_from_minor($addingMinor),
            ],
        ];

        if ($commit) {
            $stmt = $pdo->prepare('UPDATE audit_logs SET changesAfterJson = :after WHERE logId = :logId');
            $stmt->execute([':after' => json_encode($body, SHEET_JSON_FLAGS), ':logId' => $logId]);
        }

        return ['code' => $commit ? 201 : 200, 'body' => $body, 'commit' => $commit, 'logId' => $logId];
    }
}

if (!function_exists('sheet_save_contributions')) {
    /**
     * POST sheet.saveContributions — record several contribution payments at
     * once (SHEETS_PLAN task 6, D2/D3/D5/D7/D8).
     *
     * Body: {groupId, mode: validate|save, idempotencyKey (UUID), paymentMethod,
     * notes?, changes[{uid, paymentType, year, month, amount}]}.
     *
     * Every row goes through payment_record_core and ADDS to the cell (D2,
     * D3). C2: a row for ANOTHER member counts at once (approved by the saving
     * admin, in this transaction); the admin's own row stays a PENDING claim
     * for a different admin (unless the group has no other admin). Each row
     * reports approvalStatus + paymentId. All-or-nothing: validate, or any refused
     * row, rolls the whole batch back (no audit row either, so a retry with
     * the same key works). A save commits every row plus one audit row whose
     * key makes a retry return the stored result (replayed:true).
     * A PDOException is a 500 for the whole batch, never a row reason.
     *
     * Codes: 201 a committed save; 200 validate, a refused batch (saved:false)
     * and a replay; 409 a key reused for different changes; 422 shape.
     */
    function sheet_save_contributions(): void
    {
        $body = read_json_body();

        // 1. Shape.
        $groupId = $body['groupId'] ?? '';
        if (!is_string($groupId) || $groupId === '') {
            json_error('groupId is required.', 422);
        }
        $mode = $body['mode'] ?? '';
        if (!in_array($mode, ['validate', 'save'], true)) {
            json_error('mode must be validate or save.', 422);
        }
        $key = $body['idempotencyKey'] ?? '';
        if (!is_string($key)
            || preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $key) !== 1) {
            json_error('idempotencyKey must be a UUID.', 422);
        }
        $key = strtolower($key);
        $method = $body['paymentMethod'] ?? '';
        if (!in_array($method, PAYMENT_METHODS, true)) {
            json_error('paymentMethod must be one of: cash, bank_transfer, mobile_money.', 422);
        }
        $notes = $body['notes'] ?? null;
        if ($notes !== null && !is_string($notes)) {
            json_error('notes must be text.', 422);
        }
        $notes = $notes !== null && trim($notes) !== '' ? trim($notes) : null;
        $rawChanges = $body['changes'] ?? null;
        if (!is_array($rawChanges) || !array_is_list($rawChanges)) {
            json_error('changes must be a list.', 422);
        }
        // The size limit BEFORE walking the entries (no unbounded work).
        if (count($rawChanges) < 1 || count($rawChanges) > SHEET_SAVE_MAX_CHANGES) {
            json_error('A save takes between 1 and ' . SHEET_SAVE_MAX_CHANGES . ' changes.', 422);
        }
        $changes = [];
        foreach ($rawChanges as $i => $ch) {
            $n = $i + 1;
            if (!is_array($ch)) {
                json_error("Change {$n}: must be an object.", 422);
            }
            $uid = $ch['uid'] ?? '';
            if (!is_string($uid) || trim($uid) === '') {
                json_error("Change {$n}: uid is required.", 422);
            }
            $type = $ch['paymentType'] ?? '';
            if (!in_array($type, PAYMENT_TYPES, true)) {
                json_error("Change {$n}: paymentType must be one of: seed_money, monthly_contribution, service_fee.", 422);
            }
            $month = null;
            if ($type === 'monthly_contribution') {
                $month = $ch['month'] ?? '';
                if (!in_array($month, PAYMENT_MONTHS, true)) {
                    json_error("Change {$n}: month is required for a monthly contribution and must be a calendar month.", 422);
                }
            }
            $rawYear = $ch['year'] ?? null;
            if (!(is_int($rawYear) || (is_string($rawYear) && preg_match('/^\d{4}$/', $rawYear) === 1))
                || (int) $rawYear < 2000 || (int) $rawYear > 2100) {
                json_error("Change {$n}: year is not a valid year.", 422);
            }
            if (!array_key_exists('amount', $ch)) {
                json_error("Change {$n}: amount is required.", 422);
            }
            $changes[] = [
                'uid' => trim($uid),
                'paymentType' => $type,
                'year' => (int) $rawYear,
                'month' => $month,
                'amount' => $ch['amount'],
            ];
        }

        // 2. The gate (403 / 402 lapsed group, as every POST write).
        $caller = require_role($groupId, PAYMENT_ADMIN_ROLES);

        // 3. Batch rules (the 1-200 count is checked in step 1).
        $seen = [];
        $year = $changes[0]['year'];
        foreach ($changes as $i => $ch) {
            if ($ch['year'] !== $year) {
                json_error('All changes in one save must be for the same year.', 422);
            }
            $cellKey = implode('|', [$ch['uid'], $ch['paymentType'], $ch['year'], (string) $ch['month']]);
            if (isset($seen[$cellKey])) {
                json_error('Change ' . ($i + 1) . ': the same cell is changed twice in one save.', 422);
            }
            $seen[$cellKey] = true;
        }
        if ($notes !== null && strlen($notes) > SHEET_SAVE_NOTES_MAX_BYTES) {
            json_error('notes is too long.', 422);
        }

        // 4. One transaction for the batch.
        $pdo = getDbConnection();
        $pdo->beginTransaction();
        try {
            $outcome = sheet_save_contributions_in_tx(
                $pdo, $caller, $groupId, $mode, $key, $method, $notes, $year, $changes
            );
            if ($outcome['commit']) {
                $pdo->commit();
            } else {
                $pdo->rollBack();
            }
        } catch (BnRefusal $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            json_error($e->publicMessage, $e->httpCode);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        json_response($outcome['body'], $outcome['code']);
    }
}

// Members tab (SHEETS_PLAN task 7, D9): contact details only — never role,
// status or money. The next-of-kin fields live on `users` (per person), so an
// edit here shows in every group that person belongs to, exactly as
// members.update does.
const SHEET_MEMBER_FIELDS = ['phone', 'whatsappNumber', 'nextOfKinName', 'nextOfKinPhone', 'nextOfKinRelationship'];
const SHEET_MEMBERS_ACTION = 'sheet.saveMembers';

if (!function_exists('sheet_members')) {
    /**
     * GET sheet.members?groupId — one row per member of THIS group: uid and
     * fullName (read only) plus the five editable contact fields. Admins only.
     */
    function sheet_members(): void
    {
        $groupId = (string) ($_GET['groupId'] ?? '');
        if ($groupId === '') {
            json_error('groupId is required.', 422);
        }

        require_role($groupId, ['admin', 'senior_admin', 'treasurer']);

        $stmt = getDbConnection()->prepare(
            'SELECT members.uid, members.fullName, members.phone, members.whatsappNumber, '
            . 'users.nextOfKinName, users.nextOfKinPhone, users.nextOfKinRelationship '
            . 'FROM members JOIN users ON users.uid = members.uid '
            . 'WHERE members.groupId = :groupId ORDER BY members.joinedAt ASC, members.uid ASC'
        );
        $stmt->execute([':groupId' => $groupId]);

        json_response(['groupId' => $groupId, 'rows' => $stmt->fetchAll()]);
    }
}

if (!function_exists('sheet_save_members_in_tx')) {
    /**
     * The body of a Members-tab save, inside the handler's open transaction.
     * Never begins, commits or rolls back; the handler does that from the
     * result. Mirrors sheet_save_contributions_in_tx (D7, D8, SC6).
     *
     * @param array $changes normalised: uid, field, value (string|null, raw)
     * @return array{code: int, body: array, commit: bool}
     * @throws BnRefusal for a whole-batch refusal (404 group, 409 key reuse)
     */
    function sheet_save_members_in_tx(PDO $pdo, array $caller, string $groupId, string $mode, string $key,
        array $changes): array
    {
        // Lock the group FIRST: Members-tab saves on one group serialise here.
        $stmt = $pdo->prepare('SELECT groupId, groupName FROM `groups` WHERE groupId = :groupId FOR UPDATE');
        $stmt->execute([':groupId' => $groupId]);
        $group = $stmt->fetch();
        if ($group === false) {
            throw new BnRefusal('Group not found.', 404);
        }

        // The before values, locked (the members row of THIS group and the
        // person's users row, which other groups share). A uid with no row
        // here is not a member of this group.
        $uids = array_values(array_unique(array_column($changes, 'uid')));
        $placeholders = [];
        $params = [':groupId' => $groupId];
        foreach ($uids as $i => $u) {
            $placeholders[] = ":u{$i}";
            $params[":u{$i}"] = $u;
        }
        $stmt = $pdo->prepare(
            'SELECT members.uid, members.phone, members.whatsappNumber, users.nextOfKinName, '
            . 'users.nextOfKinPhone, users.nextOfKinRelationship '
            . 'FROM members JOIN users ON users.uid = members.uid '
            . 'WHERE members.groupId = :groupId AND members.uid IN (' . implode(', ', $placeholders) . ') FOR UPDATE'
        );
        $stmt->execute($params);
        $current = [];
        foreach ($stmt->fetchAll() as $r) {
            $current[$r['uid']] = $r;
        }

        // Save mode: the audit row before any write. Its primary key is the
        // idempotency key, so a replay collides here (SC6, D8).
        $logId = null;
        if ($mode === 'save') {
            $canonical = [];
            $beforeValues = [];
            foreach ($changes as $ch) {
                $canonical[] = ['uid' => $ch['uid'], 'field' => $ch['field'], 'value' => $ch['value']];
                if (isset($current[$ch['uid']]) && in_array($ch['field'], SHEET_MEMBER_FIELDS, true)) {
                    $beforeValues[] = [
                        'uid' => $ch['uid'],
                        'field' => $ch['field'],
                        'value' => $current[$ch['uid']][$ch['field']],
                    ];
                }
            }
            usort($canonical, static function (array $a, array $b): int {
                return strcmp($a['uid'] . '|' . $a['field'], $b['uid'] . '|' . $b['field']);
            });
            $payloadHash = hash('sha256', json_encode(['changes' => $canonical], SHEET_JSON_FLAGS));
            $logId = 'sheet:' . hash('sha256', implode('|', [SHEET_MEMBERS_ACTION, $groupId, (string) $caller['uid'], $key]));

            $stmt = $pdo->prepare('SELECT fullName FROM users WHERE uid = :uid LIMIT 1');
            $stmt->execute([':uid' => (string) $caller['uid']]);
            $performedByName = (string) ($stmt->fetchColumn() ?: '');

            $insert = $pdo->prepare(
                'INSERT INTO audit_logs (logId, action, entityType, entityId, performedBy, performedByName, '
                . 'performedByRole, groupId, groupName, changesBeforeJson, changesAfterJson, ipAddress, '
                . 'userAgent, timestamp) VALUES (:logId, :action, :entityType, :entityId, :performedBy, '
                . ':performedByName, :performedByRole, :groupId, :groupName, :before, NULL, :ip, :ua, NOW())'
            );
            try {
                $insert->execute([
                    ':logId' => $logId,
                    ':action' => SHEET_MEMBERS_ACTION,
                    ':entityType' => 'group',
                    ':entityId' => $groupId,
                    ':performedBy' => (string) $caller['uid'],
                    ':performedByName' => $performedByName,
                    ':performedByRole' => (string) $caller['role'],
                    ':groupId' => $groupId,
                    ':groupName' => (string) $group['groupName'],
                    ':before' => json_encode([
                        'payloadHash' => $payloadHash,
                        'changeCount' => count($changes),
                        'before' => $beforeValues,
                    ], SHEET_JSON_FLAGS),
                    ':ip' => isset($_SERVER['REMOTE_ADDR']) ? substr((string) $_SERVER['REMOTE_ADDR'], 0, 45) : null,
                    ':ua' => isset($_SERVER['HTTP_USER_AGENT']) ? (string) $_SERVER['HTTP_USER_AGENT'] : null,
                ]);
            } catch (PDOException $e) {
                if (($e->errorInfo[1] ?? null) !== 1062) {
                    throw $e;
                }
                // A replay. Only an exact replay gets the stored result.
                $stmt = $pdo->prepare(
                    'SELECT changesBeforeJson, changesAfterJson FROM audit_logs WHERE logId = :logId LIMIT 1'
                );
                $stmt->execute([':logId' => $logId]);
                $stored = $stmt->fetch();
                $before = $stored === false ? null : json_decode((string) $stored['changesBeforeJson'], true);
                if (!is_array($before) || !hash_equals((string) ($before['payloadHash'] ?? ''), $payloadHash)) {
                    throw new BnRefusal('This save key was already used for different changes.', 409);
                }
                $after = json_decode((string) $stored['changesAfterJson'], true);
                if (!is_array($after)) {
                    throw new RuntimeException('Stored sheet save result is unreadable.');
                }
                $after['replayed'] = true;
                return ['code' => 200, 'body' => $after, 'commit' => false];
            }
        }

        $rows = [];
        $okCount = 0;
        $refusedCount = 0;
        foreach ($changes as $ch) {
            $out = ['uid' => $ch['uid'], 'field' => $ch['field'], 'before' => null, 'after' => null];
            try {
                if (!in_array($ch['field'], SHEET_MEMBER_FIELDS, true)) {
                    throw new BnRefusal(
                        'Only phone, WhatsApp number and next-of-kin details can be edited in the Sheet view.',
                        422
                    );
                }
                $cur = $current[$ch['uid']] ?? null;
                if ($cur === null) {
                    throw new BnRefusal('That member is not in this group.', 404);
                }
                $out['before'] = $cur[$ch['field']];
                member_update_contacts_core($pdo, $groupId, $ch['uid'], [$ch['field'] => $ch['value']]);
                $out['after'] = member_optional_text($ch['value']);
                $okCount++;
                $out['status'] = 'ok';
                $out['reason'] = null;
            } catch (BnRefusal $e) {
                $refusedCount++;
                $out['status'] = 'refused';
                $out['reason'] = $e->publicMessage;
            }
            $rows[] = $out;
        }

        $commit = $mode === 'save' && $refusedCount === 0;
        foreach ($rows as &$r) {
            if ($r['status'] === 'ok' && $commit) {
                $r['status'] = 'saved';
            }
            $r['result'] = $r['status'] === 'refused' ? 'refused: ' . $r['reason'] : $r['status'];
        }
        unset($r);

        $body = [
            'saved' => $commit,
            'replayed' => false,
            'mode' => $mode,
            'groupId' => $groupId,
            'rows' => $rows,
            'totals' => [
                'count' => count($rows),
                'ok' => $okCount,
                'refused' => $refusedCount,
            ],
        ];

        if ($commit) {
            $stmt = $pdo->prepare('UPDATE audit_logs SET changesAfterJson = :after WHERE logId = :logId');
            $stmt->execute([':after' => json_encode($body, SHEET_JSON_FLAGS), ':logId' => $logId]);
        }

        return ['code' => $commit ? 201 : 200, 'body' => $body, 'commit' => $commit];
    }
}

if (!function_exists('sheet_save_members')) {
    /**
     * POST sheet.saveMembers — edit several members' contact details at once
     * (SHEETS_PLAN task 7, D7/D8/D9).
     *
     * Body: {groupId, mode: validate|save, idempotencyKey (UUID),
     * changes[{uid, field, value}]}. value is a string or null (blank or null
     * clears the field). Every row goes through member_update_contacts_core,
     * the same write as members.update, restricted to SHEET_MEMBER_FIELDS.
     * All-or-nothing: validate, or any refused row, rolls the whole batch back
     * (no audit row either, so a retry with the same key works). A save
     * commits every row plus one audit row whose key makes a retry return the
     * stored result (replayed:true). A PDOException is a 500 for the whole
     * batch, never a row reason.
     *
     * Codes: 201 a committed save; 200 validate, a refused batch (saved:false)
     * and a replay; 409 a key reused for different changes; 422 shape.
     */
    function sheet_save_members(): void
    {
        $body = read_json_body();

        // 1. Shape.
        $groupId = $body['groupId'] ?? '';
        if (!is_string($groupId) || $groupId === '') {
            json_error('groupId is required.', 422);
        }
        $mode = $body['mode'] ?? '';
        if (!in_array($mode, ['validate', 'save'], true)) {
            json_error('mode must be validate or save.', 422);
        }
        $key = $body['idempotencyKey'] ?? '';
        if (!is_string($key)
            || preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $key) !== 1) {
            json_error('idempotencyKey must be a UUID.', 422);
        }
        $key = strtolower($key);
        $rawChanges = $body['changes'] ?? null;
        if (!is_array($rawChanges) || !array_is_list($rawChanges)) {
            json_error('changes must be a list.', 422);
        }
        // The size limit BEFORE walking the entries (no unbounded work).
        if (count($rawChanges) < 1 || count($rawChanges) > SHEET_SAVE_MAX_CHANGES) {
            json_error('A save takes between 1 and ' . SHEET_SAVE_MAX_CHANGES . ' changes.', 422);
        }
        $changes = [];
        foreach ($rawChanges as $i => $ch) {
            $n = $i + 1;
            if (!is_array($ch)) {
                json_error("Change {$n}: must be an object.", 422);
            }
            $uid = $ch['uid'] ?? '';
            if (!is_string($uid) || trim($uid) === '') {
                json_error("Change {$n}: uid is required.", 422);
            }
            $field = $ch['field'] ?? '';
            if (!is_string($field) || preg_match('/^[A-Za-z][A-Za-z0-9_]{0,63}$/', $field) !== 1) {
                json_error("Change {$n}: field is required.", 422);
            }
            // A non-string would be stored as NULL by member_optional_text,
            // silently clearing the field: refuse it here.
            if (!array_key_exists('value', $ch) || !($ch['value'] === null || is_string($ch['value']))) {
                json_error("Change {$n}: value must be text or null.", 422);
            }
            $changes[] = ['uid' => trim($uid), 'field' => $field, 'value' => $ch['value']];
        }

        // 2. The gate (403 / 402 lapsed group, as every POST write).
        $caller = require_role($groupId, ['admin', 'senior_admin', 'treasurer']);

        // 3. One change per member and field.
        $seen = [];
        foreach ($changes as $i => $ch) {
            $cellKey = $ch['uid'] . '|' . $ch['field'];
            if (isset($seen[$cellKey])) {
                json_error('Change ' . ($i + 1) . ': the same field of the same member is changed twice in one save.', 422);
            }
            $seen[$cellKey] = true;
        }

        // 4. One transaction for the batch.
        $pdo = getDbConnection();
        $pdo->beginTransaction();
        try {
            $outcome = sheet_save_members_in_tx($pdo, $caller, $groupId, $mode, $key, $changes);
            if ($outcome['commit']) {
                $pdo->commit();
            } else {
                $pdo->rollBack();
            }
        } catch (BnRefusal $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            json_error($e->publicMessage, $e->httpCode);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        json_response($outcome['body'], $outcome['code']);
    }
}

if (!function_exists('sheet_reverse_contributions')) {
    /**
     * POST sheet.reverse {groupId, logId, reason, preview?} - C2b (S1 item 13, owner Q4 "sheet bulk saves
     * reversible the same way"): undo every row a committed Sheet save COUNTED, all-or-nothing. Chair /
     * treasurer only. Each row goes through payment_reverse_core_in_tx with that row's own entry, so a
     * row changed after the batch (a later top-up, a reversal, a pending claim) refuses the whole batch
     * (409, nothing written). Rows that were waiting for another admin wrote no entry and are left alone.
     * A save made before rows carried entryLogId is refused (409).
     */
    function sheet_reverse_contributions(): void
    {
        $body = read_json_body();
        $groupId = $body['groupId'] ?? '';
        $logId = $body['logId'] ?? '';
        if (!is_string($groupId) || $groupId === '' || !is_string($logId) || $logId === '') {
            json_error('groupId and logId are required.', 422);
        }
        $preview = ($body['preview'] ?? false) === true;

        $caller = require_role($groupId, MONEY_REVERSE_ROLES);
        try {
            $reason = $preview ? 'preview' : money_reversal_reason_or_refuse($body);
        } catch (BnRefusal $e) {
            json_error($e->publicMessage, $e->httpCode);
        }

        $pdo = getDbConnection();
        $result = money_reversal_run($pdo, $groupId, $preview, function () use ($pdo, $caller, $groupId, $logId, $reason) {
            $stmt = $pdo->prepare(
                'SELECT changesAfterJson FROM audit_logs WHERE logId = :l AND groupId = :g AND action = :a LIMIT 1'
            );
            $stmt->execute([':l' => $logId, ':g' => $groupId, ':a' => SHEET_SAVE_ACTION]);
            $raw = $stmt->fetchColumn();
            $saved = $raw === false ? null : json_decode((string) $raw, true);
            if (!is_array($saved) || ($saved['saved'] ?? false) !== true || !is_array($saved['rows'] ?? null)) {
                throw new BnRefusal('Sheet save not found.', 404);
            }

            $targets = [];
            foreach ($saved['rows'] as $row) {
                if (($row['status'] ?? '') !== 'saved') {
                    continue;
                }
                if (!array_key_exists('entryLogId', $row)) {
                    throw new BnRefusal(
                        'This Sheet save was made before reversals existed; reverse its payments one by one.',
                        409
                    );
                }
                if ($row['entryLogId'] !== null) {
                    $targets[] = [(string) $row['paymentId'], (string) $row['entryLogId']];
                }
            }
            if ($targets === []) {
                throw new BnRefusal('Nothing in this Sheet save was counted, so there is nothing to reverse.', 409);
            }

            $done = [];
            $totalMinor = 0;
            foreach ($targets as [$paymentId, $entryLogId]) {
                $r = payment_reverse_core_in_tx($pdo, $caller, $groupId, $paymentId, $entryLogId, $reason, $logId);
                $totalMinor += money_to_minor($r['amount']);
                $done[] = [
                    'paymentId' => $paymentId,
                    'uid' => $r['uid'],
                    'amount' => $r['amount'],
                    'penaltyAmount' => $r['penaltyAmount'],
                    'selfReversed' => $r['selfReversed'],
                ];
            }

            return ['rows' => $done, 'count' => count($done), 'total' => money_from_minor($totalMinor)];
        });

        json_response(['preview' => $preview, 'logId' => $logId] + $result);
    }
}
