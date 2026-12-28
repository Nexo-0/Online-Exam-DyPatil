<?php
/**
 * Teacher Admin — Canonical Subject, Syllabus Scope & Question Bank Lifecycle Management.
 *
 * Guarantees:
 *   - "Delete Active Question Bank" retires (`status = 'inactive'`) ONLY the selected
 *     subject's active rows — NEVER physically deletes historical question records.
 *   - Preserves IDs, content, options, answer keys, content hashes, exam snapshots,
 *     attempts, submitted answers, and correction history.
 *   - Zero cross-subject impact; zero privileged role references.
 */
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

$admin = require_teacher();
$pdo = db();
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'create_subject') {
        $code = strtoupper(clean_string($_POST['course_code'] ?? '', 30));
        $name = clean_string($_POST['name'] ?? '', 150);
        $dept = clean_string($_POST['department'] ?? APP_DEPARTMENT, 100);
        $sem  = clean_string($_POST['semester'] ?? '', 30);
        $sch  = clean_string($_POST['scheme'] ?? '', 30);

        if (!preg_match('/^[A-Z0-9\-_]{2,30}$/', $code)) $errors[] = 'Course code must be 2–30 alphanumeric characters.';
        if (mb_strlen($name) < 3) $errors[] = 'Subject name must be at least 3 characters.';

        if (!$errors) {
            $dup = $pdo->prepare('SELECT id FROM subjects WHERE course_code = ? LIMIT 1');
            $dup->execute([$code]);
            if ($dup->fetch()) {
                $errors[] = "Course code {$code} already exists.";
            } else {
                $pdo->prepare('INSERT INTO subjects (course_code, name, department, semester, scheme, is_active, created_by) VALUES (?,?,?,?,?,1,?)')
                    ->execute([$code, $name, $dept ?: null, $sem ?: null, $sch ?: null, $admin['id']]);
                $sid = (int) $pdo->lastInsertId();
                audit_log($admin, 'subject_created', 'subject', $sid, null, ['course_code' => $code, 'name' => $name]);
                flash('success', "Subject {$code} created. You can now add unit weightages and import its question bank.");
                redirect('admin/subjects.php?subject=' . $sid);
            }
        }
    } elseif ($action === 'edit_subject') {
        $sid  = (int) ($_POST['subject_id'] ?? 0);
        $name = clean_string($_POST['name'] ?? '', 150);
        $dept = clean_string($_POST['department'] ?? '', 100);
        $sem  = clean_string($_POST['semester'] ?? '', 30);
        $sch  = clean_string($_POST['scheme'] ?? '', 30);
        if ($sid <= 0 || mb_strlen($name) < 3) {
            $errors[] = 'Select a valid subject and enter a name (at least 3 characters).';
        } else {
            $stCur = $pdo->prepare('SELECT id, course_code, name, department, semester, scheme FROM subjects WHERE id = ? LIMIT 1');
            $stCur->execute([$sid]);
            $before = $stCur->fetch();
            if (!$before) {
                $errors[] = 'Subject not found.';
            } else {
                $pdo->prepare('UPDATE subjects SET name = ?, department = ?, semester = ?, scheme = ? WHERE id = ?')
                    ->execute([$name, $dept ?: null, $sem ?: null, $sch ?: null, $sid]);
                audit_log($admin, 'subject_updated', 'subject', $sid, $before, [
                    'name' => $name, 'department' => $dept, 'semester' => $sem, 'scheme' => $sch,
                ]);
                flash('success', "Updated metadata for Subject {$before['course_code']}.");
                redirect('admin/subjects.php?subject=' . $sid);
            }
        }
    } elseif ($action === 'save_unit') {
        $sid = (int) ($_POST['subject_id'] ?? 0);
        $unitName = clean_string($_POST['unit_name'] ?? '', 120);
        $weight = max(0.5, min(500.0, (float) ($_POST['weightage_marks'] ?? 10)));
        $order = max(0, min(99, (int) ($_POST['sort_order'] ?? 0)));

        if ($sid <= 0 || mb_strlen($unitName) < 2) {
            $errors[] = 'Select a subject and enter a valid unit name.';
        } else {
            $pdo->prepare('
                INSERT INTO subject_units (subject_id, unit_name, weightage_marks, sort_order, is_active, syllabus_enabled)
                VALUES (?, ?, ?, ?, 1, 1)
                ON DUPLICATE KEY UPDATE weightage_marks = VALUES(weightage_marks), sort_order = VALUES(sort_order), is_active = 1
            ')->execute([$sid, $unitName, $weight, $order]);
            audit_log($admin, 'subject_unit_saved', 'subject', $sid, null, ['unit' => $unitName, 'weightage_marks' => $weight]);
            flash('success', "Saved unit weightage for '{$unitName}'.");
            redirect('admin/subjects.php?subject=' . $sid);
        }
    } elseif ($action === 'save_syllabus_scope') {
        $unitId  = (int) ($_POST['unit_id'] ?? 0);
        $sid     = (int) ($_POST['subject_id'] ?? 0);
        $enabled = isset($_POST['syllabus_enabled']) ? 1 : 0;
        $rawTopics = trim((string) ($_POST['allowed_topics'] ?? ''));

        $allowedJson = null;
        if ($rawTopics !== '') {
            // Split strictly on newlines so topic names containing commas stay intact (BUG-SUB-01)
            $parts = preg_split('/\r\n|\r|\n/', $rawTopics) ?: [];
            $clean = array_values(array_unique(array_filter(array_map('trim', $parts), fn($t) => $t !== '')));
            $allowedJson = json_encode($clean, JSON_UNESCAPED_UNICODE);
        }

        if ($unitId > 0 && $sid > 0) {
            $pdo->prepare('UPDATE subject_units SET syllabus_enabled = ?, allowed_topics_json = ? WHERE id = ? AND subject_id = ?')
                ->execute([$enabled, $allowedJson, $unitId, $sid]);
            audit_log($admin, 'syllabus_scope_updated', 'subject_unit', $unitId, null, [
                'subject_id' => $sid, 'syllabus_enabled' => $enabled, 'allowed_topics' => $allowedJson,
            ]);
            flash('success', 'Active syllabus scope updated. Only eligible units/topics can now enter examinations.');
        }
        redirect('admin/subjects.php?subject=' . $sid);
    } elseif ($action === 'retire_active_bank') {
        $sid = (int) ($_POST['subject_id'] ?? 0);
        $confirmed = !empty($_POST['confirm_retire']);

        $subSt = $pdo->prepare('SELECT id, course_code, name FROM subjects WHERE id = ? LIMIT 1');
        $subSt->execute([$sid]);
        $subRow = $subSt->fetch();

        if (!$subRow) {
            $errors[] = 'Subject not found.';
        } elseif (!$confirmed) {
            $errors[] = 'Explicit confirmation is required before retiring the active question bank.';
        } else {
            $pdo->beginTransaction();
            try {
                $cntSt = $pdo->prepare("SELECT COUNT(*) FROM master_questions WHERE subject_id = ? AND status = 'active' FOR UPDATE");
                $cntSt->execute([$sid]);
                $activeCnt = (int) $cntSt->fetchColumn();

                if ($activeCnt === 0) {
                    $pdo->rollBack();
                    flash('warning', "Subject {$subRow['course_code']} has no active questions to retire.");
                } else {
                    $pdo->prepare("UPDATE master_questions SET status = 'inactive', updated_by = ? WHERE subject_id = ? AND status = 'active'")
                        ->execute([$admin['id'], $sid]);
                    $pdo->commit();
                    audit_log($admin, 'subject_active_bank_retired', 'subject', $sid, ['active_count' => $activeCnt], [
                        'course_code'   => $subRow['course_code'],
                        'retired_count' => $activeCnt,
                        'deleted_rows'  => 0,
                    ]);
                    flash('success', "Retired {$activeCnt} active question(s) for Subject {$subRow['course_code']} (status set to inactive). All historical IDs, snapshots, attempts, and answers remain preserved.");
                }
            } catch (Throwable $e) {
                $pdo->rollBack();
                error_log('retire_active_bank: ' . $e->getMessage());
                $errors[] = 'Could not retire the active question bank. No changes were saved.';
            }
            redirect('admin/subjects.php?subject=' . $sid);
        }
    } elseif ($action === 'reactivate_retired') {
        $sid = (int) ($_POST['subject_id'] ?? 0);
        $confirmed = !empty($_POST['confirm_reactivate']);
        $ids = array_values(array_unique(array_map('intval', $_POST['reactivate_ids'] ?? [])));

        if (!$ids) {
            $errors[] = 'Select at least one retired question to reactivate.';
        } elseif (!$confirmed) {
            $rc = count($ids);
            $noun = $rc === 1 ? 'retired question' : 'retired questions';
            $errors[] = "You selected {$rc} {$noun}. Confirm reactivation using the checkbox before submitting.";
        } else {
            $rules = get_subject_syllabus_rules($pdo, $sid);
            $pdo->beginTransaction();
            try {
                $sel = $pdo->prepare("SELECT id, unit, topic, status FROM master_questions WHERE id = ? AND subject_id = ? FOR UPDATE");
                $upd = $pdo->prepare("UPDATE master_questions SET status = 'active', updated_by = ? WHERE id = ? AND subject_id = ? AND status = 'inactive'");
                $reactivated = 0;
                $blocked = 0;
                foreach ($ids as $rid) {
                    $sel->execute([$rid, $sid]);
                    $row = $sel->fetch();
                    if (!$row || $row['status'] !== 'inactive') {
                        continue;
                    }
                    if (!is_question_syllabus_eligible($rules, (string) $row['unit'], (string) $row['topic'])) {
                        $blocked++;
                        continue;
                    }
                    $upd->execute([$admin['id'], $rid, $sid]);
                    $reactivated++;
                }
                $pdo->commit();
                audit_log($admin, 'retired_questions_reactivated', 'subject', $sid, null, [
                    'reactivated' => $reactivated,
                    'blocked_out_of_syllabus' => $blocked,
                ]);
                $msg = "Reactivated {$reactivated} eligible retired question(s) (original IDs, content, and answer keys preserved).";
                if ($blocked > 0) $msg .= " {$blocked} out-of-syllabus question(s) were skipped.";
                flash($reactivated > 0 ? 'success' : 'warning', $msg);
                redirect('admin/subjects.php?subject=' . $sid . '&view=retired');
            } catch (Throwable $e) {
                $pdo->rollBack();
                error_log('reactivate_retired: ' . $e->getMessage());
                $errors[] = 'Failed to reactivate retired questions. No changes were saved.';
            }
        }
    } elseif ($action === 'toggle_subject') {
        $sid = (int) ($_POST['subject_id'] ?? 0);
        if ($sid > 0) {
            $stCur = $pdo->prepare('SELECT is_active, course_code FROM subjects WHERE id = ? LIMIT 1');
            $stCur->execute([$sid]);
            $sRow = $stCur->fetch();
            if ($sRow) {
                $newState = ((int) $sRow['is_active'] === 1) ? 0 : 1;
                $pdo->prepare('UPDATE subjects SET is_active = ? WHERE id = ?')->execute([$newState, $sid]);
                audit_log($admin, $newState ? 'subject_activated' : 'subject_deactivated', 'subject', $sid, ['is_active' => (int) $sRow['is_active']], ['is_active' => $newState]);
                flash('success', "Subject {$sRow['course_code']} marked " . ($newState ? 'Active' : 'Inactive') . '.');
            }
        }
        redirect('admin/subjects.php?subject=' . $sid);
    }
}

$subjects = $pdo->query("
    SELECT s.*,
           (SELECT COUNT(*) FROM master_questions mq WHERE mq.subject_id = s.id AND mq.status = 'active') AS q_count,
           (SELECT COUNT(*) FROM master_questions mq WHERE mq.subject_id = s.id AND mq.status = 'inactive') AS q_retired_count,
           (SELECT COUNT(*) FROM quizzes q WHERE q.subject_id = s.id) AS exam_count,
           (SELECT COUNT(*) FROM subject_units su WHERE su.subject_id = s.id AND su.is_active = 1) AS unit_count
    FROM subjects s
    ORDER BY s.course_code ASC
")->fetchAll();

$selectedSid = (int) ($_GET['subject'] ?? $_POST['subject_id'] ?? ($subjects[0]['id'] ?? 0));
$viewMode = ($_GET['view'] ?? '') === 'retired' ? 'retired' : 'overview';
$selectedSubject = null;
foreach ($subjects as $s) {
    if ((int) $s['id'] === $selectedSid) { $selectedSubject = $s; break; }
}

$units = [];
$topicsByUnit = [];
$bankStats = ['active' => 0, 'retired' => 0, 'eligible' => 0, 'excluded' => 0];
$lastBankEvent = null;
$retiredList = [];

if ($selectedSubject) {
    $rules = get_subject_syllabus_rules($pdo, $selectedSid);

    $bankStats['active'] = (int) $selectedSubject['q_count'];
    $bankStats['retired'] = (int) $selectedSubject['q_retired_count'];

    $eligSt = $pdo->prepare("SELECT unit, topic FROM master_questions WHERE subject_id = ? AND status = 'active'");
    $eligSt->execute([$selectedSid]);
    foreach ($eligSt->fetchAll() as $er) {
        if (is_question_syllabus_eligible($rules, (string) $er['unit'], (string) $er['topic'])) {
            $bankStats['eligible']++;
        } else {
            $bankStats['excluded']++;
        }
    }

    $uStmt = $pdo->prepare("
        SELECT su.*,
               (SELECT COUNT(*) FROM master_questions mq WHERE mq.subject_id = su.subject_id AND mq.unit = su.unit_name AND mq.status = 'active') AS mq_active_count,
               (SELECT COUNT(*) FROM master_questions mq WHERE mq.subject_id = su.subject_id AND mq.unit = su.unit_name AND mq.status = 'inactive') AS mq_retired_count
        FROM subject_units su
        WHERE su.subject_id = ?
        ORDER BY su.sort_order ASC, su.unit_name ASC
    ");
    $uStmt->execute([$selectedSid]);
    $units = $uStmt->fetchAll();

    $tSt = $pdo->prepare('SELECT DISTINCT unit, topic FROM master_questions WHERE subject_id = ? ORDER BY unit, topic');
    $tSt->execute([$selectedSid]);
    foreach ($tSt->fetchAll() as $tr) {
        $topicsByUnit[$tr['unit']][] = $tr['topic'];
    }

    // Last import / replacement / retirement event for this subject
    if (db_has_table('audit_logs')) {
        $leSt = $pdo->prepare("
            SELECT action, after_json, created_at
            FROM audit_logs
            WHERE entity_type = 'subject'
              AND entity_id = ?
              AND action IN ('subject_csv_committed','subject_csv_imported','subject_bank_replaced','subject_active_bank_retired')
            ORDER BY id DESC LIMIT 1
        ");
        $leSt->execute([$selectedSid]);
        $lastBankEvent = $leSt->fetch() ?: null;
    }

    if ($viewMode === 'retired') {
        $rSt = $pdo->prepare("
            SELECT id, question, unit, topic, difficulty, correct_answer, updated_at
            FROM master_questions
            WHERE subject_id = ? AND status = 'inactive'
            ORDER BY unit ASC, topic ASC, id ASC
        ");
        $rSt->execute([$selectedSid]);
        $retiredList = $rSt->fetchAll();
    }
}

$pageTitle = 'Subjects & Question Bank Management';
include __DIR__ . '/../includes/header.php';
$adminActive = 'subjects';
include __DIR__ . '/_nav.php';
?>
<div class="container">
  <div class="page-header">
    <div>
      <div class="dypp-eyebrow mb-1">Question Bank Lifecycle</div>
      <h3 class="mb-0">Subjects &amp; Question Banks</h3>
      <p class="text-muted small mb-0">Manage isolated subject question banks, active syllabus scope, replacements, and safe retirement.</p>
    </div>
  </div>

  <?php foreach ($errors as $err): ?>
    <div class="alert alert-danger py-2 small"><?= e($err) ?></div>
  <?php endforeach; ?>

  <div class="row g-4">
    <div class="col-lg-4">
      <div class="card p-4 mb-4">
        <h6 class="fw-bold mb-3">Add New Subject</h6>
        <form method="post">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="create_subject">
          <div class="row g-2">
            <div class="col-5">
              <label class="form-label small">Course Code *</label>
              <input class="form-control form-control-sm text-uppercase" name="course_code" required placeholder="e.g. 316314">
            </div>
            <div class="col-7">
              <label class="form-label small">Department</label>
              <input class="form-control form-control-sm" name="department" value="<?= e(APP_DEPARTMENT) ?>">
            </div>
            <div class="col-12">
              <label class="form-label small">Subject Name *</label>
              <input class="form-control form-control-sm" name="name" required placeholder="e.g. Software Testing">
            </div>
            <div class="col-6">
              <label class="form-label small">Semester</label>
              <input class="form-control form-control-sm" name="semester" placeholder="Semester 6">
            </div>
            <div class="col-6">
              <label class="form-label small">Scheme</label>
              <input class="form-control form-control-sm" name="scheme" placeholder="K Scheme">
            </div>
          </div>
          <button type="submit" class="btn btn-primary btn-sm w-100 mt-3">Create Subject</button>
        </form>
      </div>

      <div class="card overflow-hidden">
        <div class="card-header fw-bold">Registered Subjects (<?= count($subjects) ?>)</div>
        <div class="list-group list-group-flush">
          <?php foreach ($subjects as $s): ?>
            <a href="<?= e(base_url('admin/subjects.php?subject=' . (int) $s['id'])) ?>" class="list-group-item list-group-item-action <?= (int) $s['id'] === $selectedSid ? 'active' : '' ?>">
              <div class="d-flex justify-content-between align-items-center">
                <div>
                  <strong class="tabular-nums"><?= e($s['course_code']) ?></strong>
                  <div class="small"><?= e($s['name']) ?></div>
                </div>
                <span class="badge <?= (int) $s['id'] === $selectedSid ? 'bg-light text-dark' : 'bg-success' ?> tabular-nums"><?= (int) $s['q_count'] ?> active</span>
              </div>
              <div class="small opacity-75 mt-1"><?= (int) $s['q_retired_count'] ?> retired &middot; <?= (int) $s['unit_count'] ?> units &middot; <?= (int) $s['exam_count'] ?> exam(s)</div>
            </a>
          <?php endforeach; ?>
        </div>
      </div>
    </div>

    <div class="col-lg-8">
      <?php if ($selectedSubject): ?>
        <!-- Subject Bank Overview & Lifecycle Actions -->
        <div class="card p-4 mb-4">
          <div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-3">
            <div>
              <span class="dypp-tag"><?= e($selectedSubject['course_code']) ?></span>
              <span class="badge ms-1 bg-<?= $selectedSubject['is_active'] ? 'success' : 'secondary' ?>"><?= $selectedSubject['is_active'] ? 'Active' : 'Inactive' ?></span>
              <h5 class="fw-bold mt-1 mb-0"><?= e($selectedSubject['name']) ?></h5>
              <small class="text-muted"><?= e($selectedSubject['department'] ?: '—') ?> &middot; <?= e($selectedSubject['semester'] ?: '—') ?> &middot; <?= e($selectedSubject['scheme'] ?: '—') ?></small>
            </div>
            <form method="post" <?= $selectedSubject['is_active'] ? 'data-confirm-submit="Deactivate subject ' . e($selectedSubject['course_code']) . '? It will be hidden from new imports and exam creation until reactivated."' : '' ?>>
              <?= csrf_field() ?>
              <input type="hidden" name="action" value="toggle_subject">
              <input type="hidden" name="subject_id" value="<?= (int) $selectedSubject['id'] ?>">
              <button type="submit" class="btn btn-sm btn-outline-<?= $selectedSubject['is_active'] ? 'warning' : 'success' ?>">
                <?= $selectedSubject['is_active'] ? 'Deactivate Subject' : 'Activate Subject' ?>
              </button>
            </form>
          </div>

          <div class="row g-2 mb-3">
            <div class="col-6 col-md-3"><div class="p-3 rounded bg-soft text-center"><div class="stat-label">Active</div><div class="fs-4 fw-bold text-success tabular-nums"><?= $bankStats['active'] ?></div></div></div>
            <div class="col-6 col-md-3"><div class="p-3 rounded bg-soft text-center"><div class="stat-label">Retired</div><div class="fs-4 fw-bold text-secondary tabular-nums"><?= $bankStats['retired'] ?></div></div></div>
            <div class="col-6 col-md-3"><div class="p-3 rounded bg-soft text-center"><div class="stat-label">Syllabus-Eligible</div><div class="fs-4 fw-bold text-primary tabular-nums"><?= $bankStats['eligible'] ?></div></div></div>
            <div class="col-6 col-md-3"><div class="p-3 rounded bg-soft text-center"><div class="stat-label">Excluded</div><div class="fs-4 fw-bold text-warning tabular-nums"><?= $bankStats['excluded'] ?></div></div></div>
          </div>

          <?php if ($lastBankEvent):
            $meta = json_decode((string) ($lastBankEvent['after_json'] ?? '{}'), true) ?: [];
            $evLabel = match ($lastBankEvent['action']) {
                'subject_bank_replaced'       => 'Question Bank Replaced',
                'subject_active_bank_retired' => 'Active Bank Retired',
                default                       => 'CSV Import Committed',
            };
          ?>
            <div class="small text-muted bg-soft rounded p-2 px-3 mb-3">
              <i class="bi bi-clock-history me-1"></i>
              <strong>Last action:</strong> <?= e($evLabel) ?> on <?= e(date('d M Y, H:i', strtotime($lastBankEvent['created_at']))) ?>
              <?php if (isset($meta['inserted_new'])): ?> &middot; +<?= (int) $meta['inserted_new'] ?> new<?php endif; ?>
              <?php if (isset($meta['reactivated'])): ?> &middot; <?= (int) $meta['reactivated'] ?> reactivated<?php endif; ?>
              <?php if (isset($meta['retired_count'])): ?> &middot; <?= (int) $meta['retired_count'] ?> retired<?php endif; ?>
            </div>
          <?php endif; ?>

          <div class="d-flex flex-wrap gap-2">
            <a href="<?= e(base_url('admin/import-questions.php?subject=' . (int) $selectedSubject['id'])) ?>" class="btn btn-sm btn-primary">
              <i class="bi bi-upload me-1"></i> Import CSV
            </a>
            <a href="<?= e(base_url('admin/quizzes.php?action=new&subject=' . (int) $selectedSubject['id'])) ?>" class="btn btn-sm btn-outline-primary">
              <i class="bi bi-plus-circle me-1"></i> Create Exam
            </a>
            <button type="button" class="btn btn-sm btn-outline-dark" data-bs-toggle="modal" data-bs-target="#editSubjectModal">
              <i class="bi bi-pencil me-1"></i> Edit Subject
            </button>
            <a href="<?= e(base_url('admin/import-questions.php?subject=' . (int) $selectedSubject['id'] . '&mode=replace')) ?>" class="btn btn-sm btn-charcoal">
              <i class="bi bi-arrow-repeat me-1"></i> Replace Question Bank
            </a>
            <a href="<?= e(base_url('admin/subjects.php?subject=' . (int) $selectedSubject['id'] . '&view=' . ($viewMode === 'retired' ? 'overview' : 'retired'))) ?>" class="btn btn-sm btn-outline-secondary">
              <i class="bi bi-archive me-1"></i> <?= $viewMode === 'retired' ? 'Back to Syllabus Scope' : 'View Retired Questions (' . $bankStats['retired'] . ')' ?>
            </a>
            <button type="button" class="btn btn-sm btn-outline-danger ms-md-auto" data-bs-toggle="modal" data-bs-target="#retireBankModal" <?= $bankStats['active'] === 0 ? 'disabled' : '' ?>>
              <i class="bi bi-trash me-1"></i> Delete Active Question Bank
            </button>
          </div>
        </div>

        <?php if ($viewMode === 'retired'): ?>
          <!-- Retired Questions View with Safe Syllabus-Checked Reactivation -->
          <form method="post" class="card overflow-hidden">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="reactivate_retired">
            <input type="hidden" name="subject_id" value="<?= (int) $selectedSubject['id'] ?>">
            <div class="card-header fw-bold d-flex flex-wrap justify-content-between align-items-center gap-2">
              <span>Retired Questions — <?= e($selectedSubject['course_code']) ?> (<?= count($retiredList) ?>)</span>
              <span class="badge bg-secondary">Preserves original IDs, content &amp; answer keys</span>
            </div>
            <div class="p-3 border-bottom d-flex flex-wrap justify-content-between align-items-center gap-2 small bg-soft">
              <div class="form-check mb-0">
                <input class="form-check-input" type="checkbox" name="confirm_reactivate" id="subConfirmReactChk" value="1">
                <label class="form-check-label fw-semibold" for="subConfirmReactChk">
                  I confirm reactivating selected eligible retired questions (out-of-syllabus rows cannot be reactivated).
                </label>
              </div>
              <div class="d-flex gap-2">
                <button type="button" class="btn btn-sm btn-outline-secondary" id="subSelEligBtn">Select Eligible</button>
                <button type="button" class="btn btn-sm btn-outline-secondary" id="subClrEligBtn">Clear</button>
                <button type="submit" class="btn btn-sm btn-primary">Reactivate Selected</button>
              </div>
            </div>
            <div class="table-responsive" style="max-height:520px">
              <table class="table table-sm align-middle mb-0">
                <thead class="sticky-top"><tr><th style="width:36px"></th><th>ID</th><th>Question</th><th>Unit / Topic</th><th class="text-center">Eligibility</th><th class="text-center">Key</th></tr></thead>
                <tbody>
                  <?php if (!$retiredList): ?>
                    <tr><td colspan="6" class="text-center text-muted py-4">No retired questions for this subject.</td></tr>
                  <?php endif; ?>
                  <?php foreach ($retiredList as $rq):
                    $isElig = is_question_syllabus_eligible($rules, (string) $rq['unit'], (string) $rq['topic']);
                  ?>
                    <tr class="<?= $isElig ? '' : 'opacity-75' ?>">
                      <td>
                        <?php if ($isElig): ?>
                          <input type="checkbox" class="form-check-input sub-ret-chk" name="reactivate_ids[]" value="<?= (int) $rq['id'] ?>">
                        <?php else: ?>
                          <i class="bi bi-slash-circle text-muted" title="Outside active syllabus scope"></i>
                        <?php endif; ?>
                      </td>
                      <td class="small tabular-nums fw-semibold">#<?= (int) $rq['id'] ?></td>
                      <td class="small"><?= e($rq['question']) ?></td>
                      <td class="small text-muted"><?= e(explode(' - ', $rq['unit'])[0]) ?> · <?= e($rq['topic']) ?></td>
                      <td class="text-center"><span class="badge bg-<?= $isElig ? 'success' : 'secondary' ?>"><?= $isElig ? 'Eligible' : 'Out of syllabus' ?></span></td>
                      <td class="text-center"><span class="badge bg-dark"><?= e($rq['correct_answer']) ?></span></td>
                    </tr>
                  <?php endforeach; ?>
                </tbody>
              </table>
            </div>
          </form>
          <script>
          (() => {
            const c = () => Array.from(document.querySelectorAll('.sub-ret-chk'));
            document.getElementById('subSelEligBtn')?.addEventListener('click', () => c().forEach(x => { x.checked = true; }));
            document.getElementById('subClrEligBtn')?.addEventListener('click', () => c().forEach(x => { x.checked = false; }));
          })();
          </script>
        <?php else: ?>
          <!-- Syllabus Scope & Unit Weightages -->
          <div class="card p-4">
            <h6 class="fw-bold mb-2">Syllabus Scope &amp; Unit Weightages</h6>
            <p class="small text-muted mb-2">
              Only units checked <strong>In active syllabus</strong> (and listed topics, if restricted) are eligible for new examinations.
              Leave the topics field blank to allow all topics in that unit.
            </p>
            <div class="table-responsive mb-3">
              <table class="table table-sm align-middle">
                <thead><tr><th>Unit</th><th class="text-center">Marks</th><th class="text-center">Active / Retired</th><th>Syllabus Scope</th></tr></thead>
                <tbody>
                  <?php if (!$units): ?><tr><td colspan="4" class="text-muted small text-center py-3">No unit weightages configured yet.</td></tr><?php endif; ?>
                  <?php $wSum = 0; foreach ($units as $u):
                    $wSum += (float) $u['weightage_marks'];
                    $allowedArr = !empty($u['allowed_topics_json']) ? (json_decode((string) $u['allowed_topics_json'], true) ?: []) : [];
                    $allowedText = implode("\n", $allowedArr);
                    $knownTopics = $topicsByUnit[$u['unit_name']] ?? [];
                    $syEnabled = !isset($u['syllabus_enabled']) || (int) $u['syllabus_enabled'] === 1;
                  ?>
                    <tr>
                      <td class="small fw-medium">
                        <?= e($u['unit_name']) ?>
                        <?php if (!$syEnabled): ?><div class="badge bg-secondary mt-1">Excluded</div><?php endif; ?>
                      </td>
                      <td class="text-center tabular-nums"><?= e(format_score($u['weightage_marks'])) ?></td>
                      <td class="text-center tabular-nums">
                        <span class="badge bg-success"><?= (int) $u['mq_active_count'] ?></span>
                        <span class="badge bg-light text-muted border"><?= (int) $u['mq_retired_count'] ?></span>
                      </td>
                      <td>
                        <form method="post" class="d-flex flex-column gap-1">
                          <?= csrf_field() ?>
                          <input type="hidden" name="action" value="save_syllabus_scope">
                          <input type="hidden" name="subject_id" value="<?= (int) $selectedSubject['id'] ?>">
                          <input type="hidden" name="unit_id" value="<?= (int) $u['id'] ?>">
                          <label class="form-check-label small d-inline-flex align-items-center gap-1">
                            <input type="checkbox" class="form-check-input mt-0" name="syllabus_enabled" value="1" <?= $syEnabled ? 'checked' : '' ?>>
                            In active syllabus
                          </label>
                          <textarea name="allowed_topics" class="form-control form-control-sm" rows="2" placeholder="Blank = all topics allowed. One topic per line."><?= e($allowedText) ?></textarea>
                          <?php if ($knownTopics): ?>
                            <div class="text-muted" style="font-size:0.7rem">Known: <?= e(implode(', ', $knownTopics)) ?></div>
                          <?php endif; ?>
                          <div><button type="submit" class="btn btn-sm btn-outline-primary py-0 px-2">Update Scope</button></div>
                        </form>
                      </td>
                    </tr>
                  <?php endforeach; ?>
                  <?php if ($units): ?>
                    <tr class="table-light fw-bold">
                      <td class="text-end small">Total Configured Weightage:</td>
                      <td class="text-center tabular-nums"><?= e(format_score($wSum)) ?></td>
                      <td colspan="2"></td>
                    </tr>
                  <?php endif; ?>
                </tbody>
              </table>
            </div>

            <form method="post" class="row g-2 align-items-end border-top pt-3">
              <?= csrf_field() ?>
              <input type="hidden" name="action" value="save_unit">
              <input type="hidden" name="subject_id" value="<?= (int) $selectedSubject['id'] ?>">
              <div class="col-md-6">
                <label class="form-label small mb-1">Unit Name *</label>
                <input name="unit_name" class="form-control form-control-sm" required placeholder="e.g. Unit I - Fundamentals">
              </div>
              <div class="col-md-2">
                <label class="form-label small mb-1">Marks</label>
                <input type="number" step="0.5" min="0.5" name="weightage_marks" class="form-control form-control-sm" value="10" required>
              </div>
              <div class="col-md-2">
                <label class="form-label small mb-1">Order</label>
                <input type="number" min="0" name="sort_order" class="form-control form-control-sm" value="<?= count($units) + 1 ?>">
              </div>
              <div class="col-md-2">
                <button type="submit" class="btn btn-sm btn-charcoal w-100">Save</button>
              </div>
            </form>
          </div>
        <?php endif; ?>

        <!-- Edit Subject Metadata Modal -->
        <div class="modal fade" id="editSubjectModal" tabindex="-1" aria-hidden="true">
          <div class="modal-dialog modal-dialog-centered">
            <form method="post" class="modal-content">
              <?= csrf_field() ?>
              <input type="hidden" name="action" value="edit_subject">
              <input type="hidden" name="subject_id" value="<?= (int) $selectedSubject['id'] ?>">
              <div class="modal-header">
                <h5 class="modal-title fw-bold">Edit Subject — <?= e($selectedSubject['course_code']) ?></h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
              </div>
              <div class="modal-body">
                <div class="row g-2">
                  <div class="col-12">
                    <label class="form-label small">Subject Name *</label>
                    <input class="form-control form-control-sm" name="name" required value="<?= e($selectedSubject['name']) ?>">
                  </div>
                  <div class="col-12">
                    <label class="form-label small">Department</label>
                    <input class="form-control form-control-sm" name="department" value="<?= e($selectedSubject['department'] ?? '') ?>">
                  </div>
                  <div class="col-6">
                    <label class="form-label small">Semester</label>
                    <input class="form-control form-control-sm" name="semester" value="<?= e($selectedSubject['semester'] ?? '') ?>">
                  </div>
                  <div class="col-6">
                    <label class="form-label small">Scheme</label>
                    <input class="form-control form-control-sm" name="scheme" value="<?= e($selectedSubject['scheme'] ?? '') ?>">
                  </div>
                </div>
              </div>
              <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary">Save Changes</button>
              </div>
            </form>
          </div>
        </div>

        <!-- Delete / Retire Active Question Bank Confirmation Modal -->
        <div class="modal fade" id="retireBankModal" tabindex="-1" aria-hidden="true">
          <div class="modal-dialog modal-dialog-centered">
            <form method="post" class="modal-content">
              <?= csrf_field() ?>
              <input type="hidden" name="action" value="retire_active_bank">
              <input type="hidden" name="subject_id" value="<?= (int) $selectedSubject['id'] ?>">
              <div class="modal-header">
                <h5 class="modal-title fw-bold text-danger">Delete Active Question Bank</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
              </div>
              <div class="modal-body small">
                <p>
                  This will retire all <strong><?= $bankStats['active'] ?> currently active question(s)</strong>
                  for Subject <strong><?= e($selectedSubject['course_code']) ?> — <?= e($selectedSubject['name']) ?></strong>
                  by setting their status to <code>inactive</code>.
                </p>
                <div class="alert alert-light border mb-3">
                  <strong>Preserved safely:</strong> No rows are permanently deleted. Question IDs, content, options, answer keys, content hashes, examination snapshots, attempts, submitted answers, and other subjects are untouched.
                </div>
                <div class="form-check">
                  <input class="form-check-input" type="checkbox" name="confirm_retire" id="confirmRetireBankChk" value="1" required>
                  <label class="form-check-label fw-semibold" for="confirmRetireBankChk">
                    I confirm retiring all <?= $bankStats['active'] ?> active question(s) in <?= e($selectedSubject['course_code']) ?>.
                  </label>
                </div>
              </div>
              <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-danger">Retire Active Bank</button>
              </div>
            </form>
          </div>
        </div>
      <?php endif; ?>
    </div>
  </div>
</div>
<?php include __DIR__ . '/../includes/footer.php'; ?>
