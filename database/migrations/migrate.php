<?php
/**
 * CLI-only database migration runner (tracks applied migrations in `schema_migrations`
 * so one-time data migrations like 008 NEVER re-execute during CI/CD deploys).
 * Usage: php database/migrations/migrate.php
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    die('This script can only be run from the command line.');
}

require_once __DIR__ . '/../../includes/db.php';

$pdo = db();
$pdo->exec('
    CREATE TABLE IF NOT EXISTS `schema_migrations` (
      `filename`   VARCHAR(120) NOT NULL,
      `applied_at` TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
      PRIMARY KEY (`filename`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
');

$applied = array_flip($pdo->query('SELECT filename FROM schema_migrations')->fetchAll(PDO::FETCH_COLUMN));

$files = [
    __DIR__ . '/001_dypatil_upgrade.sql',
    __DIR__ . '/002_lab_exam_system.sql',
    __DIR__ . '/003_snapshot_links.sql',
    __DIR__ . '/004_admin_test_and_results.sql',
    __DIR__ . '/005_dynamic_exam_and_optional_reason.sql',
    __DIR__ . '/006_subject_question_banks.sql',
    __DIR__ . '/007_admin_cleanup.sql',
    __DIR__ . '/008_syllabus_scope.sql',
    __DIR__ . '/009_interruption_idempotency.sql',
    __DIR__ . '/010_passing_marks_and_subject_fix.sql',
];

$recStmt = $pdo->prepare('INSERT IGNORE INTO schema_migrations (filename) VALUES (?)');
$hadError = false;

foreach ($files as $sqlFile) {
    $name = basename($sqlFile);
    if (!is_file($sqlFile)) {
        fwrite(STDERR, "Migration file not found: {$sqlFile}\n");
        exit(1);
    }
    if (isset($applied[$name])) {
        echo "{$name}: already applied (skipped).\n";
        continue;
    }

    $sql = file_get_contents($sqlFile);
    if ($sql === false) {
        fwrite(STDERR, "Unable to read {$sqlFile}\n");
        exit(1);
    }
    $sql = preg_replace('/^\s*--.*$/m', '', $sql) ?? $sql;
    $statements = array_filter(array_map('trim', explode(';', $sql)), fn($s) => $s !== '');
    $ok = 0;
    $fail = 0;
    foreach ($statements as $stmt) {
        try {
            $pdo->exec($stmt);
            $ok++;
        } catch (Throwable $e) {
            $msg = $e->getMessage();
            if (str_contains($msg, 'Duplicate key name')
                || str_contains($msg, 'already exists')
                || str_contains($msg, 'Duplicate foreign key')
                || str_contains($msg, 'Duplicate key on write or update')
                || str_contains($msg, 'errno: 121')
                || str_contains($msg, 'CONSTRAINT `fk_')) {
                $ok++;
                continue;
            }
            $fail++;
            $hadError = true;
            fwrite(STDERR, "Warning [{$name}]: " . substr($stmt, 0, 80) . "...\n  {$msg}\n");
        }
    }
    if ($fail === 0) {
        $recStmt->execute([$name]);
    }
    echo "{$name}: executed {$ok} / " . count($statements) . " statements" . ($fail ? " ({$fail} warnings)" : "") . ".\n";
}

exit($hadError ? 1 : 0);
