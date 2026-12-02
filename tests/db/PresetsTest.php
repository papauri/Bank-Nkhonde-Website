<?php
/**
 * P3-7 + D7: the onboarding rule presets (scripts/rule_presets.js).
 *
 *  - The payload is read from the real JS module with node (no copy of the
 *    values lives here), so this proves what the wizard will actually send.
 *  - Each preset saves through update_rules in-process (200) on a [TEST]
 *    group and every key round-trips through rules.get (a key update_rules
 *    silently ignores would fail the array_key_exists check).
 *  - Money and rates are 2-decimal strings, never JSON numbers.
 *  - Time edge cases: the cycle year flips only AFTER 5 January (5 Jan itself
 *    is this year), built from the local date (1 Jan 00:00 must not become
 *    31 Dec through UTC).
 *  - Wizard fill: currency inputs get whole-kwacha text ("1,000,000", never
 *    "1,000,000.00", which the save path would read as 100,000,000);
 *    switching presets resets what the new preset does not set; rules with no
 *    input (or a missing input) are reported as pending for the save step.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require_once __DIR__ . '/../lib/scenario.php';

const BN_PR_KEYS = ['money_masters', 'vsla', 'savings_club'];

/**
 * Evaluate a JS expression against the presets module (bound as `m`) in node
 * and return its JSON-decoded value. Array-form proc_open: no shell, so no
 * Windows quoting of the script.
 */
function bn_pr_node(string $expr)
{
    $path = realpath(__DIR__ . '/../../scripts/rule_presets.js');
    if ($path === false) {
        throw new BnAssertFail('scripts/rule_presets.js not found');
    }
    $parts = explode('/', str_replace('\\', '/', $path));
    $first = array_shift($parts);
    $url = 'file:///' . $first . '/' . implode('/', array_map('rawurlencode', $parts));

    $js = "import(process.argv[1]).then((m) => { process.stdout.write(JSON.stringify(" . $expr . ")); })"
        . ".catch((e) => { process.stderr.write(String(e && e.stack || e)); process.exit(1); });";
    $proc = proc_open(['node', '-e', $js, $url], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($proc)) {
        throw new BnAssertFail('could not start node');
    }
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($proc);
    if ($code !== 0 || $out === '' || $out === false) {
        throw new BnAssertFail("node failed (exit {$code}) for {$expr}: " . trim((string) $err));
    }
    $decoded = json_decode($out, true);
    if (json_last_error() !== JSON_ERROR_NONE) {
        throw new BnAssertFail("node output is not JSON for {$expr}: {$out}");
    }
    return $decoded;
}

/** What rules.get returns for a payload value. */
function bn_pr_expected($v): ?string
{
    if ($v === null) {
        return null;
    }
    if (is_bool($v)) {
        return $v ? '1' : '0';
    }
    if (is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) {
        return $v . ' 00:00:00';
    }
    return (string) $v;
}

bn_test('pr_presets_shape_and_exact_string_money', function () {
    bn_assert_same(BN_PR_KEYS, bn_pr_node('Object.keys(m.PRESETS)'), 'exactly the three presets');
    $moneyKeys = ['seedMoneyAmount', 'monthlyContributionAmount', 'loanInterestRateMonth1',
        'loanInterestRateMonth2', 'loanInterestRateMonth3', 'loanTermBandThreshold',
        'loanPenaltyDailyAmount', 'loanPenaltyMonthlyAmount', 'loanMaxSavingsMultiple'];
    foreach (BN_PR_KEYS as $key) {
        $p = bn_pr_node("m.PRESETS['{$key}']");
        bn_assert_true(is_string($p['label']) && $p['label'] !== '', "{$key}: label");
        bn_assert_true(is_string($p['summary']) && $p['summary'] !== '', "{$key}: summary");
        bn_assert_true(is_int($p['groupFields']['maxMembers']), "{$key}: maxMembers is a whole number");
        $payload = bn_pr_node("m.presetRulesPayload('{$key}')");
        bn_assert_true(!array_key_exists('groupId', $payload), "{$key}: payload carries no groupId");
        foreach ($moneyKeys as $mk) {
            if (array_key_exists($mk, $payload)) {
                bn_assert_true(is_string($payload[$mk]) && preg_match('/^\d+\.\d{2}$/', $payload[$mk]) === 1,
                    "{$key}: {$mk} is a 2-decimal string (got " . bn_export($payload[$mk]) . ')');
            }
        }
    }
    bn_assert_same('10000.00', bn_pr_node("(() => { const p = m.presetRulesPayload('vsla'); "
        . "p.monthlyContributionAmount = '1.00'; return m.presetRulesPayload('vsla').monthlyContributionAmount; })()"),
        'changing a returned payload never changes the preset');
    bn_assert_same('threw', bn_pr_node("(() => { try { m.presetRulesPayload('nope'); return 'ok'; } "
        . "catch (e) { return 'threw'; } })()"), 'unknown preset is refused');
});

bn_test('pr_money_masters_cycle_year_edges', function () {
    $cases = [
        // [JS Date args (local), expected year]
        ['2027, 0, 5, 23, 59', '2027'],  // ON the seed due date: this year
        ['2027, 0, 6, 0, 0', '2028'],    // the day after: next year
        ['2027, 0, 1, 0, 0', '2027'],    // local midnight 1 Jan (UTC would say 31 Dec)
        ['2026, 11, 3', '2027'],         // early December
        ['2026, 11, 31, 23, 59', '2027'],
    ];
    foreach ($cases as [$args, $year]) {
        $p = bn_pr_node("m.presetRulesPayload('money_masters', new Date({$args}))");
        bn_assert_same("{$year}-01-05", $p['seedMoneyDueDate'], "seed due for new Date({$args})");
        bn_assert_same("{$year}-01-01", $p['cycleDurationStartDate'], "cycle start for new Date({$args})");
        bn_assert_same("{$year}-12-10", $p['cycleDurationEndDate'], "cycle end for new Date({$args})");
    }
    foreach (['vsla', 'savings_club'] as $key) {
        $p = bn_pr_node("m.presetRulesPayload('{$key}')");
        foreach (['seedMoneyDueDate', 'cycleDurationStartDate', 'cycleDurationEndDate'] as $dateKey) {
            bn_assert_true(!array_key_exists($dateKey, $p), "{$key}: no {$dateKey}");
        }
    }
});

bn_test('pr_apply_preset_to_form_fills_and_resets', function () {
    $r = bn_pr_node("(() => {
        const mk = (v, extra = {}) => ({value: v, defaultValue: v, checked: false, defaultChecked: false, ...extra});
        const sel = (vals, def) => ({value: String(def),
            options: vals.map((x) => ({value: String(x), defaultSelected: String(x) === String(def)}))});
        const build = (withRate3) => {
            const els = {seedMoney: mk(''), monthlyContribution: mk('0'), interestRateMonth1: mk('10'),
                interestRateMonth2: mk('7'), loanPenaltyEnabled: mk('', {checked: true, defaultChecked: true}),
                seedMoneyDueDate: mk(''), cycleStartDate: {...mk(''), value: '2027-01-03'}, maxMembers: mk(''),
                cycleLength: sel([6, 9, 10, 11, 12, 18, 24], 11),
                interestMethod: sel(['reduced_balance', 'flat_rate'], 'reduced_balance'),
                requireCollateral: mk(''), requireGuarantor: mk('', {checked: true, defaultChecked: true})};
            if (withRate3) els.interestRateMonth3 = mk('5');
            return {els, doc: {getElementById: (id) => els[id] || null}};
        };
        const snap = (els) => Object.fromEntries(Object.entries(els).map(([k, e]) =>
            [k, e.options ? e.value : (k === 'loanPenaltyEnabled' || k.startsWith('require') ? e.checked : e.value)]));
        const a = build(true);
        const mm = m.applyPresetToForm('money_masters', a.doc, new Date(2026, 11, 3));
        const mmSnap = snap(a.els);
        const vs = m.applyPresetToForm('vsla', a.doc, new Date(2026, 11, 3));
        const vsSnap = snap(a.els);
        const sc = m.applyPresetToForm('savings_club', a.doc, new Date(2026, 11, 3));
        const scSnap = snap(a.els);
        const b = build(false);
        const two = m.applyPresetToForm('vsla', b.doc, new Date(2026, 11, 3));
        return {mm, mmSnap, vs, vsSnap, sc, scSnap, two};
    })()");

    $mm = $r['mmSnap'];
    bn_assert_same('1,000,000', $mm['seedMoney'], 'MM seed is whole-kwacha text (no .00 to multiply by 100)');
    bn_assert_same('0', $mm['monthlyContribution'], 'MM contribution left at page default');
    bn_assert_same('15.00', $mm['interestRateMonth1'], 'MM rate 1');
    bn_assert_same('15.00', $mm['interestRateMonth3'], 'MM rate 3');
    bn_assert_same('reduced_balance', $mm['interestMethod'], 'MM method');
    bn_assert_same('11', $mm['cycleLength'], 'MM cycle length');
    bn_assert_same('2027-01-05', $mm['seedMoneyDueDate'], 'MM seed due date');
    bn_assert_same('2027-01-01', $mm['cycleStartDate'], 'MM cycle start');
    bn_assert_same('30', $mm['maxMembers'], 'MM max members');
    bn_assert_same(true, $mm['requireCollateral'], 'MM collateral shown');
    bn_assert_same(true, $mm['requireGuarantor'], 'MM guarantor shown');
    foreach (['loanPenaltyDailyAmount', 'loanRepaymentDayOfMonth', 'guarantorsRequired',
        'loanRulesRequireCollateral', 'cycleDurationEndDate', 'seedMoneyRequired', 'exitPayoutPolicy'] as $k) {
        bn_assert_true(in_array($k, $r['mm']['pending'], true), "MM {$k} pending for the save step");
    }
    foreach (['seedMoneyAmount', 'loanInterestRateMonth1', 'loanPenaltyEnabled'] as $k) {
        bn_assert_true(!in_array($k, $r['mm']['pending'], true), "MM {$k} is saved from the form");
    }
    bn_assert_same(count($r['mm']['rules']), count(array_unique(array_merge(
        array_values(array_diff($r['mm']['applied'], ['maxMembers'])), $r['mm']['pending']))),
        'MM every rule is either saved from the form or pending');

    $vs = $r['vsSnap'];
    bn_assert_same('', $vs['seedMoney'], 'VSLA seed reset (save path sends seedMoneyRequired false)');
    bn_assert_same('10,000', $vs['monthlyContribution'], 'VSLA contribution');
    bn_assert_same('10.00', $vs['interestRateMonth2'], 'VSLA rate 2');
    bn_assert_same('flat_rate', $vs['interestMethod'], 'VSLA method');
    bn_assert_same('12', $vs['cycleLength'], 'VSLA cycle length');
    bn_assert_same('', $vs['seedMoneyDueDate'], 'VSLA seed due reset');
    bn_assert_same('2027-01-03', $vs['cycleStartDate'], 'VSLA cycle start back to the page-filled value, not blank');
    bn_assert_same('25', $vs['maxMembers'], 'VSLA max members');
    bn_assert_same(false, $vs['requireCollateral'], 'VSLA collateral reset to page default');
    bn_assert_true(in_array('loanPenaltyMonthlyAmount', $r['vs']['pending'], true), 'VSLA monthly penalty pending');

    $sc = $r['scSnap'];
    bn_assert_same('20,000', $sc['monthlyContribution'], 'club contribution');
    bn_assert_same('10', $sc['interestRateMonth1'], 'club rate reset to page default');
    bn_assert_same('12', $sc['cycleLength'], 'club cycle length');
    bn_assert_same('50', $sc['maxMembers'], 'club max members');
    bn_assert_true(in_array('loansEnabled', $r['sc']['pending'], true), 'club loansEnabled pending');

    bn_assert_true(in_array('loanInterestRateMonth3', $r['two']['pending'], true),
        'a rate with no input (2-month form) is pending, not lost');
    bn_assert_true(!in_array('loanInterestRateMonth3', $r['two']['applied'], true), 'rate 3 not applied');
});

bn_test('pr_each_preset_saves_and_round_trips', function () {
    foreach (BN_PR_KEYS as $key) {
        $payload = bn_pr_node("m.presetRulesPayload('{$key}')");
        $maxMembers = bn_pr_node("m.PRESETS['{$key}'].groupFields.maxMembers");
        $chair = bn_fixture_user('Preset chair');
        $groupId = bn_fixture_group($chair, 'Preset ' . $key, ['maxMembers' => $maxMembers]);

        bn_call('update_rules', $chair, [], array_merge($payload, ['groupId' => $groupId]), 200, "{$key}: rules.update");
        $got = bn_call('get_rules', $chair, ['groupId' => $groupId], [], 200, "{$key}: rules.get");
        foreach ($payload as $k => $v) {
            bn_assert_true(array_key_exists($k, $got), "{$key}: rules.get returns {$k}");
            bn_assert_same(bn_pr_expected($v), $got[$k] === null ? null : (string) $got[$k], "{$key}: {$k} round-trips");
        }

        $g = bn_row('SELECT maxMembers FROM `groups` WHERE groupId = :g', [':g' => $groupId]);
        bn_assert_same((string) $maxMembers, (string) ($g['maxMembers'] ?? ''), "{$key}: maxMembers saved");
    }
});
