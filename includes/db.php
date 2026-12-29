<?php
/**
 * PDO database connection (singleton) & lightweight schema inspection helpers.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

/**
 * Returns the numeric UTC offset (e.g. '+05:30') for APP_TIMEZONE so MariaDB
 * session NOW()/DATE_ADD() always match PHP time()/strtotime() — even when the
 * database container or EC2 host runs in UTC.
 */
function db_timezone_offset(): string
{
    static $offset = null;
    if ($offset !== null) {
        return $offset;
    }
    try {
        $tz = new DateTimeZone(defined('APP_TIMEZONE') ? APP_TIMEZONE : 'Asia/Kolkata');
        $secs = $tz->getOffset(new DateTimeImmutable('now', $tz));
        $sign = $secs >= 0 ? '+' : '-';
        $abs = abs($secs);
        $offset = sprintf('%s%02d:%02d', $sign, intdiv($abs, 3600), intdiv($abs % 3600, 60));
    } catch (Throwable $e) {
        $offset = '+05:30';
    }
    return $offset;
}

function db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $dsn = sprintf(
        'mysql:host=%s;port=%d;dbname=%s;charset=%s',
        DB_HOST,
        DB_PORT,
        DB_NAME,
        DB_CHARSET
    );

    $options = [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
        PDO::MYSQL_ATTR_INIT_COMMAND => "SET NAMES " . DB_CHARSET . " COLLATE utf8mb4_unicode_ci, sql_mode='STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION', time_zone='" . db_timezone_offset() . "'",
    ];

    try {
        $pdo = new PDO($dsn, DB_USER, DB_PASS, $options);
    } catch (PDOException $e) {
        error_log('DB connection error: ' . $e->getMessage());
        if (APP_DEBUG) {
            http_response_code(500);
            die('Database connection failed: ' . htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8'));
        }
        http_response_code(500);
        die('The examination service is temporarily unavailable. Please try again later.');
    }

    return $pdo;
}

/**
 * Privileged DDL database connection for CLI migrations, installer, and reset utility ONLY.
 * Runtime web pages must always use db() (SELECT, INSERT, UPDATE, DELETE only).
 */
function migration_db(bool $requireSeparateCreds = false): PDO
{
    $user = DB_MIGRATION_USER;
    $pass = DB_MIGRATION_PASS;

    if ($user === '') {
        if ($requireSeparateCreds) {
            throw new RuntimeException('Migration DB credentials (OES_DB_MIGRATION_USER / DB_MIGRATION_USER) are not configured.');
        }
        // Local single-user dev fallback (e.g. XAMPP root) when separate migration user is unset.
        $user = DB_USER;
        $pass = DB_PASS;
    }

    $dsn = sprintf(
        'mysql:host=%s;port=%d;dbname=%s;charset=%s',
        DB_HOST,
        DB_PORT,
        DB_NAME,
        DB_CHARSET
    );

    return new PDO($dsn, $user, $pass, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
        PDO::MYSQL_ATTR_INIT_COMMAND => "SET NAMES " . DB_CHARSET . " COLLATE utf8mb4_unicode_ci, sql_mode='STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION', time_zone='" . db_timezone_offset() . "'",
    ]);
}

/**
 * Checks whether a table exists in the active database (cached per request).
 */
function db_has_table(string $table): bool
{
    static $cache = [];
    if (array_key_exists($table, $cache)) {
        return $cache[$table];
    }
    try {
        $stmt = db()->prepare(
            'SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?'
        );
        $stmt->execute([$table]);
        $cache[$table] = ((int) $stmt->fetchColumn()) > 0;
    } catch (Throwable $e) {
        $cache[$table] = false;
    }
    return $cache[$table];
}

/**
 * Checks whether a column exists on a table in the active database (cached per request).
 */
function db_has_column(string $table, string $column): bool
{
    static $cache = [];
    $key = $table . '.' . $column;
    if (array_key_exists($key, $cache)) {
        return $cache[$key];
    }
    try {
        $stmt = db()->prepare(
            'SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?'
        );
        $stmt->execute([$table, $column]);
        $cache[$key] = ((int) $stmt->fetchColumn()) > 0;
    } catch (Throwable $e) {
        $cache[$key] = false;
    }
    return $cache[$key];
}
