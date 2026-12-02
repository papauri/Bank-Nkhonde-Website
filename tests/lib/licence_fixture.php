<?php
/**
 * Licence test helpers (P4-1 / P4-2): a throwaway EC P-256 keypair generated in-process and signed tokens in the
 * panel's format {payload: base64url(JSON), sig: base64url(DER ECDSA P-256/SHA-256 over the JSON bytes)}.
 * No network, no database, no real key. Loaded with require_once by the licence unit tests.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

const BN_LIC_TENANT = 'bn-test';
const BN_LIC_DOMAIN = 'banknkhonde.example';

/** 2026-12-15 12:00 UTC: midday, so date() gives the same day in any server time zone within +/-11 hours. */
function bn_lic_now(): int
{
    return gmmktime(12, 0, 0, 12, 15, 2026);
}

/**
 * A fresh EC P-256 keypair. $slot keeps a second, unrelated keypair apart. The temporary openssl config works around
 * a Windows PHP build with no openssl.cnf; private_key_bits only satisfies PHP's length check (EC ignores it).
 *
 * @return array{0:OpenSSLAsymmetricKey,1:string} [private key, public PEM]
 */
function bn_lic_keypair(string $slot = 'main'): array
{
    static $pairs = [];
    if (isset($pairs[$slot])) {
        return $pairs[$slot];
    }
    $cnf = tempnam(sys_get_temp_dir(), 'bnlic');
    file_put_contents($cnf, "[ req ]\ndistinguished_name = dn\n[ dn ]\n");
    try {
        $priv = openssl_pkey_new([
            'private_key_type' => OPENSSL_KEYTYPE_EC,
            'curve_name' => 'prime256v1',
            'private_key_bits' => 2048,
            'config' => $cnf,
        ]);
    } finally {
        @unlink($cnf);
    }
    if ($priv === false) {
        throw new RuntimeException('openssl could not make a test EC key');
    }
    $details = openssl_pkey_get_details($priv);
    return $pairs[$slot] = [$priv, (string) $details['key']];
}

function bn_lic_b64(string $raw): string
{
    return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
}

/** A payload the panel would sign, with $over replacing fields (a null value removes the field). */
function bn_lic_payload(array $over = []): array
{
    $now = bn_lic_now();
    $p = [
        'v' => 1,
        'tenant' => BN_LIC_TENANT,
        'domain' => BN_LIC_DOMAIN,
        'status' => 'active',
        'paid_until' => '2027-01-31',
        'grace_days' => 7,
        'readonly_days' => 14,
        'issued_at' => $now - 3600,
        'valid_until' => $now + 3 * 86400,
    ];
    foreach ($over as $k => $v) {
        if ($v === null) {
            unset($p[$k]);
        } else {
            $p[$k] = $v;
        }
    }
    return $p;
}

/** A signed token as the JSON string the panel answers with. */
function bn_lic_token(array $payload, string $slot = 'main'): string
{
    [$priv] = bn_lic_keypair($slot);
    $json = json_encode($payload, JSON_UNESCAPED_SLASHES);
    if (!openssl_sign($json, $sig, $priv, OPENSSL_ALGO_SHA256)) {
        throw new RuntimeException('openssl_sign failed');
    }
    return json_encode(['payload' => bn_lic_b64($json), 'sig' => bn_lic_b64($sig)]);
}

function bn_lic_pub(string $slot = 'main'): string
{
    return bn_lic_keypair($slot)[1];
}
