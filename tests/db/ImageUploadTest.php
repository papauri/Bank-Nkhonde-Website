<?php
/**
 * EMAIL_PLAN T10/T11: groups.logo and profile.avatar gates, remove=1, the
 * is_uploaded_file gate, and profile.update's own-URL check. In-process, test
 * DB only. A real multipart upload cannot run in the CLI (is_uploaded_file is
 * always false here), so the stored-file path is proven by curl on the mail-sink
 * server instead; this file proves everything around it.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require_once __DIR__ . '/../lib/scenario.php';

/**
 * call_handler() for a multipart handler: same steps, but with $_POST, $_FILES
 * and CONTENT_LENGTH set (call_handler always clears $_POST). All three are
 * reset afterwards so no later test inherits them.
 */
function bn_img_call(string $fn, ?string $uid, array $post, array $files = [], int $contentLength = 0): array
{
    if (empty($GLOBALS['__bn_guard_ok'])) {
        throw new LogicException('bn_img_call: the DB guard has not passed.');
    }
    $method = bn_route_method($fn);
    $action = bn_route_action($fn);

    $_GET = [];
    $_POST = $post;
    $_FILES = $files;
    $_SERVER['CONTENT_LENGTH'] = (string) $contentLength;
    $_SESSION = $uid === null ? [] : ['uid' => $uid];
    $GLOBALS['__bn_body'] = [];
    $GLOBALS['__bn_first'] = null;
    $GLOBALS['__bn_outbox'] = [];
    $GLOBALS['__bn_last_exception'] = null;
    $_SERVER['REQUEST_METHOD'] = $method;
    bn_set_request_write(bn_route_is_write($action, $method));

    try {
        $fn();
    } catch (BnTestResponse $e) {
        // recorded by bn_emit()
    } catch (Throwable $e) {
        if ($GLOBALS['__bn_first'] === null) {
            $GLOBALS['__bn_first'] = [500, ['ok' => false, 'error' => 'An unexpected error occurred.']];
        }
        $GLOBALS['__bn_last_exception'] = get_class($e) . ': ' . $e->getMessage();
    } finally {
        $_POST = [];
        $_FILES = [];
        unset($_SERVER['CONTENT_LENGTH']);
    }

    $pdo = getDbConnection();
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    return $GLOBALS['__bn_first'] ?? [0, null];
}

function bn_img_expect(array $res, int $code, string $label): array
{
    [$got, $env] = $res;
    if ($got !== $code) {
        $why = is_array($env) ? ($env['error'] ?? json_encode($env)) : 'no response';
        $exc = $GLOBALS['__bn_last_exception'] ?? null;
        throw new BnAssertFail("{$label}: expected HTTP {$code}, got {$got} ({$why})" . ($exc ? " [{$exc}]" : ''));
    }
    return is_array($env) ? ($env['data'] ?? $env) : [];
}

/** A $_FILES entry whose tmp_name is a real file that was NOT uploaded in this request. */
function bn_img_smuggled_file(): array
{
    return ['name' => 'a.png', 'type' => 'image/png', 'tmp_name' => __FILE__, 'error' => UPLOAD_ERR_OK, 'size' => 100];
}

function bn_img_hex_url(string $folder, string $ext = 'png'): string
{
    $base = defined('APP_BASE_PATH') ? APP_BASE_PATH : '';
    return $base . '/uploads/' . $folder . '/' . bin2hex(random_bytes(16)) . '.' . $ext;
}

bn_test('groups_logo_gate_size_role_and_remove', function () {
    $chair = bn_fixture_user('Logo Chair');
    $groupId = bn_fixture_group($chair, 'Logo');
    $member = bn_fixture_member($groupId, 'member', 'Logo Member');
    $treasurer = bn_fixture_member($groupId, 'treasurer', 'Logo Treasurer');
    $outsider = bn_fixture_user('Logo Outsider');

    // Oversize Content-Length is refused before the session is even checked.
    bn_img_expect(bn_img_call('upload_group_logo', null, ['groupId' => $groupId], [], 5 * 1024 * 1024), 413, 'anonymous oversize');
    bn_img_expect(bn_img_call('upload_group_logo', null, ['groupId' => $groupId]), 401, 'anonymous');
    bn_img_expect(bn_img_call('upload_group_logo', $member, ['groupId' => $groupId, 'remove' => '1']), 403, 'member remove');
    bn_img_expect(bn_img_call('upload_group_logo', $member, ['groupId' => $groupId], ['file' => bn_img_smuggled_file()]), 403, 'member upload');
    bn_img_expect(bn_img_call('upload_group_logo', $outsider, ['groupId' => $groupId, 'remove' => '1']), 403, 'outsider');
    bn_img_expect(bn_img_call('upload_group_logo', $chair, []), 422, 'no groupId');

    // An admin role still cannot pass a server path off as an upload.
    bn_img_expect(bn_img_call('upload_group_logo', $chair, ['groupId' => $groupId]), 422, 'no file');
    bn_img_expect(bn_img_call('upload_group_logo', $chair, ['groupId' => $groupId], ['file' => bn_img_smuggled_file()]), 422, 'smuggled tmp_name');
    bn_assert_same(null, bn_row('SELECT logoUrl FROM `groups` WHERE groupId = :g', [':g' => $groupId])['logoUrl'], 'logo untouched');

    // remove=1 clears (treasurer is allowed, T0 correction 1).
    $stmt = bn_pdo()->prepare("UPDATE `groups` SET logoUrl = :u WHERE groupId = :g AND groupName LIKE '[TEST]%'");
    $stmt->execute([':u' => bn_img_hex_url('logos'), ':g' => $groupId]);
    $before = bn_call('get_group', $member, ['groupId' => $groupId], [], 200, 'get_group before');
    bn_assert_true(array_key_exists('logoUrl', $before) && is_string($before['logoUrl']), 'get_group returns logoUrl');
    $data = bn_img_expect(bn_img_call('upload_group_logo', $treasurer, ['groupId' => $groupId, 'remove' => '1']), 200, 'treasurer remove');
    bn_assert_same(null, $data['logoUrl'], 'remove response');
    bn_assert_same(null, bn_row('SELECT logoUrl FROM `groups` WHERE groupId = :g', [':g' => $groupId])['logoUrl'], 'logo cleared');
    $after = bn_call('get_group', $member, ['groupId' => $groupId], [], 200, 'get_group after');
    bn_assert_true(array_key_exists('logoUrl', $after) && $after['logoUrl'] === null, 'get_group logoUrl null');
});

bn_test('profile_avatar_groupless_user_and_gates', function () {
    $user = bn_fixture_user('Avatar NoGroup');
    bn_assert_same(0, (int) bn_row('SELECT COUNT(*) AS n FROM members WHERE uid = :u', [':u' => $user])['n'], 'user has no group');

    bn_img_expect(bn_img_call('upload_profile_avatar', null, [], [], 5 * 1024 * 1024), 413, 'anonymous oversize');
    bn_img_expect(bn_img_call('upload_profile_avatar', null, ['remove' => '1']), 401, 'anonymous');
    bn_img_expect(bn_img_call('upload_profile_avatar', $user, []), 422, 'no file');
    bn_img_expect(bn_img_call('upload_profile_avatar', $user, [], ['file' => bn_img_smuggled_file()]), 422, 'smuggled tmp_name');

    // A group-less user can set (via profile.update, own URL) and clear (profile.avatar remove=1).
    $url = bn_img_hex_url('avatars');
    bn_call('update_profile', $user, [], ['profileImageUrl' => $url], 200, 'profile.update own avatar url');
    bn_assert_same($url, bn_row('SELECT profileImageUrl FROM users WHERE uid = :u', [':u' => $user])['profileImageUrl'], 'avatar set');
    $data = bn_img_expect(bn_img_call('upload_profile_avatar', $user, ['remove' => '1']), 200, 'remove');
    bn_assert_same(null, $data['profileImageUrl'], 'remove response');
    bn_assert_same(null, bn_row('SELECT profileImageUrl FROM users WHERE uid = :u', [':u' => $user])['profileImageUrl'], 'avatar cleared');
});

bn_test('profile_avatar_remove_clears_member_rows_too', function () {
    $chair = bn_fixture_user('Avatar Chair');
    $groupId = bn_fixture_group($chair, 'Avatar');
    $url = bn_img_hex_url('avatars', 'webp');
    bn_call('update_profile', $chair, [], ['profileImageUrl' => $url], 200, 'set avatar');
    bn_assert_same($url, bn_row('SELECT profileImageUrl FROM members WHERE uid = :u AND groupId = :g', [':u' => $chair, ':g' => $groupId])['profileImageUrl'], 'member copy set');
    bn_img_expect(bn_img_call('upload_profile_avatar', $chair, ['remove' => '1']), 200, 'remove');
    bn_assert_same(null, bn_row('SELECT profileImageUrl FROM members WHERE uid = :u AND groupId = :g', [':u' => $chair, ':g' => $groupId])['profileImageUrl'], 'member copy cleared');
});

bn_test('profile_update_accepts_only_own_avatar_or_legacy_proof_urls', function () {
    $user = bn_fixture_user('Avatar Url');
    $base = defined('APP_BASE_PATH') ? APP_BASE_PATH : '';
    bn_call('update_profile', $user, [], ['profileImageUrl' => bn_img_hex_url('proofs', 'jpg')], 200, 'legacy proofs url');
    bn_call('update_profile', $user, [], ['profileImageUrl' => ''], 200, 'blank clears');
    foreach ([
        'https://evil.example/x.png',
        bn_img_hex_url('logos'),
        $base . '/uploads/avatars/../../pages/x.png',
        bn_img_hex_url('avatars') . '?x=1',
    ] as $bad) {
        bn_call('update_profile', $user, [], ['profileImageUrl' => $bad], 422, 'refuse ' . $bad);
    }
    bn_assert_same(null, bn_row('SELECT profileImageUrl FROM users WHERE uid = :u', [':u' => $user])['profileImageUrl'], 'still blank');
});
