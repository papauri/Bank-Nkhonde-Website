<?php
/**
 * API front controller.
 *
 * Routes JSON requests to a handler and guarantees that no uncaught Throwable
 * ever reaches the client as raw text: everything is masked as a generic 500.
 *
 * Runs alongside the live Firebase stack — no client calls it yet.
 */

declare(strict_types=1);

// Boot config early so APP_BASE_PATH is defined before any handler that
// references it (files.php -> uploads.php, groups.php, profile.php).
require_once __DIR__ . '/../config.php';

// Lib/handler load list and the ROUTES table live in routes.php, shared with
// the test harness (tests/bootstrap.php).
require_once __DIR__ . '/routes.php';

header('Content-Type: application/json; charset=utf-8');

// Errors are logged, never displayed — a stack trace in a response body is a leak.
ini_set('display_errors', '0');
error_reporting(E_ALL);

try {
    start_secure_session();

    $action = (string) ($_GET['action'] ?? '');

    if ($action === '' || !isset(ROUTES[$action])) {
        json_error('Unknown action.', 404);
    }

    [$expectedMethod, $handler] = ROUTES[$action];
    $method = $_SERVER['REQUEST_METHOD'] ?? '';

    if ($method !== $expectedMethod) {
        header('Allow: ' . $expectedMethod);
        json_error('Method not allowed.', 405);
    }

    // Record whether this request may change data: POST and not exempt. The
    // read-only (lapsed group) gate in require_role() reads it.
    bn_set_request_write(bn_route_is_write($action, $method));

    $handler();
} catch (Throwable $e) {
    error_log('[api] ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
    json_error('An unexpected error occurred.', 500);
}
