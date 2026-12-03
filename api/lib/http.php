<?php
/**
 * Shared JSON response / error envelope for the API tier.
 * Every endpoint returns JSON through these helpers so the shape is uniform
 * and no internal detail (exception text, SQL, PDO state) ever reaches the wire.
 */

if (!class_exists('BnRefusal', false)) {
    /**
     * A business refusal from a shared core (no response sent yet). The handler
     * maps it to json_error($e->publicMessage, $e->httpCode); a bulk caller
     * reports it per row. Extends Exception, NOT RuntimeException: several
     * handlers catch RuntimeException and keep going.
     */
    class BnRefusal extends Exception
    {
        public int $httpCode;
        public string $publicMessage;

        public function __construct(string $publicMessage, int $httpCode)
        {
            parent::__construct($publicMessage, $httpCode);
            $this->publicMessage = $publicMessage;
            $this->httpCode = $httpCode;
        }
    }
}

if (!function_exists('json_response')) {
    /**
     * Emit a JSON success/data envelope and stop.
     */
    function json_response(array $data, int $code = 200): void
    {
        if (!headers_sent()) {
            http_response_code($code);
            header('Content-Type: application/json; charset=utf-8');
        }
        echo json_encode(['ok' => true, 'data' => $data]);
        exit;
    }
}

if (!function_exists('json_error')) {
    /**
     * Emit a JSON error envelope and stop. Only the public message is exposed;
     * callers must never pass raw exception or PDO detail here.
     */
    function json_error(string $publicMessage, int $code): void
    {
        if (!headers_sent()) {
            http_response_code($code);
            header('Content-Type: application/json; charset=utf-8');
        }
        echo json_encode(['ok' => false, 'error' => $publicMessage]);
        exit;
    }
}

if (!function_exists('file_download')) {
    /**
     * Send a file download (CSV / xlsx export) and stop. The filename is cut
     * to [A-Za-z0-9._-] here as well, so no caller can inject a quote or a
     * header line into Content-Disposition.
     */
    function file_download(string $bytes, string $mime, string $filename): void
    {
        $safe = preg_replace('/[^A-Za-z0-9._-]/', '', $filename);
        if ($safe === null || $safe === '' || $safe[0] === '.') {
            $safe = 'export' . ($safe ?? '');
        }
        $safe = substr($safe, 0, 150);
        $mime = preg_replace('/[\r\n]/', '', $mime) ?? 'application/octet-stream';
        if (!headers_sent()) {
            http_response_code(200);
            header('Content-Type: ' . $mime);
            header('Content-Disposition: attachment; filename="' . $safe . '"');
            header('Content-Length: ' . strlen($bytes));
            header('X-Content-Type-Options: nosniff');
            header('Cache-Control: private, no-store');
        }
        echo $bytes;
        exit;
    }
}

if (!function_exists('read_json_body')) {
    /**
     * Decode the request body as a JSON object. Returns an empty array when the
     * body is absent or not a JSON object, so handlers can validate fields.
     */
    function read_json_body(): array
    {
        $raw = file_get_contents('php://input');
        if ($raw === false || $raw === '') {
            return [];
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return [];
        }
        return $decoded;
    }
}
