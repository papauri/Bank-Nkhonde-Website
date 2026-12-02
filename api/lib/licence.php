<?php
/**
 * Licence client: the app side of the owner's licence panel (LAUNCH_PLAN P4-2), ported from the hotel client
 * (Liwonde_Sun_Hotel_2026/includes/licence.php): signature verification, status and trial ONLY.
 *
 * INERT until BOTH the code constant BN_LICENCE_PUBLIC_KEY (api/lib/licence-public-key.php) is non-empty AND
 * LICENCE_TENANT is set in .env. Until then bn_licence_status() answers 'unconfigured' before reading any env value
 * or opening the database, and nothing anywhere changes.
 *
 * Config (env only, never a setting): LICENCE_URL, LICENCE_TENANT, LICENCE_KEY, LICENCE_CONTACT. This site's domain
 * is the host of APP_BASE_URL. LICENCE_URL and LICENCE_KEY are for the HTTP check-in, which does not exist yet
 * (assumption A5): a token arrives only through bn_licence_accept_answer(), which nothing calls yet.
 * NOT here (on purpose): modules, staff, backups, maintenance, deploy, key override, HTTP check-in.
 *
 * Storage: system_settings rows (groupId NULL), by settingKey, value in settingValue:
 *   licence_token            JSON {payload, sig} - the last answer that VERIFIED (signature, tenant, domain, not older)
 *   licence_last_issued_at   highest issued_at ever accepted (anti-replay)
 *   licence_last_check_at    unix time of the last accept attempt (success or failure)
 *   licence_last_error       reason code of the last failure, '' after a success (never the key, never the body)
 *
 * Status (bn_licence_evaluate):
 *   - no token has ever been stored -> 'active' (a panel outage never locks a new install)
 *   - a token was stored but is now missing or fails re-verification (edited, wrong domain/tenant) -> 'grace'
 *   - otherwise bn_lv_evaluate() (server status, stricter date schedule, override), mapped to this app's words:
 *     read_only -> 'readonly'; a verified 'active' that carries trial === true and a valid trial_until -> 'trial'.
 *   - any internal fault (no database, exception) -> 'active': a fault here must never lock anyone.
 *
 * Nothing here throws to the caller.
 */

require_once __DIR__ . '/licence-verify.php';
require_once __DIR__ . '/licence-public-key.php';

if (!function_exists('bn_licence_env')) {

    /** An .env value (config/env.php exposes every KEY=value through getenv() / $_ENV). */
    function bn_licence_env(string $key): string
    {
        $v = $_ENV[$key] ?? getenv($key);
        return is_string($v) ? trim($v) : '';
    }

    function bn_licence_public_key(): string
    {
        return defined('BN_LICENCE_PUBLIC_KEY') ? trim((string) BN_LICENCE_PUBLIC_KEY) : '';
    }

    /** Pure form of the on/off rule (the tests pass their own key). */
    function bn_licence_is_enabled(string $publicKey, string $tenant): bool
    {
        return trim($publicKey) !== '' && trim($tenant) !== '';
    }

    function bn_licence_enabled(): bool
    {
        // Short-circuit on the constant first: with no key nothing else (env, database) is touched.
        $key = bn_licence_public_key();
        return $key !== '' && bn_licence_is_enabled($key, bn_licence_env('LICENCE_TENANT'));
    }

    /** @return array{url:string,tenant:string,key:string,contact:string} */
    function bn_licence_config(): array
    {
        return [
            'url'     => bn_licence_env('LICENCE_URL'),
            'tenant'  => bn_licence_env('LICENCE_TENANT'),
            'key'     => bn_licence_env('LICENCE_KEY'),
            'contact' => bn_licence_env('LICENCE_CONTACT'),
        ];
    }

    /** This site's domain: the host of APP_BASE_URL, normalised exactly as the panel does. */
    function bn_licence_site_domain(): string
    {
        return bn_lv_normalise_domain(bn_licence_env('APP_BASE_URL'));
    }

    // ------------------------------------------------------------------ storage

    /** @return string[] the four setting keys, in the order token, issued, check, error */
    function bn_licence_keys(string $prefix = 'licence_'): array
    {
        return [$prefix . 'token', $prefix . 'last_issued_at', $prefix . 'last_check_at', $prefix . 'last_error'];
    }

    /**
     * Fresh read (one query, no cache). THROWS on a database error, so a caller can never mistake a failed read for
     * "no licence yet" when checking anti-replay.
     *
     * @return array{token:string,last_issued_at:int,last_check_at:int,last_error:string}
     */
    function bn_licence_store_fetch(PDO $pdo, string $prefix = 'licence_', bool $forUpdate = false): array
    {
        $out = ['token' => '', 'last_issued_at' => 0, 'last_check_at' => 0, 'last_error' => ''];
        $keys = bn_licence_keys($prefix);
        $st = $pdo->prepare(
            'SELECT settingKey, settingValue FROM system_settings WHERE settingKey IN (?, ?, ?, ?) AND groupId IS NULL'
            . ($forUpdate ? ' FOR UPDATE' : '')
        );
        $st->execute($keys);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $v = (string) $row['settingValue'];
            switch ($row['settingKey']) {
                case $keys[0]: $out['token'] = $v; break;
                case $keys[1]: $out['last_issued_at'] = max(0, (int) $v); break;
                case $keys[2]: $out['last_check_at'] = max(0, (int) $v); break;
                case $keys[3]: $out['last_error'] = $v; break;
            }
        }
        $st->closeCursor();
        return $out;
    }

    /**
     * One setting write ($name is token|last_issued_at|last_check_at|last_error). Upsert on UNIQUE(settingKey).
     * settingId follows the app's id convention (bin2hex(random_bytes(16))). Throws on a database error.
     */
    function bn_licence_store_write(PDO $pdo, string $name, string $value, string $prefix = 'licence_'): void
    {
        if (!in_array($name, ['token', 'last_issued_at', 'last_check_at', 'last_error'], true)) {
            throw new InvalidArgumentException('Unknown licence setting.');
        }
        $st = $pdo->prepare(
            'INSERT INTO system_settings (settingId, groupId, settingKey, settingValue, createdAt, updatedAt)
             VALUES (?, NULL, ?, ?, NOW(), NOW())
             ON DUPLICATE KEY UPDATE settingValue = VALUES(settingValue), updatedAt = NOW()'
        );
        $st->execute([bin2hex(random_bytes(16)), $prefix . $name, $value]);
    }

    // ------------------------------------------------------------------ pure status

    /**
     * The free-trial fields of a VERIFIED payload. Pure. Only trial === true with a valid trial_until is a trial; an
     * older answer without the fields (or anything malformed) is not.
     *
     * @return array{trial:bool,trial_until:?string}
     */
    function bn_licence_trial(?array $payload): array
    {
        $until = is_array($payload) && isset($payload['trial_until']) && is_string($payload['trial_until']) && bn_lv_valid_date($payload['trial_until'])
            ? $payload['trial_until'] : null;
        return ['trial' => is_array($payload) && ($payload['trial'] ?? null) === true && $until !== null, 'trial_until' => $until];
    }

    /**
     * The status for a stored record. Pure: no database, no clock, no constants (the tests drive it).
     *
     * @param array $stored ['token' => string, 'last_issued_at' => int]
     * @return array{status:string,reason:string,issued_at:?int,paid_until:?string,trial_until:?string}
     */
    function bn_licence_evaluate(array $stored, string $publicKey, string $tenant, string $domain, int $now): array
    {
        $token = (string) ($stored['token'] ?? '');
        $last = max(0, (int) ($stored['last_issued_at'] ?? 0));
        $base = ['issued_at' => null, 'paid_until' => null, 'trial_until' => null];

        if ($token === '') {
            if ($last > 0) {
                // A licence was received once and the record has since gone: deleting it must not unlock anything.
                return ['status' => 'grace', 'reason' => 'token_missing'] + $base;
            }
            return ['status' => 'active', 'reason' => 'no_token'] + $base;
        }

        $r = bn_lv_evaluate($token, $publicKey, $tenant, $domain, $last, $now, 'grace');
        if (($r['reason'] ?? '') !== 'ok' || !is_array($r['payload'])) {
            return ['status' => 'grace', 'reason' => (string) ($r['reason'] ?? 'error')] + $base;
        }
        $trial = bn_licence_trial($r['payload']);
        $status = (string) $r['status'];
        if ($status === 'read_only') {
            $status = 'readonly';
        } elseif ($status === 'active' && $trial['trial']) {
            $status = 'trial';
        }
        return [
            'status' => $status,
            'reason' => 'ok',
            'issued_at' => $r['issued_at'],
            'paid_until' => (string) $r['payload']['paid_until'],
            'trial_until' => $trial['trial_until'],
        ];
    }

    // ------------------------------------------------------------------ status for this request

    /**
     * The status from explicit inputs. $readStore returns the stored record and may throw. The output holds ONLY
     * these keys (never the token, signature, payload or LICENCE_KEY): status, reason, configured, issued_at,
     * paid_until, trial_until, last_check_at, last_error, contact.
     */
    function bn_licence_status_with(string $publicKey, string $tenant, string $domain, string $contact, callable $readStore, int $now): array
    {
        $out = ['status' => 'unconfigured', 'reason' => 'unconfigured', 'configured' => false, 'issued_at' => null,
            'paid_until' => null, 'trial_until' => null, 'last_check_at' => 0, 'last_error' => '', 'contact' => ''];
        if (!bn_licence_is_enabled($publicKey, $tenant)) {
            return $out;
        }
        $out['configured'] = true;
        $out['contact'] = $contact;
        $out['status'] = 'active';
        $out['reason'] = 'error';
        try {
            $stored = $readStore();
            if (!is_array($stored)) {
                return $out;
            }
            $r = bn_licence_evaluate($stored, $publicKey, $tenant, $domain, $now);
            foreach (['status', 'reason', 'issued_at', 'paid_until', 'trial_until'] as $k) {
                $out[$k] = $r[$k];
            }
            $out['last_check_at'] = max(0, (int) ($stored['last_check_at'] ?? 0));
            $out['last_error'] = (string) ($stored['last_error'] ?? '');
        } catch (Throwable $e) {
            error_log('licence status: ' . $e->getMessage());
            $out['status'] = 'active';
            $out['reason'] = 'error';
        }
        return $out;
    }

    /**
     * The licence status for this site. 'unconfigured' means licensing is off (checked before any env or database
     * read). A failure of our own answers 'active'.
     */
    function bn_licence_status(): array
    {
        $key = bn_licence_public_key();
        if ($key === '') {
            return bn_licence_status_with('', '', '', '', function () {
                return null;
            }, 0);
        }
        try {
            $cfg = bn_licence_config();
            return bn_licence_status_with($key, $cfg['tenant'], bn_licence_site_domain(), $cfg['contact'], function () {
                return bn_licence_store_fetch(getDbConnection());
            }, time());
        } catch (Throwable $e) {
            error_log('licence status: ' . $e->getMessage());
            $out = bn_licence_status_with('', '', '', '', function () {
                return null;
            }, 0);
            return ['status' => 'active', 'reason' => 'error', 'configured' => true] + $out;
        }
    }

    // ------------------------------------------------------------------ accepting an answer from the panel

    /**
     * Verify an answer and, when it passes (signature, tenant, domain, not older than the last accepted), store it.
     * Runs in one transaction; anti-replay is checked against last_issued_at re-read under lock inside it.
     * A failure stores only last_check_at and the reason code. Never throws.
     *
     * @return array{ok:bool,reason:string}
     */
    function bn_licence_accept_with(PDO $pdo, string $rawJson, string $publicKey, string $tenant, string $domain, int $now): array
    {
        if (!bn_licence_is_enabled($publicKey, $tenant)) {
            return ['ok' => false, 'reason' => 'unconfigured'];
        }
        $answer = strlen($rawJson) <= 65536 ? json_decode($rawJson, true) : null;
        if (!is_array($answer) || !isset($answer['payload'], $answer['sig']) || !is_string($answer['payload']) || !is_string($answer['sig'])) {
            $answer = null;
        }
        try {
            $pdo->beginTransaction();
            $stored = bn_licence_store_fetch($pdo, 'licence_', true);
            $c = $answer === null
                ? ['ok' => false, 'reason' => 'malformed', 'payload' => null]
                : bn_lv_check_token($answer, $publicKey, $tenant, $domain, $stored['last_issued_at'], $now);
            if ($c['ok'] && is_array($c['payload'])) {
                $token = json_encode(['payload' => $answer['payload'], 'sig' => $answer['sig']], JSON_UNESCAPED_SLASHES);
                bn_licence_store_write($pdo, 'token', (string) $token);
                bn_licence_store_write($pdo, 'last_issued_at', (string) max($stored['last_issued_at'], (int) $c['payload']['issued_at']));
                bn_licence_store_write($pdo, 'last_error', '');
            } else {
                bn_licence_store_write($pdo, 'last_error', (string) $c['reason']);
            }
            bn_licence_store_write($pdo, 'last_check_at', (string) $now);
            $pdo->commit();
            return ['ok' => (bool) $c['ok'], 'reason' => (string) $c['reason']];
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('licence accept: ' . $e->getMessage());
            return ['ok' => false, 'reason' => 'store_failed'];
        }
    }

    /** bn_licence_accept_with() for this site. Inert (no env read, no database) while the public key is empty. */
    function bn_licence_accept_answer(string $rawJson): array
    {
        if (!bn_licence_enabled()) {
            return ['ok' => false, 'reason' => 'unconfigured'];
        }
        try {
            $cfg = bn_licence_config();
            return bn_licence_accept_with(getDbConnection(), $rawJson, bn_licence_public_key(), $cfg['tenant'], bn_licence_site_domain(), time());
        } catch (Throwable $e) {
            error_log('licence accept: ' . $e->getMessage());
            return ['ok' => false, 'reason' => 'error'];
        }
    }
}
