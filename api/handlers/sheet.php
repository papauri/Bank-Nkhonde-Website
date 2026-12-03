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
        $owedMonths = payment_cycle_months_to_date($rules, $year);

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
            'SELECT uid, fullName, status FROM members WHERE groupId = :groupId ORDER BY fullName, uid'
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

            foreach ($columns as $col) {
                $key = $col['key'];
                $type = $col['paymentType'];
                $month = $col['month'];
                $a = $acc[$uid][$key] ?? null;

                if ($type === 'seed_money') {
                    $dueMinor = $seedDueMinor;
                    $configured = $seedDueMinor !== null && $seedDueMinor > 0;
                    $inWindow = true;
                    $counts = true;
                    $inTotals = true;
                    $advance = false;
                } elseif ($type === 'service_fee') {
                    // my_obligations has no fee at all unless it is required.
                    $dueMinor = $feeDueMinor;
                    $configured = $feeRequired && $feeDueMinor !== null && $feeDueMinor > 0;
                    $inWindow = true;
                    $counts = $feeRequired;
                    $inTotals = $feeRequired;
                    $advance = false;
                } else {
                    $dueMinor = $monthlyDueMinor;
                    $configured = $monthlyDueMinor !== null && $monthlyDueMinor > 0;
                    $inWindow = in_array($month, $windowMonths, true);
                    $counts = in_array($month, $owedMonths, true);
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

        json_response($grid);
    }
}
