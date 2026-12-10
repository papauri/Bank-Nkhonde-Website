<?php
/**
 * validate.php - shared field checks for people's contact details.
 *
 * One phone rule for every write path (profile, members.update, the Sheet's
 * member cells, members.create, loan guarantors). The browser runs the same
 * rule (scripts/field_check.js checkPhone) for instant feedback; this file is
 * the gate.
 *
 * Phone rule: spaces, dashes, dots and brackets are dropped; an optional
 * leading "+" is kept; what is left must be 9 to 15 digits. Stored compact:
 * "+265 991 234 567" -> "+265991234567", "0991 234 567" -> "0991234567".
 */

require_once __DIR__ . '/http.php';

const BN_PHONE_HINT = 'Use 9 to 15 digits, for example 0991 234 567 or +265 991 234 567.';

if (!function_exists('bn_phone_normalize')) {
    /**
     * Normalise an optional phone number. Blank or absent -> null.
     *
     * @param mixed  $raw   the value from the request body
     * @param string $label the plain field name for the refusal, e.g. "Phone"
     * @throws BnRefusal 422 when the value is not a phone number
     */
    function bn_phone_normalize($raw, string $label): ?string
    {
        if ($raw === null) {
            return null;
        }
        if (!is_string($raw) && !is_int($raw)) {
            throw new BnRefusal("{$label} is not a valid phone number. " . BN_PHONE_HINT, 422);
        }
        $value = trim((string) $raw);
        if ($value === '') {
            return null;
        }
        $compact = preg_replace('/[\s\-().]+/u', '', $value);
        if (!is_string($compact) || preg_match('/^\+?\d{9,15}$/', $compact) !== 1) {
            throw new BnRefusal("{$label} is not a valid phone number. " . BN_PHONE_HINT, 422);
        }

        return $compact;
    }
}

// Every phone field a person or an admin can write, with its plain name.
const BN_PHONE_FIELD_LABELS = [
    'phone' => 'Phone',
    'whatsappNumber' => 'WhatsApp number',
    'guarantorPhone' => 'Guarantor phone',
    'guarantor2Phone' => 'Second guarantor phone',
    'nextOfKinPhone' => 'Next of kin phone',
];

if (!function_exists('bn_normalize_phone_fields')) {
    /**
     * Return $body with every phone field it carries normalised (blank -> null).
     * Keys that are absent stay absent; other keys are untouched.
     * $stored = the values already saved: a value sent back unchanged is kept as it
     * is, so a number saved before this rule never blocks saving the other fields.
     *
     * @throws BnRefusal 422 on the first value that is not a phone number
     */
    function bn_normalize_phone_fields(array $body, array $stored = []): array
    {
        foreach (BN_PHONE_FIELD_LABELS as $key => $label) {
            if (array_key_exists($key, $body)) {
                $old = $stored[$key] ?? null;
                if (is_string($old) && $old !== '' && is_string($body[$key]) && trim($body[$key]) === $old) {
                    continue;   // unchanged saved value
                }
                $body[$key] = bn_phone_normalize($body[$key], $label);
            }
        }

        return $body;
    }
}
