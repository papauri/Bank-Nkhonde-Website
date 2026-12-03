<?php
/**
 * PDO connection factory for the MySQL data layer.
 * PDO::ERRMODE_EXCEPTION, emulated prepares OFF, utf8mb4 charset.
 * Throws a clear error if any required .env key is missing — no silent
 * defaults for connection credentials.
 */

require_once __DIR__ . '/env.php';

if (!function_exists('getDbConnection')) {
    function getDbConnection(): PDO
    {
        static $pdo = null;

        if ($pdo instanceof PDO) {
            return $pdo;
        }

        $required = ['DB_HOST', 'DB_PORT', 'DB_NAME', 'DB_USER', 'DB_PASSWORD'];
        $config = [];

        foreach ($required as $key) {
            $value = getenv($key);
            if ($value === false || $value === '') {
                throw new RuntimeException(
                    "Missing required environment variable: {$key}. Check your .env file."
                );
            }
            $config[$key] = $value;
        }

        $dsn = sprintf(
            'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
            $config['DB_HOST'],
            $config['DB_PORT'],
            $config['DB_NAME']
        );

        $conn = new PDO($dsn, $config['DB_USER'], $config['DB_PASSWORD'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);

        // ONE CLOCK. PHP runs in Africa/Blantyre (config.php); the MySQL server
        // clock is GMT. Without this, NOW()/CURDATE() stamps (cycle end,
        // settledAt, ...) were 2 hours behind PHP-written stamps (paidAt), so a
        // repayment at 00:00-02:00 local could fall on both sides of a settle.
        // Malawi is UTC+2 all year (no DST), so a fixed offset is exact. Every
        // date column is DATETIME (none TIMESTAMP), so this changes only what
        // NOW()/CURDATE() return, never how stored values are read.
        // Set before the connection is cached: a failure here fails closed.
        $conn->exec("SET time_zone = '+02:00'");
        $pdo = $conn;

        return $pdo;
    }
}
