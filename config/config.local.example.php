<?php
/**
 * Copy this file to config/config.local.php and set production secrets.
 * config/config.local.php is gitignored.
 */
declare(strict_types=1);

define('DB_HOST', '127.0.0.1');
define('DB_PORT', 3306);
define('DB_NAME', 'online_exam_system');

// Runtime web application account: grant SELECT, INSERT, UPDATE, DELETE ONLY.
define('DB_USER', 'dypp_app_user');
define('DB_PASS', 'CHANGE_ME_STRONG_RUNTIME_PASSWORD');

// Dedicated migration / installer / CLI account: grant DDL privileges ONLY here (never use on web runtime).
// Leave blank on single-user local XAMPP if root is used directly.
define('DB_MIGRATION_USER', 'dypp_migrator');
define('DB_MIGRATION_PASS', 'CHANGE_ME_STRONG_MIGRATION_PASSWORD');

define('APP_DEBUG', false);
define('APP_FORCE_HTTPS', true);
define('APP_TRUST_PROXY', false); // Set true ONLY behind a trusted TLS reverse proxy (Nginx / ALB / Caddy)

// Optional: pin Super Admin access strictly to one account email
define('SUPERADMIN_EMAIL', '');

// Generate with: php -r "echo bin2hex(random_bytes(32));"
define('APP_HMAC_SECRET', 'CHANGE_ME_64_HEX_CHARACTER_RANDOM_SECRET');
