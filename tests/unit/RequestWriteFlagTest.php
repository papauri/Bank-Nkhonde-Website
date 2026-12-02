<?php
/**
 * Write-flag helpers (api/lib/session.php). Pure: no database.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

bn_test('write_flag_unset_is_fail_closed_write', function () {
    $had = array_key_exists('__bn_request_write', $GLOBALS);
    $saved = $GLOBALS['__bn_request_write'] ?? null;
    try {
        unset($GLOBALS['__bn_request_write']);
        bn_assert_same(true, bn_request_is_write(), 'unset flag counts as a write');
        bn_set_request_write(false);
        bn_assert_same(false, bn_request_is_write(), 'after set(false)');
        bn_set_request_write(true);
        bn_assert_same(true, bn_request_is_write(), 'after set(true)');
    } finally {
        unset($GLOBALS['__bn_request_write']);
        if ($had) {
            $GLOBALS['__bn_request_write'] = $saved;
        }
    }
});
