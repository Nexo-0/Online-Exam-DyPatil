<?php
/**
 * Teacher Admin — Subject- & Syllabus-Isolated Question Bank Selector & Snapshot Manager.
 *
 * GUARANTEES:
 *   - Strictly scoped to the examination's `subject_id` AND active syllabus scope
 *     (`subject_units.syllabus_enabled` + `allowed_topics_json`).
 *   - Retired/inactive questions and out-of-syllabus units/topics CANNOT enter an exam
 *     (enforced server-side across random, Hamilton balanced, and manual commits).
 *   - Snapshot locking uses `SELECT ... FOR UPDATE`, validates exact question count,
 *     4 options per question, and 1 correct option per question inside a transaction
 *     BEFORE setting `is_locked_snapshot = 1`.
 */
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

$admin = require_teacher();
$pdo = db();
$errors = [];
start_session();

$subjects = $pdo->query('SELECT id, course_code, name FROM subjects WHERE is_active = 1 ORDER BY course_code ASC')->fetchAll();

// ---------- CREATE NEW UNLOCKED EXAM DRAFT (MANDATORY SUBJECT) ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'create_draft') {
    verify_csrf();
    $subId     = (int) ($_POST['new_subject_id'] ?? 0);
    $title     = clean_string($_POST['new_title'] ?? '', 150);
    $qCount    = max(1, min(1000, (int) ($_POST['new_q_count'] ?? 50)));
    $durRaw    = trim((string) ($_POST['new_duration'] ?? ''));
    $duration  = $durRaw === '' ? null : max(1, min(480, (int) $durRaw));
    $marksPerQ = max(0.25, min(100.0, (float) ($_POST['new_marks'] ?? 1)));
    $totalCalc = round($qCount * $marksPerQ, 2);
    $pmRaw     = trim((string) ($_POST['new_passing_marks'] ?? ''));
    $negEn     = isset($_POST['new_neg_enabled']) ? 1 : 0;
    $negVal    = $negEn ? max(0.0, min(50.0, (float) ($_POST['new_neg_value'] ?? 0))) : 0.0;
    $selMethod = in_array($_POST['new_method'] ?? '', ['manual', 'balanced_auto'], true) ? $_POST['new_method'] : 'manual';

    $subChk = $pdo->prepare('SELECT id, course_code, name FROM subjects WHERE id = ? AND is_active = 1 LIMIT 1');
    $subChk->execute([$subId]);
    $subRow = $subChk->fetch();

    if (!$subRow) {
        $errors[] = 'Subject selection is mandatory when creating a new examination.';
    } elseif (mb_strlen($title) < 3) {
        $errors[] = 'Examination title must be at least 3 characters.';
    } elseif ($pmRaw === '' || !is_numeric($pmRaw) || (float) $pmRaw < 0 || (float) $pmRaw > $totalCalc) {
        $errors[] = 'Enter passing marks explicitly between 0 and ' . format_score($totalCalc) . '.';
    } else {
        $pmVal = round((float) $pmRaw, 2);
        $ppDerived = $totalCalc > 0 ? (int) round(($pmVal * 100.0) / $totalCalc) : 0;
        $rules = get_subject_syllabus_rules($pdo, $subId);
        $actSt = $pdo->prepare("SELECT unit, topic FROM master_questions WHERE subject_id = ? AND status = 'active'");
        $actSt->execute([$subId]);
        $eligibleCnt = 0;
        foreach ($actSt->fetchAll() as $ar) {
            if (is_question_syllabus_eligible($rules, (string) $ar['unit'], (string) $ar['topic'])) {
                $eligibleCnt++;
            }
        }
        if ($qCount > $eligibleCnt && $eligibleCnt > 0) {
            $errors[] = "Only {$eligibleCnt} syllabus-eligible active question(s) are currently available for {$subRow['course_code']}. Import more or adjust question count.";
        } else {
            $pdo->prepare("
                INSERT INTO quizzes (subject_id, course_code, subject, title, duration_minutes, passing_marks, passing_percent,
                                     is_published, is_locked_snapshot, policy_locked, is_archived, expected_question_count,
                                     marks_per_question, negative_marking_enabled, negative_marking_value, selection_method,
                                     max_tab_switches, integrity_policy, require_fullscreen, max_attempts, allow_retake_requests, created_by)
                VALUES (?,?,?,?,?,?,?,0,0,0,0,?,?,?,?,?,?,?,1,1,1,?)
            ")->execute([
                $subId, $subRow['course_code'], $subRow['name'], $title, $duration, $pmVal, $ppDerived,
                $qCount, $marksPerQ, $negEn, $negVal, $selMethod,
                3, 'auto_submit', $admin['id'],
            ]);
            $newQuizId = (int) $pdo->lastInsertId();
            audit_log($admin, 'quiz_draft_created', 'quiz', $newQuizId, null, [
                'subject_id' => $subId, 'title' => $title, 'expected_question_count' => $qCount,
            ]);
            flash('success', "Created draft '{$title}' for Subject {$subRow['course_code']}. Select {$qCount} eligible question(s) below.");
            redirect('admin/master-bank.php?quiz=' . $newQuizId);
        }
    }
}

$quizzes = $pdo->query("
    SELECT q.id, q.subject_id, q.title, q.is_published, q.is_locked_snapshot, q.is_archived,
           q.expected_question_count, q.marks_per_question, q.negative_marking_enabled, q.negative_marking_value,
           s.course_code AS sub_code, s.name AS sub_name,
           (SELECT COUNT(*) FROM questions WHERE quiz_id = q.id AND is_active = 1) AS qcount,
           (SELECT COUNT(*) FROM attempts WHERE quiz_id = q.id) AS acount
    FROM quizzes q
    LEFT JOIN subjects s ON s.id = q.subject_id
    ORDER BY q.is_archived ASC, q.created_at DESC
")->fetchAll();

$selectedQuizId = (int) ($_GET['quiz'] ?? $_POST['quiz_id'] ?? 0);
if ($selectedQuizId <= 0 && $quizzes) {
    foreach ($quizzes as $qz) {
        if (!empty($qz['subject_id']) && empty($qz['is_locked_snapshot']) && (int) $qz['is_published'] === 0 && empty($qz['is_archived'])) {
            $selectedQuizId = (int) $qz['id'];
            break;
        }
    }
    if ($selectedQuizId <= 0) {
        $selectedQuizId = (int) $quizzes[0]['id'];
    }
}

$targetQuiz = null;
foreach ($quizzes as $qz) {
    if ((int) $qz['id'] === $selectedQuizId) { $targetQuiz = $qz; break; }
}

$examSubjectId = $targetQuiz && !empty($targetQuiz['subject_id']) ? (int) $targetQuiz['subject_id'] : 0;
$targetCount = $targetQuiz ? max(1, (int) ($targetQuiz['expected_question_count'] ?? 50)) : 50;
$isLocked = $targetQuiz && (!empty($targetQuiz['is_locked_snapshot']) || (int) $targetQuiz['is_published'] === 1 || (int) $targetQuiz['acount'] > 0);
$isLegacyUnassigned = ($targetQuiz && $examSubjectId === 0);
$syllabusRules = $examSubjectId > 0 ? get_subject_syllabus_rules($pdo, $examSubjectId) : [];

// Helper to load syllabus-eligible active questions excluding selected previous exams of same subject
$fetchEligibleCandidates = function (array $excludeQuizIds) use ($pdo, $examSubjectId, $syllabusRules): array {
    $excludedMqIds = [];
    if ($excludeQuizIds) {
        $ph = implode(',', array_fill(0, count($excludeQuizIds), '?'));
        $exStmt = $pdo->prepare("
            SELECT DISTINCT qs.master_question_id
            FROM questions qs
            JOIN quizzes qz ON qz.id = qs.quiz_id
            WHERE qz.id IN ($ph) AND qz.subject_id = ? AND qs.master_question_id IS NOT NULL
        ");
        $exStmt->execute(array_merge($excludeQuizIds, [$examSubjectId]));
        $excludedMqIds = array_map('intval', $exStmt->fetchAll(PDO::FETCH_COLUMN));
    }
    $candSql = "SELECT id, unit, topic, difficulty FROM master_questions WHERE subject_id = ? AND status = 'active'";
    $candArgs = [$examSubjectId];
    if ($excludedMqIds) {
        $phE = implode(',', array_fill(0, count($excludedMqIds), '?'));
        $candSql .= " AND id NOT IN ($phE)";
        $candArgs = array_merge($candArgs, $excludedMqIds);
    }
    $candStmt = $pdo->prepare($candSql);
    $candStmt->execute($candArgs);
    $out = [];
    foreach ($candStmt->fetchAll() as $row) {
        if (is_question_syllabus_eligible($syllabusRules, (string) $row['unit'], (string) $row['topic'])) {
            $out[] = $row;
        }
    }
    return $out;
};

// ---------- AUTO-SELECT (HAMILTON BALANCED) OR RANDOM SELECT (CSPRNG) ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($_POST['action'] ?? '', ['auto_select', 'random_select'], true)) {
    verify_csrf();
    $mode = (string) $_POST['action'];
    if (!$targetQuiz || $isLegacyUnassigned || $isLocked) {
        $errors[] = 'Cannot select questions for a locked or legacy unassigned examination.';
    } else {
        $excludeQuizIds = array_values(array_unique(array_map('intval', $_POST['exclude_quiz_ids'] ?? [])));
        $candidates = $fetchEligibleCandidates($excludeQuizIds);

        if (count($candidates) < $targetCount) {
            flash('error', 'Insufficient eligible active questions in the current syllabus (' . count($candidates) . " eligible, {$targetCount} required). Import questions or adjust syllabus scope.");
        } elseif ($mode === 'random_select') {
            $shuffled = crypto_shuffle($candidates);
            $picked = array_map(fn($r) => (int) $r['id'], array_slice($shuffled, 0, $targetCount));
            $_SESSION['_mb_draft_selection'][$selectedQuizId] = $picked;
            $_SESSION['_mb_clear_storage'][$selectedQuizId] = true;
            flash('success', "Randomly selected {$targetCount} eligible questions (CSPRNG). Review and click Save & Lock Snapshot.");
        } else {
            $unitWeights = [];
            foreach ($syllabusRules as $uName => $uCfg) {
                if ($uCfg['enabled']) {
                    $unitWeights[$uName] = $uCfg['weightage_marks'];
                }
            }
            $res = allocate_hamilton_balanced($candidates, $targetCount, $unitWeights);
            if ($res['shortfall'] > 0) {
                flash('error', 'Insufficient eligible questions for balanced allocation (' . count($res['ids']) . " available, {$targetCount} required).");
            } else {
                $_SESSION['_mb_draft_selection'][$selectedQuizId] = $res['ids'];
                $_SESSION['_mb_clear_storage'][$selectedQuizId] = true;
                $diffStr = "Easy: {$res['diff_counts']['easy']}, Medium: {$res['diff_counts']['medium']}, Hard: {$res['diff_counts']['hard']}";
                flash('success', "Hamilton balanced selection generated {$targetCount} eligible questions ({$diffStr}). Review and click Save & Lock Snapshot.");
            }
        }
        redirect('admin/master-bank.php?quiz=' . $selectedQuizId);
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'clear_draft_selection') {
    verify_csrf();
    unset($_SESSION['_mb_draft_selection'][$selectedQuizId]);
    $_SESSION['_mb_clear_storage'][$selectedQuizId] = true;
    flash('success', 'Draft question selection cleared.');
    redirect('admin/master-bank.php?quiz=' . $selectedQuizId);
}

// ---------- COMMIT & VERIFY SNAPSHOT LOCK (STRICT DB-LEVEL ENFORCEMENT) ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'commit_selection') {
    verify_csrf();
    $selectedIds = array_values(array_unique(array_map('intval', $_POST['mq_ids'] ?? [])));

    if (!$targetQuiz || $isLegacyUnassigned) {
        $errors[] = 'Cannot modify snapshot for a missing or legacy unassigned examination.';
    } elseif ($isLocked) {
        $errors[] = 'This examination snapshot is locked and immutable.';
    } elseif (count($selectedIds) !== $targetCount) {
        $errors[] = "You must select exactly {$targetCount} unique question(s) (currently selected: " . count($selectedIds) . ').';
    } else {
        $ph = implode(',', array_fill(0, count($selectedIds), '?'));
        $mqStmt = $pdo->prepare("SELECT * FROM master_questions WHERE id IN ($ph) AND subject_id = ? AND status = 'active'");
        $mqStmt->execute(array_merge($selectedIds, [$examSubjectId]));
        $pickedRows = $mqStmt->fetchAll();

        $ineligible = [];
        foreach ($pickedRows as $pr) {
            if (!is_question_syllabus_eligible($syllabusRules, (string) $pr['unit'], (string) $pr['topic'])) {
                $ineligible[] = (int) $pr['id'];
            }
        }

        if (count($pickedRows) !== $targetCount) {
            $errors[] = 'Cross-subject, retired/inactive, or missing question IDs rejected server-side.';
            audit_log($admin, 'cross_subject_selection_blocked', 'quiz', $selectedQuizId, null, [
                'expected_subject_id' => $examSubjectId,
                'submitted_count' => count($selectedIds),
                'valid_active_in_subject' => count($pickedRows),
            ]);
        } elseif ($ineligible) {
            $errors[] = count($ineligible) . ' selected question(s) fall outside the active syllabus scope (excluded unit or topic). Selection rejected server-side.';
            audit_log($admin, 'ineligible_question_selection_blocked', 'quiz', $selectedQuizId, null, [
                'ineligible_ids' => array_slice($ineligible, 0, 20),
                'ineligible_count' => count($ineligible),
            ]);
        } else {
            $pdo->beginTransaction();
            try {
                // Row-level lock prevents duplicate submissions / concurrent snapshot races
                $lk = $pdo->prepare('SELECT is_locked_snapshot, is_published FROM quizzes WHERE id = ? FOR UPDATE');
                $lk->execute([$selectedQuizId]);
                $lkRow = $lk->fetch();
                if (!$lkRow || !empty($lkRow['is_locked_snapshot']) || (int) $lkRow['is_published'] === 1) {
                    throw new RuntimeException('Snapshot is already locked or examination is published.');
                }

                $attCnt = $pdo->prepare('SELECT COUNT(*) FROM attempts WHERE quiz_id = ?');
                $attCnt->execute([$selectedQuizId]);
                if ((int) $attCnt->fetchColumn() > 0) {
                    throw new RuntimeException('Cannot replace questions on an examination that already has attempts.');
                }

                $pdo->prepare('DELETE FROM questions WHERE quiz_id = ?')->execute([$selectedQuizId]);
                $marksPerQ = round(max(0.25, (float) ($targetQuiz['marks_per_question'] ?? 1)), 2);

                $insQ = $pdo->prepare('
                    INSERT INTO questions (quiz_id, master_question_id, text, explanation, subject, unit, topic, difficulty, marks, is_active, position, content_hash, updated_by)
                    VALUES (?,?,?,?,?,?,?,?,?,1,?,?,?)
                ');
                $insO = $pdo->prepare('INSERT INTO options (question_id, text, is_correct, position) VALUES (?,?,?,?)');

                $pos = 0;
                $letters = ['A', 'B', 'C', 'D'];
                foreach (crypto_shuffle($pickedRows) as $m) {
                    $pos++;
                    $insQ->execute([
                        $selectedQuizId, (int) $m['id'], $m['question'], $m['explanation'],
                        $m['subject'], $m['unit'], $m['topic'], $m['difficulty'],
                        $marksPerQ, $pos, $m['content_hash'], $admin['id'],
                    ]);
                    $newQid = (int) $pdo->lastInsertId();
                    $opts = [$m['option_a'], $m['option_b'], $m['option_c'], $m['option_d']];
                    $key = strtoupper(trim((string) $m['correct_answer']));
                    if (!in_array($key, $letters, true)) {
                        throw new RuntimeException("Invalid correct_answer key on master question #{$m['id']}.");
                    }
                    foreach ($opts as $oi => $ot) {
                        if (trim((string) $ot) === '') {
                            throw new RuntimeException("Blank option on master question #{$m['id']}.");
                        }
                        $insO->execute([$newQid, $ot, $key === $letters[$oi] ? 1 : 0, $oi + 1]);
                    }
                }

                // Post-insert verification inside transaction BEFORE locking
                $vQ = $pdo->prepare('SELECT COUNT(*) FROM questions WHERE quiz_id = ? AND is_active = 1');
                $vQ->execute([$selectedQuizId]);
                if ((int) $vQ->fetchColumn() !== $targetCount) {
                    throw new RuntimeException('Snapshot verification failed: saved question count mismatch.');
                }
                $vO = $pdo->prepare('
                    SELECT COUNT(*) FROM (
                      SELECT q.id, COUNT(o.id) AS oc, SUM(o.is_correct) AS cc
                      FROM questions q
                      LEFT JOIN options o ON o.question_id = q.id
                      WHERE q.quiz_id = ? AND q.is_active = 1
                      GROUP BY q.id
                      HAVING oc <> 4 OR cc <> 1
                    ) AS bad
                ');
                $vO->execute([$selectedQuizId]);
                if ((int) $vO->fetchColumn() > 0) {
                    throw new RuntimeException('Snapshot verification failed: one or more questions lack 4 options or exactly 1 correct answer.');
                }

                $pdo->prepare('UPDATE quizzes SET is_locked_snapshot = 1, expected_question_count = ? WHERE id = ?')
                    ->execute([$targetCount, $selectedQuizId]);

                $pdo->commit();
                unset($_SESSION['_mb_draft_selection'][$selectedQuizId]);
                $_SESSION['_mb_clear_storage'][$selectedQuizId] = true;
                audit_log($admin, 'exam_snapshot_locked', 'quiz', $selectedQuizId, null, [
                    'subject_id' => $examSubjectId,
                    'selected_count' => $targetCount,
                    'verified_options' => $targetCount * 4,
                ]);
                flash('success', "Verified and locked independent {$targetCount}-question snapshot for '{$targetQuiz['title']}'.");
                redirect('admin/master-bank.php?quiz=' . $selectedQuizId);
            } catch (Throwable $e) {
                $pdo->rollBack();
                error_log('master-bank commit: ' . $e->getMessage());
                $errors[] = 'Failed to lock snapshot safely; all changes rolled back.';
            }
        }
    }
}

// ---------- LOAD STRICTLY SUBJECT- & SYLLABUS-ELIGIBLE MASTER BANK ----------
$allMaster = [];
$retiredCount = 0;
$excludedBySyllabusCount = 0;
$units = [];
$topics = [];
$usageByMq = [];
$currentQuizMqIds = [];
$sameSubjectOtherExams = [];

if ($examSubjectId > 0) {
    $retSt = $pdo->prepare("SELECT COUNT(*) FROM master_questions WHERE subject_id = ? AND status = 'inactive'");
    $retSt->execute([$examSubjectId]);
    $retiredCount = (int) $retSt->fetchColumn();

    $mqSt = $pdo->prepare("SELECT id, question, option_a, option_b, option_c, option_d, correct_answer, explanation, unit, topic, difficulty, marks FROM master_questions WHERE subject_id = ? AND status = 'active' ORDER BY unit, difficulty, id");
    $mqSt->execute([$examSubjectId]);
    foreach ($mqSt->fetchAll() as $row) {
        if (!is_question_syllabus_eligible($syllabusRules, (string) $row['unit'], (string) $row['topic'])) {
            $excludedBySyllabusCount++;
            continue;
        }
        $allMaster[] = $row;
        $units[$row['unit']] = true;
        $topics[$row['topic']] = true;
    }
    $units = array_keys($units); sort($units);
    $topics = array_keys($topics); sort($topics);

    $exQ = $pdo->prepare('
        SELECT qs.quiz_id, qs.master_question_id, qz.title
        FROM questions qs
        JOIN quizzes qz ON qz.id = qs.quiz_id
        WHERE qz.subject_id = ? AND qs.is_active = 1 AND qs.master_question_id IS NOT NULL
    ');
    $exQ->execute([$examSubjectId]);
    foreach ($exQ->fetchAll() as $eq) {
        $mqId = (int) $eq['master_question_id'];
        $qzId = (int) $eq['quiz_id'];
        $usageByMq[$mqId][$qzId] = (string) $eq['title'];
        if ($qzId === $selectedQuizId) {
            $currentQuizMqIds[$mqId] = true;
        }
    }

    if (!$isLocked && !empty($_SESSION['_mb_draft_selection'][$selectedQuizId])) {
        foreach ($_SESSION['_mb_draft_selection'][$selectedQuizId] as $sid) {
            $currentQuizMqIds[(int) $sid] = true;
        }
    }

    foreach ($quizzes as $qz) {
        if ((int) ($qz['subject_id'] ?? 0) === $examSubjectId && (int) $qz['id'] !== $selectedQuizId && (int) $qz['qcount'] > 0) {
            $sameSubjectOtherExams[] = $qz;
        }
    }
}

$eligibleCount = count($allMaster);
$clearClientStorage = !empty($_SESSION['_mb_clear_storage'][$selectedQuizId]);
unset($_SESSION['_mb_clear_storage'][$selectedQuizId]);
$pageTitle = 'Question Bank & Snapshot Selection';
include __DIR__ . '/../includes/header.php';
$adminActive = 'master_bank';
include __DIR__ . '/_nav.php';
?>
<div class="container">
  <div class="page-header">
    <div>
      <div class="dypp-eyebrow mb-1">Syllabus-Scoped Question Bank</div>
      <h3 class="mb-0">Question Bank &amp; Exam Snapshots</h3>
      <p class="text-muted small mb-0">
        <?php if ($isLegacyUnassigned): ?>
          Legacy / Unassigned examination (preserved read-only).
        <?php elseif ($targetQuiz): ?>
          Subject: <strong><?= e($targetQuiz['sub_code'] . ' — ' . $targetQuiz['sub_name']) ?></strong>
          &middot; Eligible: <strong><?= $eligibleCount ?></strong>
          &middot; Excluded by syllabus: <strong><?= $excludedBySyllabusCount ?></strong>
          &middot; Retired: <strong><?= $retiredCount ?></strong>
          &middot; Required: <strong><?= $targetCount ?></strong>
        <?php endif; ?>
      </p>
    </div>
    <div class="d-flex flex-wrap gap-2 align-items-center">
      <form method="get">
        <select name="quiz" class="form-select" onchange="this.form.submit()">
          <?php foreach ($quizzes as $qz):
            $lockedFlag = (!empty($qz['is_locked_snapshot']) || (int) $qz['is_published'] === 1 || (int) $qz['acount'] > 0);
            $subLabel = !empty($qz['sub_code']) ? $qz['sub_code'] : 'Legacy';
          ?>
            <option value="<?= (int) $qz['id'] ?>" <?= $selectedQuizId === (int) $qz['id'] ? 'selected' : '' ?>>
              #<?= (int) $qz['id'] ?> [<?= e($subLabel) ?>] · <?= e($qz['title']) ?> (<?= (int) $qz['qcount'] ?>/<?= (int) ($qz['expected_question_count'] ?? 50) ?> · <?= $lockedFlag ? 'Locked' : 'Draft' ?>)
            </option>
          <?php endforeach; ?>
        </select>
      </form>
      <a href="<?= e(base_url('admin/subjects.php' . ($examSubjectId > 0 ? '?subject=' . $examSubjectId : ''))) ?>" class="btn btn-outline-secondary btn-sm">
        <i class="bi bi-sliders me-1"></i> Syllabus Scope
      </a>
      <button type="button" class="btn btn-primary btn-sm" data-bs-toggle="modal" data-bs-target="#newDraftModal">
        <i class="bi bi-plus-circle me-1"></i> New Exam Draft
      </button>
    </div>
  </div>

  <?php foreach ($errors as $err): ?>
    <div class="alert alert-danger py-2 small"><?= e($err) ?></div>
  <?php endforeach; ?>

  <?php if ($isLegacyUnassigned): ?>
    <div class="alert alert-secondary small">
      <strong>Legacy / Unassigned Examination:</strong> This examination has no assigned subject ID and is preserved strictly to protect historical attempts.
    </div>
  <?php else: ?>
    <?php if ($isLocked): ?>
      <div class="alert alert-warning d-flex flex-wrap justify-content-between align-items-center gap-2 small">
        <div>
          <i class="bi bi-lock-fill me-1"></i>
          <strong><?= e($targetQuiz['title']) ?></strong> snapshot is verified and locked with <strong><?= (int) $targetQuiz['qcount'] ?></strong> active question(s).
          Master bank changes and retired questions will never alter it.
        </div>
        <button type="button" class="btn btn-sm btn-dark" data-bs-toggle="modal" data-bs-target="#newDraftModal">Create New Exam Draft</button>
      </div>
    <?php else: ?>
      <form method="post" class="card p-3 mb-3 border-start border-4" style="border-left-color:var(--dypp-gold) !important">
        <?= csrf_field() ?>
        <input type="hidden" name="quiz_id" value="<?= $selectedQuizId ?>">
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
          <div>
            <div class="fw-bold small"><i class="bi bi-shuffle text-maroon me-1"></i> Automated Selection (Eligible Active Syllabus Only)</div>
            <div class="small text-muted">
              Available: <strong><?= $eligibleCount ?></strong> &middot; Required: <strong><?= $targetCount ?></strong>.
              <?php if ($eligibleCount < $targetCount): ?>
                <span class="text-danger fw-semibold">Import <?= $targetCount - $eligibleCount ?> more eligible question(s) before locking.</span>
              <?php endif; ?>
            </div>
          </div>
          <div class="d-flex flex-wrap gap-2">
            <button type="submit" name="action" value="auto_select" class="btn btn-sm btn-charcoal" <?= $eligibleCount < $targetCount ? 'disabled' : '' ?>>Hamilton Balanced (<?= $targetCount ?>)</button>
            <button type="submit" name="action" value="random_select" class="btn btn-sm btn-outline-dark" <?= $eligibleCount < $targetCount ? 'disabled' : '' ?>>Random Pick (<?= $targetCount ?>)</button>
            <button type="submit" name="action" value="clear_draft_selection" class="btn btn-sm btn-outline-secondary">Clear Pick</button>
          </div>
        </div>
        <?php if ($sameSubjectOtherExams): ?>
          <div class="mt-2 pt-2 border-top d-flex flex-wrap align-items-center gap-3 small">
            <span class="text-muted fw-semibold">Exclude previous exam(s) in <?= e($targetQuiz['sub_code']) ?>:</span>
            <?php foreach ($sameSubjectOtherExams as $oe): ?>
              <label class="form-check-label d-inline-flex align-items-center gap-1">
                <input type="checkbox" class="form-check-input mt-0" name="exclude_quiz_ids[]" value="<?= (int) $oe['id'] ?>">
                #<?= (int) $oe['id'] ?> <?= e($oe['title']) ?> (<?= (int) $oe['qcount'] ?> Qs)
              </label>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>
      </form>
    <?php endif; ?>

    <div class="card p-3 mb-3 sticky-top" style="top:68px;z-index:1010">
      <div class="row g-2 align-items-center">
        <div class="col-md-3"><input type="search" id="mbSearch" class="form-control form-control-sm" placeholder="Search question or topic…"></div>
        <div class="col-md-2">
          <select id="mbUnit" class="form-select form-select-sm">
            <option value="">All eligible units</option>
            <?php foreach ($units as $u): ?><option value="<?= e($u) ?>"><?= e(explode(' - ', $u)[0]) ?></option><?php endforeach; ?>
          </select>
        </div>
        <div class="col-md-2">
          <select id="mbTopic" class="form-select form-select-sm">
            <option value="">All eligible topics</option>
            <?php foreach ($topics as $t): ?><option value="<?= e($t) ?>"><?= e($t) ?></option><?php endforeach; ?>
          </select>
        </div>
        <div class="col-md-1">
          <select id="mbDiff" class="form-select form-select-sm">
            <option value="">Diff</option>
            <option value="easy">Easy</option><option value="medium">Medium</option><option value="hard">Hard</option>
          </select>
        </div>
        <div class="col-md-2">
          <select id="mbState" class="form-select form-select-sm">
            <option value="">Eligible (<?= $eligibleCount ?>)</option>
            <option value="selected">Selected only</option>
            <option value="unselected">Not selected</option>
            <option value="unused_elsewhere">Unused elsewhere</option>
          </select>
        </div>
        <div class="col-md-2 text-md-end">
          <span class="badge fs-6 bg-dark tabular-nums" id="mbCount">0 / <?= $targetCount ?></span>
        </div>
      </div>
      <?php if (!$isLocked): ?>
        <div class="mt-2 text-end">
          <button type="submit" form="mbForm" class="btn btn-primary btn-sm" id="mbSubmitBtn" disabled>
            <i class="bi bi-lock-fill me-1"></i> Verify &amp; Lock <?= $targetCount ?>-Question Snapshot
          </button>
        </div>
      <?php endif; ?>
    </div>

    <form method="post" id="mbForm" data-confirm-submit="Verify and lock these exact <?= $targetCount ?> eligible questions for this examination? Locked snapshots cannot be modified.">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="commit_selection">
      <input type="hidden" name="quiz_id" value="<?= $selectedQuizId ?>">
      <div class="card overflow-hidden">
        <div class="table-responsive" style="max-height:60vh">
          <table class="table table-sm table-hover align-middle mb-0" id="mbTable">
            <thead class="sticky-top">
              <tr><th style="width:42px">Pick</th><th>Question</th><th>Unit / Topic</th><th>Usage</th><th>Diff</th><th class="text-center">Key</th><th></th></tr>
            </thead>
            <tbody>
              <?php if (!$allMaster): ?>
                <tr>
                  <td colspan="7" class="text-center text-muted py-5">
                    <i class="bi bi-inbox fs-2 opacity-50 d-block mb-2"></i>
                    Active syllabus question bank is clean (0 eligible active questions; <?= $retiredCount ?> retired, <?= $excludedBySyllabusCount ?> excluded by syllabus).
                    <div class="mt-2"><a href="<?= e(base_url('admin/import-questions.php?subject=' . $examSubjectId)) ?>" class="btn btn-sm btn-primary">Import New Question CSV</a></div>
                  </td>
                </tr>
              <?php endif; ?>
              <?php foreach ($allMaster as $m):
                $mqId = (int) $m['id'];
                $inCurrent = isset($currentQuizMqIds[$mqId]);
                $otherExams = [];
                foreach ($usageByMq[$mqId] ?? [] as $qzId => $qzTitle) {
                    if ($qzId !== $selectedQuizId) $otherExams[] = '#' . $qzId . ' ' . $qzTitle;
                }
              ?>
                <tr data-unit="<?= e($m['unit']) ?>" data-topic="<?= e($m['topic']) ?>" data-diff="<?= e($m['difficulty']) ?>"
                    data-other-used="<?= $otherExams ? '1' : '0' ?>" data-text="<?= e(mb_strtolower($m['question'] . ' ' . $m['topic'])) ?>"
                    class="<?= $inCurrent ? 'table-success bg-opacity-25' : '' ?>">
                  <td><input type="checkbox" class="form-check-input mq-chk" name="mq_ids[]" value="<?= $mqId ?>" <?= $inCurrent ? 'checked' : '' ?> <?= $isLocked ? 'disabled' : '' ?>></td>
                  <td class="small">
                    <div class="fw-medium"><?= e($m['question']) ?></div>
                    <div class="text-muted" style="font-size:0.74rem">
                      A) <?= e(mb_substr($m['option_a'], 0, 36)) ?> &middot; B) <?= e(mb_substr($m['option_b'], 0, 36)) ?> &middot;
                      C) <?= e(mb_substr($m['option_c'], 0, 36)) ?> &middot; D) <?= e(mb_substr($m['option_d'], 0, 36)) ?>
                    </div>
                  </td>
                  <td class="small text-muted"><div><?= e(explode(' - ', $m['unit'])[0]) ?></div><div style="font-size:0.72rem"><?= e($m['topic']) ?></div></td>
                  <td class="small">
                    <?php if ($inCurrent): ?><span class="badge bg-success"><?= $isLocked ? 'In snapshot' : 'Selected' ?></span><?php endif; ?>
                    <?php if ($otherExams): ?><span class="badge text-bg-light border" title="<?= e(implode(', ', $otherExams)) ?>">Used (<?= count($otherExams) ?>)</span>
                    <?php elseif (!$inCurrent): ?><span class="text-muted" style="font-size:0.74rem">Unused</span><?php endif; ?>
                  </td>
                  <td><span class="badge bg-<?= $m['difficulty'] === 'hard' ? 'danger' : ($m['difficulty'] === 'medium' ? 'warning text-dark' : 'success') ?>"><?= e($m['difficulty']) ?></span></td>
                  <td class="text-center"><span class="badge bg-dark"><?= e($m['correct_answer']) ?></span></td>
                  <td>
                    <button type="button" class="btn btn-sm btn-outline-secondary py-0 px-2 preview-btn"
                      data-q="<?= e($m['question']) ?>" data-a="<?= e($m['option_a']) ?>" data-b="<?= e($m['option_b']) ?>"
                      data-c="<?= e($m['option_c']) ?>" data-d="<?= e($m['option_d']) ?>" data-ans="<?= e($m['correct_answer']) ?>"
                      data-exp="<?= e($m['explanation'] ?: '—') ?>" data-meta="<?= e($m['unit'] . ' · ' . $m['topic']) ?>">
                      <i class="bi bi-eye"></i>
                    </button>
                  </td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      </div>
    </form>
  <?php endif; ?>
</div>

<!-- Create Draft Modal -->
<div class="modal fade" id="newDraftModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered">
    <form method="post" class="modal-content">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="create_draft">
      <div class="modal-header"><h5 class="modal-title fw-bold">Create New Examination Draft</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
      <div class="modal-body">
        <div class="row g-3">
          <div class="col-12">
            <label class="form-label">Subject *</label>
            <select name="new_subject_id" class="form-select" required>
              <option value="">— Select canonical subject —</option>
              <?php foreach ($subjects as $sub): ?>
                <option value="<?= (int) $sub['id'] ?>" <?= $examSubjectId === (int) $sub['id'] ? 'selected' : '' ?>><?= e($sub['course_code']) ?> — <?= e($sub['name']) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="col-12">
            <label class="form-label">Examination Name *</label>
            <input name="new_title" class="form-control" required placeholder="e.g. Unit Test 1">
          </div>
          <div class="col-6"><label class="form-label">Number of Questions *</label><input type="number" name="new_q_count" class="form-control" min="1" max="1000" value="50" required></div>
          <div class="col-6"><label class="form-label">Duration (min)</label><input type="number" name="new_duration" class="form-control" min="1" max="480" placeholder="Undecided"></div>
          <div class="col-4"><label class="form-label">Marks / Q</label><input type="number" step="0.25" name="new_marks" class="form-control" min="0.25" value="1"></div>
          <div class="col-4"><label class="form-label">Passing Marks *</label><input type="number" step="0.25" name="new_passing_marks" class="form-control" min="0" required placeholder="Required"></div>
          <div class="col-4"><label class="form-label">Method</label><select name="new_method" class="form-select"><option value="manual">Manual</option><option value="balanced_auto">Balanced Auto</option></select></div>
          <div class="col-12">
            <label class="form-label">Negative Marking (Optional)</label>
            <div class="input-group"><span class="input-group-text"><input class="form-check-input mt-0" type="checkbox" name="new_neg_enabled" value="1"></span><input type="number" step="0.25" min="0" name="new_neg_value" class="form-control" value="0"></div>
          </div>
        </div>
      </div>
      <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button><button type="submit" class="btn btn-primary">Create Draft</button></div>
    </form>
  </div>
</div>

<!-- Preview Modal -->
<div class="modal fade" id="mqPreviewModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered">
    <div class="modal-content">
      <div class="modal-header"><h6 class="modal-title fw-bold" id="prevMeta">Preview</h6><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
      <div class="modal-body small"><p class="fw-semibold fs-6 mb-3" id="prevQ"></p><ul class="list-group mb-3" id="prevOpts"></ul><div class="p-2 px-3 rounded bg-soft"><strong>Explanation:</strong> <span id="prevExp"></span></div></div>
    </div>
  </div>
</div>

<script>
window.addEventListener('DOMContentLoaded', () => {
  const TARGET = <?= $targetCount ?>;
  const QUIZ_ID = <?= $selectedQuizId ?>;
  const isLocked = <?= $isLocked ? 'true' : 'false' ?>;
  const hasServerSelection = <?= !empty($_SESSION['_mb_draft_selection'][$selectedQuizId]) ? 'true' : 'false' ?>;
  const clearStorageNow = <?= $clearClientStorage ? 'true' : 'false' ?>;
  const storageKey = `dypp_mb_sel_${QUIZ_ID}`;

  const rows = Array.from(document.querySelectorAll('#mbTable tbody tr[data-unit]'));
  const chks = Array.from(document.querySelectorAll('.mq-chk'));
  const countEl = document.getElementById('mbCount');
  const submitBtn = document.getElementById('mbSubmitBtn');
  if (!countEl) return;

  const saveManualSelection = () => {
    if (isLocked) return;
    try {
      const picked = chks.filter(c => c.checked).map(c => c.value);
      sessionStorage.setItem(storageKey, JSON.stringify(picked));
    } catch (_) {}
  };

  if (clearStorageNow || isLocked) {
    try { sessionStorage.removeItem(storageKey); } catch (_) {}
  } else if (!hasServerSelection) {
    try {
      const raw = sessionStorage.getItem(storageKey);
      if (raw) {
        const saved = new Set(JSON.parse(raw).map(String));
        if (saved.size > 0) {
          chks.forEach(c => {
            c.checked = saved.has(String(c.value));
            c.closest('tr')?.classList.toggle('table-success', c.checked);
            c.closest('tr')?.classList.toggle('bg-opacity-25', c.checked);
          });
        }
      }
    } catch (_) {}
  }

  const updateCount = () => {
    const n = chks.filter(c => c.checked).length;
    countEl.textContent = isLocked ? `${n} / ${TARGET} (Locked)` : `${n} / ${TARGET}`;
    countEl.className = 'badge fs-6 tabular-nums ' + (isLocked ? 'bg-secondary' : (n === TARGET ? 'bg-success' : (n > TARGET ? 'bg-danger' : 'bg-dark')));
    if (submitBtn) submitBtn.disabled = (n !== TARGET);
  };
  const applyFilter = () => {
    const q = (document.getElementById('mbSearch')?.value || '').trim().toLowerCase();
    const u = document.getElementById('mbUnit')?.value || '';
    const t = document.getElementById('mbTopic')?.value || '';
    const d = document.getElementById('mbDiff')?.value || '';
    const st = document.getElementById('mbState')?.value || '';
    rows.forEach(r => {
      const chk = r.querySelector('.mq-chk');
      let ok = (!q || r.dataset.text.includes(q)) && (!u || r.dataset.unit === u) && (!t || r.dataset.topic === t) && (!d || r.dataset.diff === d);
      if (ok && st === 'selected') ok = chk.checked;
      if (ok && st === 'unselected') ok = !chk.checked;
      if (ok && st === 'unused_elsewhere') ok = (r.dataset.otherUsed === '0');
      r.style.display = ok ? '' : 'none';
    });
  };
  ['mbSearch','mbUnit','mbTopic','mbDiff','mbState'].forEach(id => {
    const el = document.getElementById(id);
    if (el) { el.addEventListener('input', applyFilter); el.addEventListener('change', applyFilter); }
  });
  chks.forEach(c => c.addEventListener('change', () => {
    c.closest('tr')?.classList.toggle('table-success', c.checked);
    c.closest('tr')?.classList.toggle('bg-opacity-25', c.checked);
    saveManualSelection();
    updateCount();
  }));

  // Update count FIRST so preview modal init can never block selection counter/lock button.
  updateCount();

  // Lazy Bootstrap Modal initialization (safe with deferred bootstrap.bundle.min.js)
  const pmEl = document.getElementById('mqPreviewModal');
  if (pmEl) {
    document.querySelectorAll('.preview-btn').forEach(btn => {
      btn.addEventListener('click', () => {
        document.getElementById('prevMeta').textContent = btn.dataset.meta;
        document.getElementById('prevQ').textContent = btn.dataset.q;
        document.getElementById('prevExp').textContent = btn.dataset.exp;
        const ul = document.getElementById('prevOpts'); ul.innerHTML = '';
        [['A', btn.dataset.a], ['B', btn.dataset.b], ['C', btn.dataset.c], ['D', btn.dataset.d]].forEach(([L, txt]) => {
          const li = document.createElement('li');
          const isAns = btn.dataset.ans === L;
          li.className = 'list-group-item' + (isAns ? ' list-group-item-success fw-semibold' : '');
          li.textContent = `${L}. ${txt}` + (isAns ? '  ✓ Correct Key' : '');
          ul.appendChild(li);
        });
        if (window.bootstrap && window.bootstrap.Modal) {
          window.bootstrap.Modal.getOrCreateInstance(pmEl).show();
        }
      });
    });
  }
});
</script>
<?php include __DIR__ . '/../includes/footer.php'; ?>
