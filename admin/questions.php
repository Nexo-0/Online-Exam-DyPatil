<?php
/**
 * Teacher Admin — Question Management.
 * SECURITY (server-enforced):
 *   - Teachers can CREATE questions with an initial correct answer.
 *   - When EDITING an existing question, Teachers CANNOT change which option is marked correct.
 *   - Questions referenced by submitted attempts are deactivated (soft-deleted) instead of hard-deleted.
 *   - All state-changing actions use POST + CSRF.
 */
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

$admin  = require_teacher();
$pdo    = db();
$quizId = (int) ($_GET['quiz'] ?? $_POST['quiz_id'] ?? 0);
$action = (string) ($_GET['action'] ?? $_POST['action'] ?? 'list');
$qid    = (int) ($_GET['id'] ?? $_POST['id'] ?? 0);
$errors = [];

if ($quizId <= 0) {
    flash('error', 'Please select an examination first.');
    redirect('admin/quizzes.php');
}

$qstmt = $pdo->prepare('SELECT * FROM quizzes WHERE id = ? LIMIT 1');
$qstmt->execute([$quizId]);
$quiz = $qstmt->fetch();
if (!$quiz) {
    flash('error', 'Examination not found.');
    redirect('admin/quizzes.php');
}

$hasMeta = db_has_column('questions', 'explanation') && db_has_column('questions', 'is_active');
$quizImmutable = ((int) ($quiz['is_published'] ?? 0) === 1) || !empty($quiz['is_locked_snapshot']);

// Block mutations (including POST requests) on published or locked-snapshot exams for Teacher Admin
if ($quizImmutable && in_array($action, ['toggle_active', 'delete', 'new', 'edit'], true) && $_SERVER['REQUEST_METHOD'] === 'POST') {
    flash('error', 'This examination is published or snapshot-locked. Teacher Admins cannot modify its questions or correct answers.');
    redirect('admin/questions.php?quiz=' . $quizId);
}

// ---------- TOGGLE ACTIVE / SAFE DELETE (POST ONLY) ----------
if ($action === 'toggle_active' && $qid > 0 && $hasMeta) {
    require_post();
    verify_csrf();
    $pdo->prepare('UPDATE questions SET is_active = 1 - is_active WHERE id = ? AND quiz_id = ?')->execute([$qid, $quizId]);
    audit_log($admin, 'question_status_toggled', 'question', $qid);
    flash('success', 'Question status updated.');
    redirect('admin/questions.php?quiz=' . $quizId);
}

if ($action === 'delete' && $qid > 0) {
    require_post();
    verify_csrf();
    $usedStmt = $pdo->prepare('SELECT COUNT(*) FROM attempt_answers WHERE question_id = ?');
    $usedStmt->execute([$qid]);
    $usedCount = (int) $usedStmt->fetchColumn();

    if ($usedCount > 0) {
        if ($hasMeta) {
            $pdo->prepare('UPDATE questions SET is_active = 0 WHERE id = ? AND quiz_id = ?')->execute([$qid, $quizId]);
            audit_log($admin, 'question_deactivated_in_use', 'question', $qid);
            flash('warning', 'This question appears in student attempts, so it was deactivated instead of deleted to preserve records.');
        } else {
            flash('error', 'Cannot delete a question referenced by existing attempts.');
        }
        redirect('admin/questions.php?quiz=' . $quizId);
    }

    $pdo->prepare('DELETE FROM questions WHERE id = ? AND quiz_id = ?')->execute([$qid, $quizId]);
    audit_log($admin, 'question_deleted', 'question', $qid);
    flash('success', 'Question deleted.');
    redirect('admin/questions.php?quiz=' . $quizId);
}

// ---------- CREATE / EDIT QUESTION ----------
if ($action === 'new' || $action === 'edit') {
    $editing = null;
    $opts = [];
    if ($action === 'edit') {
        $stmt = $pdo->prepare('SELECT * FROM questions WHERE id = ? AND quiz_id = ? LIMIT 1');
        $stmt->execute([$qid, $quizId]);
        $editing = $stmt->fetch();
        if (!$editing) {
            flash('error', 'Question not found.');
            redirect('admin/questions.php?quiz=' . $quizId);
        }
        $os = $pdo->prepare('SELECT * FROM options WHERE question_id = ? ORDER BY position, id');
        $os->execute([$qid]);
        $opts = $os->fetchAll();
    }

    $form = [
        'text'        => $editing['text'] ?? '',
        'explanation' => $editing['explanation'] ?? '',
        'subject'     => $editing['subject'] ?? ($quiz['subject'] ?? ($quiz['tag'] ?? '')),
        'unit'        => $editing['unit'] ?? '',
        'topic'       => $editing['topic'] ?? '',
        'difficulty'  => $editing['difficulty'] ?? 'medium',
        'marks'       => (int) ($editing['marks'] ?? 1),
        'is_active'   => isset($editing['is_active']) ? (int) $editing['is_active'] : 1,
        'opts'        => $opts ?: [
            ['id' => 0, 'text' => '', 'is_correct' => 1],
            ['id' => 0, 'text' => '', 'is_correct' => 0],
            ['id' => 0, 'text' => '', 'is_correct' => 0],
            ['id' => 0, 'text' => '', 'is_correct' => 0],
        ],
        'correct' => 0,
    ];
    foreach ($form['opts'] as $i => $o) {
        if (!empty($o['is_correct'])) {
            $form['correct'] = $i;
        }
    }

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        verify_csrf();
        $form['text']        = clean_multiline($_POST['text'] ?? '', 2000);
        $form['explanation'] = clean_multiline($_POST['explanation'] ?? '', 2000);
        $form['subject']     = clean_string($_POST['subject'] ?? '', 100);
        $form['unit']        = clean_string($_POST['unit'] ?? '', 80);
        $form['topic']       = clean_string($_POST['topic'] ?? '', 100);
        $form['difficulty']  = in_array($_POST['difficulty'] ?? '', ['easy', 'medium', 'hard'], true) ? $_POST['difficulty'] : 'medium';
        $form['marks']       = max(1, min(20, (int) ($_POST['marks'] ?? 1)));
        $form['is_active']   = isset($_POST['is_active']) ? 1 : 0;
        $optTexts            = $_POST['opt_text'] ?? [];

        if (mb_strlen($form['text']) < 3) $errors[] = 'Question statement is too short.';

        $optClean = [];
        if ($editing) {
            // Preserve existing option IDs AND `is_correct` flags strictly — Teacher cannot change correct answers!
            foreach ($opts as $idx => $existingOpt) {
                $t = clean_string($optTexts[$idx] ?? '', 500);
                if ($t === '') {
                    $errors[] = 'Option ' . chr(65 + $idx) . ' cannot be blank.';
                }
                $optClean[] = [
                    'id'         => (int) $existingOpt['id'],
                    'text'       => $t,
                    'is_correct' => (int) $existingOpt['is_correct'],
                ];
            }
        } else {
            $correctIdx = (int) ($_POST['correct'] ?? 0);
            for ($idx = 0; $idx < 4; $idx++) {
                $t = clean_string($optTexts[$idx] ?? '', 500);
                if ($t === '') {
                    $errors[] = 'All four options (A–D) are required.';
                }
                $optClean[] = [
                    'id'         => 0,
                    'text'       => $t,
                    'is_correct' => $idx === $correctIdx ? 1 : 0,
                ];
            }
            if (!array_filter($optClean, fn($o) => $o['is_correct'] === 1)) {
                $errors[] = 'Please select one correct option.';
            }
        }

        if (!$errors) {
            $pdo->beginTransaction();
            try {
                if ($editing) {
                    if ($hasMeta) {
                        $hash = question_content_hash($form['text'], $quizId);
                        $stmt = $pdo->prepare('
                            UPDATE questions
                            SET text=?, explanation=?, subject=?, unit=?, topic=?, difficulty=?, marks=?, is_active=?,
                                version=version+1, content_hash=?, updated_by=?
                            WHERE id=? AND quiz_id=?
                        ');
                        $stmt->execute([
                            $form['text'], $form['explanation'] ?: null, $form['subject'] ?: null, $form['unit'] ?: null,
                            $form['topic'] ?: null, $form['difficulty'], $form['marks'], $form['is_active'],
                            $hash, $admin['id'], $editing['id'], $quizId,
                        ]);
                    } else {
                        $pdo->prepare('UPDATE questions SET text=?, marks=? WHERE id=? AND quiz_id=?')
                            ->execute([$form['text'], $form['marks'], $editing['id'], $quizId]);
                    }
                    $updOpt = $pdo->prepare('UPDATE options SET text=? WHERE id=? AND question_id=?');
                    foreach ($optClean as $o) {
                        $updOpt->execute([$o['text'], $o['id'], $editing['id']]);
                    }
                    if (db_has_table('question_versions')) {
                        $pdo->prepare('INSERT INTO question_versions (question_id, version, snapshot_json, change_note, changed_by) VALUES (?, ?, ?, ?, ?)')
                            ->execute([
                                $editing['id'], (int) ($editing['version'] ?? 1) + 1,
                                json_encode(['question' => $form, 'options' => $optClean], JSON_UNESCAPED_UNICODE),
                                'Edited by Teacher Admin (answer key preserved)', $admin['id'],
                            ]);
                    }
                    audit_log($admin, 'question_updated', 'question', (int) $editing['id'], $editing, ['text' => $form['text'], 'marks' => $form['marks']]);
                } else {
                    $posStmt = $pdo->prepare('SELECT COALESCE(MAX(position), 0) + 1 FROM questions WHERE quiz_id = ?');
                    $posStmt->execute([$quizId]);
                    $pos = (int) $posStmt->fetchColumn();

                    if ($hasMeta) {
                        $hash = question_content_hash($form['text'], $quizId);
                        $stmt = $pdo->prepare('
                            INSERT INTO questions (quiz_id, text, explanation, subject, unit, topic, difficulty, marks, is_active, position, content_hash, updated_by)
                            VALUES (?,?,?,?,?,?,?,?,?,?,?,?)
                        ');
                        $stmt->execute([
                            $quizId, $form['text'], $form['explanation'] ?: null, $form['subject'] ?: null, $form['unit'] ?: null,
                            $form['topic'] ?: null, $form['difficulty'], $form['marks'], $form['is_active'], $pos, $hash, $admin['id'],
                        ]);
                    } else {
                        $stmt = $pdo->prepare('INSERT INTO questions (quiz_id, text, marks, position) VALUES (?,?,?,?)');
                        $stmt->execute([$quizId, $form['text'], $form['marks'], $pos]);
                    }
                    $thisQid = (int) $pdo->lastInsertId();
                    $insOpt = $pdo->prepare('INSERT INTO options (question_id, text, is_correct, position) VALUES (?,?,?,?)');
                    foreach ($optClean as $i => $o) {
                        $insOpt->execute([$thisQid, $o['text'], $o['is_correct'], $i + 1]);
                    }
                    audit_log($admin, 'question_created', 'question', $thisQid);
                }
                $pdo->commit();
                flash('success', $editing ? 'Question updated (correct answer key unchanged).' : 'Question added.');
                redirect('admin/questions.php?quiz=' . $quizId);
            } catch (Throwable $e) {
                $pdo->rollBack();
                error_log('admin/questions save: ' . $e->getMessage());
                $errors[] = 'Could not save question. Please verify your entries and try again.';
            }
        }
    }

    $pageTitle = ($editing ? 'Edit' : 'New') . ' Question';
    include __DIR__ . '/../includes/header.php';
    $adminActive = 'quizzes';
    include __DIR__ . '/_nav.php';
    ?>
    <div class="container">
      <a href="<?= e(base_url('admin/questions.php?quiz=' . $quizId)) ?>" class="small text-decoration-none text-muted">&larr; Back to questions</a>
      <h3 class="fw-bold mt-2 mb-3"><?= $editing ? 'Edit Question' : 'Add New Question' ?> · <small class="text-muted fw-normal"><?= e($quiz['title']) ?></small></h3>

      <?php foreach ($errors as $err): ?>
        <div class="alert alert-danger py-2 small"><?= e($err) ?></div>
      <?php endforeach; ?>

      <div class="card p-4">
        <form method="post">
          <?= csrf_field() ?>
          <div class="mb-3">
            <label class="form-label">Question Statement *</label>
            <textarea class="form-control" name="text" rows="3" data-autogrow required><?= e($form['text']) ?></textarea>
          </div>

          <div class="row g-3 mb-3">
            <div class="col-md-3">
              <label class="form-label">Subject</label>
              <input class="form-control" name="subject" value="<?= e($form['subject']) ?>">
            </div>
            <div class="col-md-3">
              <label class="form-label">Unit</label>
              <input class="form-control" name="unit" value="<?= e($form['unit']) ?>" placeholder="e.g. Unit 1">
            </div>
            <div class="col-md-3">
              <label class="form-label">Topic</label>
              <input class="form-control" name="topic" value="<?= e($form['topic']) ?>">
            </div>
            <div class="col-md-3">
              <label class="form-label">Difficulty</label>
              <select class="form-select" name="difficulty">
                <?php foreach (['easy' => 'Easy', 'medium' => 'Medium', 'hard' => 'Hard'] as $dk => $dl): ?>
                  <option value="<?= $dk ?>" <?= $form['difficulty'] === $dk ? 'selected' : '' ?>><?= $dl ?></option>
                <?php endforeach; ?>
              </select>
            </div>
          </div>

          <div class="mb-3">
            <label class="form-label">
              Options (A–D)
              <?php if ($editing): ?>
                <span class="text-muted fw-normal small ms-1"><i class="bi bi-lock"></i> Correct answer selection is locked after question creation.</span>
              <?php else: ?>
                <span class="text-muted fw-normal small ms-1">(Select the correct option)</span>
              <?php endif; ?>
            </label>
            <?php for ($i = 0; $i < count($form['opts']); $i++):
              $cur = $form['opts'][$i];
            ?>
              <div class="input-group mb-2">
                <span class="input-group-text">
                  <input class="form-check-input mt-0" type="radio" name="correct" value="<?= $i ?>" <?= $form['correct'] === $i ? 'checked' : '' ?> <?= $editing ? 'disabled' : '' ?>>
                  <span class="ms-2 fw-semibold"><?= chr(65 + $i) ?></span>
                </span>
                <input class="form-control" name="opt_text[<?= $i ?>]" required placeholder="Option <?= chr(65 + $i) ?>" value="<?= e($cur['text']) ?>">
              </div>
            <?php endfor; ?>
          </div>

          <div class="row g-3 mb-3">
            <div class="col-md-9">
              <label class="form-label">Explanation (Optional)</label>
              <textarea class="form-control" name="explanation" rows="2" data-autogrow placeholder="Shown in review breakdown after submission."><?= e($form['explanation']) ?></textarea>
            </div>
            <div class="col-md-3">
              <label class="form-label">Marks</label>
              <input type="number" class="form-control" name="marks" min="1" max="20" value="<?= (int) $form['marks'] ?>">
              <?php if ($hasMeta): ?>
                <div class="form-check mt-3">
                  <input class="form-check-input" type="checkbox" name="is_active" id="activeChk" <?= !empty($form['is_active']) ? 'checked' : '' ?>>
                  <label class="form-check-label small" for="activeChk">Active in exam</label>
                </div>
              <?php endif; ?>
            </div>
          </div>

          <div class="d-flex gap-2 mt-4">
            <button class="btn btn-primary" type="submit"><i class="bi bi-save me-1"></i> Save Question</button>
            <a class="btn btn-outline-secondary" href="<?= e(base_url('admin/questions.php?quiz=' . $quizId)) ?>">Cancel</a>
          </div>
        </form>
      </div>
    </div>
    <?php include __DIR__ . '/../includes/footer.php';
    return;
}

// ---------- LIST ----------
$qs = $pdo->prepare('SELECT * FROM questions WHERE quiz_id = ? ORDER BY position, id');
$qs->execute([$quizId]);
$questions = $qs->fetchAll();

$pageTitle = 'Questions · ' . $quiz['title'];
include __DIR__ . '/../includes/header.php';
$adminActive = 'quizzes';
include __DIR__ . '/_nav.php';
?>
<div class="container">
  <a href="<?= e(base_url('admin/quizzes.php')) ?>" class="small text-decoration-none text-muted">&larr; Back to examinations</a>
  <div class="page-header mt-2">
    <div>
      <h3 class="mb-0"><?= e($quiz['title']) ?></h3>
      <p class="text-muted small mb-0"><?= count($questions) ?> question(s) &middot; <?= (int) $quiz['duration_minutes'] ?> min &middot; Passing: <?= (int) $quiz['passing_percent'] ?>%</p>
    </div>
    <div class="d-flex flex-wrap gap-2">
      <a class="btn btn-outline-primary" href="<?= e(base_url('admin/import-questions.php?quiz=' . $quizId)) ?>"><i class="bi bi-upload me-1"></i> Bulk CSV Import</a>
      <a class="btn btn-primary" href="<?= e(base_url('admin/questions.php?quiz=' . $quizId . '&action=new')) ?>"><i class="bi bi-plus-lg me-1"></i> Add Question</a>
    </div>
  </div>

  <div class="card overflow-hidden">
    <?php if (!$questions): ?>
      <div class="p-5 text-center text-muted">
        <i class="bi bi-list-check fs-1 opacity-50"></i>
        <p class="mt-2 mb-3">No questions added yet. Add individually or upload a validated CSV bank.</p>
        <a href="<?= e(base_url('admin/import-questions.php?quiz=' . $quizId)) ?>" class="btn btn-outline-primary btn-sm">Import CSV Question Bank</a>
      </div>
    <?php else: ?>
      <div class="list-group list-group-flush">
        <?php foreach ($questions as $idx => $q):
          $opts = $pdo->prepare('SELECT text, is_correct FROM options WHERE question_id = ? ORDER BY position, id');
          $opts->execute([$q['id']]);
          $oRows = $opts->fetchAll();
          $isActive = !isset($q['is_active']) || (int) $q['is_active'] === 1;
        ?>
          <div class="list-group-item bg-transparent p-3 <?= $isActive ? '' : 'opacity-75' ?>">
            <div class="d-flex justify-content-between align-items-start gap-3">
              <div class="flex-grow-1">
                <div class="d-flex flex-wrap align-items-center gap-2 small text-muted mb-1">
                  <strong class="text-body">Q<?= $idx + 1 ?></strong>
                  <span><?= (int) $q['marks'] ?> mark<?= (int) $q['marks'] > 1 ? 's' : '' ?></span>
                  <?php if (!empty($q['difficulty'])): ?><span class="dypp-tag dypp-tag-neutral"><?= e(ucfirst($q['difficulty'])) ?></span><?php endif; ?>
                  <?php if (!empty($q['unit'])): ?><span>&middot; <?= e($q['unit']) ?></span><?php endif; ?>
                  <?php if (!empty($q['topic'])): ?><span>&middot; <?= e($q['topic']) ?></span><?php endif; ?>
                  <?php if (!$isActive): ?><span class="badge bg-secondary">Inactive</span><?php endif; ?>
                </div>
                <div class="fw-semibold mb-2"><?= e($q['text']) ?></div>
                <div class="d-flex flex-wrap gap-1 small">
                  <?php foreach ($oRows as $oi => $o): ?>
                    <span class="badge <?= $o['is_correct'] ? 'bg-success' : 'text-bg-light border' ?>">
                      <?= chr(65 + $oi) ?>: <?= e($o['text']) ?>
                    </span>
                  <?php endforeach; ?>
                </div>
              </div>
              <div class="text-nowrap d-flex gap-1">
                <a class="btn btn-sm btn-outline-primary" href="<?= e(base_url('admin/questions.php?quiz=' . $quizId . '&action=edit&id=' . (int) $q['id'])) ?>" title="Edit"><i class="bi bi-pencil"></i></a>
                <form method="post" action="<?= e(base_url('admin/questions.php')) ?>" class="d-inline" data-confirm-submit="Remove this question? Questions used in attempts will be deactivated instead.">
                  <?= csrf_field() ?>
                  <input type="hidden" name="quiz_id" value="<?= $quizId ?>">
                  <input type="hidden" name="action" value="delete">
                  <input type="hidden" name="id" value="<?= (int) $q['id'] ?>">
                  <button type="submit" class="btn btn-sm btn-outline-danger" title="Remove"><i class="bi bi-trash"></i></button>
                </form>
              </div>
            </div>
          </div>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </div>
</div>
<?php include __DIR__ . '/../includes/footer.php'; ?>
