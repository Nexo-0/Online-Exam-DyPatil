<?php
/**
 * CLI-only Fresh Database Operational Data Reset.
 *
 * Clears all operational data (users, questions, quizzes, attempts, answers,
 * corrections, interruptions, retakes, feedback, logs, batches, import history)
 * while PRESERVING:
 * - Database & all tables, indexes, foreign keys, constraints & triggers
 * - schema_migrations (Migrations 001..010)
 * - Subject 316313 and its 5 official MSBTE syllabus units (subject_units)
 * - Baseline institutional system_settings keys
 *
 * Usage:
 *   php cli/reset-fresh-db.php --dry-run
 *   php cli/reset-fresh-db.php --confirm-fresh-reset
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    die('CLI access only.');
}

$args = array_slice($argv, 1);
$dryRun = in_array('--dry-run', $args, true);
$confirmed = in_array('--confirm-fresh-reset', $args, true);

if (!$dryRun && !$confirmed) {
    fwrite(STDERR, "Refusing to run without explicit flag.\n");
    fwrite(STDERR, "Preview counts:  php cli/reset-fresh-db.php --dry-run\n");
    fwrite(STDERR, "Execute reset:   php cli/reset-fresh-db.php --confirm-fresh-reset\n");
    exit(1);
}

require_once __DIR__ . '/../includes/db.php';
$pdo = db();

// Child-to-parent order respects foreign keys even without disabling checks.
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

echo "=== Fresh Database Reset Plan (" . ($dryRun ? 'DRY RUN — NO CHANGES' : 'EXECUTING') . ") ===\n";
echo "Tables to CLEAR:\n";
$existingClear = [];
foreach ($tablesToClear as $t) {
    if (!db_has_table($t)) {
        echo sprintf("  %-24s (missing — skipped)\n", $t);
        continue;
    }
    $cnt = (int) $pdo->query("SELECT COUNT(*) FROM `{$t}`")->fetchColumn();
    echo sprintf("  %-24s %6d row(s)\n", $t, $cnt);
    $existingClear[] = $t;
}

echo "\nTables to PRESERVE:\n";
foreach ($tablesToPreserve as $t) {
    if (!db_has_table($t)) {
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

$pdo->beginTransaction();
try {
    // Null out FK references from preserved tables to users before clearing users.
    if (db_has_table('subjects') && db_has_column('subjects', 'created_by')) {
        $pdo->exec('UPDATE `subjects` SET `created_by` = NULL WHERE `created_by` IS NOT NULL');
    }
    if (db_has_table('system_settings') && db_has_column('system_settings', 'updated_by')) {
        $pdo->exec('UPDATE `system_settings` SET `updated_by` = NULL WHERE `updated_by` IS NOT NULL');
    }

    foreach ($existingClear as $t) {
        $pdo->exec("DELETE FROM `{$t}`");
    }

    // Keep only Subject 316313 after dependent question/quiz rows are cleared.
    if (db_has_table('subjects')) {
        $pdo->exec("DELETE FROM `subjects` WHERE `course_code` <> '316313'");
        $pdo->exec("UPDATE `subjects` SET `is_active` = 1 WHERE `course_code` = '316313'");
    }

    // Reset baseline operational settings cleanly.
    if (db_has_table('system_settings')) {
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

// Note: ALTER TABLE causes implicit commit in MySQL, so reset AUTO_INCREMENT after commit.
foreach ($existingClear as $t) {
    try {
        $pdo->exec("ALTER TABLE `{$t}` AUTO_INCREMENT = 1");
    } catch (Throwable $e) {
        fwrite(STDERR, "Note: AUTO_INCREMENT reset skipped for {$t}: " . $e->getMessage() . "\n");
    }
}

echo "\n=== Post-Reset Verification ===\n";
foreach (array_merge($existingClear, $tablesToPreserve) as $t) {
    if (!db_has_table($t)) {
        continue;
    }
    $cnt = (int) $pdo->query("SELECT COUNT(*) FROM `{$t}`")->fetchColumn();
    echo sprintf("  %-24s %6d row(s)\n", $t, $cnt);
}
echo "\nFresh database reset complete. Remove config/.installed.lock if re-running install.php, or run php cli/create-superadmin.php.\n";
