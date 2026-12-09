<?php
/**
 * SECURITY_PLAN B7 + S corrections (owner 2026-12-09): the group's bank details are read by all four roles and
 * changed only by the ACTIVE chair with their password plus a 6-digit code emailed to their stored address.
 * Every active member is then alerted (numbers masked to the last 4) and Activity shows it group-wide.
 * Mail goes to the bootstrap double only; nothing is sent.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require_once __DIR__ . '/../lib/scenario.php';

const BN_BD_PW = 'chair-pass-77'; // allow-secret (test-account password)
const BN_BD_A = [
    'bankName' => 'National Bank', 'accountName' => '[TEST] Village Group', 'accountNumber' => '1001 2345 6781',
    'branch' => 'Limbe', 'mobileMoneyProvider' => 'Airtel Money', 'mobileMoneyName' => 'Treasurer',
    'mobileMoneyNumber' => '0991 234 567', 'notes' => 'Use your name as the reference',
];

function bn_bd_set_password(string $uid): void
{
    $s = bn_pdo()->prepare("UPDATE users SET passwordHash = :h WHERE uid = :u AND email LIKE '%@example.invalid'");
    $s->execute([':h' => hash_password(BN_BD_PW), ':u' => $uid]);
    bn_assert_same(1, $s->rowCount(), 'password set (one row)');
}

function bn_bd_member_set(string $groupId, string $uid, string $col, string $value): void
{
    bn_assert_test_group($groupId);
    if (!in_array($col, ['status', 'email'], true)) {
        throw new LogicException('bn_bd_member_set: column not allowed');
    }
    $s = bn_pdo()->prepare("UPDATE members SET {$col} = :v WHERE groupId = :g AND uid = :u");
    $s->execute([':v' => $value, ':g' => $groupId, ':u' => $uid]);
    bn_assert_same(1, $s->rowCount(), "members.{$col} set (one row)");
}

/** Chair (with a password), admin, treasurer, two members. */
function bn_bd_group(string $label): array
{
    $chair = bn_fixture_user($label . ' chair');
    $g = bn_fixture_group($chair, $label);
    bn_bd_set_password($chair);
    return [
        'g' => $g,
        'chair' => $chair,
        'admin' => bn_fixture_member($g, 'admin', $label . ' admin'),
        'treasurer' => bn_fixture_member($g, 'treasurer', $label . ' treasurer'),
        'member' => bn_fixture_member($g, 'member', $label . ' member'),
        'other' => bn_fixture_member($g, 'member', $label . ' other'),
    ];
}

/** The code in the one captured mail (text and html agree). */
function bn_bd_code(): string
{
    $out = $GLOBALS['__bn_outbox'];
    bn_assert_same(1, count($out), 'one code mail');
    if (preg_match('/Your code is (\d{6})\./', $out[0]['text'], $t) !== 1
        || preg_match('/Your code is (\d{6})\./', $out[0]['html'], $h) !== 1 || $t[1] !== $h[1]) {
        throw new BnAssertFail('code missing from the mail text or html');
    }
    return $t[1];
}

function bn_bd_request(array $f, array $details, int $expect = 200, string $label = 'request', ?string $uid = null): array
{
    return bn_call('request_group_bank_details_change', $uid ?? $f['chair'], [],
        ['groupId' => $f['g'], 'details' => $details, 'password' => BN_BD_PW], $expect, $label);
}

function bn_bd_confirm(array $f, int $changeId, string $code, int $expect, string $label, ?string $uid = null): array
{
    return bn_call('confirm_group_bank_details_change', $uid ?? $f['chair'], [],
        ['groupId' => $f['g'], 'changeId' => $changeId, 'code' => $code], $expect, $label);
}

/** Request + confirm; returns the confirm response. */
function bn_bd_apply(array $f, array $details): array
{
    $r = bn_bd_request($f, $details);
    return bn_bd_confirm($f, (int) $r['changeId'], bn_bd_code(), 200, 'confirm');
}

function bn_bd_stored(string $groupId): ?array
{
    return bn_row('SELECT accountNumber, mobileMoneyNumber, bankName, updatedBy FROM group_bank_details WHERE groupId = :g',
        [':g' => $groupId]);
}

function bn_bd_wrong(string $code): string
{
    return str_pad((string) (((int) $code + 1) % 1000000), 6, '0', STR_PAD_LEFT);
}

bn_test('bank_details_all_roles_read_only_the_chair_may_request', function () {
    bn_with_env(bn_mail_env(), function () {
        $f = bn_bd_group('BD roles');
        foreach (['chair', 'admin', 'treasurer', 'member'] as $who) {
            $d = bn_call('get_group_bank_details', $f[$who], ['groupId' => $f['g']], [], 200, "{$who} reads");
            bn_assert_same(null, $d['details'], "{$who}: none set yet");
            bn_assert_same($who === 'chair', $d['canChange'], "{$who}: canChange");
        }
        bn_call('get_group_bank_details', null, ['groupId' => $f['g']], [], 401, 'anonymous');
        $outsider = bn_fixture_user('BD outsider');
        bn_call('get_group_bank_details', $outsider, ['groupId' => $f['g']], [], 403, 'outsider');

        foreach (['admin', 'treasurer', 'member'] as $who) {
            bn_bd_set_password($f[$who]);
            bn_bd_request($f, BN_BD_A, 403, "{$who} request", $f[$who]);
        }
        bn_assert_same(0, (int) bn_row('SELECT COUNT(*) AS n FROM bank_detail_changes WHERE groupId = :g',
            [':g' => $f['g']])['n'], 'no pending change from refused callers');
        bn_assert_same(0, count($GLOBALS['__bn_outbox']), 'no mail');
        bn_assert_true(bn_route_is_write('groups.bankDetails.request', 'POST'), 'request is gated');
        bn_assert_true(bn_route_is_write('groups.bankDetails.confirm', 'POST'), 'confirm is gated');
    });
});

bn_test('bank_details_wrong_password_403_nothing_applied_and_sixth_try_429', function () {
    bn_with_env(bn_mail_env(), function () {
        $f = bn_bd_group('BD password');
        $body = ['groupId' => $f['g'], 'details' => BN_BD_A, 'password' => 'not-the-password']; // allow-secret (wrong on purpose)
        for ($i = 1; $i <= 5; $i++) {
            $e = bn_call('request_group_bank_details_change', $f['chair'], [], $body, 403, "wrong password {$i}");
            bn_assert_same('Your password is incorrect.', $e['error'], 'plain message');
        }
        bn_assert_same(5, (int) bn_row('SELECT COUNT(*) AS n FROM bank_detail_pw_failures WHERE uid = :u',
            [':u' => $f['chair']])['n'], 'five failures stored');
        $e = bn_bd_request($f, BN_BD_A, 429, 'sixth try, right password');
        bn_assert_true(!isset($e['changeId']), 'no change on 429');
        bn_assert_same(null, bn_bd_stored($f['g']), 'nothing applied');
        bn_assert_same(0, (int) bn_row('SELECT COUNT(*) AS n FROM bank_detail_changes WHERE groupId = :g',
            [':g' => $f['g']])['n'], 'no pending change');
        bn_assert_same(0, count($GLOBALS['__bn_outbox']), 'no mail');
    });
});

bn_test('bank_details_validation_and_mail_not_configured', function () {
    $f = bn_bd_group('BD validate');
    bn_with_env(bn_mail_env(), function () use ($f) {
        bn_bd_request($f, ['bankName' => '', 'mobileMoneyProvider' => ''], 422, 'nothing entered');
        bn_bd_request($f, array_merge(BN_BD_A, ['accountNumber' => '1001-ABC-678']), 422, 'letters in account number');
        bn_bd_request($f, array_merge(BN_BD_A, ['accountName' => '']), 422, 'bank without account name');
        bn_bd_request($f, array_merge(BN_BD_A, ['notes' => str_repeat('x', 201)]), 422, 'note too long');
        bn_call('request_group_bank_details_change', $f['chair'], [], ['groupId' => $f['g'], 'details' => BN_BD_A],
            422, 'no password');
    });
    bn_with_env(bn_mail_env(false), function () use ($f) {
        $e = bn_bd_request($f, BN_BD_A, 503, 'mail not configured');
        bn_assert_true(!isset($e['changeId']), 'no changeId');
    });
    bn_assert_same(0, (int) bn_row('SELECT COUNT(*) AS n FROM bank_detail_changes WHERE groupId = :g',
        [':g' => $f['g']])['n'], 'no pending change stored');
});

bn_test('bank_details_full_flow_code_to_stored_address_apply_audit_alerts_activity', function () {
    bn_with_env(bn_mail_env(), function () {
        $f = bn_bd_group('BD flow');
        // members.email differs from users.email: every mail must use users.email.
        bn_bd_member_set($f['g'], $f['chair'], 'email', 'decoy_' . bin2hex(random_bytes(4)) . '@example.invalid');
        $suspended = bn_fixture_member($f['g'], 'member', 'BD flow suspended');
        bn_bd_member_set($f['g'], $suspended, 'status', 'suspended');
        $second = bn_fixture_member($f['g'], 'senior_admin', 'BD flow second chair');

        $r = bn_bd_request($f, BN_BD_A);
        bn_assert_same('t***@example.invalid', $r['sentTo'], 'masked address');
        bn_assert_true(preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $r['expiresAt']) === 1, 'expiresAt');
        $out = $GLOBALS['__bn_outbox'];
        bn_assert_same($f['chair'] . '@example.invalid', $out[0]['to'], 'code to the stored users.email only');
        $code = bn_bd_code();
        bn_assert_true(strpos(json_encode($r), $code) === false, 'code not in the response');
        $row = bn_row('SELECT codeHash, attempts FROM bank_detail_changes WHERE changeId = :id', [':id' => $r['changeId']]);
        bn_assert_same(hash('sha256', $code), $row['codeHash'], 'only the sha256 stored');
        bn_assert_same(null, bn_bd_stored($f['g']), 'nothing applied before the code');

        // Another senior admin cannot confirm, and spends no try.
        bn_bd_confirm($f, (int) $r['changeId'], $code, 403, 'other uid', $second);
        bn_assert_same(0, (int) bn_row('SELECT attempts FROM bank_detail_changes WHERE changeId = :id',
            [':id' => $r['changeId']])['attempts'], 'no try spent by the other uid');

        $c = bn_bd_confirm($f, (int) $r['changeId'], $code, 200, 'chair confirms');
        $alerts = $GLOBALS['__bn_outbox']; // the next call resets the mail double
        bn_assert_same(true, $c['saved'], 'saved');
        bn_assert_same(0, $c['alertsFailed'], 'no failed alert');

        $d = bn_call('get_group_bank_details', $f['member'], ['groupId' => $f['g']], [], 200, 'member reads');
        bn_assert_same(BN_BD_A, $d['details'], 'full details for the member (needed to pay)');
        bn_assert_same('[TEST] BD flow chair', $d['updatedByName'], 'changed by');

        // Alerts: every ACTIVE member (admins included), to users.email, masked only.
        $out = $alerts;
        $to = array_column($out, 'to');
        sort($to);
        $want = [];
        foreach (['chair', 'admin', 'treasurer', 'member', 'other'] as $who) {
            $want[] = $f[$who] . '@example.invalid';
        }
        $want[] = $second . '@example.invalid';
        sort($want);
        bn_assert_same($want, $to, 'one alert per active member, none to the suspended one');
        bn_assert_same(count($want), $c['alertsSent'], 'alertsSent count');
        foreach ($out as $m) {
            bn_assert_same("The group's bank details changed", $m['subject'], 'subject');
            foreach (['text', 'html'] as $part) {
                bn_assert_true(strpos($m[$part], '1001 2345 6781') === false && strpos($m[$part], '100123456781') === false,
                    'full account number never mailed');
                bn_assert_true(strpos($m[$part], '0991 234 567') === false, 'full mobile number never mailed');
            }
            bn_assert_true(strpos($m['text'], '****6781') !== false && strpos($m['text'], '****4567') !== false,
                'masked last 4 shown');
            bn_assert_true(strpos($m['text'], 'If you did not expect this, contact your chair') !== false, 'warning line');
        }

        $audit = bn_rows("SELECT performedBy, changesBeforeJson, changesAfterJson FROM audit_logs "
            . "WHERE groupId = :g AND action = 'groups.bankDetailsChanged'", [':g' => $f['g']]);
        bn_assert_same(1, count($audit), 'one audit row');
        bn_assert_same($f['chair'], $audit[0]['performedBy'], 'audit: who');
        bn_assert_same(null, $audit[0]['changesBeforeJson'], 'audit: nothing before');
        $after = json_decode((string) $audit[0]['changesAfterJson'], true);
        bn_assert_same('****6781', $after['accountNumber'], 'audit: masked account number');
        bn_assert_same('****4567', $after['mobileMoneyNumber'], 'audit: masked mobile number');

        $lines = bn_call('activity_list', $f['other'], ['groupId' => $f['g'], 'perPage' => 'all'], [], 200, 'activity');
        $what = array_column($lines['rows'], 'what');
        bn_assert_true(in_array('Group bank details changed', $what, true), 'a plain member sees it (group-wide)');

        bn_bd_confirm($f, (int) $r['changeId'], $code, 400, 'same code twice');
    });
});

bn_test('bank_details_five_wrong_codes_cancel_and_expired_code_refused', function () {
    bn_with_env(bn_mail_env(), function () {
        $f = bn_bd_group('BD codes');
        $r = bn_bd_request($f, BN_BD_A);
        $code = bn_bd_code();
        for ($i = 1; $i <= 4; $i++) {
            $e = bn_bd_confirm($f, (int) $r['changeId'], bn_bd_wrong($code), 400, "wrong code {$i}");
            bn_assert_same('Wrong code. ' . (5 - $i) . ($i === 4 ? ' try' : ' tries') . ' left.', $e['error'], 'tries left');
        }
        $e = bn_bd_confirm($f, (int) $r['changeId'], bn_bd_wrong($code), 400, 'wrong code 5');
        bn_assert_true(strpos($e['error'], 'cancelled') !== false, 'fifth wrong code cancels');
        bn_assert_true(bn_row('SELECT cancelledAt FROM bank_detail_changes WHERE changeId = :id',
            [':id' => $r['changeId']])['cancelledAt'] !== null, 'cancelledAt set');
        bn_bd_confirm($f, (int) $r['changeId'], $code, 400, 'right code after cancel');
        bn_assert_same(null, bn_bd_stored($f['g']), 'nothing applied');

        // Expired.
        $r = bn_bd_request($f, BN_BD_A, 200, 'second request');
        $code = bn_bd_code();
        bn_assert_test_group($f['g']);
        $s = bn_pdo()->prepare('UPDATE bank_detail_changes SET expiresAt = NOW() - INTERVAL 1 SECOND '
            . 'WHERE changeId = :id AND groupId = :g');
        $s->execute([':id' => $r['changeId'], ':g' => $f['g']]);
        bn_assert_same(1, $s->rowCount(), 'expired (one row)');
        bn_bd_confirm($f, (int) $r['changeId'], $code, 400, 'expired code');
        bn_assert_same(null, bn_bd_stored($f['g']), 'nothing applied after expiry');

        // A new request retires the older code.
        $r1 = bn_bd_request($f, BN_BD_A, 200, 'request one');
        $code1 = bn_bd_code();
        bn_bd_request($f, array_merge(BN_BD_A, ['bankName' => 'Standard Bank']), 200, 'request two');
        bn_bd_confirm($f, (int) $r1['changeId'], $code1, 400, 'older code no longer works');
        bn_assert_same(null, bn_bd_stored($f['g']), 'still nothing applied');
    });
});

bn_test('bank_details_confirm_reads_current_details_not_the_request_snapshot', function () {
    bn_with_env(bn_mail_env(), function () {
        $f = bn_bd_group('BD current');
        bn_bd_apply($f, BN_BD_A);
        $r = bn_bd_request($f, array_merge(BN_BD_A, ['accountNumber' => '2002 0000 9999']));
        $code = bn_bd_code();
        // Between request and confirm the stored row becomes B (last 4 = 5555).
        bn_assert_test_group($f['g']);
        $s = bn_pdo()->prepare("UPDATE group_bank_details SET accountNumber = '3003 0000 5555' WHERE groupId = :g");
        $s->execute([':g' => $f['g']]);
        bn_assert_same(1, $s->rowCount(), 'row overwritten to B');

        bn_bd_confirm($f, (int) $r['changeId'], $code, 200, 'confirm');
        // Both audit rows may share a second (logId is random): pick the one whose "after" is the new number.
        $before = null;
        foreach (bn_rows("SELECT changesBeforeJson, changesAfterJson FROM audit_logs WHERE groupId = :g "
            . "AND action = 'groups.bankDetailsChanged'", [':g' => $f['g']]) as $a) {
            if ((json_decode((string) $a['changesAfterJson'], true)['accountNumber'] ?? '') === '****9999') {
                $before = json_decode((string) $a['changesBeforeJson'], true);
            }
        }
        bn_assert_true(is_array($before), 'audit row for the second change');
        bn_assert_same('****5555', $before['accountNumber'], 'old = what was stored at confirm time');
        $text = $GLOBALS['__bn_outbox'][0]['text'];
        bn_assert_true(strpos($text, '****5555') !== false && strpos($text, '****9999') !== false, 'alert: B -> new');
        bn_assert_same('2002 0000 9999', bn_bd_stored($f['g'])['accountNumber'], 'new applied');
        bn_assert_same(2, (int) bn_row("SELECT COUNT(*) AS n FROM audit_logs WHERE groupId = :g "
            . "AND action = 'groups.bankDetailsChanged'", [':g' => $f['g']])['n'], 'two audit rows');
    });
});

bn_test('bank_details_inactive_chair_refused_at_request_and_at_confirm', function () {
    bn_with_env(bn_mail_env(), function () {
        $f = bn_bd_group('BD inactive');
        $r = bn_bd_request($f, BN_BD_A);
        $code = bn_bd_code();
        bn_bd_member_set($f['g'], $f['chair'], 'status', 'suspended');
        bn_bd_confirm($f, (int) $r['changeId'], $code, 403, 'suspended chair confirms');
        bn_bd_request($f, BN_BD_A, 403, 'suspended chair requests');
        bn_assert_same(null, bn_bd_stored($f['g']), 'nothing applied');
        $d = bn_call('get_group_bank_details', $f['chair'], ['groupId' => $f['g']], [], 200, 'still reads');
        bn_assert_same(false, $d['canChange'], 'canChange false when not active');
    });
});

bn_test('bank_details_read_only_group_refuses_request_and_confirm', function () {
    bn_with_env(bn_mail_env(), function () {
        $f = bn_bd_group('BD readonly');
        $r = bn_bd_request($f, BN_BD_A);
        $code = bn_bd_code();
        bn_assert_test_group($f['g']);
        $s = bn_pdo()->prepare("UPDATE `groups` SET trialEndsAt = :t, paidUntil = NULL, subscriptionStatus = 'auto' "
            . 'WHERE groupId = :g');
        $s->execute([':t' => substr(bn_day(-2), 0, 10), ':g' => $f['g']]);
        bn_assert_same(1, $s->rowCount(), 'group lapsed (one row)');
        bn_bd_request($f, BN_BD_A, 402, 'request on a read-only group');
        bn_bd_confirm($f, (int) $r['changeId'], $code, 402, 'confirm on a read-only group');
        bn_assert_same(null, bn_bd_stored($f['g']), 'nothing applied');
        bn_call('get_group_bank_details', $f['member'], ['groupId' => $f['g']], [], 200, 'reads stay open');
    });
});
