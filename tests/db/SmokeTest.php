<?php
/**
 * Harness smoke test (P1-2): create a [TEST] group in-process through
 * create_group, check what it created, then clean up by ledger and prove the
 * rows are gone.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

bn_test('smoke_create_group_in_process_and_clean_up', function () {
    $pdo = bn_pdo();
    $chair = bn_fixture_user('Chair');
    $groupId = bn_fixture_group($chair, 'Smoke');
    // groups.create is on the read-only gate's exempt list (P3-4), so the
    // router sets the write flag to false for it.
    bn_assert_same(false, bn_request_is_write(), 'POST create_group (exempt) ran with the write flag off, as the router sets it');
    // The only mail create_group queues is the owner signup notice (P3-5).
    $owner = trim((string) getenv('OWNER_NOTIFY_EMAIL'));
    $expectMail = ($owner !== '' && filter_var($owner, FILTER_VALIDATE_EMAIL) !== false) ? 1 : 0;
    bn_assert_same($expectMail, count($GLOBALS['__bn_fixture_group_outbox']), 'create_group queued only the owner notice');

    $g = $pdo->prepare('SELECT groupName, createdBy FROM `groups` WHERE groupId = :g');
    $g->execute([':g' => $groupId]);
    $row = $g->fetch();
    bn_assert_same('[TEST] Smoke', $row['groupName'] ?? null, 'group name');
    bn_assert_same($chair, $row['createdBy'] ?? null, 'group createdBy');

    $m = $pdo->prepare('SELECT role FROM members WHERE groupId = :g AND uid = :u');
    $m->execute([':g' => $groupId, ':u' => $chair]);
    bn_assert_same('senior_admin', $m->fetchColumn(), 'chair role');

    $r = $pdo->prepare('SELECT COUNT(*) FROM group_rules WHERE groupId = :g');
    $r->execute([':g' => $groupId]);
    bn_assert_same(1, (int) $r->fetchColumn(), 'group_rules row born with the group');

    // An unauthenticated create is refused, and creates nothing.
    [$code] = call_handler('create_group', null, [], ['groupName' => '[TEST] Anon']);
    bn_assert_same(401, $code, 'anonymous create_group');

    // A GET route runs as a read.
    [$code] = call_handler('session_status_handler', null);
    bn_assert_same(401, $code, 'anonymous session status');
    bn_assert_same(false, bn_request_is_write(), 'GET session ran as a read');

    bn_assert_same(false, $pdo->inTransaction(), 'no transaction left open');

    bn_cleanup();

    $g->execute([':g' => $groupId]);
    bn_assert_same(false, $g->fetch(), 'group deleted');
    $u = $pdo->prepare('SELECT COUNT(*) FROM users WHERE uid = :u');
    $u->execute([':u' => $chair]);
    bn_assert_same(0, (int) $u->fetchColumn(), 'chair user deleted');
    $r->execute([':g' => $groupId]);
    bn_assert_same(0, (int) $r->fetchColumn(), 'group_rules deleted');
    bn_assert_same(false, is_file(bn_ledger_path()), 'ledger cleared');
});
