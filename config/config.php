<?php
/**
 * DY Patil Polytechnic, Ambi – Online Examination Platform Configuration.
 *
 * Copy config.local.example.php to config.local.php to override per-environment.
 * Anything in config.local.php is gitignored. Never commit real secrets.
 */

declare(strict_types=1);

// Pull local overrides FIRST so define() calls inside config.local.php actually win
// without triggering "Constant already defined" warnings.
$local = __DIR__ . '/config.local.php';
if (is_file($local)) {
    require_once $local;
}

// ---------- Database (Runtime — SELECT/INSERT/UPDATE/DELETE only in production) ----------
if (!defined('DB_HOST'))    define('DB_HOST', getenv('OES_DB_HOST') ?: '127.0.0.1');
if (!defined('DB_PORT'))    define('DB_PORT', (int) (getenv('OES_DB_PORT') ?: 3306));
if (!defined('DB_NAME'))    define('DB_NAME', getenv('OES_DB_NAME') ?: 'online_exam_system');
if (!defined('DB_USER'))    define('DB_USER', getenv('OES_DB_USER') ?: 'root');
if (!defined('DB_PASS'))    define('DB_PASS', getenv('OES_DB_PASS') !== false ? getenv('OES_DB_PASS') : '');
if (!defined('DB_CHARSET')) define('DB_CHARSET', 'utf8mb4');

// ---------- Database (Migrations / Installer / CLI Reset — DDL account) ----------
if (!defined('DB_MIGRATION_USER')) {
    define('DB_MIGRATION_USER', getenv('OES_DB_MIGRATION_USER') !== false && getenv('OES_DB_MIGRATION_USER') !== ''
        ? (string) getenv('OES_DB_MIGRATION_USER')
        : '');
}
if (!defined('DB_MIGRATION_PASS')) {
    define('DB_MIGRATION_PASS', getenv('OES_DB_MIGRATION_PASS') !== false
        ? (string) getenv('OES_DB_MIGRATION_PASS')
        : '');
}

// ---------- Institution & Application ----------
if (!defined('APP_NAME'))         define('APP_NAME', 'DY Patil Polytechnic, Ambi');
if (!defined('APP_SHORT_NAME'))   define('APP_SHORT_NAME', 'DYPP Ambi');
if (!defined('APP_PLATFORM'))     define('APP_PLATFORM', 'Online Examination Portal');
if (!defined('APP_DEPARTMENT'))   define('APP_DEPARTMENT', 'Computer Engineering');
if (!defined('APP_ACADEMIC_YEAR')) define('APP_ACADEMIC_YEAR', '2025-26');
if (!defined('APP_COURSE_CODE'))  define('APP_COURSE_CODE', '316313');
if (!defined('APP_SUBJECT_NAME')) define('APP_SUBJECT_NAME', 'Emerging Trends in Computer Engineering and Information Technology');
if (!defined('APP_TAGLINE'))      define('APP_TAGLINE', 'Online Examination Management System — DY Patil Polytechnic, Ambi');
if (!defined('APP_DEVELOPER'))    define('APP_DEVELOPER', 'Kunal Petare');
if (!defined('APP_VERSION'))      define('APP_VERSION', '1.0.0');
if (!defined('APP_TIMEZONE'))     define('APP_TIMEZONE', 'Asia/Kolkata');
if (!defined('APP_DEBUG'))        define('APP_DEBUG', filter_var(getenv('OES_APP_DEBUG') ?: 'false', FILTER_VALIDATE_BOOLEAN));
if (!defined('APP_FORCE_HTTPS'))  define('APP_FORCE_HTTPS', filter_var(getenv('OES_FORCE_HTTPS') ?: 'false', FILTER_VALIDATE_BOOLEAN));
if (!defined('APP_TRUST_PROXY'))  define('APP_TRUST_PROXY', filter_var(getenv('OES_TRUST_PROXY') ?: 'false', FILTER_VALIDATE_BOOLEAN));
if (!defined('APP_ALLOWED_HOSTS')) define('APP_ALLOWED_HOSTS', trim((string) (getenv('OES_ALLOWED_HOSTS') ?: ''))); // Comma-separated host allow-list for base_url()
if (!defined('REG_MAX_ATTEMPTS')) define('REG_MAX_ATTEMPTS', 10); // per IP per hour (30-PC shared lab friendly)
if (!defined('REG_WINDOW_MIN'))   define('REG_WINDOW_MIN', 60);

// ---------- Session & Cookies ----------
if (!defined('SESSION_NAME'))         define('SESSION_NAME', 'dypp_oes_session');
if (!defined('SESSION_LIFETIME'))     define('SESSION_LIFETIME', 60 * 60 * 4); // 4 hours absolute
if (!defined('SESSION_IDLE_TIMEOUT')) define('SESSION_IDLE_TIMEOUT', 60 * 45); // 45 min idle

// ---------- Security ----------
// Prefer Argon2id when available in PHP build; fallback to bcrypt.
if (!defined('PASSWORD_ALGO')) {
    define('PASSWORD_ALGO', defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_BCRYPT);
}
if (!defined('CSRF_TOKEN_KEY'))        define('CSRF_TOKEN_KEY', 'csrf_token');
if (!defined('LOGIN_MAX_ATTEMPTS'))    define('LOGIN_MAX_ATTEMPTS', 5);
if (!defined('LOGIN_LOCKOUT_MINUTES')) define('LOGIN_LOCKOUT_MINUTES', 15);
if (!defined('SUPERADMIN_EMAIL'))      define('SUPERADMIN_EMAIL', getenv('OES_SUPERADMIN_EMAIL') ?: ''); // Optional allow-list pin
if (!defined('APP_HMAC_SECRET'))       define('APP_HMAC_SECRET', getenv('OES_HMAC_SECRET') ?: ''); // Set strong random 64-char secret in config.local.php

date_default_timezone_set(APP_TIMEZONE);

if (APP_DEBUG) {
    error_reporting(E_ALL);
    ini_set('display_errors', '1');
} else {
    error_reporting(E_ALL & ~E_DEPRECATED & ~E_NOTICE);
    ini_set('display_errors', '0');
    ini_set('log_errors', '1');
}
