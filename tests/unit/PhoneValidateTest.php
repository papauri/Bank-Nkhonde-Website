<?php
/**
 * bn_phone_normalize() / bn_normalize_phone_fields() (api/lib/validate.php): the one phone rule
 * behind profile.update, members.update, the Sheet's member cells, members.create and loan guarantors.
 * The browser runs the same rule (scripts/field_check.js checkPhone). Pure: no database.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require_once BN_TEST_ROOT . '/api/lib/validate.php';

function bn_pv_refusal($raw): ?string
{
    try {
        bn_phone_normalize($raw, 'Phone');
    } catch (BnRefusal $e) {
        bn_assert_same(422, $e->httpCode, 'refusal is a 422');
        return $e->publicMessage;
    }
    return null;
}

bn_test('phone_valid_numbers_are_stored_compact', function () {
    $cases = [
        '+265 991 234 567' => '+265991234567',
        '0991234567' => '0991234567',
        ' 0991 234 567 ' => '0991234567',
        '(+265) 888-123-456' => '+265888123456',
        '0991.234.567' => '0991234567',
        '00265991234567' => '00265991234567',
        '099123456' => '099123456',             // 9 digits: the shortest accepted
        '+123456789012345' => '+123456789012345', // 15 digits: the longest accepted
    ];
    foreach ($cases as $in => $out) {
        bn_assert_same($out, bn_phone_normalize($in, 'Phone'), "valid: {$in}");
    }
});

bn_test('phone_blank_is_null', function () {
    bn_assert_same(null, bn_phone_normalize(null, 'Phone'), 'null');
    bn_assert_same(null, bn_phone_normalize('', 'Phone'), 'empty');
    bn_assert_same(null, bn_phone_normalize('   ', 'Phone'), 'spaces');
});

bn_test('phone_not_a_number_is_refused_with_the_field_name', function () {
    foreach (['12345', '09912345', 'abc', '0991-abc-123', '+', '++265991234567', '0991234567890123',
                 '+265 991 234 567 ext 2', '0991/234/567'] as $bad) {
        bn_assert_same('Phone is not a valid phone number. ' . BN_PHONE_HINT, bn_pv_refusal($bad), "refused: {$bad}");
    }
    bn_assert_true(bn_pv_refusal(['0991234567']) !== null, 'an array is refused');
    try {
        bn_phone_normalize('12', 'Next of kin phone');
        bn_assert_true(false, 'short number must be refused');
    } catch (BnRefusal $e) {
        bn_assert_same('Next of kin phone is not a valid phone number. ' . BN_PHONE_HINT, $e->publicMessage, 'label used');
    }
});

bn_test('phone_fields_normalised_and_other_keys_untouched', function () {
    $out = bn_normalize_phone_fields(['phone' => ' 0991 234 567 ', 'whatsappNumber' => '', 'address' => ' Plot 9 ']);
    bn_assert_same(['phone' => '0991234567', 'whatsappNumber' => null, 'address' => ' Plot 9 '], $out, 'normalised');
    bn_assert_same([], bn_normalize_phone_fields([]), 'absent keys stay absent');
    try {
        bn_normalize_phone_fields(['phone' => '0991234567', 'guarantorPhone' => '55']);
        bn_assert_true(false, 'a bad guarantor phone must be refused');
    } catch (BnRefusal $e) {
        bn_assert_same('Guarantor phone is not a valid phone number. ' . BN_PHONE_HINT, $e->publicMessage, 'guarantor label');
    }
});

bn_test('phone_unchanged_saved_value_is_kept_even_if_old_format', function () {
    $stored = ['phone' => '0888', 'whatsappNumber' => '0991234567'];
    $out = bn_normalize_phone_fields(['phone' => ' 0888 ', 'whatsappNumber' => '0991 234 567'], $stored);
    bn_assert_same(' 0888 ', $out['phone'], 'unchanged old number passes through (trimmed later by the handler)');
    bn_assert_same('0991234567', $out['whatsappNumber'], 'changed spacing is normalised');
    try {
        bn_normalize_phone_fields(['phone' => '0889'], $stored);
        bn_assert_true(false, 'a changed bad number must be refused');
    } catch (BnRefusal $e) {
        bn_assert_same(422, $e->httpCode, 'changed bad number refused');
    }
    try {
        bn_normalize_phone_fields(['phone' => ''], ['phone' => '']);
        bn_assert_true(true, 'blank stays allowed');
    } catch (BnRefusal $e) {
        bn_assert_true(false, 'blank must not be refused');
    }
});
