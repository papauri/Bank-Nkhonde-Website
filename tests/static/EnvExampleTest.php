<?php
/**
 * P5-2: every .env key the app reads is documented in .env.example.
 * Source checks only, no database, never reads .env itself.
 *
 * Keys are found in api/, config/ and config.php through:
 *   getenv('X'), $_ENV['X'], bn_licence_env('X')    literal reads
 *   $required = ['X', ...]                           key lists read via getenv($key)
 *                                                    (config/database.php, smtp_config())
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

/** @return string[] the PHP files the app reads env from */
function bn_envx_source_files(): array
{
    $files = [BN_TEST_ROOT . '/config.php'];
    foreach (['api', 'config'] as $dir) {
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(BN_TEST_ROOT . '/' . $dir, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            if ($f->isFile() && strtolower($f->getExtension()) === 'php') {
                $files[] = $f->getPathname();
            }
        }
    }
    sort($files);
    return $files;
}

/** @return array<string,string> key => first file that reads it */
function bn_envx_scanned_keys(): array
{
    $keys = [];
    $add = function (string $key, string $file) use (&$keys) {
        if (!isset($keys[$key])) {
            $keys[$key] = substr($file, strlen(BN_TEST_ROOT) + 1);
        }
    };
    $q = '[\'"]([A-Z][A-Z0-9_]*)[\'"]';
    foreach (bn_envx_source_files() as $file) {
        $src = (string) file_get_contents($file);
        foreach ([
            '/\bgetenv\(\s*' . $q . '\s*\)/',
            '/\$_ENV\[\s*' . $q . '\s*\]/',
            '/\bbn_licence_env\(\s*' . $q . '\s*\)/',
        ] as $re) {
            preg_match_all($re, $src, $m);
            foreach ($m[1] as $k) {
                $add($k, $file);
            }
        }
        // Key lists read in a loop through getenv($key).
        if (preg_match_all('/\$required\s*=\s*\[([^\]]*)\]/', $src, $lists)) {
            foreach ($lists[1] as $list) {
                preg_match_all('/' . $q . '/', $list, $m);
                foreach ($m[1] as $k) {
                    $add($k, $file);
                }
            }
        }
    }
    ksort($keys);
    return $keys;
}

/** @return array<string,string> KEY => value of every uncommented KEY= line in .env.example */
function bn_envx_example(): array
{
    $out = [];
    $lines = file(BN_TEST_ROOT . '/.env.example', FILE_IGNORE_NEW_LINES) ?: [];
    foreach ($lines as $line) {
        if (preg_match('/^\s*([A-Z][A-Z0-9_]*)\s*=(.*)$/', $line, $m)) {
            $out[$m[1]] = trim($m[2]);
        }
    }
    return $out;
}

bn_test('env_example_scan_finds_the_known_keys', function () {
    // Floor: a broken scan must not pass by finding nothing.
    $scanned = bn_envx_scanned_keys();
    $missing = [];
    foreach ([
        'APP_ENV', 'APP_BASE_URL',
        'DB_HOST', 'DB_PORT', 'DB_NAME', 'DB_USER', 'DB_PASSWORD',
        'SMTP_HOST', 'SMTP_PORT', 'SMTP_SECURE', 'SMTP_USER', 'SMTP_PASSWORD', 'SMTP_FROM', 'SMTP_FROM_NAME',
        'TRIAL_DAYS', 'OWNER_NOTIFY_EMAIL',
        'LICENCE_URL', 'LICENCE_TENANT', 'LICENCE_KEY', 'LICENCE_CONTACT',
    ] as $k) {
        if (!isset($scanned[$k])) {
            $missing[] = $k;
        }
    }
    bn_assert_same([], $missing, 'known env keys the scan did not find');
});

bn_test('env_example_lists_every_key_the_app_reads', function () {
    $example = bn_envx_example();
    $missing = [];
    foreach (bn_envx_scanned_keys() as $k => $file) {
        if (!array_key_exists($k, $example)) {
            $missing[] = $k . ' (' . $file . ')';
        }
    }
    bn_assert_same([], $missing, 'env keys read by the app but absent from .env.example');
});

bn_test('env_example_secrets_are_blank', function () {
    // The example is tracked by git: secret keys stay empty (DB_PASSWORD keeps
    // its long-standing 'changeme' placeholder).
    $example = bn_envx_example();
    foreach (['SMTP_PASSWORD', 'LICENCE_KEY'] as $k) {
        bn_assert_same('', $example[$k] ?? null, $k . ' is blank in .env.example');
    }
});
