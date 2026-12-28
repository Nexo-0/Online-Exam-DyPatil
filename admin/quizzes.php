<?php
/**
 * Teacher Admin — Examinations CRUD & Per-Exam Policy Configuration.
 *
 * GUARANTEES:
 *   - Every policy (passing %, duration, question count, marks/Q, negative marking,
 *     max attempts, tab-switch warning limit, integrity policy, availability window,
 *     retake request availability) is configured independently per examination.
 *   - Global settings supply hard safety limits / optional form starting values and
 *     never silently override an examination's configured policy.
 *   - Published / policy-locked examination policies are IMMUTABLE to Teacher Admin
 *     (enforced server-side). Changes require Super Admin override workflow.
 *   - Permanent delete is permitted ONLY when attempt_count === 0 (for drafts or
 *     published exams). Exams with attempts can ONLY be archived/cancelled.
 */
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

$admin  = require_teacher();
$pdo    = db();
$action = (string) ($_GET['action'] ?? $_POST['action'] ?? 'list');
$id     = (int) ($_GET['id'] ?? $_POST['id'] ?? 0);
$errors = [];

$hasExtendedQuiz = db_has_column('quizzes', 'instructions');
$hasPolicyLock   = db_has_column('quizzes', 'policy_locked');
$hasArchived     = db_has_column('quizzes', 'is_archived');
$hasRetakeFlag   = db_has_column('quizzes', 'allow_retake_requests');

$hardMinDur = max(1, (int) get_setting('min_duration_minutes', '1'));
$hardMaxDur = max($hardMinDur, (int) get_setting('max_duration_minutes', '480'));

// Helper: convert DB timestamp to HTML datetime-local input value
function to_dt_local(?string $dbVal): string
{
    if (!$dbVal) return '';
    $ts = strtotime($dbVal);
    return $ts !== false ? date('Y-m-d\TH:i', $ts) : '';
}

// Helper: parse datetime-local input to SQL DATETIME or null
function from_dt_local(?string $raw): ?string
{
    $raw = trim((string) $raw);
    if ($raw === '') return null;
    $ts = strtotime($raw);
    return $ts !== false ? date('Y-m-d H:i:s', $ts) : null;
}

// ---------- CREATE NEW VERSION / DRAFT FROM EXISTING ----------
if ($action === 'new_version' && $id > 0) {
    require_post();
    verify_csrf();
    $orig = $pdo->prepare('SELECT * FROM quizzes WHERE id = ? LIMIT 1');
    $orig->execute([$id]);
    $oRow = $orig->fetch();
    if ($oRow) {
        $newTitle = clean_string($oRow['title'] . ' (New Draft)', 150);
        $pdo->prepare("
            INSERT INTO quizzes (subject_id, title, tag, subject, course_code, intro, instructions, duration_minutes, passing_marks, passing_percent,
                                 is_published, is_locked_snapshot, policy_locked, is_archived, expected_question_count,
                                 marks_per_question, negative_marking_enabled, negative_marking_value, selection_method,
                                 max_tab_switches, integrity_policy, require_fullscreen, max_attempts, allow_retake_requests, created_by)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, 0, 0, 0, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ")->execute([
            $oRow['subject_id'] ?: null, $newTitle, $oRow['tag'], $oRow['subject'], $oRow['course_code'],
            $oRow['intro'], $oRow['instructions'], $oRow['duration_minutes'],
            $oRow['passing_marks'] !== null ? (float) $oRow['passing_marks'] : null,
            (int) $oRow['passing_percent'],
            (int) ($oRow['expected_question_count'] ?? 50),
            (float) ($oRow['marks_per_question'] ?? 1.00),
            (int) ($oRow['negative_marking_enabled'] ?? 0),
            (float) ($oRow['negative_marking_value'] ?? 0.00),
            $oRow['selection_method'] ?? 'manual',
            (int) ($oRow['max_tab_switches'] ?? 3), $oRow['integrity_policy'] ?? 'warn',
            (int) ($oRow['require_fullscreen'] ?? 0), (int) ($oRow['max_attempts'] ?? 1),
            (int) ($oRow['allow_retake_requests'] ?? 1), $admin['id'],
        ]);
        $newId = (int) $pdo->lastInsertId();
        audit_log($admin, 'quiz_new_version_draft_created', 'quiz', $newId, ['source_quiz_id' => $id]);
        flash('success', "Created new unlocked examination draft '{$newTitle}'. Review policies and select its questions.");
        redirect('admin/quizzes.php?action=edit&id=' . $newId);
    }
    redirect('admin/quizzes.php');
}

// ---------- ARCHIVE / CANCEL (FOR EXAMS WITH ATTEMPTS OR SAFE RETIREMENT) ----------
if ($action === 'archive' && $id > 0 && $hasArchived) {
    require_post();
    verify_csrf();
    $st = $pdo->prepare('SELECT id, title, is_published, is_archived FROM quizzes WHERE id = ? LIMIT 1');
    $st->execute([$id]);
    $row = $st->fetch();
    if ($row && empty($row['is_archived'])) {
        $pdo->prepare('UPDATE quizzes SET is_archived = 1, is_published = 0, archived_at = NOW(), archived_by = ? WHERE id = ?')
            ->execute([$admin['id'], $id]);
        audit_log($admin, 'quiz_archived', 'quiz', $id, $row, ['is_archived' => 1, 'is_published' => 0]);
        flash('success', "Examination '{$row['title']}' archived. All historical attempts, scores, and audit records are preserved.");
    }
    redirect('admin/quizzes.php');
}

// ---------- UNARCHIVE / RESTORE & REACTIVATE (LIFECYCLE ONLY — POLICIES & SNAPSHOT STAY LOCKED) ----------
if (in_array($action, ['unarchive', 'restore'], true) && $id > 0 && $hasArchived) {
    require_post();
    verify_csrf();
    $st = $pdo->prepare('SELECT id, title, is_published, is_archived, is_locked_snapshot, policy_locked, duration_minutes, expected_question_count, starts_at, ends_at FROM quizzes WHERE id = ? LIMIT 1');
    $st->execute([$id]);
    $row = $st->fetch();
    if ($row && (!empty($row['is_archived']) || (empty($row['is_published']) && !empty($row['is_locked_snapshot'])))) {
        $qcSt = $pdo->prepare('SELECT COUNT(*) FROM questions WHERE quiz_id = ? AND is_active = 1');
        $qcSt->execute([$id]);
        $activeQ = (int) $qcSt->fetchColumn();
        $expectedQ = max(1, (int) ($row['expected_question_count'] ?? 1));
        $hasValidDur = !empty($row['duration_minutes']) && (int) $row['duration_minutes'] > 0;
        $snapReady = !empty($row['is_locked_snapshot']) && $activeQ === $expectedQ;

        $startTs = !empty($row['starts_at']) ? strtotime((string) $row['starts_at']) : null;
        $endTs   = !empty($row['ends_at']) ? strtotime((string) $row['ends_at']) : null;
        $windowInvalid = ($startTs !== null && $endTs !== null && $endTs <= $startTs);
        $windowExpired = ($endTs !== null && $endTs < time());

        if ($windowInvalid) {
            flash('error', "Cannot restore '{$row['title']}' as live: its availability end time is before its start time.");
            redirect('admin/quizzes.php');
        }

        // Only make published/live when snapshot, duration, and window are all valid.
        // Policies and question snapshot columns are NEVER unlocked or modified here.
        $newPublished = ($snapReady && $hasValidDur && !$windowExpired) ? 1 : 0;

        $pdo->prepare('UPDATE quizzes SET is_archived = 0, is_published = ?, archived_at = NULL, archived_by = NULL WHERE id = ?')
            ->execute([$newPublished, $id]);

        audit_log($admin, 'quiz_restored', 'quiz', $id,
            ['is_archived' => (int) $row['is_archived'], 'is_published' => (int) $row['is_published']],
            ['is_archived' => 0, 'is_published' => $newPublished, 'policies_preserved' => true, 'snapshot_preserved' => true]
        );

        if ($newPublished === 1) {
            $winNote = (!empty($row['starts_at']) || !empty($row['ends_at']))
                ? ' Previous availability window preserved.'
                : '';
            flash('success', "Examination '{$row['title']}' restored and made active.{$winNote} All policies, locked question snapshot, and historical records remain unchanged.");
        } else {
            $why = $windowExpired
                ? 'its configured availability end time has already passed'
                : (!$hasValidDur ? 'its duration is not configured' : 'its question snapshot is incomplete');
            flash('warning', "Examination '{$row['title']}' unarchived as unpublished because {$why}. All historical records remain unchanged.");
        }
    }
    redirect('admin/quizzes.php');
}

// ---------- PERMANENT DELETE (STRICTLY ZERO ATTEMPTS ONLY — NO EXCEPTIONS) ----------
if ($action === 'delete' && $id > 0) {
    require_post();
    verify_csrf();
    $qRow = $pdo->prepare('SELECT id, title, is_published FROM quizzes WHERE id = ? LIMIT 1');
    $qRow->execute([$id]);
    $quizMeta = $qRow->fetch();
    if (!$quizMeta) {
        flash('error', 'Examination not found.');
        redirect('admin/quizzes.php');
    }

    $acStmt = $pdo->prepare('SELECT COUNT(*) FROM attempts WHERE quiz_id = ?');
    $acStmt->execute([$id]);
    $attemptCount = (int) $acStmt->fetchColumn();

    if ($attemptCount > 0) {
        flash('error', "Cannot permanently delete '{$quizMeta['title']}' because {$attemptCount} attempt record(s) exist. Archive/Cancel it instead to preserve examination history.");
        audit_log($admin, 'quiz_delete_blocked_has_attempts', 'quiz', $id, null, ['attempt_count' => $attemptCount]);
        redirect('admin/quizzes.php');
    }

    $pdo->prepare('DELETE FROM quizzes WHERE id = ?')->execute([$id]);
    audit_log($admin, 'quiz_deleted', 'quiz', $id, $quizMeta, null);
    flash('success', "Examination '{$quizMeta['title']}' permanently deleted.");
    redirect('admin/quizzes.php');
}

// ---------- CREATE / EDIT ----------
if ($action === 'new' || $action === 'edit') {
    $editing = null;
    $attemptCountEdit = 0;
    if ($action === 'edit') {
        $stmt = $pdo->prepare('SELECT * FROM quizzes WHERE id = ? LIMIT 1');
        $stmt->execute([$id]);
        $editing = $stmt->fetch();
        if (!$editing) {
            flash('error', 'Examination not found.');
            redirect('admin/quizzes.php');
        }
        $ac = $pdo->prepare('SELECT COUNT(*) FROM attempts WHERE quiz_id = ?');
        $ac->execute([$id]);
        $attemptCountEdit = (int) $ac->fetchColumn();
    }

    $isPolicyImmutable = $editing && ((int) $editing['is_published'] === 1 || ($hasPolicyLock && !empty($editing['policy_locked'])) || $attemptCountEdit > 0);
    $subjectsList = $pdo->query('SELECT id, course_code, name FROM subjects WHERE is_active = 1 ORDER BY course_code ASC')->fetchAll();

    // Starting form values — NO hardcoded default passing marks! Preselect ?subject= when provided.
    $preSubjectId = (int) ($_GET['subject'] ?? 0);
    $vals = $editing ?: [
        'subject_id'               => $preSubjectId > 0 ? $preSubjectId : 0,
        'title'                    => '',
        'tag'                      => '',
        'subject'                  => '',
        'course_code'              => '',
        'intro'                    => '',
        'instructions'             => '',
        'duration_minutes'         => '',
        'passing_marks'            => '',
        'passing_percent'          => 0,
        'is_published'             => 0,
        'is_archived'              => 0,
        'expected_question_count'  => 50,
        'marks_per_question'       => 1.00,
        'negative_marking_enabled' => 0,
        'negative_marking_value'   => 0.00,
        'selection_method'         => 'manual',
        'max_tab_switches'         => 3,
        'integrity_policy'         => 'auto_submit',
        'require_fullscreen'       => 1,
        'max_attempts'             => 1,
        'allow_retake_requests'    => 1,
        'starts_at'                => null,
        'ends_at'                  => null,
    ];

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        verify_csrf();
        $vals['title'] = clean_string($_POST['title'] ?? '', 150);
        $vals['tag']   = clean_string($_POST['tag'] ?? '', 60);
        $vals['intro'] = clean_multiline($_POST['intro'] ?? '', 1000);
        if ($hasExtendedQuiz) {
            $vals['instructions'] = clean_multiline($_POST['instructions'] ?? '', 3000);
        }

        // Subject assignment (mandatory on new; locked on edit)
        if (!$editing) {
            $subId = (int) ($_POST['subject_id'] ?? 0);
            $subChk = $pdo->prepare('SELECT id, course_code, name FROM subjects WHERE id = ? AND is_active = 1 LIMIT 1');
            $subChk->execute([$subId]);
            $subRow = $subChk->fetch();
            if (!$subRow) {
                $errors[] = 'Please select a valid active Subject for this examination.';
            } else {
                $vals['subject_id']  = (int) $subRow['id'];
                $vals['course_code'] = (string) $subRow['course_code'];
                $vals['subject']     = (string) $subRow['name'];
            }
        } else {
            $vals['subject_id']  = $editing['subject_id'] ?? null;
            $vals['course_code'] = $editing['course_code'] ?? null;
            $vals['subject']     = $editing['subject'] ?? null;
        }

        if ($isPolicyImmutable) {
            // Strictly preserve ALL policy fields server-side when published / locked!
            $policyFields = [
                'duration_minutes', 'passing_marks', 'passing_percent', 'expected_question_count', 'marks_per_question',
                'negative_marking_enabled', 'negative_marking_value', 'selection_method',
                'max_tab_switches', 'integrity_policy', 'require_fullscreen', 'max_attempts',
                'allow_retake_requests', 'starts_at', 'ends_at', 'is_published',
            ];
            foreach ($policyFields as $pf) {
                if (array_key_exists($pf, $editing)) {
                    $vals[$pf] = $editing[$pf];
                }
            }
        } else {
            $durRaw = trim((string) ($_POST['duration_minutes'] ?? ''));
            if ($durRaw === '') {
                $vals['duration_minutes'] = null;
            } else {
                $durVal = (int) $durRaw;
                if ($durVal < $hardMinDur || $durVal > $hardMaxDur) {
                    $errors[] = "Duration must be between {$hardMinDur} and {$hardMaxDur} minutes (system safety limit).";
                }
                $vals['duration_minutes'] = $durVal;
            }

            $vals['expected_question_count']  = max(1, min(1000, (int) ($_POST['expected_question_count'] ?? 50)));
            $vals['marks_per_question']       = max(0.25, min(100.0, (float) ($_POST['marks_per_question'] ?? 1)));
            $totalMarksCalc                   = round($vals['expected_question_count'] * $vals['marks_per_question'], 2);

            // Absolute passing marks — NO hardcoded default! Required for new exams.
            $pmRaw = trim((string) ($_POST['passing_marks'] ?? ''));
            $isLegacyPctOnly = ($editing && $editing['passing_marks'] === null && $pmRaw === '');
            if ($isLegacyPctOnly) {
                $vals['passing_marks']   = null;
                $vals['passing_percent'] = (int) $editing['passing_percent'];
            } elseif ($pmRaw === '' || !is_numeric($pmRaw)) {
                $errors[] = 'Please enter passing marks explicitly (0 to ' . format_score($totalMarksCalc) . ').';
                $vals['passing_marks'] = $pmRaw;
            } else {
                $pmVal = round((float) $pmRaw, 2);
                if ($pmVal < 0 || $pmVal > $totalMarksCalc) {
                    $errors[] = 'Passing marks must be between 0 and total marks (' . format_score($totalMarksCalc) . ').';
                }
                $vals['passing_marks']   = $pmVal;
                $vals['passing_percent'] = $totalMarksCalc > 0 ? (int) round(($pmVal * 100.0) / $totalMarksCalc) : 0;
            }

            $vals['negative_marking_enabled'] = isset($_POST['negative_marking_enabled']) ? 1 : 0;
            $vals['negative_marking_value']   = $vals['negative_marking_enabled'] ? max(0.0, min(50.0, (float) ($_POST['negative_marking_value'] ?? 0))) : 0.0;
            $vals['selection_method']         = in_array($_POST['selection_method'] ?? '', ['manual', 'balanced_auto'], true) ? $_POST['selection_method'] : 'manual';
            $vals['max_attempts']             = max(0, min(50, (int) ($_POST['max_attempts'] ?? 1)));
            $vals['max_tab_switches']         = max(0, min(50, (int) ($_POST['max_tab_switches'] ?? 3)));
            $vals['integrity_policy']         = in_array($_POST['integrity_policy'] ?? '', ['log', 'warn', 'flag', 'auto_submit'], true) ? $_POST['integrity_policy'] : 'auto_submit';
            $vals['require_fullscreen']       = isset($_POST['require_fullscreen']) ? 1 : 0;
            $vals['allow_retake_requests']    = isset($_POST['allow_retake_requests']) ? 1 : 0;
            $vals['starts_at']                = from_dt_local($_POST['starts_at'] ?? '');
            $vals['ends_at']                  = from_dt_local($_POST['ends_at'] ?? '');
            $vals['is_published']             = isset($_POST['is_published']) ? 1 : 0;

            if ($vals['starts_at'] !== null && $vals['ends_at'] !== null && strtotime($vals['ends_at']) <= strtotime($vals['starts_at'])) {
                $errors[] = 'Availability end time must be after the start time.';
            }

            if ($vals['is_published'] === 1 && $vals['duration_minutes'] === null) {
                $errors[] = 'Cannot publish an examination while its duration is undecided. Set a duration first.';
                $vals['is_published'] = 0;
            }
            if ($vals['is_published'] === 1) {
                $curQCount = 0;
                $isSnapLocked = false;
                if ($editing) {
                    $qcSt = $pdo->prepare('SELECT COUNT(*) FROM questions WHERE quiz_id = ? AND is_active = 1');
                    $qcSt->execute([(int) $editing['id']]);
                    $curQCount = (int) $qcSt->fetchColumn();
                    $isSnapLocked = !empty($editing['is_locked_snapshot']);
                }
                if (!$isSnapLocked || $curQCount !== $vals['expected_question_count']) {
                    $errors[] = "Cannot publish until exactly {$vals['expected_question_count']} eligible question(s) are saved and snapshot-locked (currently {$curQCount}, locked: " . ($isSnapLocked ? 'yes' : 'no') . ').';
                    $vals['is_published'] = 0;
                }
            }
        }

        if (mb_strlen($vals['title']) < 3) {
            $errors[] = 'Examination title must be at least 3 characters.';
        }

        if (!$errors) {
            if ($editing) {
                $lockAfter = ($isPolicyImmutable || (int) $vals['is_published'] === 1) ? 1 : 0;
                $stmt = $pdo->prepare('
                    UPDATE quizzes SET title=?, tag=?, intro=?, instructions=?, duration_minutes=?, passing_marks=?, passing_percent=?,
                           is_published=?, expected_question_count=?, marks_per_question=?,
                           negative_marking_enabled=?, negative_marking_value=?, selection_method=?,
                           max_tab_switches=?, integrity_policy=?, require_fullscreen=?, max_attempts=?,
                           allow_retake_requests=?, starts_at=?, ends_at=?,
                           is_locked_snapshot = GREATEST(is_locked_snapshot, ?),
                           policy_locked = GREATEST(policy_locked, ?)
                    WHERE id=?
                ');
                $stmt->execute([
                    $vals['title'], $vals['tag'] ?: null, $vals['intro'] ?: null,
                    $vals['instructions'] ?: null, $vals['duration_minutes'],
                    $vals['passing_marks'] !== null && $vals['passing_marks'] !== '' ? (float) $vals['passing_marks'] : null,
                    (int) $vals['passing_percent'],
                    (int) $vals['is_published'], (int) $vals['expected_question_count'], (float) $vals['marks_per_question'],
                    (int) $vals['negative_marking_enabled'], (float) $vals['negative_marking_value'], $vals['selection_method'],
                    (int) $vals['max_tab_switches'], $vals['integrity_policy'], (int) $vals['require_fullscreen'],
                    (int) $vals['max_attempts'], (int) $vals['allow_retake_requests'],
                    $vals['starts_at'], $vals['ends_at'],
                    (int) $vals['is_published'], $lockAfter, $editing['id'],
                ]);
                audit_log($admin, 'quiz_updated', 'quiz', (int) $editing['id'], $editing, $vals);
                flash('success', $isPolicyImmutable ? 'Metadata saved (published examination policies remained locked).' : 'Examination policies and details saved.');
                redirect('admin/quizzes.php');
            } else {
                $stmt = $pdo->prepare('
                    INSERT INTO quizzes (subject_id, course_code, title, tag, subject, intro, instructions, duration_minutes, passing_marks, passing_percent,
                                         is_published, policy_locked, is_archived, expected_question_count, marks_per_question,
                                         negative_marking_enabled, negative_marking_value, selection_method,
                                         max_tab_switches, integrity_policy, require_fullscreen, max_attempts,
                                         allow_retake_requests, starts_at, ends_at, created_by)
                    VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)
                ');
                $stmt->execute([
                    $vals['subject_id'], $vals['course_code'], $vals['title'], $vals['tag'] ?: null, $vals['subject'] ?: null,
                    $vals['intro'] ?: null, $vals['instructions'] ?: null, $vals['duration_minutes'],
                    (float) $vals['passing_marks'], (int) $vals['passing_percent'],
                    (int) $vals['is_published'], (int) $vals['is_published'], 0,
                    (int) $vals['expected_question_count'], (float) $vals['marks_per_question'],
                    (int) $vals['negative_marking_enabled'], (float) $vals['negative_marking_value'], $vals['selection_method'],
                    (int) $vals['max_tab_switches'], $vals['integrity_policy'], (int) $vals['require_fullscreen'],
                    (int) $vals['max_attempts'], (int) $vals['allow_retake_requests'],
                    $vals['starts_at'], $vals['ends_at'], $admin['id'],
                ]);
                $newId = (int) $pdo->lastInsertId();
                audit_log($admin, 'quiz_created', 'quiz', $newId, null, $vals);
                flash('success', "Examination created with its own independent policies. Now select exactly {$vals['expected_question_count']} question(s) from the Question Bank.");
                redirect('admin/master-bank.php?quiz=' . $newId);
            }
        }
    }

    $dis = $isPolicyImmutable ? 'disabled' : '';
    $pageTitle = ($editing ? 'Edit' : 'New') . ' Examination';
    include __DIR__ . '/../includes/header.php';
    $adminActive = 'quizzes';
    include __DIR__ . '/_nav.php';
    ?>
    <div class="container">
      <a href="<?= e(base_url('admin/quizzes.php')) ?>" class="small text-decoration-none text-muted">&larr; Back to examinations</a>
      <h3 class="fw-bold mt-2 mb-3"><?= $editing ? 'Edit Examination &amp; Policies' : 'Create Examination &amp; Policies' ?></h3>

      <?php foreach ($errors as $err): ?>
        <div class="alert alert-danger py-2 small"><?= e($err) ?></div>
      <?php endforeach; ?>

      <?php if ($isPolicyImmutable): ?>
        <div class="alert alert-warning d-flex flex-wrap justify-content-between align-items-center gap-2 small">
          <div>
            <i class="bi bi-lock-fill me-1"></i>
            <strong>Policies Locked:</strong> These examination settings are locked after publication to protect fairness and historical results.
            To run a different policy or question set, create a new version draft.
          </div>
          <?php if ($editing && (!empty($editing['is_archived']) || (empty($editing['is_published']) && !empty($editing['is_locked_snapshot'])))): ?>
            <form method="post" action="<?= e(base_url('admin/quizzes.php')) ?>" class="d-inline" data-confirm-submit="Restore and reactivate '<?= e($editing['title']) ?>'? Its locked policies, question snapshot, and historical attempts will remain unchanged.">
              <?= csrf_field() ?>
              <input type="hidden" name="action" value="restore">
              <input type="hidden" name="id" value="<?= (int) $editing['id'] ?>">
              <button type="submit" class="btn btn-sm btn-success">
                <i class="bi bi-arrow-counterclockwise me-1"></i> Restore / Reactivate
              </button>
            </form>
          <?php endif; ?>
        </div>
      <?php endif; ?>

      <div class="card p-4">
        <form method="post">
          <?= csrf_field() ?>
          <h6 class="fw-bold text-maroon mb-3">1. Identity &amp; Description</h6>
          <div class="row g-3 mb-4">
            <div class="col-md-6">
              <label class="form-label">Subject *</label>
              <?php if ($editing): ?>
                <input class="form-control" value="<?= !empty($vals['course_code']) ? e($vals['course_code'] . ' — ' . ($vals['subject'] ?? '')) : 'Legacy / Unassigned' ?>" disabled>
                <div class="form-text">Subject cannot be changed after creation.</div>
              <?php else: ?>
                <select name="subject_id" class="form-select" required>
                  <option value="">— Select subject —</option>
                  <?php foreach ($subjectsList as $sub): ?>
                    <option value="<?= (int) $sub['id'] ?>" <?= (int) ($vals['subject_id'] ?? 0) === (int) $sub['id'] ? 'selected' : '' ?>>
                      <?= e($sub['course_code']) ?> — <?= e($sub['name']) ?>
                    </option>
                  <?php endforeach; ?>
                </select>
              <?php endif; ?>
            </div>
            <div class="col-md-4">
              <label class="form-label">Examination Title *</label>
              <input class="form-control" name="title" required value="<?= e($vals['title']) ?>">
            </div>
            <div class="col-md-2">
              <label class="form-label">Tag / Code</label>
              <input class="form-control" name="tag" value="<?= e($vals['tag'] ?? '') ?>" placeholder="e.g. UT1">
            </div>
            <div class="col-12">
              <label class="form-label">Short Description</label>
              <textarea class="form-control" name="intro" rows="2" data-autogrow><?= e($vals['intro'] ?? '') ?></textarea>
            </div>
            <div class="col-12">
              <label class="form-label">Student Instructions</label>
              <textarea class="form-control" name="instructions" rows="3" data-autogrow placeholder="Exam-specific instructions shown before starting."><?= e($vals['instructions'] ?? '') ?></textarea>
            </div>
          </div>

          <h6 class="fw-bold text-maroon mb-3">2. Examination Policies (Configured Per Exam)</h6>
          <div class="row g-3 mb-4">
            <div class="col-md-3">
              <label class="form-label">Number of Questions *</label>
              <input type="number" class="form-control" name="expected_question_count" id="qCountInput" min="1" max="1000" required value="<?= (int) ($vals['expected_question_count'] ?? 50) ?>" <?= $dis ?>>
            </div>
            <div class="col-md-3">
              <label class="form-label">Marks per Question *</label>
              <input type="number" step="0.25" class="form-control" name="marks_per_question" id="marksPerQInput" min="0.25" max="100" required value="<?= e(format_score($vals['marks_per_question'] ?? 1)) ?>" <?= $dis ?>>
            </div>
            <div class="col-md-3">
              <label class="form-label">Passing Marks *</label>
              <?php $pmValStr = ($vals['passing_marks'] !== null && $vals['passing_marks'] !== '') ? format_score($vals['passing_marks']) : ''; ?>
              <input type="number" step="0.25" class="form-control" name="passing_marks" id="passingMarksInput" min="0" <?= $editing && $editing['passing_marks'] === null ? '' : 'required' ?> value="<?= e($pmValStr) ?>" placeholder="Enter marks" <?= $dis ?>>
              <div class="form-text" id="totalMarksHint">
                <?php $tCalc = round((int) ($vals['expected_question_count'] ?? 50) * (float) ($vals['marks_per_question'] ?? 1), 2); ?>
                Total Marks: <strong><?= e(format_score($tCalc)) ?></strong><?= ($editing && $editing['passing_marks'] === null) ? ' · Legacy: ' . (int) $editing['passing_percent'] . '%' : '' ?>
              </div>
            </div>
            <div class="col-md-3">
              <label class="form-label">Duration (minutes)</label>
              <input type="number" class="form-control" name="duration_minutes" min="<?= $hardMinDur ?>" max="<?= $hardMaxDur ?>" value="<?= $vals['duration_minutes'] !== null && $vals['duration_minutes'] !== '' ? (int) $vals['duration_minutes'] : '' ?>" placeholder="Undecided" <?= $dis ?>>
              <div class="form-text">Bounds: <?= $hardMinDur ?>–<?= $hardMaxDur ?> min. Required before publish.</div>
            </div>
            <div class="col-md-3">
              <label class="form-label">Negative Marking</label>
              <div class="input-group">
                <span class="input-group-text">
                  <input class="form-check-input mt-0" type="checkbox" name="negative_marking_enabled" value="1" <?= !empty($vals['negative_marking_enabled']) ? 'checked' : '' ?> <?= $dis ?>>
                </span>
                <input type="number" step="0.25" min="0" max="50" class="form-control" name="negative_marking_value" value="<?= e(format_score($vals['negative_marking_value'] ?? 0)) ?>" placeholder="0.25" <?= $dis ?>>
              </div>
              <div class="form-text">Penalty deducted per wrong answer.</div>
            </div>
            <div class="col-md-3">
              <label class="form-label">Maximum Attempts</label>
              <input type="number" class="form-control" name="max_attempts" min="0" max="50" value="<?= (int) ($vals['max_attempts'] ?? 1) ?>" <?= $dis ?>>
              <div class="form-text"><code>0</code> = unlimited; <code>1+</code> = exact limit.</div>
            </div>
            <div class="col-md-3">
              <label class="form-label">Tab-Switch Warning Limit</label>
              <input type="number" class="form-control" name="max_tab_switches" min="0" max="50" value="<?= (int) ($vals['max_tab_switches'] ?? 3) ?>" <?= $dis ?>>
            </div>
            <div class="col-md-3">
              <label class="form-label">Integrity Policy</label>
              <select class="form-select" name="integrity_policy" <?= $dis ?>>
                <?php foreach (['log' => 'Log silently', 'warn' => 'Warn student', 'flag' => 'Warn & flag attempt', 'auto_submit' => 'Auto-submit at limit'] as $pk => $pl): ?>
                  <option value="<?= $pk ?>" <?= ($vals['integrity_policy'] ?? 'warn') === $pk ? 'selected' : '' ?>><?= e($pl) ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="col-md-3">
              <label class="form-label">Question Selection Method</label>
              <select class="form-select" name="selection_method" <?= $dis ?>>
                <option value="manual" <?= ($vals['selection_method'] ?? 'manual') === 'manual' ? 'selected' : '' ?>>Manual Selection</option>
                <option value="balanced_auto" <?= ($vals['selection_method'] ?? '') === 'balanced_auto' ? 'selected' : '' ?>>Hamilton Balanced Auto</option>
              </select>
            </div>
            <div class="col-md-4">
              <label class="form-label">Available From (Optional)</label>
              <input type="datetime-local" class="form-control" name="starts_at" value="<?= e(to_dt_local($vals['starts_at'] ?? null)) ?>" <?= $dis ?>>
            </div>
            <div class="col-md-4">
              <label class="form-label">Available Until (Optional)</label>
              <input type="datetime-local" class="form-control" name="ends_at" value="<?= e(to_dt_local($vals['ends_at'] ?? null)) ?>" <?= $dis ?>>
            </div>
            <div class="col-12 d-flex flex-wrap gap-4 pt-1">
              <div class="form-check">
                <input class="form-check-input" type="checkbox" name="allow_retake_requests" id="rrChk" <?= !empty($vals['allow_retake_requests']) ? 'checked' : '' ?> <?= $dis ?>>
                <label class="form-check-label small" for="rrChk">Allow students to submit retake requests</label>
              </div>
              <div class="form-check">
                <input class="form-check-input" type="checkbox" name="require_fullscreen" id="fsChk" <?= !empty($vals['require_fullscreen']) ? 'checked' : '' ?> <?= $dis ?>>
                <label class="form-check-label small" for="fsChk">Request fullscreen mode</label>
              </div>
              <div class="form-check">
                <input class="form-check-input" type="checkbox" name="is_published" id="pubChk" <?= !empty($vals['is_published']) ? 'checked' : '' ?> <?= $dis ?>>
                <label class="form-check-label small fw-semibold" for="pubChk">Publish examination (locks policies)</label>
              </div>
            </div>
          </div>

          <div class="d-flex gap-2 mt-4">
            <button class="btn btn-primary" type="submit"><i class="bi bi-save me-1"></i> Save Examination</button>
            <a class="btn btn-outline-secondary" href="<?= e(base_url('admin/quizzes.php')) ?>">Cancel</a>
          </div>
        </form>
      </div>
    </div>
    <script>
    (() => {
      const qEl = document.getElementById('qCountInput');
      const mEl = document.getElementById('marksPerQInput');
      const pmEl = document.getElementById('passingMarksInput');
      const hint = document.getElementById('totalMarksHint');
      if (!qEl || !mEl || !hint) return;
      const syncTotal = () => {
        const total = Math.round(((parseFloat(qEl.value) || 0) * (parseFloat(mEl.value) || 0)) * 100) / 100;
        hint.innerHTML = 'Total Marks: <strong>' + total + '</strong>';
        if (pmEl) pmEl.max = String(total);
      };
      qEl.addEventListener('input', syncTotal);
      mEl.addEventListener('input', syncTotal);
    })();
    </script>
    <?php include __DIR__ . '/../includes/footer.php';
    return;
}

// ---------- LIST ----------
$rows = $pdo->query('
    SELECT q.*, s.course_code AS sub_code, s.name AS sub_name,
           (SELECT COUNT(*) FROM questions WHERE quiz_id = q.id AND is_active = 1) AS qcount,
           (SELECT COUNT(*) FROM attempts  WHERE quiz_id = q.id) AS acount
    FROM quizzes q
    LEFT JOIN subjects s ON s.id = q.subject_id
    ORDER BY q.is_archived ASC, q.created_at DESC
')->fetchAll();

$pageTitle = 'Teacher Admin · Examinations';
include __DIR__ . '/../includes/header.php';
$adminActive = 'quizzes';
include __DIR__ . '/_nav.php';
?>
<div class="container">
  <div class="page-header">
    <div>
      <h3 class="mb-0">Examinations</h3>
      <p class="text-muted small mb-0">Configure per-exam policies, availability windows, question snapshots, and lifecycle status.</p>
    </div>
    <div class="d-flex gap-2">
      <a class="btn btn-outline-primary" href="<?= e(base_url('admin/import-questions.php')) ?>"><i class="bi bi-upload me-1"></i> CSV Import</a>
      <a class="btn btn-primary" href="<?= e(base_url('admin/quizzes.php?action=new')) ?>"><i class="bi bi-plus-lg me-1"></i> New Examination</a>
    </div>
  </div>

  <div class="card overflow-hidden">
    <?php if (!$rows): ?>
      <div class="p-5 text-center text-muted">No examinations created yet.</div>
    <?php else: ?>
      <div class="table-responsive">
        <table class="table table-hover align-middle">
          <thead>
            <tr>
              <th>Examination</th>
              <th>Subject</th>
              <th class="text-center">Questions</th>
              <th class="text-center">Attempts</th>
              <th class="text-center">Duration</th>
              <th class="text-center">Passing</th>
              <th class="text-center">Status</th>
              <th class="text-end">Actions</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($rows as $r):
              $archived = !empty($r['is_archived']);
              $hasAtts  = ((int) $r['acount']) > 0;
            ?>
              <tr class="<?= $archived ? 'opacity-75' : '' ?>">
                <td>
                  <div class="fw-semibold"><?= e($r['title']) ?></div>
                  <div class="small text-muted">
                    <?php if (!empty($r['starts_at']) || !empty($r['ends_at'])): ?>
                      Window: <?= !empty($r['starts_at']) ? e(date('d M H:i', strtotime($r['starts_at']))) : 'Open' ?> &rarr; <?= !empty($r['ends_at']) ? e(date('d M H:i', strtotime($r['ends_at']))) : 'No end' ?>
                    <?php else: ?>
                      <?= e($r['intro'] ? mb_substr($r['intro'], 0, 50) : 'Always open when published') ?>
                    <?php endif; ?>
                  </div>
                </td>
                <td>
                  <?php if (!empty($r['sub_code'])): ?>
                    <span class="dypp-tag"><?= e($r['sub_code']) ?></span>
                  <?php else: ?>
                    <span class="badge text-bg-light border">Legacy / Unassigned</span>
                  <?php endif; ?>
                </td>
                <td class="text-center tabular-nums"><?= (int) $r['qcount'] ?>/<?= (int) ($r['expected_question_count'] ?? 50) ?></td>
                <td class="text-center tabular-nums"><?= (int) $r['acount'] ?></td>
                <td class="text-center tabular-nums"><?= !empty($r['duration_minutes']) ? (int) $r['duration_minutes'] . 'm' : '<span class="text-warning small">TBD</span>' ?></td>
                <td class="text-center tabular-nums small">
                  <?php if ($r['passing_marks'] !== null):
                    $tM = (int) ($r['expected_question_count'] ?? 50) * (float) ($r['marks_per_question'] ?? 1);
                  ?>
                    <?= e(format_score($r['passing_marks'])) ?> / <?= e(format_score($tM)) ?>
                  <?php else: ?>
                    <?= (int) $r['passing_percent'] ?>% <span class="text-muted">(legacy)</span>
                  <?php endif; ?>
                </td>
                <td class="text-center">
                  <?php if ($archived): ?>
                    <span class="badge bg-dark">Archived</span>
                  <?php elseif ($r['is_published']): ?>
                    <span class="badge bg-success">Published</span>
                  <?php else: ?>
                    <span class="badge bg-secondary">Draft</span>
                  <?php endif; ?>
                  <?php if (!empty($r['is_locked_snapshot']) || !empty($r['policy_locked'])): ?>
                    <div class="mt-1"><span class="badge text-bg-light border small"><i class="bi bi-lock-fill"></i> Locked</span></div>
                  <?php endif; ?>
                </td>
                <td class="text-end text-nowrap">
                  <a class="btn btn-sm btn-outline-dark" href="<?= e(base_url('admin/master-bank.php?quiz=' . (int) $r['id'])) ?>" title="Question Bank Snapshot"><i class="bi bi-check2-square"></i></a>
                  <a class="btn btn-sm btn-outline-primary" href="<?= e(base_url('admin/questions.php?quiz=' . (int) $r['id'])) ?>" title="View/manage questions"><i class="bi bi-list-check"></i></a>
                  <a class="btn btn-sm btn-outline-secondary" href="<?= e(base_url('admin/quizzes.php?action=edit&id=' . (int) $r['id'])) ?>" title="Edit examination"><i class="bi bi-pencil"></i></a>
                  <form method="post" action="<?= e(base_url('admin/quizzes.php')) ?>" class="d-inline" data-confirm-submit="Create a new unlocked draft copied from '<?= e($r['title']) ?>' to configure independent policies and questions?">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="new_version">
                    <input type="hidden" name="id" value="<?= (int) $r['id'] ?>">
                    <button type="submit" class="btn btn-sm btn-outline-warning" title="Create New Version Draft"><i class="bi bi-files"></i></button>
                  </form>
                  <?php $canRestore = $archived || (empty($r['is_published']) && !empty($r['is_locked_snapshot'])); ?>
                  <?php if ($canRestore): ?>
                    <form method="post" action="<?= e(base_url('admin/quizzes.php')) ?>" class="d-inline" data-confirm-submit="Restore &amp; reactivate '<?= e($r['title']) ?>'? All locked policies, question snapshots, historical attempts, and results will remain unchanged.">
                      <?= csrf_field() ?>
                      <input type="hidden" name="action" value="restore">
                      <input type="hidden" name="id" value="<?= (int) $r['id'] ?>">
                      <button type="submit" class="btn btn-sm btn-outline-success" title="Restore / Reactivate"><i class="bi bi-arrow-counterclockwise"></i></button>
                    </form>
                  <?php endif; ?>
                  <?php if ($hasAtts): ?>
                    <?php if (!$archived): ?>
                      <form method="post" action="<?= e(base_url('admin/quizzes.php')) ?>" class="d-inline" data-confirm-submit="ARCHIVE / CANCEL '<?= e($r['title']) ?>'? This exam has <?= (int) $r['acount'] ?> attempt(s), so it cannot be deleted. Archiving hides it from students while preserving all historical attempts, scores, and audit logs.">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="archive">
                        <input type="hidden" name="id" value="<?= (int) $r['id'] ?>">
                        <button type="submit" class="btn btn-sm btn-outline-dark" title="Archive / Cancel (has attempts)"><i class="bi bi-archive"></i></button>
                      </form>
                    <?php endif; ?>
                  <?php else: ?>
                    <?php if (!$archived && !empty($r['is_published'])): ?>
                      <form method="post" action="<?= e(base_url('admin/quizzes.php')) ?>" class="d-inline" data-confirm-submit="ARCHIVE / CANCEL '<?= e($r['title']) ?>'? This hides the examination from students while preserving its locked snapshot.">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="archive">
                        <input type="hidden" name="id" value="<?= (int) $r['id'] ?>">
                        <button type="submit" class="btn btn-sm btn-outline-dark" title="Archive / Cancel"><i class="bi bi-archive"></i></button>
                      </form>
                    <?php endif; ?>
                    <form method="post" action="<?= e(base_url('admin/quizzes.php')) ?>" class="d-inline" data-confirm-submit="PERMANENTLY DELETE '<?= e($r['title']) ?>' (<?= $r['is_published'] ? 'PUBLISHED' : 'DRAFT' ?>, 0 attempts, <?= (int) $r['qcount'] ?> snapshot question(s))? This action cannot be undone. Master question bank items will remain intact.">
                      <?= csrf_field() ?>
                      <input type="hidden" name="action" value="delete">
                      <input type="hidden" name="id" value="<?= (int) $r['id'] ?>">
                      <button type="submit" class="btn btn-sm btn-outline-danger" title="Permanently Delete (0 attempts)"><i class="bi bi-trash"></i></button>
                    </form>
                  <?php endif; ?>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </div>
</div>
<?php include __DIR__ . '/../includes/footer.php'; ?>
