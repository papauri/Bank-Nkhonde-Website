<?php
/**
 * SHEETS_PLAN task 7: GET sheet.members + POST sheet.saveMembers on the test
 * DB, and members.update through the shared member_update_contacts_core.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require_once __DIR__ . '/../lib/scenario.php';

$bnSm = new stdClass();

function bn_sm_uuid(): string
{
    $h = bin2hex(random_bytes(16));
    return substr($h, 0, 8) . '-' . substr($h, 8, 4) . '-' . substr($h, 12, 4) . '-' . substr($h, 16, 4)
        . '-' . substr($h, 20, 12);
}

function bn_sm_ctx(stdClass $c): stdClass
{
    if (isset($c->groupId)) {
        return $c;
    }
    $c->chair = bn_fixture_user('Sheet members chair');
    $c->groupId = bn_fixture_group($c->chair, 'Sheet members');
    $c->member = bn_fixture_member($c->groupId, 'member', 'Sheet members plain member');
    return $c;
}

/** POST sheet.saveMembers as $uid. */
function bn_sm_save(?string $uid, string $groupId, string $mode, array $changes, string $key, int $expect,
    string $label): array
{
    return bn_call('sheet_save_members', $uid, [], [
        'groupId' => $groupId,
        'mode' => $mode,
        'idempotencyKey' => $key,
        'changes' => $changes,
    ], $expect, $label);
}

function bn_sm_ch(string $uid, string $field, ?string $value): array
{
    return ['uid' => $uid, 'field' => $field, 'value' => $value];
}

/** The member's contact, role/status/money and KYC columns as stored. */
function bn_sm_row(string $groupId, string $uid): ?array
{
    return bn_row(
        'SELECT m.phone, m.whatsappNumber, m.fullName, m.role, m.status, m.seedMoneyPaid, '
        . 'm.monthlyContributionsCurrent, m.eligibleForLoan, u.nextOfKinName, u.nextOfKinPhone, '
        . 'u.nextOfKinRelationship, u.idNumber '
        . 'FROM members m JOIN users u ON u.uid = m.uid WHERE m.groupId = :g AND m.uid = :u',
        [':g' => $groupId, ':u' => $uid]
    );
}

function bn_sm_audit_count(string $groupId): int
{
    // Sheet saves only: a members.update hand edit writes its own members.detailsChanged row (MEMBER_EDIT_PLAN E3).
    return (int) bn_row("SELECT COUNT(*) AS n FROM audit_logs WHERE groupId = :g AND action = 'sheet.saveMembers'",
        [':g' => $groupId])['n'];
}

function bn_sm_log_id(string $groupId, string $callerUid, string $key): string
{
    return 'sheet:' . hash('sha256', 'sheet.saveMembers|' . $groupId . '|' . $callerUid . '|' . $key);
}

/** Object keys sorted at every level (MySQL's JSON type re-orders keys; lists keep their order). */
function bn_sm_ksort($v)
{
    if (!is_array($v)) {
        return $v;
    }
    $v = array_map('bn_sm_ksort', $v);
    if (!array_is_list($v)) {
        ksort($v);
    }
    return $v;
}

function bn_sm_lapse(string $groupId): void
{
    bn_assert_test_group($groupId);
    $s = bn_pdo()->prepare(
        "UPDATE `groups` SET trialEndsAt = :t, paidUntil = NULL, subscriptionStatus = 'auto' WHERE groupId = :g"
    );
    $s->execute([':t' => substr(bn_day(-1), 0, 10), ':g' => $groupId]);
}

bn_test('sheet_members_get_lists_this_group_only', function () use ($bnSm) {
    $c = bn_sm_ctx($bnSm);
    $otherChair = bn_fixture_user('Sheet members other chair');
    $other = bn_fixture_group($otherChair, 'Sheet members other');
    $outsider = bn_fixture_member($other, 'member', 'Other group member');

    $d = bn_call('sheet_members', $c->chair, ['groupId' => $c->groupId], [], 200, 'admin GET');
    $want = array_column(bn_rows('SELECT uid FROM members WHERE groupId = :g', [':g' => $c->groupId]), 'uid');
    $got = array_column($d['rows'], 'uid');
    sort($want);
    sort($got);
    bn_assert_same($want, $got, 'exactly this group\'s members');
    bn_assert_true(!in_array($outsider, $got, true), 'another group\'s member is not listed');
    foreach ($d['rows'] as $r) {
        $keys = array_keys($r);
        sort($keys);
        bn_assert_same(['fullName', 'nextOfKinName', 'nextOfKinPhone', 'nextOfKinRelationship', 'phone', 'uid',
            'whatsappNumber'], $keys, 'only uid, fullName and the 5 contact fields (no role/status/money)');
    }

    bn_call('sheet_members', $c->member, ['groupId' => $c->groupId], [], 403, 'a member');
    bn_call('sheet_members', $outsider, ['groupId' => $c->groupId], [], 403, 'not in the group');
    bn_call('sheet_members', null, ['groupId' => $c->groupId], [], 401, 'anonymous');
});

bn_test('sheet_members_allowed_fields_save_and_validate_writes_nothing', function () use ($bnSm) {
    $c = bn_sm_ctx($bnSm);
    $m = bn_fixture_member($c->groupId, 'member', 'Allowed fields');
    $audit0 = bn_sm_audit_count($c->groupId);

    // Validate: the real core runs, then everything rolls back.
    $v = bn_sm_save($c->chair, $c->groupId, 'validate', [bn_sm_ch($m, 'phone', '0991000001')], bn_sm_uuid(),
        200, 'validate');
    bn_assert_same(false, $v['saved'], 'validate never saves');
    bn_assert_same('ok', $v['rows'][0]['result'], 'validate row ok');
    bn_assert_same(null, bn_sm_row($c->groupId, $m)['phone'], 'validate wrote nothing');
    bn_assert_same($audit0, bn_sm_audit_count($c->groupId), 'validate wrote no audit row');

    $d = bn_sm_save($c->chair, $c->groupId, 'save', [
        bn_sm_ch($m, 'phone', '  0991000001 '),
        bn_sm_ch($m, 'whatsappNumber', '0882000002'),
        bn_sm_ch($m, 'nextOfKinName', 'Chikondi Banda'),
        bn_sm_ch($m, 'nextOfKinPhone', '0993000003'),
        bn_sm_ch($m, 'nextOfKinRelationship', 'Sister'),
    ], bn_sm_uuid(), 201, 'save the 5 fields');
    bn_assert_same(true, $d['saved'], 'saved');
    bn_assert_same(['saved', 'saved', 'saved', 'saved', 'saved'], array_column($d['rows'], 'result'), 'every row saved');
    bn_assert_same('0991000001', $d['rows'][0]['after'], 'after = the stored (trimmed) value');
    bn_assert_same(null, $d['rows'][0]['before'], 'before = the old value');
    $row = bn_sm_row($c->groupId, $m);
    bn_assert_same(['0991000001', '0882000002', 'Chikondi Banda', '0993000003', 'Sister'],
        [$row['phone'], $row['whatsappNumber'], $row['nextOfKinName'], $row['nextOfKinPhone'],
            $row['nextOfKinRelationship']], 'stored');
    bn_assert_same($audit0 + 1, bn_sm_audit_count($c->groupId), 'one audit row');

    // A blank value clears the field (stored as NULL, as members.update does).
    $d = bn_sm_save($c->chair, $c->groupId, 'save', [bn_sm_ch($m, 'whatsappNumber', '   ')], bn_sm_uuid(),
        201, 'clear');
    bn_assert_same(['0882000002', null], [$d['rows'][0]['before'], $d['rows'][0]['after']], 'before/after of a clear');
    bn_assert_same(null, bn_sm_row($c->groupId, $m)['whatsappNumber'], 'cleared');
});

bn_test('sheet_members_role_status_money_fields_are_refused', function () use ($bnSm) {
    $c = bn_sm_ctx($bnSm);
    $m = bn_fixture_member($c->groupId, 'member', 'Refused fields');
    $before = bn_sm_row($c->groupId, $m);
    $audit0 = bn_sm_audit_count($c->groupId);

    foreach (['role' => 'senior_admin', 'status' => 'inactive', 'seedMoneyPaid' => '1000.00',
        'eligibleForLoan' => '1', 'fullName' => 'Renamed', 'idNumber' => 'X1', 'uid' => 'x'] as $field => $value) {
        $d = bn_sm_save($c->chair, $c->groupId, 'save', [
            bn_sm_ch($m, 'phone', '0991999999'),
            bn_sm_ch($m, $field, $value),
        ], bn_sm_uuid(), 200, "{$field} with a valid phone");
        bn_assert_same(false, $d['saved'], "{$field}: batch not saved");
        bn_assert_same('ok', $d['rows'][0]['result'], "{$field}: the phone row alone was fine");
        bn_assert_same('refused: Only phone, WhatsApp number and next-of-kin details can be edited in the Sheet view.',
            $d['rows'][1]['result'], "{$field}: refused");
    }
    bn_assert_same($before, bn_sm_row($c->groupId, $m), 'nothing written (phone, role, status, money, name, KYC)');
    bn_assert_same($audit0, bn_sm_audit_count($c->groupId), 'no audit row');
});

bn_test('sheet_members_over_length_is_refused_and_nothing_written', function () use ($bnSm) {
    $c = bn_sm_ctx($bnSm);
    $m = bn_fixture_member($c->groupId, 'member', 'Over length');
    $before = bn_sm_row($c->groupId, $m);
    $audit0 = bn_sm_audit_count($c->groupId);

    // Phone cells: more than 15 digits (or letters, or too few digits) is not a phone number.
    $cases = [
        ['phone', str_repeat('1', 21), 'Phone is not a valid phone number. ' . BN_PHONE_HINT],
        ['whatsappNumber', str_repeat('2', 16), 'WhatsApp number is not a valid phone number. ' . BN_PHONE_HINT],
        ['nextOfKinName', str_repeat('é', 256), 'nextOfKinName is too long (at most 255 characters).'],
        ['nextOfKinPhone', '0991-abc-123', 'Next of kin phone is not a valid phone number. ' . BN_PHONE_HINT],
        ['phone', '09912345', 'Phone is not a valid phone number. ' . BN_PHONE_HINT],
        ['nextOfKinRelationship', str_repeat('r', 101), 'nextOfKinRelationship is too long (at most 100 characters).'],
    ];
    foreach ($cases as [$field, $value, $message]) {
        $other = $field === 'phone' ? 'whatsappNumber' : 'phone';
        $d = bn_sm_save($c->chair, $c->groupId, 'save', [
            bn_sm_ch($m, $other, '0880000000'),
            bn_sm_ch($m, $field, $value),
        ], bn_sm_uuid(), 200, "{$field} refused");
        bn_assert_same("refused: {$message}", $d['rows'][1]['result'], "{$field} refusal text");
    }
    bn_assert_same($before, bn_sm_row($c->groupId, $m), 'nothing written');
    bn_assert_same($audit0, bn_sm_audit_count($c->groupId), 'no audit row');

    // The boundary: exactly the column width saves; characters, not bytes
    // (255 x 'é' is 510 bytes and fits varchar(255) utf8mb4).
    bn_sm_save($c->chair, $c->groupId, 'save', [
        bn_sm_ch($m, 'phone', '+265 991 234 567'),
        bn_sm_ch($m, 'nextOfKinName', str_repeat('é', 255)),
        bn_sm_ch($m, 'nextOfKinRelationship', str_repeat('r', 100)),
    ], bn_sm_uuid(), 201, 'exactly the widths');
    $row = bn_sm_row($c->groupId, $m);
    bn_assert_same(['+265991234567', str_repeat('é', 255), str_repeat('r', 100)],
        [$row['phone'], $row['nextOfKinName'], $row['nextOfKinRelationship']], 'stored at full width');
});

bn_test('sheet_members_uid_not_in_group_is_refused', function () use ($bnSm) {
    $c = bn_sm_ctx($bnSm);
    $m = bn_fixture_member($c->groupId, 'member', 'In group');
    $otherChair = bn_fixture_user('Sheet members foreign chair');
    $other = bn_fixture_group($otherChair, 'Sheet members foreign');
    $foreign = bn_fixture_member($other, 'member', 'Foreign member');
    $foreignBefore = bn_sm_row($other, $foreign);
    $mBefore = bn_sm_row($c->groupId, $m);
    $audit0 = bn_sm_audit_count($c->groupId);

    $d = bn_sm_save($c->chair, $c->groupId, 'save', [
        bn_sm_ch($m, 'phone', '0991222333'),
        bn_sm_ch($foreign, 'nextOfKinName', 'Should not land'),
        bn_sm_ch('test_nobody_' . bin2hex(random_bytes(4)), 'phone', '0991'),
    ], bn_sm_uuid(), 200, 'foreign and unknown uids');
    bn_assert_same(false, $d['saved'], 'not saved');
    bn_assert_same('refused: That member is not in this group.', $d['rows'][1]['result'], 'foreign uid refused');
    bn_assert_same('refused: That member is not in this group.', $d['rows'][2]['result'], 'unknown uid refused');
    bn_assert_same($foreignBefore, bn_sm_row($other, $foreign), 'the foreign person\'s users row is untouched');
    bn_assert_same($mBefore, bn_sm_row($c->groupId, $m), 'all-or-nothing: the valid row was not written');
    bn_assert_same($audit0, bn_sm_audit_count($c->groupId), 'no audit row');
});

bn_test('sheet_members_same_key_twice_is_a_replay', function () use ($bnSm) {
    $c = bn_sm_ctx($bnSm);
    $m = bn_fixture_member($c->groupId, 'member', 'Replay');
    $key = bn_sm_uuid();
    $changes = [bn_sm_ch($m, 'phone', '0991444555'), bn_sm_ch($m, 'nextOfKinPhone', '0881444555')];
    $first = bn_sm_save($c->chair, $c->groupId, 'save', $changes, $key, 201, 'first save');
    $audit1 = bn_sm_audit_count($c->groupId);

    // Someone edits the phone after the first save; a replay must not undo it.
    bn_call('update_member', $c->chair, [], ['groupId' => $c->groupId, 'uid' => $m, 'phone' => '0991000000'],
        200, 'later hand edit');

    $second = bn_sm_save($c->chair, $c->groupId, 'save', array_reverse($changes), strtoupper($key), 200, 'replay');
    bn_assert_same(true, $second['replayed'], 'replayed:true');
    bn_assert_same(bn_sm_ksort(array_merge($first, ['replayed' => true])), bn_sm_ksort($second),
        'the stored result, unchanged');
    bn_assert_same('0991000000', bn_sm_row($c->groupId, $m)['phone'], 'a replay writes nothing');
    bn_assert_same($audit1, bn_sm_audit_count($c->groupId), 'one audit row');

    $e = bn_sm_save($c->chair, $c->groupId, 'save', [bn_sm_ch($m, 'phone', '0991444556'),
        bn_sm_ch($m, 'nextOfKinPhone', '0881444555')], $key, 409, 'same key, different value');
    bn_assert_same('This save key was already used for different changes.', $e['error'], '409 message');
    bn_sm_save($c->chair, $c->groupId, 'save', [bn_sm_ch($m, 'whatsappNumber', '0991444555'),
        bn_sm_ch($m, 'nextOfKinPhone', '0881444555')], $key, 409, 'same key, different field');
    bn_assert_same('0991000000', bn_sm_row($c->groupId, $m)['phone'], 'a 409 writes nothing');
    bn_assert_same($audit1, bn_sm_audit_count($c->groupId), 'still one audit row');
});

bn_test('sheet_members_audit_row_has_who_when_before_after', function () use ($bnSm) {
    $c = bn_sm_ctx($bnSm);
    $m = bn_fixture_member($c->groupId, 'member', 'Audit');
    bn_call('update_member', $c->chair, [], ['groupId' => $c->groupId, 'uid' => $m, 'phone' => '0990000001',
        'nextOfKinName' => 'Old Name'], 200, 'set old values');
    $key = bn_sm_uuid();
    $t0 = bn_row('SELECT NOW() AS t')['t'];
    $d = bn_sm_save($c->chair, $c->groupId, 'save', [
        bn_sm_ch($m, 'phone', '0990000002'),
        bn_sm_ch($m, 'nextOfKinName', 'New Name'),
    ], $key, 201, 'audited save');

    $a = bn_row('SELECT * FROM audit_logs WHERE logId = :id', [':id' => bn_sm_log_id($c->groupId, $c->chair, $key)]);
    bn_assert_true($a !== null, 'audit row at the expected logId');
    bn_assert_same(['sheet.saveMembers', 'group', $c->groupId, $c->chair, '[TEST] Sheet members chair',
        'senior_admin', $c->groupId, '[TEST] Sheet members'],
        [$a['action'], $a['entityType'], $a['entityId'], $a['performedBy'], $a['performedByName'],
            $a['performedByRole'], $a['groupId'], $a['groupName']], 'who / what');
    bn_assert_true($a['timestamp'] >= $t0, 'when');
    $before = json_decode($a['changesBeforeJson'], true);
    bn_assert_same(64, strlen((string) $before['payloadHash']), 'payloadHash stored');
    bn_assert_same(2, $before['changeCount'], 'count');
    bn_assert_same(bn_sm_ksort([
        ['uid' => $m, 'field' => 'phone', 'value' => '0990000001'],
        ['uid' => $m, 'field' => 'nextOfKinName', 'value' => 'Old Name'],
    ]), bn_sm_ksort($before['before']), 'before values');
    $after = json_decode($a['changesAfterJson'], true);
    bn_assert_same(bn_sm_ksort($d), bn_sm_ksort($after), 'audit after = response');
    bn_assert_same([['0990000001', '0990000002'], ['Old Name', 'New Name']],
        [[$after['rows'][0]['before'], $after['rows'][0]['after']], [$after['rows'][1]['before'],
            $after['rows'][1]['after']]], 'before/after per row');
});

bn_test('sheet_members_batch_shape_rules_are_422', function () use ($bnSm) {
    $c = bn_sm_ctx($bnSm);
    $m = bn_fixture_member($c->groupId, 'member', 'Shape');
    $before = bn_sm_row($c->groupId, $m);
    $audit0 = bn_sm_audit_count($c->groupId);

    $many = [];
    for ($i = 0; $i < 201; $i++) {
        $many[] = bn_sm_ch($m . $i, 'phone', '1');
    }
    bn_sm_save($c->chair, $c->groupId, 'save', $many, bn_sm_uuid(), 422, '201 changes');
    bn_sm_save($c->chair, $c->groupId, 'save', [], bn_sm_uuid(), 422, 'no changes');
    bn_sm_save($c->chair, $c->groupId, 'save', [bn_sm_ch($m, 'phone', '1'), bn_sm_ch($m, 'phone', '2')],
        bn_sm_uuid(), 422, 'same field twice');
    bn_sm_save($c->chair, $c->groupId, 'save', [['uid' => $m, 'field' => 'phone', 'value' => 991]],
        bn_sm_uuid(), 422, 'a number value');
    bn_sm_save($c->chair, $c->groupId, 'save', [['uid' => $m, 'field' => 'phone']], bn_sm_uuid(), 422, 'no value');
    bn_sm_save($c->chair, $c->groupId, 'save', [bn_sm_ch($m, 'phone', '1')], 'not-a-uuid', 422, 'bad key');
    bn_sm_save($c->chair, $c->groupId, 'oops', [bn_sm_ch($m, 'phone', '1')], bn_sm_uuid(), 422, 'bad mode');
    bn_sm_save($c->chair, $c->groupId, 'save', [bn_sm_ch($m, 'phone = 1, role', '1')], bn_sm_uuid(), 422,
        'a field that is not a name');
    bn_assert_same($before, bn_sm_row($c->groupId, $m), 'nothing written');
    bn_assert_same($audit0, bn_sm_audit_count($c->groupId), 'no audit row');

    // 200 is the limit, not refused as a shape (each unknown uid is a row refusal).
    $two = [];
    for ($i = 0; $i < 200; $i++) {
        $two[] = bn_sm_ch($m . '_x' . $i, 'phone', '1');
    }
    $d = bn_sm_save($c->chair, $c->groupId, 'validate', $two, bn_sm_uuid(), 200, '200 changes');
    bn_assert_same(200, $d['totals']['refused'], '200 rows walked');
});

bn_test('sheet_members_access_member_403_lapsed_402', function () use ($bnSm) {
    $c = bn_sm_ctx($bnSm);
    $change = [bn_sm_ch($c->member, 'phone', '0995555555')];
    $before = bn_sm_row($c->groupId, $c->member);
    $audit0 = bn_sm_audit_count($c->groupId);
    bn_sm_save($c->member, $c->groupId, 'save', $change, bn_sm_uuid(), 403, 'a member');
    bn_sm_save($c->member, $c->groupId, 'validate', $change, bn_sm_uuid(), 403, 'a member, validate');
    bn_sm_save(null, $c->groupId, 'save', $change, bn_sm_uuid(), 401, 'anonymous');
    bn_assert_same($before, bn_sm_row($c->groupId, $c->member), 'nothing written');
    bn_assert_same($audit0, bn_sm_audit_count($c->groupId), 'no audit row');

    $chair = bn_fixture_user('Sheet members lapsed chair');
    $g = bn_fixture_group($chair, 'Sheet members lapsed');
    $m = bn_fixture_member($g, 'member', 'Lapsed member');
    bn_sm_lapse($g);
    bn_sm_save($chair, $g, 'save', [bn_sm_ch($m, 'phone', '0995555555')], bn_sm_uuid(), 402, 'a lapsed group');
    bn_assert_same(null, bn_sm_row($g, $m)['phone'], 'lapsed: nothing written');
    bn_assert_same(0, bn_sm_audit_count($g), 'lapsed: no audit row');
});

bn_test('members_update_same_behaviour_through_the_core', function () use ($bnSm) {
    $c = bn_sm_ctx($bnSm);
    $m = bn_fixture_member($c->groupId, 'member', 'Update');

    $d = bn_call('update_member', $c->chair, [], ['groupId' => $c->groupId, 'uid' => $m, 'phone' => ' 0991 234 567 ',
        'nextOfKinName' => 'Kin', 'idNumber' => 'ID-1'], 200, 'members + KYC fields');
    bn_assert_same('0991234567', $d['phone'], 'returns the members row (stored compact)');
    bn_assert_same($m, $d['uid'], 'row uid');
    bn_assert_true(!array_key_exists('nextOfKinName', $d), 'the response is the members row, as before');
    $row = bn_sm_row($c->groupId, $m);
    bn_assert_same(['0991234567', 'Kin', 'ID-1'], [$row['phone'], $row['nextOfKinName'], $row['idNumber']], 'stored');

    $before = bn_sm_row($c->groupId, $m);
    $e = bn_call('update_member', $c->chair, [], ['groupId' => $c->groupId, 'uid' => $m,
        'phone' => str_repeat('9', 21)], 422, 'over-long phone (was a 500)');
    bn_assert_same('Phone is not a valid phone number. ' . BN_PHONE_HINT, $e['error'], 'over-long message');
    $e = bn_call('update_member', $c->chair, [], ['groupId' => $c->groupId, 'uid' => $m,
        'whatsappNumber' => '09912'], 422, 'too few digits');
    bn_assert_same('WhatsApp number is not a valid phone number. ' . BN_PHONE_HINT, $e['error'], 'short number message');
    bn_call('update_member', $c->chair, [], ['groupId' => $c->groupId, 'uid' => $m, 'phone' => '0992123456',
        'nextOfKinRelationship' => str_repeat('r', 101)], 422, 'over-long KYC field with a valid phone');
    bn_assert_same($before, bn_sm_row($c->groupId, $m), 'a 422 writes nothing (not even the valid phone)');

    // MEMBER_EDIT_PLAN S10: a KYC-only body is now accepted (was a 422).
    bn_call('update_member', $c->chair, [], ['groupId' => $c->groupId, 'uid' => $m, 'nextOfKinName' => 'Kin 2'],
        200, 'KYC-only body');
    bn_assert_same('Kin 2', bn_sm_row($c->groupId, $m)['nextOfKinName'], 'KYC-only value stored');
    bn_call('update_member', $c->chair, [], ['groupId' => $c->groupId, 'uid' => $m, 'nextOfKinName' => 'Kin'],
        200, 'KYC-only body, put back');
    $e = bn_call('update_member', $c->chair, [], ['groupId' => $c->groupId, 'uid' => $m, 'role' => 'admin'],
        422, 'role only');
    bn_assert_same('No updatable fields provided.', $e['error'], 'role is not reachable');
    $e = bn_call('update_member', $c->chair, [], ['groupId' => $c->groupId, 'uid' => $m, 'fullName' => '  '],
        422, 'empty fullName');
    bn_assert_same('fullName cannot be empty.', $e['error'], 'fullName message');
    $e = bn_call('update_member', $c->chair, [], ['groupId' => $c->groupId, 'uid' => 'test_nobody', 'phone' => '0991234567'],
        404, 'not a member');
    bn_assert_same('Member not found.', $e['error'], '404 message');
    bn_call('update_member', $c->chair, [], ['groupId' => '', 'uid' => $m, 'phone' => '1'], 422, 'no groupId');
    bn_call('update_member', $c->chair, [], ['groupId' => $c->groupId, 'uid' => '', 'phone' => '1'], 422, 'no uid');
    bn_call('update_member', $c->member, [], ['groupId' => $c->groupId, 'uid' => $m, 'phone' => '1'], 403, 'a member');
    bn_assert_same($before, bn_sm_row($c->groupId, $m), 'still nothing written');

    $d = bn_call('update_member', $c->chair, [], ['groupId' => $c->groupId, 'uid' => $m, 'fullName' => 'Renamed',
        'role' => 'senior_admin', 'seedMoneyPaid' => '5000.00'], 200, 'name with ignored role/money keys');
    $row = bn_sm_row($c->groupId, $m);
    bn_assert_same(['Renamed', 'member', $before['seedMoneyPaid']], [$row['fullName'], $row['role'],
        $row['seedMoneyPaid']], 'role and money keys are ignored');
});

bn_test('member_update_contacts_core_throws_bnrefusal_and_emits_nothing', function () use ($bnSm) {
    $c = bn_sm_ctx($bnSm);
    $m = bn_fixture_member($c->groupId, 'member', 'Core direct');
    $cases = [
        [['phone' => str_repeat('1', 21)], 422, 'Phone is not a valid phone number. ' . BN_PHONE_HINT],
        [['nextOfKinPhone' => str_repeat('1', 21)], 422, 'Next of kin phone is not a valid phone number. ' . BN_PHONE_HINT],
        [[], 422, 'No updatable fields provided.'],
        [['role' => 'admin', 'status' => 'inactive'], 422, 'No updatable fields provided.'],
        [['fullName' => ' '], 422, 'fullName cannot be empty.'],
    ];
    $before = bn_sm_row($c->groupId, $m);
    foreach ($cases as [$fields, $code, $msg]) {
        $GLOBALS['__bn_first'] = null;
        $caught = null;
        try {
            member_update_contacts_core(bn_pdo(), $c->groupId, $m, $fields);
        } catch (Throwable $t) {
            $caught = $t;
        }
        bn_assert_true($caught instanceof BnRefusal, "{$msg}: a BnRefusal");
        bn_assert_same([$code, $msg], [$caught->httpCode, $caught->publicMessage], "{$msg}: code + text");
        bn_assert_same(null, $GLOBALS['__bn_first'], "{$msg}: the core emitted nothing");
    }
    $GLOBALS['__bn_first'] = null;
    $caught = null;
    try {
        member_update_contacts_core(bn_pdo(), $c->groupId, 'test_nobody', ['phone' => '0991234567']);
    } catch (Throwable $t) {
        $caught = $t;
    }
    bn_assert_true($caught instanceof BnRefusal && $caught->httpCode === 404, 'not a member: 404 BnRefusal');
    bn_assert_same(null, $GLOBALS['__bn_first'], '404: the core emitted nothing');
    bn_assert_same($before, bn_sm_row($c->groupId, $m), 'nothing written');

    // The core takes a users-only set (the sheet saves next-of-kin alone).
    member_update_contacts_core(bn_pdo(), $c->groupId, $m, ['nextOfKinRelationship' => 'Brother']);
    bn_assert_same('Brother', bn_sm_row($c->groupId, $m)['nextOfKinRelationship'], 'users-only set saved');
});
