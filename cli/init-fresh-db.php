<?php
/**
 * CLI-only Fresh Database Schema Bootstrap (for Docker Compose / headless EC2 installs).
 *
 * - Uses privileged `migration_db()` (runtime web user cannot run DDL).
 * - Creates base schema tables from database/schema.sql with CREATE TABLE IF NOT EXISTS.
 * - Strips sample/demo quizzes completely (zero demo data inserted).
 * - Applies Migrations 001..010 via migrate.php logic and records checksums in schema_migrations.
 * - Safe & idempotent: never executes DROP TABLE or overwrites existing live data.
 *
 * Usage:
 *   php cli/init-fresh-db.php
 *   docker compose --profile ops run --rm migrate php cli/init-fresh-db.php
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    die('CLI access only.');
}

require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/sql_runner.php';

$schemaPath = __DIR__ . '/../database/schema.sql';
if (!is_file($schemaPath)) {
    fwrite(STDERR, "FATAL: Base schema file not found: {$schemaPath}\n");
    exit(1);
}

try {
    $pdo = migration_db(false);
} catch (Throwable $e) {
    fwrite(STDERR, "FATAL: Cannot connect with migration DB credentials: {$e->getMessage()}\n");
    exit(1);
}

$raw = file_get_contents($schemaPath);
if ($raw === false) {
    fwrite(STDERR, "FATAL: Unable to read {$schemaPath}\n");
    exit(1);
}

// Strip sample content completely — fresh production DB must have zero demo quizzes.
$cut = strpos($raw, '-- SAMPLE CONTENT');
if ($cut !== false) {
    $raw = substr($raw, 0, $cut);
}

$executed = 0;
foreach (sql_split_statements($raw) as $stmt) {
    if (preg_match('/^(CREATE\s+DATABASE|USE|DROP\s+TABLE)\b/i', $stmt)) {
        continue;
    }
    $stmt = preg_replace('/^CREATE\s+TABLE\s+(?!IF\s+NOT\s+EXISTS)/i', 'CREATE TABLE IF NOT EXISTS ', $stmt) ?? $stmt;
    $pdo->exec($stmt);
    $executed++;
}

echo "Base schema ensured ({$executed} statements, zero sample quizzes).\n";

// Run strict migration runner to apply & verify 001..010.
$migrateScript = __DIR__ . '/../database/migrations/migrate.php';
passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($migrateScript), $exitCode);
exit($exitCode);
