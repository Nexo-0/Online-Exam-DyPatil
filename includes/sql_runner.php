<?php
/**
 * Shared Quote-Aware SQL Lexer & Strict Migration Execution Helper.
 * Used by database/migrations/migrate.php and install.php.
 *
 * - Properly handles single quotes, double quotes, backticks, backslash escapes,
 *   escaped quotes ('', "", ``), line comments (-- and #), and block comments.
 * - Fails loudly on unsupported DELIMITER directives.
 * - Checks ONLY explicit numeric MySQL/MariaDB error codes for idempotency —
 *   never swallows arbitrary errors via broad substring matching.
 */
declare(strict_types=1);

/**
 * Splits a SQL script into individual executable statements using a state machine.
 *
 * @return string[]
 */
function sql_split_statements(string $sql): array
{
    $len = strlen($sql);
    $stmts = [];
    $buf = '';
    $inSingle = false;
    $inDouble = false;
    $inBacktick = false;
    $inLineComment = false;
    $inBlockComment = false;

    for ($i = 0; $i < $len; $i++) {
        $ch = $sql[$i];
        $next = ($i + 1 < $len) ? $sql[$i + 1] : '';

        if ($inLineComment) {
            if ($ch === "\n") {
                $inLineComment = false;
                $buf .= $ch;
            }
            continue;
        }

        if ($inBlockComment) {
            if ($ch === '*' && $next === '/') {
                $inBlockComment = false;
                $i++;
            }
            continue;
        }

        if ($inSingle) {
            $buf .= $ch;
            if ($ch === '\\' && $next !== '') {
                $buf .= $next;
                $i++;
            } elseif ($ch === "'" && $next === "'") {
                $buf .= $next;
                $i++;
            } elseif ($ch === "'") {
                $inSingle = false;
            }
            continue;
        }

        if ($inDouble) {
            $buf .= $ch;
            if ($ch === '\\' && $next !== '') {
                $buf .= $next;
                $i++;
            } elseif ($ch === '"' && $next === '"') {
                $buf .= $next;
                $i++;
            } elseif ($ch === '"') {
                $inDouble = false;
            }
            continue;
        }

        if ($inBacktick) {
            $buf .= $ch;
            if ($ch === '`' && $next === '`') {
                $buf .= $next;
                $i++;
            } elseif ($ch === '`') {
                $inBacktick = false;
            }
            continue;
        }

        // Start of comments
        if ($ch === '-' && $next === '-' && ($i + 2 >= $len || ctype_space($sql[$i + 2]))) {
            $inLineComment = true;
            $i++;
            continue;
        }
        if ($ch === '#') {
            $inLineComment = true;
            continue;
        }
        if ($ch === '/' && $next === '*') {
            // Preserve executable conditional comments (/*!...*/)
            if ($i + 2 < $len && $sql[$i + 2] === '!') {
                $buf .= $ch;
                continue;
            }
            $inBlockComment = true;
            $i++;
            continue;
        }

        // Start of quoted strings / identifiers
        if ($ch === "'") {
            $inSingle = true;
            $buf .= $ch;
            continue;
        }
        if ($ch === '"') {
            $inDouble = true;
            $buf .= $ch;
            continue;
        }
        if ($ch === '`') {
            $inBacktick = true;
            $buf .= $ch;
            continue;
        }

        if ($ch === ';') {
            $trimmed = trim($buf);
            if ($trimmed !== '') {
                if (preg_match('/^DELIMITER\b/i', $trimmed)) {
                    throw new RuntimeException('Unsupported DELIMITER directive encountered in SQL file.');
                }
                $stmts[] = $trimmed;
            }
            $buf = '';
            continue;
        }

        $buf .= $ch;
    }

    if ($inSingle || $inDouble || $inBacktick || $inBlockComment) {
        throw new RuntimeException('Unterminated quote or block comment detected in SQL file.');
    }

    $tail = trim($buf);
    if ($tail !== '') {
        if (preg_match('/^DELIMITER\b/i', $tail)) {
            throw new RuntimeException('Unsupported DELIMITER directive encountered in SQL file.');
        }
        $stmts[] = $tail;
    }

    return $stmts;
}

/**
 * Returns true ONLY for explicit MySQL/MariaDB idempotent DDL error codes
 * when the matching statement type already exists. Never matches generic text.
 */
function sql_is_idempotent_ddl_error(PDOException $e, string $stmt): bool
{
    $driverCode = isset($e->errorInfo[1]) ? (int) $e->errorInfo[1] : 0;

    // 1050: Table already exists
    if ($driverCode === 1050 && preg_match('/^\s*CREATE\s+TABLE\b/i', $stmt)) {
        return true;
    }
    // 1060: Duplicate column name
    if ($driverCode === 1060 && preg_match('/^\s*ALTER\s+TABLE\b/i', $stmt)) {
        return true;
    }
    // 1061: Duplicate key/index name
    if ($driverCode === 1061 && preg_match('/^\s*(CREATE\s+(UNIQUE\s+)?INDEX|ALTER\s+TABLE)\b/i', $stmt)) {
        return true;
    }
    // 1826: Duplicate foreign key constraint name (MySQL 8 / MariaDB)
    if ($driverCode === 1826 && preg_match('/^\s*ALTER\s+TABLE\b.*\bADD\s+CONSTRAINT\b/is', $stmt)) {
        return true;
    }
    // 1005 with errno 121 (MariaDB duplicate FK constraint name on ADD CONSTRAINT ONLY)
    if ($driverCode === 1005
        && str_contains($e->getMessage(), 'errno: 121')
        && preg_match('/^\s*ALTER\s+TABLE\b.*\bADD\s+CONSTRAINT\b/is', $stmt)) {
        return true;
    }
    // 1022: Can't write; duplicate key in table (MariaDB duplicate FK name on ADD CONSTRAINT ONLY)
    if ($driverCode === 1022 && preg_match('/^\s*ALTER\s+TABLE\b.*\bADD\s+CONSTRAINT\b/is', $stmt)) {
        return true;
    }

    return false;
}

/**
 * Computes a normalized SHA-256 checksum for a migration SQL file (LF line endings).
 */
function sql_file_checksum(string $path): string
{
    $raw = file_get_contents($path);
    if ($raw === false) {
        throw new RuntimeException("Unable to read SQL file for checksum: {$path}");
    }
    $norm = str_replace(["\r\n", "\r"], "\n", $raw);
    return hash('sha256', $norm);
}

/**
 * Ensures schema_migrations exists with backwards-compatible schema plus optional checksum column.
 */
function sql_ensure_migrations_table(PDO $pdo): void
{
    $pdo->exec('
        CREATE TABLE IF NOT EXISTS `schema_migrations` (
          `filename`   VARCHAR(120) NOT NULL,
          `applied_at` TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
          PRIMARY KEY (`filename`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ');

    $hasChecksum = (int) $pdo->query(
        "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'schema_migrations' AND COLUMN_NAME = 'checksum'"
    )->fetchColumn();

    if ($hasChecksum === 0) {
        $pdo->exec('ALTER TABLE `schema_migrations` ADD COLUMN `checksum` CHAR(64) NULL DEFAULT NULL AFTER `filename`');
    }
}

/**
 * Post-migration structural sanity checks for known migrations (immutable verification).
 */
function sql_verify_migration_outcome(PDO $pdo, string $filename): void
{
    $tableExists = static function (string $t) use ($pdo): bool {
        $st = $pdo->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
        $st->execute([$t]);
        return ((int) $st->fetchColumn()) > 0;
    };
    $colExists = static function (string $t, string $c) use ($pdo): bool {
        $st = $pdo->prepare('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?');
        $st->execute([$t, $c]);
        return ((int) $st->fetchColumn()) > 0;
    };

    $checks = [
        '001_dypatil_upgrade.sql' => [
            fn() => $tableExists('answer_corrections'),
            fn() => $tableExists('exam_interruptions'),
            fn() => $tableExists('audit_logs'),
            fn() => $tableExists('system_settings'),
            fn() => $colExists('users', 'mfa_secret'),
        ],
        '002_lab_exam_system.sql' => [
            fn() => $tableExists('master_questions'),
            fn() => $tableExists('retake_requests'),
            fn() => $tableExists('registration_attempts'),
            fn() => $colExists('attempts', 'deadline_at'),
        ],
        '003_snapshot_links.sql' => [
            fn() => $colExists('questions', 'master_question_id'),
        ],
        '004_admin_test_and_results.sql' => [
            fn() => $colExists('attempts', 'attempt_type'),
            fn() => $colExists('users', 'is_test_account'),
        ],
        '005_dynamic_exam_and_optional_reason.sql' => [
            fn() => $colExists('quizzes', 'marks_per_question'),
            fn() => $colExists('quizzes', 'negative_marking_enabled'),
        ],
        '006_subject_question_banks.sql' => [
            fn() => $tableExists('subjects'),
            fn() => $tableExists('subject_units'),
            fn() => $colExists('master_questions', 'subject_id'),
            fn() => $colExists('quizzes', 'subject_id'),
        ],
        '007_admin_cleanup.sql' => [
            fn() => $colExists('users', 'deleted_at'),
            fn() => $colExists('quizzes', 'policy_locked'),
            fn() => $colExists('quizzes', 'is_archived'),
        ],
        '008_syllabus_scope.sql' => [
            fn() => $colExists('subject_units', 'syllabus_enabled'),
            fn() => $colExists('subject_units', 'allowed_topics_json'),
        ],
        '009_interruption_idempotency.sql' => [
            fn() => $colExists('exam_interruptions', 'client_event_id'),
            fn() => $colExists('exam_interruptions', 'counts_as_violation'),
        ],
        '010_passing_marks_and_subject_fix.sql' => [
            fn() => $colExists('quizzes', 'passing_marks'),
        ],
        '011_decimal_question_marks.sql' => [
            static function () use ($pdo): bool {
                $st = $pdo->prepare("SELECT DATA_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = 'marks'");
                $st->execute(['questions']);
                $t1 = strtolower((string) $st->fetchColumn());
                $st->execute(['master_questions']);
                $t2 = strtolower((string) $st->fetchColumn());
                return $t1 === 'decimal' && $t2 === 'decimal';
            },
        ],
        '012_remove_unreferenced_seeded_subject.sql' => [
            fn() => $tableExists('subjects') && $tableExists('subject_units'),
            static function () use ($pdo): bool {
                $orphans = (int) $pdo->query(
                    'SELECT COUNT(*) FROM subject_units su LEFT JOIN subjects s ON s.id = su.subject_id WHERE s.id IS NULL'
                )->fetchColumn();
                return $orphans === 0;
            },
        ],
    ];

    foreach ($checks[$filename] ?? [] as $idx => $fn) {
        if (!$fn()) {
            throw new RuntimeException("Post-migration verification failed for {$filename} (check #" . ($idx + 1) . ").");
        }
    }
}
