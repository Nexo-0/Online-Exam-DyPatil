<?php
/**
 * CLI-only Strict Database Migration Runner.
 *
 * - Uses the privileged migration DB connection (`migration_db()`).
 * - Splits SQL using the quote-aware state machine in `includes/sql_runner.php`.
 * - Stops immediately (fail-fast) on any unexpected error; only explicit MySQL/MariaDB
 *   idempotent DDL error codes are tolerated.
 * - Verifies post-migration schema invariants before recording a file in `schema_migrations`.
 * - Tracks normalized SHA-256 checksums to detect tampering with immutable migrations.
 *
 * Usage:
 *   php database/migrations/migrate.php
 *   php database/migrations/migrate.php --verify-only
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    die('This script can only be run from the command line.');
}

require_once __DIR__ . '/../../includes/db.php';
require_once __DIR__ . '/../../includes/sql_runner.php';

$verifyOnly = in_array('--verify-only', array_slice($argv, 1), true);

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
    __DIR__ . '/011_decimal_question_marks.sql',
    __DIR__ . '/012_remove_unreferenced_seeded_subject.sql',
];

try {
    $pdo = migration_db(false);
    sql_ensure_migrations_table($pdo);
} catch (Throwable $e) {
    fwrite(STDERR, "FATAL: Unable to connect with migration database credentials: " . $e->getMessage() . "\n");
    exit(1);
}

$appliedRows = $pdo->query('SELECT filename, checksum FROM schema_migrations')->fetchAll();
$applied = [];
foreach ($appliedRows as $row) {
    $applied[(string) $row['filename']] = $row['checksum'] !== null ? (string) $row['checksum'] : null;
}

$recStmt = $pdo->prepare(
    'INSERT INTO schema_migrations (filename, checksum) VALUES (?, ?) ON DUPLICATE KEY UPDATE checksum = COALESCE(checksum, VALUES(checksum))'
);
$updChecksumStmt = $pdo->prepare(
    'UPDATE schema_migrations SET checksum = ? WHERE filename = ? AND checksum IS NULL'
);

foreach ($files as $sqlFile) {
    $name = basename($sqlFile);
    if (!is_file($sqlFile)) {
        fwrite(STDERR, "FATAL: Migration file not found: {$sqlFile}\n");
        exit(1);
    }

    $checksum = sql_file_checksum($sqlFile);

    if (array_key_exists($name, $applied)) {
        $recorded = $applied[$name];
        if ($recorded !== null && !hash_equals($recorded, $checksum)) {
            fwrite(STDERR, "FATAL: Checksum mismatch for already-applied migration {$name}! Immutable migrations must never be modified.\n");
            exit(1);
        }
        if ($recorded === null && !$verifyOnly) {
            $updChecksumStmt->execute([$checksum, $name]);
        }
        if ($verifyOnly) {
            sql_verify_migration_outcome($pdo, $name);
            echo "{$name}: verified (applied).\n";
        } else {
            echo "{$name}: already applied (skipped).\n";
        }
        continue;
    }

    if ($verifyOnly) {
        fwrite(STDERR, "PENDING: {$name} has not been applied yet.\n");
        exit(1);
    }

    $rawSql = file_get_contents($sqlFile);
    if ($rawSql === false) {
        fwrite(STDERR, "FATAL: Unable to read {$sqlFile}\n");
        exit(1);
    }

    try {
        $statements = sql_split_statements($rawSql);
    } catch (Throwable $e) {
        fwrite(STDERR, "FATAL [{$name}]: SQL parse error: {$e->getMessage()}\n");
        exit(1);
    }

    $executed = 0;
    $skippedIdempotent = 0;
    foreach ($statements as $idx => $stmt) {
        try {
            $pdo->exec($stmt);
            $executed++;
        } catch (PDOException $e) {
            if (sql_is_idempotent_ddl_error($e, $stmt)) {
                $skippedIdempotent++;
                continue;
            }
            $code = isset($e->errorInfo[1]) ? (int) $e->errorInfo[1] : 0;
            fwrite(
                STDERR,
                "FATAL [{$name}] statement #" . ($idx + 1) . " (driver code {$code}): "
                . substr($stmt, 0, 120) . "\n  {$e->getMessage()}\n"
            );
            exit(1);
        }
    }

    try {
        sql_verify_migration_outcome($pdo, $name);
    } catch (Throwable $e) {
        fwrite(STDERR, "FATAL [{$name}]: {$e->getMessage()}\n");
        exit(1);
    }

    $recStmt->execute([$name, $checksum]);
    echo "{$name}: applied ({$executed} executed, {$skippedIdempotent} idempotent skips, verified).\n";
}

echo $verifyOnly ? "All migrations verified successfully.\n" : "All migrations up to date.\n";
exit(0);
