<?php
/**
 * Test bootstrap. Loads the app in-process with test doubles defined FIRST.
 *
 * The app's json_response / json_error / read_json_body (api/lib/http.php) and
 * send_mail (api/lib/mailer.php) are all wrapped in function_exists(), so the
 * doubles below win with zero change to app code:
 *   - json_response / json_error throw BnTestResponse instead of exit.
 *   - read_json_body returns $GLOBALS['__bn_body'].
 *   - send_mail appends to $GLOBALS['__bn_outbox']; nothing is ever sent.
 *
 * Loading the app makes NO database connection. Only tests/lib/fixtures.php
 * bn_db_guard() connects, after its checks pass.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

define('BN_TEST_ROOT', dirname(__DIR__));
define('BN_TEST_DIR', __DIR__);

/**
 * A handler's JSON emission. Extends Error, NOT RuntimeException: several
 * handlers catch RuntimeException and keep going (spec-check 1B).
 */
final class BnTestResponse extends Error
{
    public int $status;
    public array $payload;

    public function __construct(int $status, array $payload)
    {
        parent::__construct('BnTestResponse ' . $status);
        $this->status = $status;
        $this->payload = $payload;
    }
}

$GLOBALS['__bn_first'] = null;   // first emission of the current call: [code, payload]
$GLOBALS['__bn_body'] = [];
$GLOBALS['__bn_outbox'] = [];
$GLOBALS['__bn_download'] = null;

/**
 * Record the FIRST emission only, so a handler that catches the throw and
 * converts it into a 500 still reports the original code.
 */
function bn_emit(int $code, array $payload): void
{
    if ($GLOBALS['__bn_first'] === null) {
        $GLOBALS['__bn_first'] = [$code, $payload];
    }
    throw new BnTestResponse($code, $payload);
}

function json_response(array $data, int $code = 200): void
{
    bn_emit($code, ['ok' => true, 'data' => $data]);
}

function json_error(string $publicMessage, int $code): void
{
    bn_emit($code, ['ok' => false, 'error' => $publicMessage]);
}

/**
 * file_download double: keeps the bytes in $GLOBALS['__bn_download'] (the test
 * clears it before each call) and records a 200 like the json_* doubles.
 */
function file_download(string $bytes, string $mime, string $filename): void
{
    $GLOBALS['__bn_download'] = ['bytes' => $bytes, 'mime' => $mime, 'filename' => $filename];
    bn_emit(200, ['ok' => true, 'download' => ['mime' => $mime, 'filename' => $filename, 'size' => strlen($bytes)]]);
}

function read_json_body(): array
{
    $body = $GLOBALS['__bn_body'] ?? [];
    return is_array($body) ? $body : [];
}

function send_mail(
    string $toEmail,
    string $toName,
    string $subject,
    string $textBody,
    string $htmlBody
): void {
    $GLOBALS['__bn_outbox'][] = [
        'to' => $toEmail,
        'toName' => $toName,
        'subject' => $subject,
        'text' => $textBody,
        'html' => $htmlBody,
    ];
}

require_once BN_TEST_ROOT . '/config.php';
require_once BN_TEST_ROOT . '/api/routes.php';

require_once __DIR__ . '/lib/assert.php';
require_once __DIR__ . '/lib/call.php';
require_once __DIR__ . '/lib/fixtures.php';
