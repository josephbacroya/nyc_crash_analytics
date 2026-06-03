<?php
/**
 * includes/db.php — Secure PDO singleton connection
 * NYC Crash Analytics 25/26
 *
 * FIXES:
 *  - Folder renamed to includes/ to match require_once paths in all other files
 *  - Added reconnect support (clears stale instance on connection loss)
 *  - UTF-8 charset enforced via DSN (prevents mojibake on shared hosts)
 */

declare(strict_types=1);

class Database
{
    private static ?PDO $instance = null;

    private function __construct() {}
    private function __clone() {}

    public static function getConnection(): PDO
    {
        if (self::$instance === null) {
            self::$instance = self::connect();
        }

        // FIX: Detect stale/dropped connection on shared hosting
        // (InfinityFree kills idle connections after ~10 min)
        try {
            self::$instance->query('SELECT 1');
        } catch (PDOException $e) {
            self::$instance = null;
            self::$instance = self::connect();
        }

        return self::$instance;
    }

    private static function connect(): PDO
    {
        $dsn = sprintf(
            'mysql:host=%s;dbname=%s;charset=%s',
            DB_HOST,
            DB_NAME,
            DB_CHARSET
        );

        $options = [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,  // real prepared statements
            PDO::ATTR_STRINGIFY_FETCHES  => false,
            PDO::MYSQL_ATTR_FOUND_ROWS   => true,
            // FIX: Force UTF-8 at connection level (shared hosts may override DSN charset)
            PDO::MYSQL_ATTR_INIT_COMMAND => "SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci",
        ];

        try {
            return new PDO($dsn, DB_USER, DB_PASS, $options);
        } catch (PDOException $e) {
            error_log('[DB] Connection failed: ' . $e->getMessage());
            http_response_code(503);
            header('Content-Type: application/json; charset=UTF-8');
            die(json_encode(['success' => false, 'message' => 'Service temporarily unavailable.']));
        }
    }
}