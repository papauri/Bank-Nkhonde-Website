<?php
/**
 * Helpers shared by the DB scenario tests (tests/db/*Test.php).
 *
 * Every write here is scoped to a ledger test group (checked), so a scenario
 * can never touch a row it did not create. Reads go through the guarded PDO.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

/** Midnight of today + $offsetDays, as 'Y-m-d H:i:s'. */
function bn_day(int $offsetDays): string
{
    return (new DateTimeImmutable('today'))->modify(($offsetDays >= 0 ? '+' : '') . $offsetDays . ' day')
        ->format('Y-m-d 00:00:00');
}

function bn_assert_test_group(string $groupId): void
{
    if (!in_array($groupId, bn_ledger_load()['groups'], true)) {
        throw new LogicException('Not a ledger test group: ' . $groupId);
    }
}

/**
 * Scoped UPDATE of one test group's group_rules row. Column names are
 * checked against a strict identifier pattern; values are bound.
 */
function bn_rules(string $groupId, array $set): void
{
    bn_assert_test_group($groupId);
    $parts = [];
    $params = [':groupId' => $groupId];
    $i = 0;
    foreach ($set as $col => $value) {
        if (!preg_match('/^[A-Za-z][A-Za-z0-9]*$/', (string) $col)) {
            throw new LogicException('Bad column ' . $col);
        }
        $parts[] = "`{$col}` = :v{$i}";
        $params[':v' . $i] = $value;
        $i++;
    }
    $stmt = bn_pdo()->prepare('UPDATE group_rules SET ' . implode(', ', $parts) . ' WHERE groupId = :groupId');
    $stmt->execute($params);
    if ($stmt->rowCount() > 1) {
        throw new LogicException('bn_rules touched more than one row.');
    }
}

/** Scoped UPDATE of one test member's joinedAt (min-membership tests). */
function bn_set_member_joined(string $groupId, string $uid, string $joinedAt): void
{
    bn_assert_test_group($groupId);
    $stmt = bn_pdo()->prepare('UPDATE members SET joinedAt = :j WHERE groupId = :g AND uid = :u');
    $stmt->execute([':j' => $joinedAt, ':g' => $groupId, ':u' => $uid]);
    if ($stmt->rowCount() !== 1) {
        throw new LogicException("bn_set_member_joined matched {$stmt->rowCount()} rows.");
    }
}

/** All rows of a guarded read. */
function bn_rows(string $sql, array $params = []): array
{
    $stmt = bn_pdo()->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll();
}

/** First row (or null) of a guarded read. */
function bn_row(string $sql, array $params = []): ?array
{
    $rows = bn_rows($sql, $params);
    return $rows === [] ? null : $rows[0];
}

/** Sum a DECIMAL column over rows, exactly, in minor units. */
function bn_sum_rows_minor(array $rows, string $col): int
{
    $sum = 0;
    foreach ($rows as $r) {
        $sum += money_to_minor(trim((string) ($r[$col] ?? '0.00')));
    }
    return $sum;
}

/**
 * Call a handler and assert the HTTP code. Returns the envelope's data (or
 * the whole envelope for an error). The failure message carries the error
 * text and any exception the handler raised.
 */
function bn_call(string $fn, ?string $uid, array $get, array $body, int $expect, string $label): array
{
    [$code, $env] = call_handler($fn, $uid, $get, $body);
    if ($code !== $expect) {
        $why = is_array($env) ? ($env['error'] ?? json_encode($env)) : 'no response';
        $exc = $GLOBALS['__bn_last_exception'] ?? null;
        throw new BnAssertFail("{$label}: expected HTTP {$expect}, got {$code} ({$why})"
            . ($exc ? " [exception: {$exc}]" : ''));
    }
    return is_array($env) ? ($env['data'] ?? $env) : [];
}

/**
 * A loan row inserted directly (for engine tests that need a schedule but not
 * the request/approve flow). Scoped to a ledger test group.
 */
function bn_fixture_loan_row(string $groupId, string $uid, array $over = []): string
{
    bn_assert_test_group($groupId);
    $loanId = bin2hex(random_bytes(16));
    $cols = array_merge([
        'loanId' => $loanId,
        'groupId' => $groupId,
        'loanNumber' => 'LN-T' . strtoupper(bin2hex(random_bytes(3))),
        'borrowerId' => $uid,
        'borrowerName' => '[TEST] Borrower',
        'borrowerEmail' => $uid . '@example.invalid',
        'principalAmount' => '100000.00',
        'approvedAmount' => '100000.00',
        'status' => 'approved',
        'repaymentPeriod' => 2,
        'totalInterest' => '0.00',
        'totalRepayment' => '100000.00',
        'monthlyPayment' => '50000.00',
        'amountRepaid' => '0.00',
        'remainingBalance' => '100000.00',
        'penaltiesCharged' => '0.00',
        'purpose' => '[TEST]',
    ], $over);
    $names = array_keys($cols);
    $sql = 'INSERT INTO loans (' . implode(', ', array_map(fn ($c) => "`{$c}`", $names))
        . ', requestedAt, createdAt, updatedAt) VALUES ('
        . implode(', ', array_map(fn ($c) => ':' . $c, $names)) . ', NOW(), NOW(), NOW())';
    $params = [];
    foreach ($cols as $c => $v) {
        $params[':' . $c] = $v;
    }
    bn_pdo()->prepare($sql)->execute($params);
    return $loanId;
}

/** One schedule row for a test loan (the loan must belong to a ledger group). */
function bn_fixture_schedule_row(string $loanId, int $month, string $dueDate, string $balance, string $status = 'pending'): void
{
    $loan = bn_row('SELECT groupId FROM loans WHERE loanId = :l', [':l' => $loanId]);
    bn_assert_test_group((string) ($loan['groupId'] ?? ''));
    bn_pdo()->prepare(
        'INSERT INTO loan_repayment_schedule (loanId, month, dueDate, principalDue, interestDue, totalDue, '
        . 'amountPaid, balance, status) VALUES (:l, :m, :d, :b, \'0.00\', :b2, \'0.00\', :b3, :s)'
    )->execute([':l' => $loanId, ':m' => $month, ':d' => $dueDate, ':b' => $balance, ':b2' => $balance,
        ':b3' => $balance, ':s' => $status]);
}

/** Scoped UPDATE of one schedule row of a test loan. */
function bn_update_schedule(string $loanId, int $month, array $set): void
{
    $loan = bn_row('SELECT groupId FROM loans WHERE loanId = :l', [':l' => $loanId]);
    bn_assert_test_group((string) ($loan['groupId'] ?? ''));
    $parts = [];
    $params = [':l' => $loanId, ':m' => $month];
    $i = 0;
    foreach ($set as $col => $value) {
        if (!in_array($col, ['dueDate', 'balance', 'totalDue', 'principalDue', 'amountPaid', 'status'], true)) {
            throw new LogicException('Bad schedule column ' . $col);
        }
        $parts[] = "`{$col}` = :v{$i}";
        $params[':v' . $i] = $value;
        $i++;
    }
    $stmt = bn_pdo()->prepare('UPDATE loan_repayment_schedule SET ' . implode(', ', $parts)
        . ' WHERE loanId = :l AND month = :m');
    $stmt->execute($params);
    if ($stmt->rowCount() !== 1) {
        throw new LogicException("bn_update_schedule matched {$stmt->rowCount()} rows.");
    }
}

/**
 * The independent money oracle for one group (plan 1A/1B), from raw rows:
 *   in  = payments approved/completed + loan_payments approved
 *         + contribution penalties paid (penalty_settlements.amountPaid with no
 *           loanId; a loan penalty is already inside loan_payments.amount)
 *   out = loans lent (approved/disbursed/completed/defaulted, approvedAmount)
 *         + settled cycle_payouts + members.exitSettledAmount
 *         + non-voided group_expenses (C3)
 *   cash = in - out
 * @return array{in:int,out:int,cash:int}
 */
function bn_money_oracle(string $groupId): array
{
    $g = [':g' => $groupId];
    $in = bn_sum_rows_minor(bn_rows(
        "SELECT amountPaid FROM payments WHERE groupId = :g AND approvalStatus IN ('approved','completed')", $g
    ), 'amountPaid');
    $in += bn_sum_rows_minor(bn_rows(
        "SELECT amount FROM loan_payments WHERE groupId = :g AND status = 'approved'", $g
    ), 'amount');
    $in += bn_sum_rows_minor(bn_rows(
        'SELECT amountPaid FROM penalty_settlements WHERE groupId = :g AND loanId IS NULL', $g
    ), 'amountPaid');

    $out = 0;
    foreach (bn_rows(
        "SELECT principalAmount, approvedAmount FROM loans WHERE groupId = :g "
        . "AND status IN ('approved','disbursed','completed','defaulted')", $g
    ) as $r) {
        $out += money_to_minor(trim((string) ($r['approvedAmount'] ?? $r['principalAmount'])));
    }
    $out += bn_sum_rows_minor(bn_rows(
        "SELECT payoutAmount FROM cycle_payouts WHERE groupId = :g AND status = 'settled'", $g
    ), 'payoutAmount');
    $out += bn_sum_rows_minor(bn_rows(
        'SELECT exitSettledAmount FROM members WHERE groupId = :g AND exitSettledAmount IS NOT NULL', $g
    ), 'exitSettledAmount');
    // C3: group expenses the group paid (non-voided, all time).
    $out += bn_sum_rows_minor(bn_rows(
        'SELECT amount FROM group_expenses WHERE groupId = :g AND voidedAt IS NULL', $g
    ), 'amount');

    return ['in' => $in, 'out' => $out, 'cash' => $in - $out];
}

/**
 * One APPROVED loan_payments row for a test loan, with an explicit paidAt
 * (rollover clock tests). Does not move the schedule; the caller does that.
 */
function bn_fixture_loan_payment(string $loanId, string $paidAt, string $amount, string $principal): string
{
    $loan = bn_row('SELECT groupId, borrowerId FROM loans WHERE loanId = :l', [':l' => $loanId]);
    bn_assert_test_group((string) ($loan['groupId'] ?? ''));
    $paymentId = bin2hex(random_bytes(16));
    bn_pdo()->prepare(
        'INSERT INTO loan_payments (paymentId, loanId, groupId, uid, userName, amount, principalPortion, '
        . 'interestPortion, rolloverInterestPortion, penaltyPortion, scheduledAmount, scheduledMonth, status, '
        . 'paidAt, approvedAt, createdAt, paymentMethod) VALUES (:p, :l, :g, :u, \'[TEST]\', :a, :pr, \'0.00\', '
        . '\'0.00\', \'0.00\', :a2, 1, \'approved\', :paid, :paid2, NOW(), \'cash\')'
    )->execute([':p' => $paymentId, ':l' => $loanId, ':g' => $loan['groupId'], ':u' => $loan['borrowerId'],
        ':a' => $amount, ':pr' => $principal, ':a2' => $amount, ':paid' => $paidAt, ':paid2' => $paidAt]);
    return $paymentId;
}
