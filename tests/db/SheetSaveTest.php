<?php
/**
 * SHEETS_PLAN task 6: POST sheet.saveContributions on the test DB.
 *
 * Fixture year = last year (every month started). Cycle March..October,
 * seed 1,000.00, monthly 100.00 due on the 5th, fee 50.00 required, fixed
 * seed/fee due dates (so dueDate is comparable across twin groups),
 * penalties off.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require_once __DIR__ . '/../lib/scenario.php';

$bnSs = new stdClass();

function bn_ss_uuid(): string
{
    $h = bin2hex(random_bytes(16));
    return substr($h, 0, 8) . '-' . substr($h, 8, 4) . '-' . substr($h, 12, 4) . '-' . substr($h, 16, 4)
        . '-' . substr($h, 20, 12);
}

function bn_ss_group(string $chair, int $year, string $label): string
{
    $groupId = bn_fixture_group($chair, $label);
    bn_rules($groupId, [
        'seedMoneyAmount' => '1000.00',
        'seedMoneyRequired' => 1,
        'seedMoneyDueDate' => sprintf('%04d-03-31 00:00:00', $year),
        'monthlyContributionAmount' => '100.00',
        'monthlyContributionRequired' => 1,
        'monthlyContributionDayOfMonth' => 5,
        'cycleDurationStartDate' => sprintf('%04d-03-01 00:00:00', $year),
        'cycleDurationEndDate' => sprintf('%04d-10-31 00:00:00', $year),
        'serviceFeeRequired' => 1,
        'serviceFeeAmount' => '50.00',
        'serviceFeeDueDate' => sprintf('%04d-04-30 00:00:00', $year),
        'contributionPenaltyEnabled' => 0,
    ]);
    return $groupId;
}

function bn_ss_ctx(stdClass $c): stdClass
{
    if (isset($c->groupId)) {
        return $c;
    }
    $c->year = (int) date('Y') - 1;
    $c->chair = bn_fixture_user('Sheet save chair');
    $c->groupId = bn_ss_group($c->chair, $c->year, 'Sheet save');
    $c->member = bn_fixture_member($c->groupId, 'member', 'Sheet save plain member');
    return $c;
}

/** POST sheet.saveContributions as $uid. */
function bn_ss_save(string $uid, string $groupId, string $mode, array $changes, string $key, int $expect,
    string $label, array $extra = []): array
{
    return bn_call('sheet_save_contributions', $uid, [], array_merge([
        'groupId' => $groupId,
        'mode' => $mode,
        'idempotencyKey' => $key,
        'paymentMethod' => 'cash',
        'changes' => $changes,
    ], $extra), $expect, $label);
}

function bn_ss_change(string $uid, string $type, int $year, ?string $month, string $amount): array
{
    return ['uid' => $uid, 'paymentType' => $type, 'year' => $year, 'month' => $month, 'amount' => $amount];
}

function bn_ss_record(string $chair, string $groupId, string $uid, string $type, string $amount, int $year,
    ?string $month = null, array $extra = []): string
{
    $body = array_merge(['groupId' => $groupId, 'targetUid' => $uid, 'paymentType' => $type,
        'paymentMethod' => 'cash', 'amount' => $amount, 'year' => $year], $extra);
    if ($month !== null) {
        $body['month'] = $month;
    }
    $d = bn_call('record_payment', $chair, [], $body, 201, "hand record {$type} {$amount}");
    return (string) $d['payment']['paymentId'];
}

/** C2: the chair's record for a member already counts (approved at once); assert it. */
function bn_ss_approve(string $chair, string $paymentId): void
{
    $row = bn_row('SELECT approvalStatus, approvedBy FROM payments WHERE paymentId = :p', [':p' => $paymentId]);
    bn_assert_true(in_array($row['approvalStatus'] ?? '', ['approved', 'completed'], true)
        && ($row['approvedBy'] ?? null) === $chair, 'counted at once by the chair ' . $paymentId);
}

/** The member's own upload: since C2 the only kind of record that still waits. */
function bn_ss_upload(string $groupId, string $uid, string $type, string $amount, int $year, ?string $month = null): string
{
    $body = ['groupId' => $groupId, 'paymentType' => $type, 'paymentMethod' => 'cash', 'amount' => $amount, 'year' => $year];
    if ($month !== null) {
        $body['month'] = $month;
    }
    $d = bn_call('record_payment', $uid, [], $body, 201, "upload {$type} {$amount}");
    return (string) $d['payment']['paymentId'];
}

function bn_ss_count(string $table, string $groupId): int
{
    return (int) bn_row("SELECT COUNT(*) AS n FROM {$table} WHERE groupId = :g", [':g' => $groupId])['n'];
}

function bn_ss_member_rows(string $groupId, string $uid): array
{
    return bn_rows('SELECT * FROM payments WHERE groupId = :g AND uid = :u', [':g' => $groupId, ':u' => $uid]);
}

/** Object keys sorted at every level (MySQL's JSON type re-orders keys; lists keep their order). */
function bn_ss_ksort($v)
{
    if (!is_array($v)) {
        return $v;
    }
    $v = array_map('bn_ss_ksort', $v);
    if (!array_is_list($v)) {
        ksort($v);
    }
    return $v;
}

function bn_ss_log_id(string $groupId, string $callerUid, string $key): string
{
    return 'sheet:' . hash('sha256', 'sheet.saveContributions|' . $groupId . '|' . $callerUid . '|' . $key);
}

/**
 * The group's payments rows with ids and timestamps removed and every uid
 * replaced by its label, keyed and sorted by obligation.
 */
function bn_ss_comparable(string $groupId, array $uidLabels): array
{
    $out = [];
    foreach (bn_rows('SELECT * FROM payments WHERE groupId = :g', [':g' => $groupId]) as $r) {
        $row = [];
        foreach ($r as $col => $v) {
            if ($col === 'paymentId' || $col === 'groupId' || preg_match('/At$/', $col)) {
                continue;
            }
            $row[$col] = is_string($v) && isset($uidLabels[$v]) ? $uidLabels[$v] : $v;
        }
        $out[$row['uid'] . '|' . $row['paymentType'] . '|' . $row['year'] . '|' . $row['month']] = $row;
    }
    ksort($out);
    return $out;
}

bn_test('sheet_save_bulk_equals_hand_entries_on_a_twin_group', function () {
    $year = (int) date('Y') - 1;
    $sides = [];
    foreach (['bulk', 'hand'] as $side) {
        $chair = bn_fixture_user("Twin {$side} chair");
        $g = bn_ss_group($chair, $year, "Twin {$side}");
        $m1 = bn_fixture_member($g, 'member', "Twin {$side} m1");
        $m2 = bn_fixture_member($g, 'member', "Twin {$side} m2");
        // A partly paid, approved March for m1: the batch tops it up (D3).
        bn_ss_approve($chair, bn_ss_record($chair, $g, $m1, 'monthly_contribution', '40.00', $year, 'March'));
        $sides[$side] = ['chair' => $chair, 'g' => $g, 'm1' => $m1, 'm2' => $m2];
    }

    $plan = [
        ['chair', 'monthly_contribution', 'March', '100.00'],   // the admin's own cell (SC7)
        ['m1', 'seed_money', null, '400.00'],
        ['m1', 'monthly_contribution', 'March', '30.00'],       // top-up of the approved 40
        ['m1', 'monthly_contribution', 'April', '60.00'],
        ['m2', 'service_fee', null, '50.00'],
        ['m2', 'monthly_contribution', 'October', '100.00'],
    ];

    $b = $sides['bulk'];
    $changes = [];
    foreach ($plan as [$who, $type, $month, $amount]) {
        $changes[] = bn_ss_change($b[$who], $type, $year, $month, $amount);
    }
    $d = bn_ss_save($b['chair'], $b['g'], 'save', $changes, bn_ss_uuid(), 201, 'bulk save', ['notes' => 'Sheet batch']);
    bn_assert_same(true, $d['saved'], 'saved');
    bn_assert_same(['count' => 6, 'ok' => 6, 'refused' => 0, 'adding' => '740.00'], $d['totals'], 'totals');
    foreach ($d['rows'] as $i => $r) {
        bn_assert_same('saved', $r['result'], "row {$i} saved");
    }
    bn_assert_same(['verified' => '40.00', 'adding' => '30.00', 'newPendingTotal' => '70.00', 'due' => '100.00'],
        $d['rows'][2]['effect'], 'top-up effect: verified 40 + adding 30 = 70 of 100');

    $h = $sides['hand'];
    foreach ($plan as [$who, $type, $month, $amount]) {
        bn_ss_record($h['chair'], $h['g'], $h[$who], $type, $amount, $year, $month, ['notes' => 'Sheet batch']);
    }

    $labels = static function (array $s): array {
        return [$s['chair'] => 'chair', $s['m1'] => 'm1', $s['m2'] => 'm2'];
    };
    $bulkRows = bn_ss_comparable($b['g'], $labels($b));
    $handRows = bn_ss_comparable($h['g'], $labels($h));
    bn_assert_same(6, count($bulkRows), 'six obligations written (March top-up is one row)');
    bn_assert_same($handRows, $bulkRows, 'bulk rows = hand rows, column for column');

    // C2 + SC7, spelt out: every row counts at once (the chair's own cell too:
    // the twin groups have one admin, so it is selfApproved).
    foreach ($bulkRows as $k => $r) {
        bn_assert_true(in_array($r['approvalStatus'], ['approved', 'completed'], true), "{$k} counted at once");
        bn_assert_same('chair', $r['approvedBy'], "{$k} approvedBy the saving chair");
        bn_assert_same($r['uid'] === 'chair' ? 0 : 1, (int) $r['recordedManually'], "{$k} recordedManually");
    }
    $march = $bulkRows['m1|monthly_contribution|' . $year . '|March'];
    bn_assert_same(['70.00', null], [$march['amountPaid'], $march['priorVerifiedAmount']],
        'top-up of the verified 40 counted at once: 70, nothing left aside');
});

bn_test('sheet_save_validate_writes_nothing', function () use ($bnSs) {
    $c = bn_ss_ctx($bnSs);
    $m = bn_fixture_member($c->groupId, 'member', 'Validate only');
    $before = [bn_ss_count('payments', $c->groupId), bn_ss_count('audit_logs', $c->groupId)];
    $key = bn_ss_uuid();
    $d = bn_ss_save($c->chair, $c->groupId, 'validate', [
        bn_ss_change($m, 'monthly_contribution', $c->year, 'May', '100.00'),
        bn_ss_change($m, 'seed_money', $c->year, null, '250.50'),
    ], $key, 200, 'validate');
    bn_assert_same(false, $d['saved'], 'validate never saves');
    bn_assert_same(['ok', 'ok'], array_column($d['rows'], 'result'), 'both rows would pass');
    bn_assert_same('350.50', $d['totals']['adding'], 'validate totals');
    bn_assert_same(['verified' => '0.00', 'adding' => '250.50', 'newPendingTotal' => '250.50', 'due' => '1000.00'],
        $d['rows'][1]['effect'], 'seed effect');
    bn_assert_same($before, [bn_ss_count('payments', $c->groupId), bn_ss_count('audit_logs', $c->groupId)],
        'no payments row, no audit row');

    // The same key can then save for real.
    $d = bn_ss_save($c->chair, $c->groupId, 'save', [
        bn_ss_change($m, 'monthly_contribution', $c->year, 'May', '100.00'),
    ], $key, 201, 'save after validate');
    bn_assert_same(true, $d['saved'], 'saved after validate');
});

bn_test('sheet_save_one_refused_row_writes_nothing_and_retry_works', function () use ($bnSs) {
    $c = bn_ss_ctx($bnSs);
    $m = bn_fixture_member($c->groupId, 'member', 'One refused');
    $before = [bn_ss_count('payments', $c->groupId), bn_ss_count('audit_logs', $c->groupId)];
    $key = bn_ss_uuid();
    $d = bn_ss_save($c->chair, $c->groupId, 'save', [
        bn_ss_change($m, 'monthly_contribution', $c->year, 'March', '100.00'),
        bn_ss_change($m, 'monthly_contribution', $c->year, 'January', '100.00'),
        bn_ss_change($m, 'monthly_contribution', $c->year, 'April', '0'),
        bn_ss_change($m, 'monthly_contribution', $c->year, 'May', '12.345'),
        bn_ss_change($m, 'monthly_contribution', $c->year, 'June', '100.01'),
        array_merge(bn_ss_change($m, 'monthly_contribution', $c->year, 'July', '0'), ['amount' => 12.345]),
        array_merge(bn_ss_change($m, 'service_fee', $c->year, null, '0'), ['amount' => 50]),
    ], $key, 200, 'save with refusals');
    bn_assert_same(false, $d['saved'], 'not saved');
    bn_assert_same([
        'ok',
        "refused: This month is outside the group's cycle.",
        'refused: amount must be greater than zero.',
        'refused: amount must be an amount with at most 2 decimals.',
        'refused: Payment exceeds the amount due. Outstanding on this obligation: 100.00.',
        'refused: amount must be a string like 1000.00',
        'refused: amount must be a string like 1000.00',
    ], array_column($d['rows'], 'result'), 'per-row reasons (a JSON number is never rounded)');
    bn_assert_same(['count' => 7, 'ok' => 1, 'refused' => 6, 'adding' => '100.00'], $d['totals'], 'totals');
    bn_assert_same($before, [bn_ss_count('payments', $c->groupId), bn_ss_count('audit_logs', $c->groupId)],
        'zero rows written, no audit row');

    // The rolled-back save left no audit row, so the same key now saves.
    $d = bn_ss_save($c->chair, $c->groupId, 'save', [
        bn_ss_change($m, 'monthly_contribution', $c->year, 'March', '100.00'),
    ], $key, 201, 'retry with the good row');
    bn_assert_same([false, 'saved'], [$d['replayed'], $d['rows'][0]['result']], 'retry saved, not a replay');
    bn_assert_same(1, count(bn_ss_member_rows($c->groupId, $m)), 'one row');
});

bn_test('sheet_save_refuses_locked_cells', function () use ($bnSs) {
    $c = bn_ss_ctx($bnSs);
    $pend = bn_fixture_member($c->groupId, 'member', 'Locked pending');
    $paid = bn_fixture_member($c->groupId, 'member', 'Locked paid');
    $gone = bn_fixture_member($c->groupId, 'member', 'Locked inactive');
    bn_ss_upload($c->groupId, $pend, 'monthly_contribution', '50.00', $c->year, 'May');
    bn_ss_approve($c->chair, bn_ss_record($c->chair, $c->groupId, $paid, 'service_fee', '50.00', $c->year));
    bn_assert_test_group($c->groupId);
    $s = bn_pdo()->prepare("UPDATE members SET status = 'inactive' WHERE groupId = :g AND uid = :u");
    $s->execute([':g' => $c->groupId, ':u' => $gone]);
    bn_assert_same(1, $s->rowCount(), 'one member made inactive');
    $outsider = bn_fixture_user('Not in group');

    $before = bn_ss_count('payments', $c->groupId);
    $d = bn_ss_save($c->chair, $c->groupId, 'save', [
        bn_ss_change($pend, 'monthly_contribution', $c->year, 'May', '10.00'),
        bn_ss_change($paid, 'service_fee', $c->year, null, '1.00'),
        bn_ss_change($paid, 'monthly_contribution', $c->year, 'November', '100.00'),
        bn_ss_change($gone, 'monthly_contribution', $c->year, 'March', '100.00'),
        bn_ss_change($outsider, 'seed_money', $c->year, null, '100.00'),
    ], bn_ss_uuid(), 200, 'locked cells');
    bn_assert_same([
        'refused: ' . SHEET_LOCK_REASONS['pending'],
        'refused: ' . SHEET_LOCK_REASONS['paid'],
        'refused: ' . SHEET_LOCK_REASONS['out_of_cycle'],
        'refused: ' . SHEET_LOCK_REASONS['member_not_active'],
        'refused: That member is not in this group.',
    ], array_column($d['rows'], 'result'), 'every locked cell refused');
    bn_assert_same(false, $d['saved'], 'nothing saved');
    bn_assert_same($before, bn_ss_count('payments', $c->groupId), 'nothing written');
    bn_assert_same('50.00', bn_ss_member_rows($c->groupId, $pend)[0]['amountPaid'], 'pending row untouched');
});

bn_test('sheet_save_batch_shape_rules_are_422', function () use ($bnSs) {
    $c = bn_ss_ctx($bnSs);
    $m = bn_fixture_member($c->groupId, 'member', 'Shape');
    $before = [bn_ss_count('payments', $c->groupId), bn_ss_count('audit_logs', $c->groupId)];
    $ok = bn_ss_change($m, 'monthly_contribution', $c->year, 'March', '10.00');

    $e = bn_ss_save($c->chair, $c->groupId, 'save', [$ok, $ok], bn_ss_uuid(), 422, 'duplicate cell');
    bn_assert_same('Change 2: the same cell is changed twice in one save.', $e['error'], 'duplicate message');
    // A seed row with a stray month is still the same seed cell.
    $seed = bn_ss_change($m, 'seed_money', $c->year, null, '10.00');
    $seedStray = array_merge($seed, ['month' => 'April']);
    bn_ss_save($c->chair, $c->groupId, 'validate', [$seed, $seedStray], bn_ss_uuid(), 422, 'duplicate seed, stray month');

    $many = [];
    foreach (range(1, 201) as $i) {
        $many[] = bn_ss_change('uid-' . $i, 'seed_money', $c->year, null, '1.00');
    }
    bn_ss_save($c->chair, $c->groupId, 'validate', $many, bn_ss_uuid(), 422, '201 changes');
    bn_ss_save($c->chair, $c->groupId, 'validate', [], bn_ss_uuid(), 422, 'no changes');
    $e = bn_ss_save($c->chair, $c->groupId, 'save', [$ok,
        bn_ss_change($m, 'monthly_contribution', $c->year - 1, 'April', '10.00')], bn_ss_uuid(), 422, 'mixed years');
    bn_assert_same('All changes in one save must be for the same year.', $e['error'], 'mixed years message');

    bn_ss_save($c->chair, $c->groupId, 'save', [$ok], 'not-a-uuid', 422, 'bad key');
    bn_ss_save($c->chair, $c->groupId, 'commit', [$ok], bn_ss_uuid(), 422, 'bad mode');
    bn_ss_save($c->chair, $c->groupId, 'save', [$ok], bn_ss_uuid(), 422, 'bad method', ['paymentMethod' => 'card']);
    bn_ss_save($c->chair, $c->groupId, 'save', [array_merge($ok, ['month' => 'Smarch'])], bn_ss_uuid(), 422, 'bad month');
    bn_ss_save($c->chair, $c->groupId, 'save', [array_merge($ok, ['year' => '1999'])], bn_ss_uuid(), 422, 'bad year');
    bn_ss_save($c->chair, $c->groupId, 'save', [$ok], bn_ss_uuid(), 422, 'notes not text', ['notes' => ['x']]);
    bn_ss_save($c->chair, $c->groupId, 'save', [$ok], bn_ss_uuid(), 422, 'notes too long',
        ['notes' => str_repeat('n', 65536)]);
    bn_assert_same($before, [bn_ss_count('payments', $c->groupId), bn_ss_count('audit_logs', $c->groupId)],
        'nothing written by any 422');
});

bn_test('sheet_save_same_key_twice_is_a_replay', function () use ($bnSs) {
    $c = bn_ss_ctx($bnSs);
    $m = bn_fixture_member($c->groupId, 'member', 'Replay');
    $key = bn_ss_uuid();
    $changes = [
        bn_ss_change($m, 'monthly_contribution', $c->year, 'June', '100.00'),
        bn_ss_change($m, 'service_fee', $c->year, null, '25.00'),
    ];
    $first = bn_ss_save($c->chair, $c->groupId, 'save', $changes, $key, 201, 'first save');
    $rowsAfterFirst = bn_ss_member_rows($c->groupId, $m);
    $auditAfterFirst = bn_ss_count('audit_logs', $c->groupId);

    // Same changes in another order, upper-case key: still the same save.
    $second = bn_ss_save($c->chair, $c->groupId, 'save', array_reverse($changes), strtoupper($key), 200, 'replay');
    bn_assert_same(true, $second['replayed'], 'replayed:true');
    bn_assert_same(bn_ss_ksort(array_merge($first, ['replayed' => true])), bn_ss_ksort($second),
        'the stored result, unchanged');
    bn_assert_same($rowsAfterFirst, bn_ss_member_rows($c->groupId, $m), 'one set of rows');
    bn_assert_same($auditAfterFirst, bn_ss_count('audit_logs', $c->groupId), 'one audit row');

    // The same key with different changes: 409, nothing written.
    $e = bn_ss_save($c->chair, $c->groupId, 'save', [
        bn_ss_change($m, 'monthly_contribution', $c->year, 'July', '100.00'),
    ], $key, 409, 'same key, different changes');
    bn_assert_same('This save key was already used for different changes.', $e['error'], '409 message');
    bn_ss_save($c->chair, $c->groupId, 'save', $changes, $key, 409, 'same key, different method',
        ['paymentMethod' => 'mobile_money']);
    bn_assert_same($rowsAfterFirst, bn_ss_member_rows($c->groupId, $m), 'still one set of rows');
    bn_assert_same($auditAfterFirst, bn_ss_count('audit_logs', $c->groupId), 'still one audit row');
});

bn_test('sheet_save_audit_row_has_who_when_count_total', function () use ($bnSs) {
    $c = bn_ss_ctx($bnSs);
    $m = bn_fixture_member($c->groupId, 'member', 'Audit');
    $key = bn_ss_uuid();
    $t0 = bn_row('SELECT NOW() AS t')['t'];
    $d = bn_ss_save($c->chair, $c->groupId, 'save', [
        bn_ss_change($m, 'monthly_contribution', $c->year, 'August', '75.25'),
        bn_ss_change($m, 'seed_money', $c->year, null, '300.00'),
    ], $key, 201, 'audited save', ['notes' => 'Counted at the meeting']);

    $a = bn_row('SELECT * FROM audit_logs WHERE logId = :id', [':id' => bn_ss_log_id($c->groupId, $c->chair, $key)]);
    bn_assert_true($a !== null, 'audit row at the expected logId');
    bn_assert_same(['sheet.saveContributions', 'group', $c->groupId, $c->chair, '[TEST] Sheet save chair',
        'senior_admin', $c->groupId, '[TEST] Sheet save'],
        [$a['action'], $a['entityType'], $a['entityId'], $a['performedBy'], $a['performedByName'],
            $a['performedByRole'], $a['groupId'], $a['groupName']], 'who / what');
    bn_assert_true($a['timestamp'] >= $t0, 'when');
    $before = json_decode($a['changesBeforeJson'], true);
    bn_assert_same(64, strlen((string) $before['payloadHash']), 'payloadHash stored');
    bn_assert_same(2, $before['changeCount'], 'count before');
    $after = json_decode($a['changesAfterJson'], true);
    bn_assert_same(bn_ss_ksort(['count' => 2, 'ok' => 2, 'refused' => 0, 'adding' => '375.25']),
        bn_ss_ksort($after['totals']), 'count + total');
    bn_assert_same(bn_ss_ksort($d), bn_ss_ksort($after), 'audit = response');
    $notes = array_unique(array_column(bn_ss_member_rows($c->groupId, $m), 'notes'));
    bn_assert_same(['Counted at the meeting'], array_values($notes), 'batch note on every row');
});

bn_test('sheet_save_seed_over_credit_across_years_is_refused', function () use ($bnSs) {
    $c = bn_ss_ctx($bnSs);
    $m = bn_fixture_member($c->groupId, 'member', 'Seed across years');
    // 600 of the 1,000 seed money approved two years before the grid year.
    bn_ss_approve($c->chair, bn_ss_record($c->chair, $c->groupId, $m, 'seed_money', '600.00', $c->year - 2));
    $before = bn_ss_count('payments', $c->groupId);

    $d = bn_ss_save($c->chair, $c->groupId, 'save', [
        bn_ss_change($m, 'seed_money', $c->year, null, '400.01'),
    ], bn_ss_uuid(), 200, 'seed over the all-years arrears');
    bn_assert_same('refused: Payment exceeds the amount due. Outstanding on this obligation: 400.00.',
        $d['rows'][0]['result'], 'refused with the all-years remainder');
    bn_assert_same($before, bn_ss_count('payments', $c->groupId), 'nothing written');

    $d = bn_ss_save($c->chair, $c->groupId, 'save', [
        bn_ss_change($m, 'seed_money', $c->year, null, '400.00'),
    ], bn_ss_uuid(), 201, 'seed exactly the remainder');
    bn_assert_same('saved', $d['rows'][0]['result'], 'the exact remainder saves');
    bn_assert_same(['verified' => '600.00', 'adding' => '400.00', 'newPendingTotal' => '1000.00', 'due' => '1000.00'],
        $d['rows'][0]['effect'], 'seed effect = the all-years position: verified 600 + adding 400 = 1000 of 1000');
});

bn_test('sheet_save_advance_flag_only_for_months_not_started', function () {
    $chair = bn_fixture_user('Sheet advance chair');
    $g = bn_fixture_group($chair, 'Sheet advance');
    bn_rules($g, [
        'seedMoneyAmount' => null,
        'monthlyContributionAmount' => '100.00',
        'monthlyContributionDayOfMonth' => 28,
        'cycleDurationStartDate' => date('Y') . '-01-01 00:00:00',
        'cycleDurationEndDate' => null,
        'cycleDurationMonths' => 24,
        'serviceFeeRequired' => 0,
        'contributionPenaltyEnabled' => 0,
    ]);
    $m = bn_fixture_member($g, 'member', 'Advance');
    $y = (int) date('Y');
    $current = PAYMENT_MONTHS[(int) date('n') - 1];
    bn_ss_save($chair, $g, 'save', [bn_ss_change($m, 'monthly_contribution', $y, $current, '100.00')],
        bn_ss_uuid(), 201, 'current month');
    bn_ss_save($chair, $g, 'save', [bn_ss_change($m, 'monthly_contribution', $y + 1, 'January', '100.00')],
        bn_ss_uuid(), 201, 'next January');
    $flags = [];
    foreach (bn_ss_member_rows($g, $m) as $r) {
        $flags[$r['year'] . ' ' . $r['month']] = (int) $r['isAdvancedPayment'];
    }
    bn_assert_same(0, $flags["{$y} {$current}"], 'current month is never advance (SC8)');
    bn_assert_same(1, $flags[($y + 1) . ' January'], 'a month not started is advance');
});

bn_test('sheet_save_access_member_403_lapsed_402', function () use ($bnSs) {
    $c = bn_ss_ctx($bnSs);
    $change = [bn_ss_change($c->member, 'monthly_contribution', $c->year, 'March', '100.00')];
    $before = [bn_ss_count('payments', $c->groupId), bn_ss_count('audit_logs', $c->groupId)];
    bn_ss_save($c->member, $c->groupId, 'save', $change, bn_ss_uuid(), 403, 'a member');
    bn_ss_save($c->member, $c->groupId, 'validate', $change, bn_ss_uuid(), 403, 'a member, validate');
    bn_call('sheet_save_contributions', null, [], ['groupId' => $c->groupId, 'mode' => 'save',
        'idempotencyKey' => bn_ss_uuid(), 'paymentMethod' => 'cash', 'changes' => $change], 401, 'anonymous');
    bn_assert_same($before, [bn_ss_count('payments', $c->groupId), bn_ss_count('audit_logs', $c->groupId)],
        'nothing written');

    $chair = bn_fixture_user('Sheet lapsed chair');
    $g = bn_ss_group($chair, $c->year, 'Sheet lapsed');
    $m = bn_fixture_member($g, 'member', 'Lapsed member');
    bn_assert_test_group($g);
    $s = bn_pdo()->prepare(
        "UPDATE `groups` SET trialEndsAt = :t, paidUntil = NULL, subscriptionStatus = 'auto' WHERE groupId = :g"
    );
    $s->execute([':t' => substr(bn_day(-1), 0, 10), ':g' => $g]);
    bn_ss_save($chair, $g, 'save', [bn_ss_change($m, 'monthly_contribution', $c->year, 'March', '100.00')],
        bn_ss_uuid(), 402, 'a lapsed group');
    bn_assert_same([0, 0], [bn_ss_count('payments', $g), bn_ss_count('audit_logs', $g)], 'lapsed: nothing written');
});
