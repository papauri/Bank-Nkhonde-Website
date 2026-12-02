<?php
/**
 * call_handler(): run one API handler in-process, as the router would.
 *
 * Handlers touch the database, so this refuses to run unless the DB guard
 * (tests/lib/fixtures.php bn_db_guard) has passed in this process.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

/**
 * The HTTP method the router requires for $fn, from the shared ROUTES table.
 * A handler that is not routed is a test bug: fail loudly.
 */
function bn_route_method(string $fn): string
{
    foreach (ROUTES as $route) {
        if ($route[1] === $fn) {
            return $route[0];
        }
    }
    throw new LogicException("call_handler: '{$fn}' is not a routed handler.");
}

/**
 * The action name the router uses for $fn (for the write-gate exempt list).
 */
function bn_route_action(string $fn): string
{
    foreach (ROUTES as $action => $route) {
        if ($route[1] === $fn) {
            return (string) $action;
        }
    }
    throw new LogicException("call_handler: '{$fn}' is not a routed handler.");
}

/**
 * @param string      $fn   Handler function name (must be in ROUTES).
 * @param string|null $uid  Session identity, or null for an anonymous call.
 * @param array       $get  Query parameters ($_GET).
 * @param array       $body JSON body (read_json_body()).
 * @return array{0:int,1:?array} [HTTP code, envelope]. Code 0 = the handler
 *         returned without emitting any response.
 */
function call_handler(string $fn, ?string $uid, array $get = [], array $body = []): array
{
    if (empty($GLOBALS['__bn_guard_ok'])) {
        throw new LogicException('call_handler: the DB guard has not passed.');
    }

    $method = bn_route_method($fn);
    $action = bn_route_action($fn);

    // 1. Fresh request state. A uid is always set when given: a missing uid
    //    with no active session is the anonymous case.
    $_GET = $get;
    $_POST = [];
    $_SESSION = $uid === null ? [] : ['uid' => $uid];
    $GLOBALS['__bn_body'] = $body;
    $GLOBALS['__bn_first'] = null;
    $GLOBALS['__bn_outbox'] = [];
    $GLOBALS['__bn_last_exception'] = null;
    $_SERVER['REQUEST_METHOD'] = $method;
    // Exactly as the router (api/index.php) sets it.
    bn_set_request_write(bn_route_is_write($action, $method));

    // 2. Call the handler. 3. First response wins; any other uncaught
    //    Throwable becomes the router's generic 500.
    try {
        $fn();
    } catch (BnTestResponse $e) {
        // recorded by bn_emit()
    } catch (Throwable $e) {
        if ($GLOBALS['__bn_first'] === null) {
            $GLOBALS['__bn_first'] = [500, ['ok' => false, 'error' => 'An unexpected error occurred.']];
        }
        $GLOBALS['__bn_last_exception'] = get_class($e) . ': ' . $e->getMessage()
            . ' at ' . basename($e->getFile()) . ':' . $e->getLine();
    }

    // 4. A real request ends with the connection closing, which rolls back
    //    any transaction the handler left open.
    $pdo = getDbConnection();
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    // 5.
    return $GLOBALS['__bn_first'] ?? [0, null];
}
