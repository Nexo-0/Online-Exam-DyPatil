<?php
/**
 * CLI-only Fresh Database Operational Data Reset.
 *
 * Security & Safety Safeguards:
 * - CLI-only (HTTP access rejected with 403).
 * - Uses privileged `migration_db()` (runtime web DB user cannot run resets).
 * - Audits EVERY table in the active database against explicit clear/preserve lists
 *   and refuses to run if unknown tables or unexpected foreign keys are discovered.
 * - Requires BOTH:
 *     1) `--backup-file=/path/outside/webroot/backup.sql` (verified existing & non-empty)
 *     2) `--confirm-fresh-reset` AND interactive typing of `RESET-FRESH-DB`
 *        (or `--yes-i-verified-backup` for scripted runs).
 * - Preserves database, schema, indexes, foreign keys, `schema_migrations`,
 *   Subject 316313, its 5 official syllabus units, and baseline `system_settings`.
 *
 * Usage:
 *   php cli/reset-fresh-db.php --dry-run
 *   php cli/reset-fresh-db.php --confirm-fresh-reset --backup-file=/var/backups/online-exam/pre_reset.sql
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    die('CLI access only.');
}

$args = array_slice($argv, 1);
$dryRun = in_array('--dry-run', $args, true);
$confirmed = in_array('--confirm-fresh-reset', $args, true);
$nonInteractiveOk = in_array('--yes-i-verified-backup', $args, true);
$backupFile = null;

foreach ($args as $a) {
    if (str_starts_with($a, '--backup-file=')) {
        $backupFile = substr($a, strlen('--backup-file='));
    }
}

if (!$dryRun && !$confirmed) {
    fwrite(STDERR, "Refusing to run without explicit flag.\n");
    fwrite(STDERR, "Preview counts:  php cli/reset-fresh-db.php --dry-run\n");
    fwrite(STDERR, "Execute reset:   php cli/reset-fresh-db.php --confirm-fresh-reset --backup-file=/path/to/backup.sql\n");
    exit(1);
}

require_once __DIR__ . '/../includes/db.php';

try {
    $pdo = migration_db(false);
} catch (Throwable $e) {
    fwrite(STDERR, "FATAL: Unable to connect with migration/reset database credentials: " . $e->getMessage() . "\n");
    exit(1);
}

// Child-to-parent order respects foreign keys without disabling checks.
$tablesToClear = [
    'answer_corrections',
    'exam_interruptions',
    'retake_requests',
    'attempt_answers',
    'attempts',
    'batch_students',
    'exam_batches',
    'question_versions',
    'quiz_config_history',
    'options',
    'questions',
    'import_batches',
    'quizzes',
    'master_questions',
    'feedback',
    'audit_logs',
    'login_attempts',
    'registration_attempts',
    'users',
];

$tablesToPreserve = [
    'schema_migrations',
    'subjects',
    'subject_units',
    'system_settings',
];

$knownTables = array_merge($tablesToClear, $tablesToPreserve);
$actualTables = $pdo->query("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE' ORDER BY TABLE_NAME")->fetchAll(PDO::FETCH_COLUMN);
$unknownTables = array_values(array_diff($actualTables, $knownTables));

// Explicit allow-list of permitted foreign-key relationships (table.column -> referenced_table : DELETE_RULE).
// Destructive reset refuses to execute if ANY unexpected foreign-key relationship exists.
$allowedForeignKeys = [
    'answer_corrections.attempt_id->attempts:CASCADE',
    'answer_corrections.corrected_by->users:RESTRICT',
    'answer_corrections.question_id->questions:CASCADE',
    'attempts.quiz_id->quizzes:CASCADE',
    'attempts.user_id->users:CASCADE',
    'attempt_answers.attempt_id->attempts:CASCADE',
    'attempt_answers.question_id->questions:CASCADE',
    'attempt_answers.selected_option_id->options:SET NULL',
    'batch_students.assigned_by->users:SET NULL',
    'batch_students.batch_id->exam_batches:CASCADE',
    'batch_students.user_id->users:CASCADE',
    'exam_batches.created_by->users:SET NULL',
    'exam_batches.quiz_id->quizzes:CASCADE',
    'exam_interruptions.attempt_id->attempts:CASCADE',
    'exam_interruptions.quiz_id->quizzes:CASCADE',
    'exam_interruptions.user_id->users:CASCADE',
    'feedback.user_id->users:SET NULL',
    'import_batches.quiz_id->quizzes:CASCADE',
    'import_batches.uploaded_by->users:SET NULL',
    'master_questions.subject_id->subjects:RESTRICT',
    'options.question_id->questions:CASCADE',
    'questions.quiz_id->quizzes:CASCADE',
    'question_versions.changed_by->users:SET NULL',
    'question_versions.question_id->questions:CASCADE',
    'quizzes.created_by->users:SET NULL',
    'quizzes.subject_id->subjects:RESTRICT',
    'quiz_config_history.changed_by->users:SET NULL',
    'quiz_config_history.quiz_id->quizzes:CASCADE',
    'retake_requests.attempt_id->attempts:CASCADE',
    'retake_requests.quiz_id->quizzes:CASCADE',
    'retake_requests.user_id->users:CASCADE',
    'subjects.created_by->users:SET NULL',
    'subject_units.subject_id->subjects:CASCADE',
    'system_settings.updated_by->users:SET NULL',
];

$fks = $pdo->query("
    SELECT k.TABLE_NAME, k.COLUMN_NAME, k.REFERENCED_TABLE_NAME, r.DELETE_RULE
    FROM information_schema.KEY_COLUMN_USAGE k
    JOIN information_schema.REFERENTIAL_CONSTRAINTS r
      ON r.CONSTRAINT_SCHEMA = k.TABLE_SCHEMA AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME AND r.TABLE_NAME = k.TABLE_NAME
    WHERE k.TABLE_SCHEMA = DATABASE() AND k.REFERENCED_TABLE_NAME IS NOT NULL
    ORDER BY k.TABLE_NAME, k.COLUMN_NAME
")->fetchAll();

$actualFkKeys = [];
foreach ($fks as $fk) {
    $actualFkKeys[] = "{$fk['TABLE_NAME']}.{$fk['COLUMN_NAME']}->{$fk['REFERENCED_TABLE_NAME']}:{$fk['DELETE_RULE']}";
}
$unexpectedFks = array_values(array_diff($actualFkKeys, $allowedForeignKeys));

echo "=== Fresh Database Reset Plan (" . ($dryRun ? 'DRY RUN — NO CHANGES' : 'EXECUTING') . ") ===\n";
echo "Active database tables discovered: " . count($actualTables) . "\n";
echo "Foreign keys verified: " . count($fks) . " (" . count($unexpectedFks) . " unexpected)\n";

if ($unknownTables) {
    fwrite(STDERR, "WARNING: Unclassified table(s) detected: " . implode(', ', $unknownTables) . "\n");
    if (!$dryRun) {
        fwrite(STDERR, "FATAL: Refusing to reset with unclassified tables present. Update cli/reset-fresh-db.php after reviewing them.\n");
        exit(1);
    }
}

if ($unexpectedFks) {
    fwrite(STDERR, "WARNING: Unexpected foreign-key relationship(s) detected:\n");
    foreach ($unexpectedFks as $ufk) {
        fwrite(STDERR, "  - {$ufk}\n");
    }
    if (!$dryRun) {
        fwrite(STDERR, "FATAL: Refusing to reset with unexpected foreign-key relationships present. Review schema and update allow-list in cli/reset-fresh-db.php.\n");
        exit(1);
    }
}

echo "\nTables to CLEAR:\n";
$existingClear = [];
foreach ($tablesToClear as $t) {
    if (!in_array($t, $actualTables, true)) {
        echo sprintf("  %-24s (missing — skipped)\n", $t);
        continue;
    }
    $cnt = (int) $pdo->query("SELECT COUNT(*) FROM `{$t}`")->fetchColumn();
    echo sprintf("  %-24s %6d row(s)\n", $t, $cnt);
    $existingClear[] = $t;
}

echo "\nTables to PRESERVE:\n";
foreach ($tablesToPreserve as $t) {
    if (!in_array($t, $actualTables, true)) {
        echo sprintf("  %-24s (missing)\n", $t);
        continue;
    }
    $cnt = (int) $pdo->query("SELECT COUNT(*) FROM `{$t}`")->fetchColumn();
    echo sprintf("  %-24s %6d row(s)\n", $t, $cnt);
}

if ($dryRun) {
    echo "\nDry run complete. No data was modified.\n";
    exit(0);
}

// Verify backup file exists, is non-empty, and lives outside the public web root.
if ($backupFile === null || trim($backupFile) === '') {
    fwrite(STDERR, "FATAL: --backup-file=/path/outside/webroot/backup.sql is required before resetting.\n");
    exit(1);
}
$realBackup = realpath($backupFile);
$realWebRoot = realpath(__DIR__ . '/..');
if ($realBackup === false || !is_file($realBackup) || filesize($realBackup) < 1024) {
    fwrite(STDERR, "FATAL: Backup file does not exist or is too small (< 1 KB): {$backupFile}\n");
    exit(1);
}
if ($realWebRoot !== false && str_starts_with(strtolower($realBackup), strtolower($realWebRoot . DIRECTORY_SEPARATOR))) {
    fwrite(STDERR, "FATAL: Backup file must be stored OUTSIDE the application web root!\n");
    exit(1);
}

echo "\nVerified off-webroot backup: {$realBackup} (" . filesize($realBackup) . " bytes)\n";

if (!$nonInteractiveOk) {
    fwrite(STDOUT, "Type RESET-FRESH-DB to permanently clear all operational rows: ");
    $reply = trim((string) fgets(STDIN));
    if ($reply !== 'RESET-FRESH-DB') {
        fwrite(STDERR, "Aborted. Confirmation phrase did not match.\n");
        exit(1);
    }
}

$hasColumn = static function (PDO $conn, string $table, string $column): bool {
    $st = $conn->prepare('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?');
    $st->execute([$table, $column]);
    return ((int) $st->fetchColumn()) > 0;
};

$pdo->beginTransaction();
try {
    // Null out FK references from preserved tables to users before clearing users.
    if (in_array('subjects', $actualTables, true) && $hasColumn($pdo, 'subjects', 'created_by')) {
        $pdo->exec('UPDATE `subjects` SET `created_by` = NULL WHERE `created_by` IS NOT NULL');
    }
    if (in_array('system_settings', $actualTables, true) && $hasColumn($pdo, 'system_settings', 'updated_by')) {
        $pdo->exec('UPDATE `system_settings` SET `updated_by` = NULL WHERE `updated_by` IS NOT NULL');
    }

    foreach ($existingClear as $t) {
        $pdo->exec("DELETE FROM `{$t}`");
    }

    // Keep only Subject 316313 after dependent question/quiz rows are cleared.
    if (in_array('subjects', $actualTables, true)) {
        $pdo->exec("DELETE FROM `subjects` WHERE `course_code` <> '316313'");
        $pdo->exec("UPDATE `subjects` SET `is_active` = 1 WHERE `course_code` = '316313'");
    }

    // Reset baseline operational settings cleanly.
    if (in_array('system_settings', $actualTables, true)) {
        $defaults = [
            'institution_name'             => 'DY Patil Polytechnic, Ambi',
            'fixed_department'             => 'Computer Engineering',
            'fixed_academic_year'          => '2025-26',
            'fixed_course_code'            => '316313',
            'fixed_subject_name'           => 'Emerging Trends in Computer Engineering and Information Technology',
            'registration_open'            => '0',
            'registration_closes_at'       => '',
            'default_passing_percent'      => '50',
            'default_max_tab_switches'     => '3',
            'default_integrity_policy'     => 'warn',
            'require_superadmin_mfa'       => '1',
            'expected_bulk_bank_size'      => '250',
            'default_max_attempts'         => '1',
            'max_duration_minutes'         => '240',
            'min_duration_minutes'         => '10',
            'allow_student_retake_request' => '1',
        ];
        $up = $pdo->prepare('INSERT INTO `system_settings` (`setting_key`, `setting_value`, `updated_by`) VALUES (?, ?, NULL) ON DUPLICATE KEY UPDATE `setting_value` = VALUES(`setting_value`), `updated_by` = NULL');
        foreach ($defaults as $k => $v) {
            $up->execute([$k, $v]);
        }
    }

    $pdo->commit();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, "ERROR: Fresh reset failed and was rolled back: " . $e->getMessage() . "\n");
    exit(1);
}

// Note: ALTER TABLE causes implicit commit in MySQL/MariaDB, so reset AUTO_INCREMENT after commit.
foreach ($existingClear as $t) {
    try {
        $pdo->exec("ALTER TABLE `{$t}` AUTO_INCREMENT = 1");
    } catch (Throwable $e) {
        fwrite(STDERR, "Note: AUTO_INCREMENT reset skipped for {$t}: " . $e->getMessage() . "\n");
    }
}

echo "\n=== Post-Reset Verification ===\n";
foreach (array_merge($existingClear, $tablesToPreserve) as $t) {
    if (!in_array($t, $actualTables, true)) {
        continue;
    }
    $cnt = (int) $pdo->query("SELECT COUNT(*) FROM `{$t}`")->fetchColumn();
    echo sprintf("  %-24s %6d row(s)\n", $t, $cnt);
}
echo "\nFresh database reset complete. Preserved schema_migrations, Subject 316313, subject_units, and baseline system_settings.\n";
