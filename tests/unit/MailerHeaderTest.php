<?php
/**
 * Mailer header helpers (EMAIL_PLAN T2): control characters stripped, RFC 2047
 * for non-ASCII Subject and names, Subject capped at 150 characters, and
 * mail_is_configured(). Pure: no database, no socket, nothing sent.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

/** Run $fn with env overrides (null = unset), restoring every key afterwards. */
function bn_mh_with_env(array $vars, callable $fn): void
{
    $saved = [];
    foreach ($vars as $k => $v) {
        $saved[$k] = getenv($k);
        putenv($v === null ? $k : "{$k}={$v}");
    }
    try {
        $fn();
    } finally {
        foreach ($saved as $k => $v) {
            putenv($v === false ? $k : "{$k}={$v}");
        }
    }
}

/** Decode a folded RFC 2047 value back to UTF-8, asserting every word is well-formed. */
function bn_mh_decode(string $encoded): string
{
    $out = '';
    foreach (explode("\r\n ", $encoded) as $word) {
        bn_assert_true(strlen($word) <= 75, 'encoded-word at most 75 chars');
        bn_assert_same(1, preg_match('/^=\?UTF-8\?B\?([A-Za-z0-9+\/=]+)\?=$/', $word, $m), 'encoded-word shape');
        $chunk = base64_decode($m[1], true);
        bn_assert_true($chunk !== false && mb_check_encoding($chunk, 'UTF-8'), 'each word is whole UTF-8');
        $out .= $chunk;
    }
    return $out;
}

bn_test('mail_header_clean_strips_crlf_injection', function () {
    $v = mail_header_clean("Hello\r\nBcc: everyone@example.invalid");
    bn_assert_same('HelloBcc: everyone@example.invalid', $v, 'CRLF removed');
    bn_assert_same(0, preg_match('/[\r\n]/', $v), 'no line break left');
});

bn_test('mail_header_clean_strips_all_controls_and_del', function () {
    $v = mail_header_clean("a\x00b\x01c\tc\x1Fd\x7Fe ");
    bn_assert_same('abccde', $v, 'controls and DEL stripped, trimmed');
    bn_assert_same('Chikondi Banda', mail_header_clean('Chikondi Banda'), 'plain name unchanged');
});

bn_test('mail_header_encode_ascii_passes_through', function () {
    bn_assert_same('Reset your Bank Nkhonde password', mail_header_encode('Reset your Bank Nkhonde password'), 'ascii');
    bn_assert_same('', mail_header_encode(''), 'empty');
});

bn_test('mail_header_encode_non_ascii_subject', function () {
    $s = 'Moni Chikondi – ndalama zanu zafika ✓';
    $e = mail_header_encode($s);
    bn_assert_same(0, preg_match('/[^\x20-\x7E\r\n]/', $e), 'only ASCII on the wire');
    bn_assert_same(0, strpos($e, '=?UTF-8?B?'), 'starts as an encoded-word');
    bn_assert_same($s, bn_mh_decode($e), 'round-trips');
});

bn_test('mail_header_encode_long_multibyte_folds_on_char_boundaries', function () {
    $s = str_repeat('Zikomo ü ✓ ', 20);
    $e = mail_header_encode($s);
    bn_assert_true(substr_count($e, "\r\n ") >= 2, 'folded into several words');
    bn_assert_same($s, bn_mh_decode($e), 'round-trips across folds');
});

bn_test('mail_subject_cap_150_chars_mb_safe', function () {
    // 149 ASCII + a 3-byte char at position 150 + more: the cap keeps that char whole.
    $s = str_repeat('a', 149) . '✓' . str_repeat('b', 10);
    $c = mail_subject_cap($s);
    bn_assert_same(150, mb_strlen($c, 'UTF-8'), '150 characters');
    bn_assert_same('✓', mb_substr($c, 149, 1, 'UTF-8'), 'boundary char kept whole');
    bn_assert_true(mb_check_encoding($c, 'UTF-8'), 'valid UTF-8');
    bn_assert_same('Short', mail_subject_cap('Short'), 'short unchanged');
    $exact = str_repeat('é', 150);
    bn_assert_same($exact, mail_subject_cap($exact), 'exactly 150 kept');
});

bn_test('mail_format_subject_cleans_caps_encodes', function () {
    $v = mail_format_subject("Hi\r\nBcc: x@example.invalid");
    bn_assert_same('HiBcc: x@example.invalid', $v, 'ascii subject cleaned, not encoded');
    $long = mail_format_subject(str_repeat('é', 200));
    bn_assert_same(str_repeat('é', 150), bn_mh_decode($long), 'capped before encoding');
});

bn_test('mail_format_address_names', function () {
    bn_assert_same('Chikondi Banda <qa@example.invalid>', mail_format_address('Chikondi Banda', 'qa@example.invalid'), 'ascii name');
    bn_assert_same('qa@example.invalid', mail_format_address('', 'qa@example.invalid'), 'no name');
    bn_assert_same('qa@example.invalid', mail_format_address("\r\n", 'qa@example.invalid'), 'control-only name dropped');
    $v = mail_format_address("Évelyne\r\nBcc: x@example.invalid", "qa@example.invalid\r\n");
    bn_assert_same(0, preg_match('/\r\n(?! )/', $v), 'no unfolded line break');
    bn_assert_same(1, preg_match('/^(.+) <qa@example\.invalid>$/s', $v, $m), 'name <email>');
    bn_assert_same('ÉvelyneBcc: x@example.invalid', bn_mh_decode($m[1]), 'name encoded, injection stripped');
});

bn_test('mail_is_configured_needs_smtp_and_base_url', function () {
    $all = [
        'SMTP_HOST' => 'smtp.example.invalid', 'SMTP_PORT' => '465', 'SMTP_SECURE' => 'ssl',
        'SMTP_USER' => 'u@example.invalid', 'SMTP_PASSWORD' => 'not-a-real-value', // allow-secret
        'SMTP_FROM' => 'u@example.invalid', 'SMTP_FROM_NAME' => 'Bank Nkhonde',
        'APP_BASE_URL' => 'https://bn.example.invalid',
    ];
    bn_mh_with_env($all, function () {
        bn_assert_same(true, mail_is_configured(), 'all set');
    });
    bn_mh_with_env(['APP_BASE_URL' => ''] + $all, function () {
        bn_assert_same(false, mail_is_configured(), 'APP_BASE_URL blank');
    });
    bn_mh_with_env(['APP_BASE_URL' => null] + $all, function () {
        bn_assert_same(false, mail_is_configured(), 'APP_BASE_URL unset');
    });
    bn_mh_with_env(['SMTP_HOST' => ''] + $all, function () {
        bn_assert_same(false, mail_is_configured(), 'SMTP_HOST blank');
    });
});
