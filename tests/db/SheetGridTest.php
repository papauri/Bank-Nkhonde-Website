<?php
/**
 * SHEETS_PLAN task 5: GET sheet.contributions / sheet_contribution_grid(), on
 * the test DB.
 *
 * The grid is checked against payments.obligations (my_obligations) member by
 * member: the same due / verified / arrears / counts per cell, and the same
 * approvalStatus per month (my_obligations carries no status for seed money or
 * the service fee, so those compare figures only).
 *
 * Fixture year = last year, so every month has started whatever today is.
 * Cycle March..October of that year (Jan, Feb, Nov, Dec are out of cycle).
 * Seed 1,000.00, monthly 100.00, service fee 50.00 required, penalties off.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require_once __DIR__ . '/../lib/scenario.php';

$bnSg = new stdClass();

function bn_sg_record(stdClass $c, string $uid, string $type, string $amount, array $extra = []): string
{
    $d = bn_call('record_payment', $c->chair, [], array_merge([
        'groupId' => $c->groupId,
        'targetUid' => $uid,
        'paymentType' => $type,
        'paymentMethod' => 'cash',
        'amount' => $amount,
        'year' => $c->year,
    ], $extra), 201, "record {$type} {$amount}");
    return (string) $d['payment']['paymentId'];
}

/** The member's own upload: since C2 the only kind of record that still waits for approval. */
function bn_sg_upload(stdClass $c, string $uid, string $type, string $amount, array $extra = []): string
{
    $d = bn_call('record_payment', $uid, [], array_merge([
        'groupId' => $c->groupId,
        'paymentType' => $type,
        'paymentMethod' => 'cash',
        'amount' => $amount,
        'year' => $c->year,
    ], $extra), 201, "upload {$type} {$amount}");
    return (string) $d['payment']['paymentId'];
}

/** C2: the chair's record for a member already counts (approved at once); assert it. */
function bn_sg_approve(stdClass $c, string $paymentId): void
{
    $row = bn_row('SELECT approvalStatus FROM payments WHERE paymentId = :p', [':p' => $paymentId]);
    bn_assert_true(in_array($row['approvalStatus'] ?? '', ['approved', 'completed'], true), 'counted at once ' . $paymentId);
}

function bn_sg_ctx(stdClass $c): stdClass
{
    if (isset($c->groupId)) {
        return $c;
    }
    $c->year = (int) date('Y') - 1;
    $c->chair = bn_fixture_user('Sheet chair');
    $c->groupId = bn_fixture_group($c->chair, 'Sheet grid');
    bn_rules($c->groupId, [
        'seedMoneyAmount' => '1000.00',
        'seedMoneyRequired' => 1,
        'seedMoneyDueDate' => null,
        'monthlyContributionAmount' => '100.00',
        'monthlyContributionRequired' => 1,
        'monthlyContributionDayOfMonth' => null,
        'cycleDurationStartDate' => sprintf('%04d-03-01 00:00:00', $c->year),
        'cycleDurationEndDate' => sprintf('%04d-10-31 00:00:00', $c->year),
        'serviceFeeRequired' => 1,
        'serviceFeeAmount' => '50.00',
        'serviceFeeDueDate' => null,
        'contributionPenaltyEnabled' => 0,
    ]);
    foreach (['unpaid' => 'Unpaid', 'part' => 'Partial', 'full' => 'Fully paid', 'pend' => 'Pending',
        'rej' => 'Rejected', 'top' => 'Top-up', 'gone' => 'Inactive'] as $k => $label) {
        $c->$k = bn_fixture_member($c->groupId, 'member', $label);
    }
    $c->member = $c->unpaid;

    // Partial: 40 of March and 400 of seed approved; an OUT-OF-CYCLE January
    // payment approved (real cash, owes nothing).
    bn_sg_approve($c, bn_sg_record($c, $c->part, 'monthly_contribution', '40.00', ['month' => 'March']));
    bn_sg_approve($c, bn_sg_record($c, $c->part, 'seed_money', '400.00'));
    bn_sg_approve($c, bn_sg_record($c, $c->part, 'monthly_contribution', '100.00', ['month' => 'January']));

    // Fully paid: April, the fee, and seed money paid in an EARLIER year.
    bn_sg_approve($c, bn_sg_record($c, $c->full, 'monthly_contribution', '100.00', ['month' => 'April']));
    bn_sg_approve($c, bn_sg_record($c, $c->full, 'service_fee', '50.00'));
    bn_sg_approve($c, bn_sg_record($c, $c->full, 'seed_money', '1000.00', ['year' => $c->year - 1]));

    // Pending: May and seed money awaiting approval.
    $c->pendMayId = bn_sg_upload($c, $c->pend, 'monthly_contribution', '100.00', ['month' => 'May']);
    $c->pendSeedId = bn_sg_upload($c, $c->pend, 'seed_money', '500.00');

    // Rejected: June refused.
    $rejId = bn_sg_upload($c, $c->rej, 'monthly_contribution', '100.00', ['month' => 'June']);
    bn_call('reject_payment', $c->chair, [], ['paymentId' => $rejId, 'rejectionReason' => 'No cash seen'], 200, 'reject');

    // Top-up pending: 30 of July approved, then 20 more claimed.
    bn_sg_approve($c, bn_sg_record($c, $c->top, 'monthly_contribution', '30.00', ['month' => 'July']));
    $c->topId = bn_sg_upload($c, $c->top, 'monthly_contribution', '20.00', ['month' => 'July']);

    // Inactive: paid March while active, then made inactive. Scoped UPDATE.
    bn_sg_approve($c, bn_sg_record($c, $c->gone, 'monthly_contribution', '100.00', ['month' => 'March']));
    bn_assert_test_group($c->groupId);
    $s = bn_pdo()->prepare("UPDATE members SET status = 'inactive' WHERE groupId = :g AND uid = :u");
    $s->execute([':g' => $c->groupId, ':u' => $c->gone]);
    if ($s->rowCount() !== 1) {
        throw new LogicException('inactive fixture matched ' . $s->rowCount() . ' rows');
    }

    return $c;
}

function bn_sg_grid(stdClass $c, ?int $year = null, ?string $groupId = null): array
{
    return bn_call('sheet_contributions', $c->chair, [
        'groupId' => $groupId ?? $c->groupId,
        'year' => (string) ($year ?? $c->year),
    ], [], 200, 'grid');
}

function bn_sg_row(array $grid, string $uid): array
{
    foreach ($grid['rows'] as $row) {
        if ($row['uid'] === $uid) {
            return $row;
        }
    }
    throw new BnAssertFail("grid has no row for {$uid}");
}

/** The pre-refactor payment_cycle_months_to_date, frozen verbatim (commit 98f7839). */
function bn_sg_old_months_to_date(?array $rules, int $year): array
{
    $today = payment_day(date('Y-m-d'));
    $windowStart = null;
    $windowEnd = null;
    $rawStart = $rules['cycleDurationStartDate'] ?? null;
    if ($rawStart !== null && trim((string) $rawStart) !== '') {
        try {
            $windowStart = payment_day((string) $rawStart)->modify('first day of this month');
            $rawEnd = $rules['cycleDurationEndDate'] ?? null;
            $lengthMonths = (int) ($rules['cycleDurationMonths'] ?? 0);
            if ($rawEnd !== null && trim((string) $rawEnd) !== '') {
                $windowEnd = payment_day((string) $rawEnd)->modify('first day of next month');
            } elseif ($lengthMonths > 0) {
                $windowEnd = $windowStart->modify('+' . $lengthMonths . ' months');
            }
        } catch (InvalidArgumentException $e) {
            $windowStart = null;
            $windowEnd = null;
        }
    }
    $months = [];
    foreach (PAYMENT_MONTHS as $index => $name) {
        $monthStart = payment_day(sprintf('%04d-%02d-01', $year, $index + 1));
        if ($monthStart > $today) {
            break;
        }
        if ($windowStart !== null && $monthStart < $windowStart) {
            continue;
        }
        if ($windowEnd !== null && $monthStart >= $windowEnd) {
            break;
        }
        $months[] = $name;
    }
    return $months;
}

bn_test('sheet_months_to_date_unchanged_after_refactor', function () {
    $y = (int) date('Y');
    $ruleSets = [
        'null' => null,
        'no start' => ['cycleDurationStartDate' => null],
        'blank start' => ['cycleDurationStartDate' => '  '],
        'mid-year start' => ['cycleDurationStartDate' => $y . '-07-15 00:00:00'],
        'start+end' => ['cycleDurationStartDate' => ($y - 1) . '-03-01', 'cycleDurationEndDate' => $y . '-04-30'],
        'start+months' => ['cycleDurationStartDate' => ($y - 1) . '-11-01', 'cycleDurationMonths' => 6],
        'end wins over months' => ['cycleDurationStartDate' => $y . '-02-01', 'cycleDurationEndDate' => $y . '-02-28',
            'cycleDurationMonths' => 12],
        'unparseable start' => ['cycleDurationStartDate' => 'not a date', 'cycleDurationEndDate' => $y . '-05-01'],
        'end before start' => ['cycleDurationStartDate' => $y . '-09-01', 'cycleDurationEndDate' => $y . '-03-31'],
        'future start' => ['cycleDurationStartDate' => ($y + 1) . '-01-01'],
    ];
    foreach ($ruleSets as $label => $rules) {
        foreach ([2020, $y - 1, $y, $y + 1, 2099] as $year) {
            bn_assert_same(
                bn_sg_old_months_to_date($rules, $year),
                payment_cycle_months_to_date($rules, $year),
                "{$label} / {$year}"
            );
        }
    }
    // The in-year window is the same list with no today bound.
    bn_assert_same(
        ['March', 'April', 'May', 'June', 'July', 'August', 'September', 'October'],
        payment_cycle_months_in_year(['cycleDurationStartDate' => ($y + 1) . '-03-10',
            'cycleDurationEndDate' => ($y + 1) . '-10-01'], $y + 1),
        'future window, no today bound'
    );
    bn_assert_same([], payment_cycle_months_to_date(['cycleDurationStartDate' => ($y + 1) . '-03-10'], $y + 1),
        'future window owes nothing yet');
    bn_assert_same(PAYMENT_MONTHS, payment_cycle_months_in_year(null, $y + 1), 'no rules: all twelve');
});

bn_test('sheet_grid_parity_with_my_obligations', function () use ($bnSg) {
    $c = bn_sg_ctx($bnSg);
    $grid = bn_sg_grid($c);
    bn_assert_same(8, count($grid['rows']), 'every member, chair and inactive included');
    bn_assert_same(14, count($grid['columns']), 'seed + 12 months + fee');

    foreach ([$c->chair, $c->unpaid, $c->part, $c->full, $c->pend, $c->rej, $c->top, $c->gone] as $uid) {
        $o = bn_call('my_obligations', $c->chair, ['groupId' => $c->groupId, 'uid' => $uid,
            'year' => (string) $c->year], [], 200, 'obligations');
        $row = bn_sg_row($grid, $uid);
        $cells = $row['cells'];

        $seed = $cells['seed_money'];
        bn_assert_same($o['seedMoney']['totalAmount'], $seed['due'], "{$uid} seed due");
        bn_assert_same($o['seedMoney']['amountPaid'], $seed['verified'], "{$uid} seed verified");
        bn_assert_same($o['seedMoney']['arrears'], $seed['arrears'], "{$uid} seed arrears");

        foreach ($o['monthlyContributions']['months'] as $m) {
            $cell = $cells[$m['month']];
            $l = "{$uid} {$m['month']}";
            bn_assert_same($m['totalAmount'], $cell['due'], "{$l} due");
            bn_assert_same($m['amountPaid'], $cell['verified'], "{$l} verified");
            bn_assert_same($m['arrears'], $cell['arrears'], "{$l} arrears");
            bn_assert_same($m['approvalStatus'], $cell['status'], "{$l} status");
            bn_assert_same($m['counts'], $cell['counts'], "{$l} counts");
            // inCycle = the March..October window; counts implies inCycle.
            $window = in_array($m['month'], array_slice(PAYMENT_MONTHS, 2, 8), true);
            bn_assert_same($window, $m['inCycle'], "{$l} inCycle");
            bn_assert_true(!$m['counts'] || $m['inCycle'], "{$l} counts implies inCycle");
        }

        bn_assert_true($o['serviceFee'] !== null, 'fee is required in this fixture');
        $fee = $cells['service_fee'];
        bn_assert_same($o['serviceFee']['totalAmount'], $fee['due'], "{$uid} fee due");
        bn_assert_same($o['serviceFee']['amountPaid'], $fee['verified'], "{$uid} fee verified");
        bn_assert_same($o['serviceFee']['arrears'], $fee['arrears'], "{$uid} fee arrears");

        bn_assert_same($o['summary']['contributed'], $row['totals']['verified'], "{$uid} row verified = contributed");
        bn_assert_same($o['summary']['arrears'], $row['totals']['arrears'], "{$uid} row arrears = summary arrears");
    }
});

bn_test('sheet_grid_cell_states_and_lock_reasons', function () use ($bnSg) {
    $c = bn_sg_ctx($bnSg);
    $grid = bn_sg_grid($c);
    $cell = static function (string $uid, string $key) use ($grid): array {
        return bn_sg_row($grid, $uid)['cells'][$key];
    };
    $lock = static function (?string $reason, array $x, string $label): void {
        bn_assert_same($reason, $x['lockReason'], $label . ' lockReason');
        bn_assert_same($reason === null, $x['editable'], $label . ' editable');
    };

    // Unpaid: in-cycle months, seed and fee open; Jan/Feb/Nov/Dec out of cycle.
    $lock(null, $cell($c->unpaid, 'seed_money'), 'unpaid seed');
    $lock(null, $cell($c->unpaid, 'March'), 'unpaid March');
    $lock(null, $cell($c->unpaid, 'October'), 'unpaid October (last cycle month)');
    $lock('out_of_cycle', $cell($c->unpaid, 'February'), 'unpaid February');
    $lock('out_of_cycle', $cell($c->unpaid, 'November'), 'unpaid November');
    $lock(null, $cell($c->unpaid, 'service_fee'), 'unpaid fee');
    bn_assert_same('unpaid', $cell($c->unpaid, 'March')['status'], 'no row -> unpaid');
    bn_assert_same(null, $cell($c->unpaid, 'March')['paymentId'], 'no row -> no paymentId');

    // Partial: still open; out-of-cycle January cash shows but owes nothing.
    $x = $cell($c->part, 'March');
    $lock(null, $x, 'partial March');
    bn_assert_same(['100.00', '40.00', '60.00', 'approved'], [$x['due'], $x['verified'], $x['arrears'], $x['status']],
        'partial March figures');
    $lock(null, $cell($c->part, 'seed_money'), 'partial seed');
    $x = $cell($c->part, 'January');
    $lock('out_of_cycle', $x, 'partial January');
    bn_assert_same(['100.00', false], [$x['verified'], $x['counts']], 'January cash counted, not owed');

    // Fully paid, including seed money paid in an earlier year (all-years test).
    $lock('paid', $cell($c->full, 'April'), 'full April');
    $lock('paid', $cell($c->full, 'service_fee'), 'full fee');
    $x = $cell($c->full, 'seed_money');
    $lock('paid', $x, 'full seed (paid last year)');
    bn_assert_same(['1000.00', 'unpaid'], [$x['verified'], $x['status']], 'seed verified across years, no row this year');

    // Pending: locked with a link to the pending row.
    $x = $cell($c->pend, 'May');
    $lock('pending', $x, 'pending May');
    bn_assert_same(['0.00', '100.00', 'pending', $c->pendMayId, $c->pendMayId],
        [$x['verified'], $x['pending'], $x['status'], $x['paymentId'], $x['pendingPaymentId']], 'pending May figures');
    $x = $cell($c->pend, 'seed_money');
    $lock('pending', $x, 'pending seed');
    bn_assert_same($c->pendSeedId, $x['pendingPaymentId'], 'pending seed link');

    // Rejected: open again, nothing verified.
    $x = $cell($c->rej, 'June');
    $lock(null, $x, 'rejected June');
    bn_assert_same(['rejected', '0.00', '0.00'], [$x['status'], $x['verified'], $x['pending']], 'rejected June figures');

    // Top-up pending: the whole row is pending; the prior 30 is kept aside.
    $x = $cell($c->top, 'July');
    $lock('pending', $x, 'top-up July');
    bn_assert_same(['0.00', '50.00', '30.00', $c->topId], [$x['verified'], $x['pending'], $x['priorVerified'],
        $x['pendingPaymentId']], 'top-up July figures');

    // Inactive member: every cell locked, even a paid one; their cash still shows.
    foreach (bn_sg_row($grid, $c->gone)['cells'] as $key => $x) {
        $lock('member_not_active', $x, "inactive {$key}");
    }
    bn_assert_same('100.00', $cell($c->gone, 'March')['verified'], 'inactive March cash');

    // A past year: no monthly cell is an advance.
    foreach (PAYMENT_MONTHS as $m) {
        bn_assert_same(false, $cell($c->unpaid, $m)['advance'], "past {$m} not advance");
    }
    bn_assert_true(isset($grid['lockReasons']['out_of_cycle']), 'lock labels sent');
});

bn_test('sheet_grid_totals_reconcile_in_minor_units', function () use ($bnSg) {
    $c = bn_sg_ctx($bnSg);
    $grid = bn_sg_grid($c);
    $grand = ['due' => 0, 'verified' => 0, 'pending' => 0, 'arrears' => 0];
    $cols = [];
    foreach ($grid['rows'] as $row) {
        $sum = ['due' => 0, 'verified' => 0, 'pending' => 0, 'arrears' => 0];
        foreach ($row['cells'] as $key => $x) {
            // The fee is required here, so every cell is in the verified total.
            $add = [
                'due' => $x['counts'] ? money_to_minor($x['due']) : 0,
                'verified' => money_to_minor($x['verified']),
                'pending' => money_to_minor($x['pending']),
                'arrears' => $x['counts'] ? money_to_minor($x['arrears']) : 0,
            ];
            foreach ($add as $k => $v) {
                $sum[$k] += $v;
                $cols[$key][$k] = ($cols[$key][$k] ?? 0) + $v;
            }
        }
        foreach ($sum as $k => $v) {
            bn_assert_same(money_from_minor($v), $row['totals'][$k], "{$row['uid']} row {$k}");
            $grand[$k] += $v;
        }
    }
    foreach ($cols as $key => $t) {
        foreach ($t as $k => $v) {
            bn_assert_same(money_from_minor($v), $grid['columnTotals'][$key][$k], "column {$key} {$k}");
        }
    }
    foreach ($grand as $k => $v) {
        bn_assert_same(money_from_minor($v), $grid['grandTotals'][$k], "grand {$k}");
    }
    // Hand-checked: part 40+400+100, full 100+50+1000, inactive 100, top-up 0
    // (its approved 30 sits inside a now-pending row) -> 1790.00.
    bn_assert_same('1790.00', $grid['grandTotals']['verified'], 'grand verified by hand');
    bn_assert_same('650.00', $grid['grandTotals']['pending'], 'grand pending: 100 + 500 + 50');
});

bn_test('sheet_grid_inside_outer_transaction_emits_nothing', function () use ($bnSg) {
    $c = bn_sg_ctx($bnSg);
    $pdo = bn_pdo();
    $GLOBALS['__bn_first'] = null;
    $pdo->beginTransaction();
    try {
        $grid = sheet_contribution_grid($pdo, $c->groupId, $c->year);
        bn_assert_true($pdo->inTransaction(), 'still in the caller transaction');
        bn_assert_same(null, $GLOBALS['__bn_first'], 'no response emitted');
        bn_assert_same('pending', bn_sg_row($grid, $c->pend)['cells']['May']['lockReason'], 'same grid in a tx');
        bn_assert_throws(BnRefusal::class, static function () use ($pdo, $c): void {
            sheet_contribution_grid($pdo, $c->groupId, 1999);
        }, 'bad year refused');
        bn_assert_true($pdo->inTransaction(), 'refusal left the transaction alone');
        bn_assert_same(null, $GLOBALS['__bn_first'], 'refusal emitted nothing');
    } finally {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
    }
});

bn_test('sheet_grid_advance_and_not_configured', function () use ($bnSg) {
    $c = bn_sg_ctx($bnSg);
    $chair = bn_fixture_user('Sheet chair 2');
    $groupId = bn_fixture_group($chair, 'Sheet grid 2');
    // Monthly only: no seed amount, fee not required, a two-year cycle from
    // 1 January this year (cycleDurationStartDate is NOT NULL in the schema).
    bn_rules($groupId, [
        'seedMoneyAmount' => null,
        'monthlyContributionAmount' => '100.00',
        'monthlyContributionDayOfMonth' => null,
        'cycleDurationStartDate' => date('Y') . '-01-01 00:00:00',
        'cycleDurationEndDate' => null,
        'cycleDurationMonths' => 24,
        'serviceFeeRequired' => 0,
        'serviceFeeAmount' => '50.00',
        'contributionPenaltyEnabled' => 0,
    ]);
    $y = (int) date('Y');
    $current = PAYMENT_MONTHS[(int) date('n') - 1];

    $grid = bn_call('sheet_contributions', $chair, ['groupId' => $groupId, 'year' => (string) $y], [], 200, 'grid 2');
    $cells = bn_sg_row($grid, $chair)['cells'];
    bn_assert_same('not_configured', $cells['seed_money']['lockReason'], 'no seed amount');
    bn_assert_same('not_configured', $cells['service_fee']['lockReason'], 'fee not required');
    bn_assert_same('0.00', $cells['service_fee']['due'], 'not-required fee owes nothing');
    $x = $cells[$current];
    bn_assert_same([false, true, null], [$x['advance'], $x['editable'], $x['lockReason']], 'current month: open, NOT advance (SC8)');
    if ((int) date('n') < 12) {
        $next = PAYMENT_MONTHS[(int) date('n')];
        bn_assert_same([true, true, false], [$cells[$next]['advance'], $cells[$next]['editable'], $cells[$next]['counts']],
            'next month: open, advance, not owed yet');
    }

    $grid = bn_call('sheet_contributions', $chair, ['groupId' => $groupId, 'year' => (string) ($y + 1)], [], 200, 'grid next year');
    $x = bn_sg_row($grid, $chair)['cells']['January'];
    bn_assert_same([true, true, false], [$x['advance'], $x['editable'], $x['counts']], 'next January: advance');
    bn_assert_same('0.00', $grid['grandTotals']['due'], 'a future year owes nothing yet');

    // payments.obligations for that future year: January is a later cycle
    // month (inCycle, payable ahead) yet owes nothing (counts false).
    $o = bn_call('my_obligations', $chair, ['groupId' => $groupId, 'year' => (string) ($y + 1)], [], 200, 'obligations next year');
    $jan = $o['monthlyContributions']['months'][0];
    bn_assert_same(['January', true, false, false], [$jan['month'], $jan['inCycle'], $jan['counts'], $jan['overdue']],
        'next January: in cycle, not owed, not late');
    bn_assert_same('0.00', $o['summary']['arrears'], 'a future year: obligations owe nothing yet');

    // Year defaults to the current year.
    $grid = bn_call('sheet_contributions', $chair, ['groupId' => $groupId], [], 200, 'grid default year');
    bn_assert_same($y, $grid['year'], 'default year');
});

bn_test('sheet_grid_access_and_year_validation', function () use ($bnSg) {
    $c = bn_sg_ctx($bnSg);
    $get = ['groupId' => $c->groupId, 'year' => (string) $c->year];
    $env = bn_call('sheet_contributions', $c->member, $get, [], 403, 'member');
    bn_assert_true(!isset($env['rows']), 'a member gets no grid');
    bn_call('sheet_contributions', null, $get, [], 401, 'anonymous');
    bn_call('sheet_contributions', bn_fixture_user('Outsider'), $get, [], 403, 'not in group');
    foreach (['1999', '2101', '20x6', '2026abc', ' 2026', '-2026', '26'] as $bad) {
        bn_call('sheet_contributions', $c->chair, ['groupId' => $c->groupId, 'year' => $bad], [], 422, "year '{$bad}'");
    }
    bn_call('sheet_contributions', $c->chair, ['groupId' => $c->groupId, 'year' => ['2026']], [], 422, 'year array');
    bn_call('sheet_contributions', $c->chair, ['year' => '2026'], [], 422, 'no groupId');
});
