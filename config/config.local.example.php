<?php
/**
 * Copy this file to config/config.local.php and set production secrets.
 * config/config.local.php is gitignored.
 */
declare(strict_types=1);

define('DB_HOST', '127.0.0.1');
define('DB_PORT', 3306);
define('DB_NAME', 'online_exam_system');
define('DB_USER', 'dypp_app_user');
define('DB_PASS', 'CHANGE_ME_STRONG_DB_PASSWORD');

define('APP_DEBUG', false);
define('APP_FORCE_HTTPS', true);

// Optional: pin Super Admin access strictly to one account email
define('SUPERADMIN_EMAIL', '');

// Generate with: php -r "echo bin2hex(random_bytes(32));"
define('APP_HMAC_SECRET', 'CHANGE_ME_64_HEX_CHARACTER_RANDOM_SECRET');
