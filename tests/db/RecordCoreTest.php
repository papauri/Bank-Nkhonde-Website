<?php
/**
 * SHEETS_PLAN task 1: payment_record_core(), the one money path behind
 * payments.record and the bulk sheet save. Called DIRECTLY, on the test DB.
 *
 * Every refusal must be a BnRefusal (exact class) with the handler's exact code
 * and message, and must emit nothing: $GLOBALS['__bn_first'] stays null (SC3; in
 * tests a stray json_error would throw BnTestResponse and could look like a
 * pass). Each refusal is then replayed through the handler, which must answer
 * with the same code and message (byte-identical envelope).
 *
 * Seed money 1,000.00 due today-10, fixed penalty 5.00/day, grace 0, so an
 * unpaid member owes a 50.00 penalty. No service fee is configured.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require_once __DIR__ . '/../lib/scenario.php';

$bnRc = new stdClass();

function bn_rc_rules(string $groupId, array $over = []): void
{
    bn_rules($groupId, array_merge([
        'seedMoneyAmount' => '1000.00',
        'seedMoneyRequired' => 1,
        'seedMoneyDueDate' => bn_day(-10),
        'monthlyContributionAmount' => '50.00',
        'monthlyContributionRequired' => 1,
        'monthlyContributionDayOfMonth' => null,
        'cycleDurationStartDate' => (new DateTimeImmutable('first day of next month'))->format('Y-m-d 00:00:00'),
        'cycleDurationEndDate' => null,
        'serviceFeeRequired' => 0,
        'serviceFeeAmount' => null,
        'contributionPenaltyEnabled' => 1,
        'contributionPenaltyType' => 'fixed',
        'contributionPenaltyPeriod' => 'day',
        'contributionPenaltyDailyAmount' => '5.00',
        'contributionPenaltyGracePeriodDays' => 0,
    ], $over));
}

function bn_rc_ctx(stdClass $c): stdClass
{
    if (isset($c->groupId)) {
        return $c;
    }
    $c->chair = bn_fixture_user('Core chair');
    $c->groupId = bn_fixture_group($c->chair, 'Record core');
    bn_rc_rules($c->groupId);
    foreach (['m1' => 'Member one', 'gone' => 'Inactive', 'part' => 'Partial', 'tx' => 'Outer tx',
        'top' => 'Top-up', 'a' => 'Core twin', 'b' => 'Handler twin'] as $k => $label) {
        $c->$k = bn_fixture_member($c->groupId, 'member', $label);
    }
    // Scoped: one member of a ledger test group.
    bn_assert_test_group($c->groupId);
    bn_pdo()->prepare("UPDATE members SET status = 'inactive' WHERE groupId = :g AND uid = :u")
        ->execute([':g' => $c->groupId, ':u' => $c->gone]);

    // A group whose penalty config the engine refuses (fixed, no daily amount).
    $c->chair2 = bn_fixture_user('Core chair 2');
    $c->group2 = bn_fixture_group($c->chair2, 'Record core 501');
    bn_rc_rules($c->group2, ['contributionPenaltyDailyAmount' => null]);
    $c->m2 = bn_fixture_member($c->group2, 'member', 'Broken config');
    return $c;
}

function bn_rc_admin(string $uid): array
{
    return ['uid' => $uid, 'role' => 'senior_admin'];
}

function bn_rc_seed(string $targetUid, string $amount, array $extra = []): array
{
    return array_merge([
        'targetUid' => $targetUid,
        'paymentType' => 'seed_money',
        'paymentMethod' => 'cash',
        'amount' => $amount,
    ], $extra);
}

function bn_rc_row(string $groupId, string $uid): ?array
{
    return bn_row(
        "SELECT * FROM payments WHERE groupId = :g AND uid = :u AND paymentType = 'seed_money'",
        [':g' => $groupId, ':u' => $uid]
    );
}

/**
 * The core must refuse with exactly ($code, $msg), as a BnRefusal, emitting
 * nothing; then the handler must send the same envelope.
 */
function bn_rc_refused(array $caller, string $groupId, array $input, int $code, string $msg, string $label): void
{
    $pdo = bn_pdo();
    $GLOBALS['__bn_first'] = null;
    $thrown = null;
    try {
        payment_record_core($pdo, $caller, $groupId, $input);
    } catch (Throwable $e) {
        $thrown = $e;
    }
    bn_assert_true($thrown !== null, "{$label}: core refused");
    bn_assert_same('BnRefusal', get_class($thrown), "{$label}: class (" . $thrown->getMessage() . ')');
    bn_assert_same($code, $thrown->httpCode, "{$label}: code");
    bn_assert_same($msg, $thrown->publicMessage, "{$label}: message");
    bn_assert_same(null, $GLOBALS['__bn_first'], "{$label}: core emitted nothing");
    bn_assert_same(false, $pdo->inTransaction(), "{$label}: no transaction left open");

    [$hCode, $env] = call_handler('record_payment', (string) $caller['uid'], [],
        array_merge(['groupId' => $groupId], $input));
    bn_assert_same([$code, ['ok' => false, 'error' => $msg]], [$hCode, $env], "{$label}: handler envelope");
}

bn_test('record_core_shape_refusals', function () use ($bnRc) {
    $c = bn_rc_ctx($bnRc);
    $a = bn_rc_admin($c->chair);
    bn_rc_refused($a, '', bn_rc_seed($c->m1, '1.00'), 422, 'groupId is required.', 'no groupId');
    bn_rc_refused($a, $c->groupId, bn_rc_seed($c->m1, '1.00', ['paymentType' => 'loan']), 422,
        'paymentType must be one of: seed_money, monthly_contribution, service_fee.', 'bad type');
    bn_rc_refused($a, $c->groupId, bn_rc_seed($c->m1, '1.00', ['paymentMethod' => 'cheque']), 422,
        'paymentMethod must be one of: cash, bank_transfer, mobile_money.', 'bad method');
    bn_rc_refused($a, $c->groupId, bn_rc_seed($c->m1, '1.00', ['paymentType' => 'monthly_contribution']), 422,
        'month is required for a monthly contribution and must be a calendar month.', 'monthly without month');
    bn_rc_refused($a, $c->groupId, bn_rc_seed($c->m1, '1.00', ['year' => 1999]), 422,
        'year is not a valid year.', 'year 1999');
    bn_assert_same(null, bn_rc_row($c->groupId, $c->m1), 'nothing written');
});

bn_test('record_core_access_and_member_refusals', function () use ($bnRc) {
    $c = bn_rc_ctx($bnRc);
    $a = bn_rc_admin($c->chair);
    bn_rc_refused(['uid' => $c->m1, 'role' => 'member'], $c->groupId, bn_rc_seed($c->part, '1.00'), 403,
        'You do not have permission to record a payment for another member.', 'member on behalf');
    bn_rc_refused($a, $c->groupId, bn_rc_seed('test_not_a_member', '1.00'), 404,
        'That member is not in this group.', 'unknown member');
    bn_rc_refused($a, $c->groupId, bn_rc_seed($c->gone, '1.00'), 409,
        'That member is not active in this group.', 'inactive member');
    bn_assert_same(null, bn_rc_row($c->groupId, $c->part), 'nothing written for part');
    bn_assert_same(null, bn_rc_row($c->groupId, $c->gone), 'nothing written for gone');
});

bn_test('record_core_amount_and_rule_refusals', function () use ($bnRc) {
    $c = bn_rc_ctx($bnRc);
    $a = bn_rc_admin($c->chair);
    $fmt = 'amount must be an amount with at most 2 decimals.';
    bn_rc_refused($a, $c->groupId, bn_rc_seed($c->m1, '1', ['amount' => []]), 422, 'Invalid amount.', 'amount []');
    bn_rc_refused($a, $c->groupId, bn_rc_seed($c->m1, '1', ['amount' => true]), 422, 'Invalid amount.', 'amount true');
    bn_rc_refused($a, $c->groupId, bn_rc_seed($c->m1, 'abc'), 422, $fmt, 'amount abc');
    bn_rc_refused($a, $c->groupId, bn_rc_seed($c->m1, '1.234'), 422, $fmt, 'amount 3 dp');
    bn_rc_refused($a, $c->groupId, bn_rc_seed($c->m1, '-5.00'), 422, $fmt, 'amount negative');
    bn_rc_refused($a, $c->groupId, bn_rc_seed($c->m1, '0.00'), 422, 'amount must be greater than zero.', 'amount zero');
    bn_rc_refused($a, $c->groupId, bn_rc_seed($c->m1, '1.00', ['paymentType' => 'service_fee']), 409,
        'This group has not configured an amount for this payment type.', 'service fee not configured');
    bn_assert_same(null, bn_rc_row($c->groupId, $c->m1), 'nothing written');
});

bn_test('record_core_obligation_and_penalty_refusals', function () use ($bnRc) {
    $c = bn_rc_ctx($bnRc);
    $a = bn_rc_admin($c->chair);
    $pdo = bn_pdo();

    // C2: an admin's record for a member counts at once, so the pending claim
    // is the member's own upload (targetUid = self is the member's own payment).
    $r = payment_record_core($pdo, ['uid' => $c->part, 'role' => 'member'], $c->groupId, bn_rc_seed($c->part, '400.00'));
    bn_assert_same(false, $pdo->inTransaction(), 'owned transaction committed');
    bn_assert_same(true, $r['awaitingApproval'], 'member upload waits');
    $pid = (string) $r['payment']['paymentId'];
    bn_rc_refused($a, $c->groupId, bn_rc_seed($c->part, '1.00'), 409,
        'A payment for this obligation is already awaiting approval; it must be approved or rejected first.',
        'second pending claim');
    bn_call('approve_payment', $c->chair, [], ['paymentId' => $pid], 200, 'approve 400');

    // Edge: one tambala over the outstanding 600.00.
    bn_rc_refused($a, $c->groupId, bn_rc_seed($c->part, '600.01'), 422,
        'Payment exceeds the amount due. Outstanding on this obligation: 600.00.', 'overpay by 0.01');
    bn_rc_refused($a, $c->groupId, bn_rc_seed($c->part, '1.00', ['penaltyAmount' => 'x']), 422,
        'penaltyAmount must be an amount with at most 2 decimals.', 'penalty abc');
    bn_rc_refused($a, $c->groupId, bn_rc_seed($c->part, '1.00', ['penaltyAmount' => []]), 422,
        'Invalid amount.', 'penalty []');
    bn_rc_refused($a, $c->groupId, bn_rc_seed($c->part, '1.00', ['penaltyAmount' => '50.01']), 422,
        'The penalty payment exceeds the outstanding penalty of 50.00.', 'penalty over 50.00');

    $row = bn_rc_row($c->groupId, $c->part);
    bn_assert_same('approved', $row['approvalStatus'], 'refusals left the approved row alone');
    bn_assert_same('400.00', $row['amountPaid'], 'refusals left amountPaid alone');

    // C2: the admin's record of the rest counts at once (no approve step).
    $r = payment_record_core($pdo, $a, $c->groupId, bn_rc_seed($c->part, '600.00'));
    bn_assert_same('completed', $r['payment']['approvalStatus'], 'the rest counted at once');
    bn_rc_refused($a, $c->groupId, bn_rc_seed($c->part, '0.01'), 409,
        'This obligation is already fully paid.', 'fully paid');
});

bn_test('record_core_penalty_engine_refusal_is_501', function () use ($bnRc) {
    $c = bn_rc_ctx($bnRc);
    $a = bn_rc_admin($c->chair2);
    $why = 'This group charges a fixed daily contribution penalty but contributionPenaltyDailyAmount is not set.';
    // Penalty claim path (:2976) and the every-record path (:3028).
    bn_rc_refused($a, $c->group2, bn_rc_seed($c->m2, '100.00', ['penaltyAmount' => '1.00']), 501, $why, 'penalty claim');
    bn_rc_refused($a, $c->group2, bn_rc_seed($c->m2, '100.00'), 501, $why, 'plain record');
    bn_assert_same(null, bn_rc_row($c->group2, $c->m2), 'a 501 wrote nothing');

    bn_rc_rules($c->group2, ['contributionPenaltyEnabled' => 0, 'contributionPenaltyDailyAmount' => null]);
    bn_rc_refused($a, $c->group2, bn_rc_seed($c->m2, '100.00', ['penaltyAmount' => '1.00']), 409,
        'There is no outstanding penalty on this obligation to collect.', 'no penalty to collect');
});

bn_test('record_core_does_not_commit_inside_an_outer_transaction', function () use ($bnRc) {
    $c = bn_rc_ctx($bnRc);
    $a = bn_rc_admin($c->chair);
    $pdo = bn_pdo();
    $pdo->beginTransaction();
    try {
        $r = payment_record_core($pdo, $a, $c->groupId, bn_rc_seed($c->tx, '250.00'));
        bn_assert_same(true, $pdo->inTransaction(), 'outer transaction still open after the core');
        bn_assert_same('250.00', $r['payment']['amountPaid'] ?? null, 'returned row');
        bn_assert_same(['verifiedBefore' => '0.00', 'adding' => '250.00', 'newPendingTotal' => '250.00', 'due' => '1000.00'],
            $r['effect'], 'effect of a new row');
        // C2: approved inside the SAME (outer) transaction, entry row included.
        bn_assert_same('approved', bn_rc_row($c->groupId, $c->tx)['approvalStatus'] ?? null, 'row visible inside');
        bn_assert_same(false, $r['awaitingApproval'], 'counted at once inside');
        bn_assert_same(1, count(bn_rows('SELECT logId FROM audit_logs WHERE entityId = :p AND action = \'payment.entry\'',
            [':p' => $r['payment']['paymentId']])), 'entry row inside');

        // A refusal inside the outer transaction neither commits nor rolls back.
        $GLOBALS['__bn_first'] = null;
        bn_assert_throws('BnRefusal', function () use ($pdo, $a, $c) {
            payment_record_core($pdo, $a, $c->groupId, bn_rc_seed($c->tx, '750.01'));
        }, 'overpayment refused inside');
        bn_assert_same(null, $GLOBALS['__bn_first'], 'refusal inside emitted nothing');
        bn_assert_same(true, $pdo->inTransaction(), 'outer transaction still open after a refusal');
        bn_assert_same('250.00', bn_rc_row($c->groupId, $c->tx)['amountPaid'] ?? null, 'row survives the refusal');
    } finally {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
    }
    bn_assert_same(null, bn_rc_row($c->groupId, $c->tx), 'outer rollback leaves no row');
    bn_assert_same([], bn_rows('SELECT logId FROM audit_logs WHERE entityId = :p', [':p' => $r['payment']['paymentId']]),
        'outer rollback leaves no entry row');
});

bn_test('record_core_topup_inside_outer_transaction_keeps_prior_verified', function () use ($bnRc) {
    $c = bn_rc_ctx($bnRc);
    $a = bn_rc_admin($c->chair);
    $pdo = bn_pdo();
    // C2: the admin's 400 counts at once; the pending top-up is the member's own upload.
    $r = payment_record_core($pdo, $a, $c->groupId, bn_rc_seed($c->top, '400.00'));
    $pid = (string) $r['payment']['paymentId'];
    bn_assert_same('approved', $r['payment']['approvalStatus'], '400 counted at once');

    $pdo->beginTransaction();
    try {
        $r = payment_record_core($pdo, ['uid' => $c->top, 'role' => 'member'], $c->groupId, bn_rc_seed($c->top, '100.00'));
        bn_assert_same(true, $pdo->inTransaction(), 'outer transaction still open');
        bn_assert_same(['verifiedBefore' => '400.00', 'adding' => '100.00', 'newPendingTotal' => '500.00', 'due' => '1000.00'],
            $r['effect'], 'effect of a top-up');
        $row = bn_rc_row($c->groupId, $c->top);
        bn_assert_same($pid, $row['paymentId'], 'same row updated, not a new one');
        bn_assert_same('500.00', $row['amountPaid'], 'amountPaid after top-up');
        bn_assert_same('400.00', $row['priorVerifiedAmount'], 'priorVerifiedAmount kept');
        bn_assert_same('pending', $row['approvalStatus'], 'row pending');
        bn_assert_same('500.00', $row['arrears'], 'arrears 1,000 - 500');
        bn_assert_same(0, (int) $row['recordedManually'], 'the member\'s own upload');
    } finally {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
    }
    $row = bn_rc_row($c->groupId, $c->top);
    bn_assert_same('approved', $row['approvalStatus'], 'rollback restores the approved row');
    bn_assert_same('400.00', $row['amountPaid'], 'rollback restores amountPaid');
    bn_assert_same(null, $row['priorVerifiedAmount'], 'rollback restores priorVerifiedAmount');
});

bn_test('record_core_owned_write_matches_the_handler', function () use ($bnRc) {
    $c = bn_rc_ctx($bnRc);
    $pdo = bn_pdo();
    $extra = ['penaltyAmount' => '20.00', 'notes' => '[TEST] twin'];
    payment_record_core($pdo, bn_rc_admin($c->chair), $c->groupId, bn_rc_seed($c->a, '300.00', $extra));
    bn_assert_same(false, $pdo->inTransaction(), 'core committed its own transaction');
    $h = bn_call('record_payment', $c->chair, [], array_merge(['groupId' => $c->groupId], bn_rc_seed($c->b, '300.00', $extra)),
        201, 'handler twin');
    bn_assert_same(['payment', 'awaitingApproval', 'selfApproved', 'penaltySettled', 'penalty', 'replayed'], array_keys($h),
        'handler envelope keys');
    // C2: an admin's record for a member counts at once.
    bn_assert_same(false, $h['awaitingApproval'], 'awaitingApproval');
    bn_assert_same('20.00', $h['penaltySettled'], 'penaltySettled');

    $ra = bn_rc_row($c->groupId, $c->a);
    $rb = bn_rc_row($c->groupId, $c->b);
    foreach (['year', 'paymentType', 'month', 'totalAmount', 'amountPaid', 'arrears', 'penaltyAmountClaimed',
        'approvalStatus', 'paymentStatus', 'dueDate', 'paymentMethod', 'notes', 'recordedManually',
        'isAdvancedPayment', 'priorVerifiedAmount'] as $col) {
        bn_assert_same($rb[$col], $ra[$col], "core vs handler: {$col}");
    }
    bn_assert_same('300.00', $ra['amountPaid'], 'amountPaid');
    bn_assert_same('0.00', $ra['penaltyAmountClaimed'], 'penalty claim converted at once');
    bn_assert_same('approved', $ra['approvalStatus'], 'approved at once');
    bn_assert_same(['20.00', 'partial'], array_values(bn_row('SELECT amountPaid, status FROM penalty_settlements WHERE paymentId = :p',
        [':p' => $ra['paymentId']])), 'penalty settled');

    // SC7: an admin's own payment is not "recorded on behalf".
    $own = payment_record_core($pdo, bn_rc_admin($c->chair), $c->groupId, [
        'paymentType' => 'seed_money', 'paymentMethod' => 'cash', 'amount' => '10.00',
    ]);
    bn_assert_same(0, (int) $own['payment']['recordedManually'], 'own payment recordedManually');
    bn_assert_same($c->chair, (string) $own['payment']['uid'], 'own payment uid');
    // A one-admin group (the chair is the only admin): own payment counts, flagged.
    bn_assert_same([false, true], [$own['awaitingApproval'], $own['selfApproved']], 'own payment self-approved');
});

/** A second connection to the SAME guarded test DB (never printed, checked by name). */
function bn_rc_second_connection(): PDO
{
    bn_pdo(); // the guard must have passed
    $dsn = sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
        getenv('DB_HOST'), getenv('DB_PORT'), getenv('DB_NAME'));
    $b = new PDO($dsn, (string) getenv('DB_USER'), (string) getenv('DB_PASSWORD'), [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    if ($b->query('SELECT DATABASE()')->fetchColumn() !== BN_TEST_DB_NAME) {
        throw new LogicException('second connection is not the test DB');
    }
    return $b;
}

bn_test('record_core_penalty_db_error_is_never_a_refusal', function () {
    // PDOException extends RuntimeException. With the session's only lock on
    // another table, the engine's penalty_settlements read fails (1100) inside
    // payment_penalty_or_refuse: it must surface as PDOException (a 500), not
    // BnRefusal(<SQLSTATE text>, 501).
    $pdo = bn_pdo();
    $rules = [
        'contributionPenaltyEnabled' => 1,
        'contributionPenaltyType' => 'fixed',
        'contributionPenaltyPeriod' => 'day',
        'contributionPenaltyDailyAmount' => '5.00',
        'contributionPenaltyGracePeriodDays' => 0,
    ];
    $pdo->exec('LOCK TABLES `audit_logs` READ');
    try {
        $thrown = null;
        try {
            payment_penalty_or_refuse($rules, bn_day(-10), 100000, 100000, 'test_no_such_payment');
        } catch (Throwable $e) {
            $thrown = $e;
        }
    } finally {
        $pdo->exec('UNLOCK TABLES');
    }
    bn_assert_true($thrown !== null, 'the forced DB error was raised');
    bn_assert_same('PDOException', get_class($thrown), 'DB error class (' . $thrown->getMessage() . ')');
    // Sanity: the same call without the fault prices the penalty (10 x 5.00).
    $p = payment_penalty_or_refuse($rules, bn_day(-10), 100000, 100000, 'test_no_such_payment');
    bn_assert_same('50.00', $p['amountOutstanding'], 'penalty without the fault');
});

bn_test('record_core_hand_entry_takes_the_groups_lock_first', function () use ($bnRc) {
    // Connection B holds the group's row FOR UPDATE (as a bulk save would). A
    // hand entry on the shared connection must wait on that lock: with a 1 s
    // wait it times out as a PDOException (never a BnRefusal), rolls back its
    // own transaction and writes nothing. The amount overpays, so WITHOUT the
    // groups lock the core would answer a 422 refusal at once and never wait.
    $c = bn_rc_ctx($bnRc);
    $pdo = bn_pdo();
    $b = bn_rc_second_connection();
    $b->beginTransaction();
    try {
        $b->prepare('SELECT groupId FROM `groups` WHERE groupId = :g FOR UPDATE')->execute([':g' => $c->groupId]);
        $pdo->exec('SET SESSION innodb_lock_wait_timeout = 1');
        $thrown = null;
        try {
            payment_record_core($pdo, bn_rc_admin($c->chair), $c->groupId, bn_rc_seed($c->m1, '1000.01'));
        } catch (Throwable $e) {
            $thrown = $e;
        }
    } finally {
        $pdo->exec('SET SESSION innodb_lock_wait_timeout = DEFAULT');
        $b->rollBack();
        $b = null;
    }
    bn_assert_true($thrown !== null, 'the hand entry waited on the groups lock');
    bn_assert_same('PDOException', get_class($thrown), 'lock wait class (' . $thrown->getMessage() . ')');
    bn_assert_same(false, $pdo->inTransaction(), 'the core rolled back its own transaction');
    bn_assert_same(null, bn_rc_row($c->groupId, $c->m1), 'nothing written');
});
