<?php
/**
 * Group expenses (SIMPLIFY_PLAN C3, S2 items 9 + 10): money the GROUP spends,
 * not a member's - bank charges, transfer fees, other costs.
 *
 *   expenses.list   GET  admin roles: every row newest first, names, totals.
 *   expenses.record POST admin roles: one expense, idempotent on idempotencyKey.
 *   expenses.void   POST admin roles: marks a row void with a reason. Never DELETE.
 *
 * THIS FILE MOVES REAL MONEY. Amounts are integer minor units via
 * api/lib/money.php; no float ever touches an amount. Every write is one
 * transaction that locks the `groups` row FOR UPDATE first, then checks, then
 * writes. A refusal rolls back: nothing is written.
 *
 * Cash: payment_group_cash_position (payments.php) and cycle_shareout_cash_held
 * (cycle.php) subtract the non-voided rows. Screens never subtract again.
 *
 * Dates use the DATABASE clock (CURDATE(); the session zone is Malawi time,
 * config/database.php) so "today" agrees with cycle_payouts.cycleEndDate,
 * which is written with NOW().
 *
 * Requires payments.php first (PAYMENT_ADMIN_ROLES, payment_write_audit).
 */

require_once __DIR__ . '/../lib/http.php';
require_once __DIR__ . '/../lib/session.php';
require_once __DIR__ . '/../lib/money.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/payments.php';

const EXPENSE_CATEGORIES = ['bank_charge', 'transfer_fee', 'other'];

if (!function_exists('expense_row_out')) {
    /** One group_expenses row (joined with names) as the API shows it; money as a string. */
    function expense_row_out(array $row): array
    {
        return [
            'expenseId' => (string) $row['expenseId'],
            'groupId' => (string) $row['groupId'],
            'expenseDate' => (string) $row['expenseDate'],
            'amount' => money_from_minor(money_to_minor(trim((string) $row['amount']))),
            'category' => (string) $row['category'],
            'note' => $row['note'] === null ? null : (string) $row['note'],
            'recordedBy' => (string) $row['recordedBy'],
            'recordedByName' => $row['recordedByName'] === null ? null : (string) $row['recordedByName'],
            'createdAt' => (string) $row['createdAt'],
            'voidedAt' => $row['voidedAt'] === null ? null : (string) $row['voidedAt'],
            'voidedBy' => $row['voidedBy'] === null ? null : (string) $row['voidedBy'],
            'voidedByName' => $row['voidedByName'] === null ? null : (string) $row['voidedByName'],
            'voidReason' => $row['voidReason'] === null ? null : (string) $row['voidReason'],
        ];
    }
}

if (!function_exists('expense_select_sql')) {
    function expense_select_sql(): string
    {
        return 'SELECT ge.expenseId, ge.groupId, ge.expenseDate, ge.amount, ge.category, ge.note, ge.recordedBy, '
            . 'ru.fullName AS recordedByName, ge.createdAt, ge.voidedAt, ge.voidedBy, vu.fullName AS voidedByName, '
            . 'ge.voidReason FROM group_expenses ge '
            . 'LEFT JOIN users ru ON ru.uid = ge.recordedBy LEFT JOIN users vu ON vu.uid = ge.voidedBy ';
    }
}

if (!function_exists('expense_fetch')) {
    function expense_fetch(PDO $pdo, string $expenseId): ?array
    {
        $stmt = $pdo->prepare(expense_select_sql() . 'WHERE ge.expenseId = :e LIMIT 1');
        $stmt->execute([':e' => $expenseId]);
        $row = $stmt->fetch();

        return $row === false ? null : $row;
    }
}

if (!function_exists('expense_fetch_by_key')) {
    function expense_fetch_by_key(PDO $pdo, string $groupId, string $key): ?array
    {
        $stmt = $pdo->prepare(expense_select_sql() . 'WHERE ge.groupId = :g AND ge.idempotencyKey = :k LIMIT 1');
        $stmt->execute([':g' => $groupId, ':k' => $key]);
        $row = $stmt->fetch();

        return $row === false ? null : $row;
    }
}

if (!function_exists('expense_in_settled_window')) {
    /**
     * True when the date falls inside a share-out already settled: CAST(date AS DATETIME) <
     * MAX(cycleEndDate) of the group's settled cycle_payouts (windows are end-exclusive).
     * Compared in SQL, on the DB clock.
     */
    function expense_in_settled_window(PDO $pdo, string $groupId, string $expenseDate): bool
    {
        $stmt = $pdo->prepare(
            'SELECT CAST(:d AS DATETIME) < MAX(cycleEndDate) FROM cycle_payouts '
            . "WHERE groupId = :g AND status = 'settled'"
        );
        $stmt->execute([':d' => $expenseDate, ':g' => $groupId]);

        return (int) $stmt->fetchColumn() === 1;
    }
}

if (!function_exists('expense_lock_group')) {
    function expense_lock_group(PDO $pdo, string $groupId): void
    {
        $lock = $pdo->prepare('SELECT groupId FROM `groups` WHERE groupId = :g FOR UPDATE');
        $lock->execute([':g' => $groupId]);
        if ($lock->fetch() === false) {
            throw new BnRefusal('Group not found.', 404);
        }
    }
}

if (!function_exists('expenses_list')) {
    /** GET expenses.list {groupId} - admin roles. Newest first; totals as money strings. */
    function expenses_list(): void
    {
        $groupId = (string) ($_GET['groupId'] ?? '');
        if ($groupId === '') {
            json_error('groupId is required.', 422);
        }
        require_role($groupId, PAYMENT_ADMIN_ROLES);

        $pdo = getDbConnection();
        $stmt = $pdo->prepare(expense_select_sql()
            . 'WHERE ge.groupId = :g ORDER BY ge.expenseDate DESC, ge.createdAt DESC, ge.expenseId DESC');
        $stmt->execute([':g' => $groupId]);

        $rows = [];
        $totalMinor = 0;
        $voidedMinor = 0;
        $count = 0;
        foreach ($stmt->fetchAll() as $row) {
            $minor = money_to_minor(trim((string) $row['amount']));
            if ($row['voidedAt'] === null) {
                $totalMinor += $minor;
                $count++;
            } else {
                $voidedMinor += $minor;
            }
            $rows[] = expense_row_out($row);
        }

        json_response([
            'expenses' => $rows,
            'totals' => [
                'total' => money_from_minor($totalMinor),
                'count' => $count,
                'voided' => money_from_minor($voidedMinor),
            ],
        ]);
    }
}

if (!function_exists('expenses_record')) {
    /**
     * POST expenses.record {groupId, expenseDate, amount, category, note?, idempotencyKey?} - admin roles.
     * 201 with the new row; a repeated idempotencyKey returns the FIRST row (200, duplicate:true).
     */
    function expenses_record(): void
    {
        $body = read_json_body();
        $groupId = is_string($body['groupId'] ?? null) ? $body['groupId'] : '';
        if ($groupId === '') {
            json_error('groupId is required.', 422);
        }
        $caller = require_role($groupId, PAYMENT_ADMIN_ROLES);

        $amountRaw = $body['amount'] ?? null;
        $amount = is_string($amountRaw) || is_int($amountRaw) ? trim((string) $amountRaw) : '';
        if (!preg_match('/^\d{1,13}(\.\d{1,2})?$/', $amount)) {
            json_error('Enter the amount as a number with at most 2 decimals.', 422);
        }
        $amountMinor = money_to_minor($amount);
        if ($amountMinor <= 0) {
            json_error('The amount must be more than zero.', 422);
        }

        $expenseDate = is_string($body['expenseDate'] ?? null) ? trim($body['expenseDate']) : '';
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $expenseDate, $d)
            || !checkdate((int) $d[2], (int) $d[3], (int) $d[1])) {
            json_error('Enter the expense date as YYYY-MM-DD.', 422);
        }

        $category = is_string($body['category'] ?? null) ? $body['category'] : '';
        if (!in_array($category, EXPENSE_CATEGORIES, true)) {
            json_error('Choose a category: bank charge, transfer fee or other.', 422);
        }

        $noteRaw = $body['note'] ?? null;
        if ($noteRaw !== null && !is_string($noteRaw)) {
            json_error('The note must be text.', 422);
        }
        $note = $noteRaw === null ? null : trim($noteRaw);
        if ($note === '') {
            $note = null;
        }
        if ($note !== null && mb_strlen($note, 'UTF-8') > 255) {
            json_error('The note can be at most 255 characters.', 422);
        }

        $keyRaw = $body['idempotencyKey'] ?? null;
        if ($keyRaw !== null && !is_string($keyRaw)) {
            json_error('idempotencyKey must be text.', 422);
        }
        $key = $keyRaw === null || $keyRaw === '' ? null : $keyRaw;
        if ($key !== null && strlen($key) > 64) {
            json_error('idempotencyKey can be at most 64 characters.', 422);
        }

        $pdo = getDbConnection();
        $pdo->beginTransaction();
        try {
            expense_lock_group($pdo, $groupId);

            // A retry of a request that already landed: the first row, whatever happened since.
            if ($key !== null) {
                $existing = expense_fetch_by_key($pdo, $groupId, $key);
                if ($existing !== null) {
                    $pdo->rollBack();
                    json_response(['expense' => expense_row_out($existing), 'duplicate' => true]);
                }
            }

            $today = (string) $pdo->query('SELECT CURDATE()')->fetchColumn();
            if ($expenseDate > $today) {
                throw new BnRefusal('The expense date cannot be in the future.', 422);
            }

            $stmt = $pdo->prepare('SELECT cycleDurationStartDate FROM group_rules WHERE groupId = :g LIMIT 1');
            $stmt->execute([':g' => $groupId]);
            $cycleStart = $stmt->fetchColumn();
            if ($cycleStart !== false && $cycleStart !== null && (string) $cycleStart !== ''
                && $expenseDate < substr((string) $cycleStart, 0, 10)) {
                throw new BnRefusal('The expense date is before the current cycle started ('
                    . substr((string) $cycleStart, 0, 10) . ').', 422);
            }

            if (expense_in_settled_window($pdo, $groupId, $expenseDate)) {
                throw new BnRefusal('This date falls inside a cycle that has already been shared out. '
                    . 'If the share-out was settled today, record the expense with tomorrow\'s date.', 409);
            }

            $expenseId = bin2hex(random_bytes(16));
            $insert = $pdo->prepare(
                'INSERT INTO group_expenses (expenseId, groupId, expenseDate, amount, category, note, recordedBy, '
                . 'createdAt, idempotencyKey) VALUES (:e, :g, :d, :a, :c, :n, :r, NOW(), :k)'
            );
            $insert->execute([
                ':e' => $expenseId,
                ':g' => $groupId,
                ':d' => $expenseDate,
                ':a' => money_from_minor($amountMinor),
                ':c' => $category,
                ':n' => $note,
                ':r' => (string) $caller['uid'],
                ':k' => $key,
            ]);

            payment_write_audit($pdo, $caller, $groupId, 'exp-rec:' . bin2hex(random_bytes(16)),
                'expense.recorded', 'group_expense', $expenseId, null, [
                    'expenseDate' => $expenseDate,
                    'amount' => money_from_minor($amountMinor),
                    'category' => $category,
                    'note' => $note,
                ]);

            $row = expense_fetch($pdo, $expenseId);
            $pdo->commit();
        } catch (BnRefusal $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            json_error($e->publicMessage, $e->httpCode);
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            // The same idempotencyKey landed first (uq_group_expenses_idem): answer with that row.
            if ($key !== null && (int) ($e->errorInfo[1] ?? 0) === 1062
                && strpos($e->getMessage(), 'uq_group_expenses_idem') !== false) {
                $existing = expense_fetch_by_key($pdo, $groupId, $key);
                if ($existing !== null) {
                    json_response(['expense' => expense_row_out($existing), 'duplicate' => true]);
                }
            }
            throw $e;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        json_response(['expense' => expense_row_out($row), 'duplicate' => false], 201);
    }
}

if (!function_exists('expenses_void')) {
    /**
     * POST expenses.void {expenseId, reason} - admin roles. The group comes from the expense row,
     * never from the body. Sets voidedAt/voidedBy/voidReason; the row is kept.
     */
    function expenses_void(): void
    {
        $body = read_json_body();
        $expenseId = is_string($body['expenseId'] ?? null) ? $body['expenseId'] : '';
        if ($expenseId === '') {
            json_error('expenseId is required.', 422);
        }

        $pdo = getDbConnection();
        $stmt = $pdo->prepare('SELECT groupId FROM group_expenses WHERE expenseId = :e LIMIT 1');
        $stmt->execute([':e' => $expenseId]);
        $groupId = $stmt->fetchColumn();
        if ($groupId === false) {
            json_error('Expense not found.', 404);
        }
        $groupId = (string) $groupId;
        $caller = require_role($groupId, PAYMENT_ADMIN_ROLES);

        $reason = is_string($body['reason'] ?? null) ? trim($body['reason']) : '';
        $reasonLength = mb_strlen($reason, 'UTF-8');
        if ($reasonLength < 3 || $reasonLength > 255) {
            json_error('Give a reason of 3 to 255 characters.', 422);
        }

        $pdo->beginTransaction();
        try {
            expense_lock_group($pdo, $groupId);

            $stmt = $pdo->prepare('SELECT expenseDate, amount, category, voidedAt FROM group_expenses '
                . 'WHERE expenseId = :e AND groupId = :g FOR UPDATE');
            $stmt->execute([':e' => $expenseId, ':g' => $groupId]);
            $locked = $stmt->fetch();
            if ($locked === false) {
                throw new BnRefusal('Expense not found.', 404);
            }
            if ($locked['voidedAt'] !== null) {
                throw new BnRefusal('This expense has already been voided.', 409);
            }
            if (expense_in_settled_window($pdo, $groupId, (string) $locked['expenseDate'])) {
                throw new BnRefusal('This expense is dated inside a cycle that has already been shared out; '
                    . 'it cannot be voided.', 409);
            }

            $upd = $pdo->prepare('UPDATE group_expenses SET voidedAt = NOW(), voidedBy = :by, voidReason = :r '
                . 'WHERE expenseId = :e AND voidedAt IS NULL');
            $upd->execute([':by' => (string) $caller['uid'], ':r' => $reason, ':e' => $expenseId]);
            if ($upd->rowCount() === 0) {
                throw new BnRefusal('This expense has already been voided.', 409);
            }

            $amount = money_from_minor(money_to_minor(trim((string) $locked['amount'])));
            payment_write_audit($pdo, $caller, $groupId, 'exp-void:' . bin2hex(random_bytes(16)),
                'expense.voided', 'group_expense', $expenseId, [
                    'expenseDate' => (string) $locked['expenseDate'],
                    'amount' => $amount,
                    'category' => (string) $locked['category'],
                    'voidedAt' => null,
                ], [
                    'voidReason' => $reason,
                ]);

            $row = expense_fetch($pdo, $expenseId);
            $pdo->commit();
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

        json_response(['expense' => expense_row_out($row)]);
    }
}
