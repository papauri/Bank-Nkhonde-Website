<?php
/**
 * Bank Nkhonde Configuration
 *
 * The environment comes from APP_ENV in the project-root .env (config/env.php):
 *   APP_ENV=UAT   local development / testing (errors shown on CLI pages)
 *   APP_ENV=PROD  production
 * Unset or any other value = PROD, so a server with a missing .env line never
 * shows errors to visitors. APP_BASE_URL (optional) overrides the base URL.
 */
require_once __DIR__ . '/config/env.php';

if (!defined('ENVIRONMENT')) {
    $bnAppEnv = strtoupper(trim((string) (getenv('APP_ENV') ?: '')));
    define('ENVIRONMENT', $bnAppEnv === 'UAT' ? 'UAT' : 'PROD');
    unset($bnAppEnv);
}

// Environment-specific settings
$config = [];
$bnBaseUrl = trim((string) (getenv('APP_BASE_URL') ?: ''));

if (ENVIRONMENT === 'PROD') {
    $config['base_url'] = $bnBaseUrl !== '' ? $bnBaseUrl : 'https://banknkonde.com';
    $config['environment'] = 'production';
    $config['debug'] = false;
} else {
    $config['base_url'] = $bnBaseUrl !== '' ? $bnBaseUrl : 'http://127.0.0.1:8000';
    $config['environment'] = 'development';
    $config['debug'] = true;
}
unset($bnBaseUrl);

// Detect the app's base path from the request so upload URLs (and any other
// server-generated absolute paths) always resolve correctly whether the app
// lives at the domain root or in a subdirectory. The constant is safe to use
// in every handler: it is derived from the server's own SCRIPT_NAME, never
// from user input, and it never includes a query string or fragment.
if (!defined('APP_BASE_PATH')) {
    // API requests hit api/index.php; the app root is one directory above.
    $scriptPath = $_SERVER['SCRIPT_NAME'] ?? '/index.php';
    $apiPos = strrpos($scriptPath, '/api/index.php');
    if ($apiPos !== false) {
        $appPath = substr($scriptPath, 0, $apiPos);
    } else {
        // Fallback: anything up to the last / excluding the file name.
        $appPath = rtrim(dirname($scriptPath), '/\\');
    }
    // Normalise: never end with a slash (makes concatenation predictable).
    define('APP_BASE_PATH', $appPath !== '' ? $appPath : '');
}

// Common configuration
$config['app_name'] = 'Bank Nkhonde';
$config['app_base_path'] = APP_BASE_PATH;

// Make config available globally
$GLOBALS['config'] = $config;

// Helper function to get config values
if (!function_exists('get_config')) {
    function get_config($key) {
        return isset($GLOBALS['config'][$key]) ? $GLOBALS['config'][$key] : null;
    }
}

// Errors are always logged; they are only DISPLAYED in UAT. (api/index.php
// turns display off again for JSON responses in every environment.)
error_reporting(E_ALL);
ini_set('display_errors', $config['debug'] ? '1' : '0');
ini_set('log_errors', '1');

// Set default timezone
date_default_timezone_set('Africa/Blantyre');
?>
