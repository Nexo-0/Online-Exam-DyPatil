<?php
/**
 * Examination Result Page.
 * SECURITY (CRITICAL):
 *   - STUDENTS see ONLY their final score (`Your Score: X / Y`), submission status,
 *     optional "Administratively Corrected" indicator, and a Retake Request form.
 *     NO correct answers, NO wrong/skipped breakdown, NO explanations in HTML/JS!
 *   - TEACHER ADMIN & SUPER ADMIN see the full detailed breakdown, interruption logs,
 *     and correction markers.
 */
declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';

$me = require_login();
$attemptId = (int) ($_GET['id'] ?? 0);
if ($attemptId <= 0) {
    redirect(is_any_staff_role($me['role']) ? 'admin/attempts.php' : 'dashboard.php');
}

$pdo = db();
$stmt = $pdo->prepare('
    SELECT a.*, q.title AS quiz_title, q.tag AS quiz_tag, q.course_code, q.passing_marks, q.passing_percent,
           q.allow_retake_requests,
           u.name AS student_name, u.roll_no AS student_roll, u.email AS student_email
    FROM attempts a
    JOIN quizzes q ON q.id = a.quiz_id
    JOIN users   u ON u.id = a.user_id
    WHERE a.id = ? LIMIT 1
');
$stmt->execute([$attemptId]);
$att = $stmt->fetch();

if (!$att) {
    flash('error', 'Examination record not found.');
    redirect(is_any_staff_role($me['role']) ? 'admin/attempts.php' : 'dashboard.php');
}

$isStaff = is_any_staff_role($me['role']);
$isSuperAdminUser = is_super_admin_role($me['role']);
if ((int) $att['user_id'] !== (int) $me['id'] && !$isStaff) {
    http_response_code(403);
    flash('error', 'You are not authorized to view this record.');
    redirect('dashboard.php');
}
// Teacher Admin & students cannot view ADMIN_TEST records
if ((($att['attempt_type'] ?? 'OFFICIAL') === 'ADMIN_TEST' || !empty($att['is_admin_test'])) && !$isSuperAdminUser) {
    http_response_code(403);
    die('Forbidden.');
}

// Handle student retake request submission (separate from Super Admin answer correction)
$rrErrors = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$isStaff && ($_POST['action'] ?? '') === 'request_retake') {
    verify_csrf();
    $reason = clean_multiline($_POST['reason'] ?? '', 1000);
    if (isset($att['allow_retake_requests']) && (int) $att['allow_retake_requests'] !== 1) {
        $rrErrors[] = 'Retake requests are disabled for this examination.';
    } elseif (mb_strlen($reason) < 10) {
        $rrErrors[] = 'Please provide a clear reason for your retake request (minimum 10 characters).';
    } elseif (db_has_table('retake_requests')) {
        $dup = $pdo->prepare("SELECT id FROM retake_requests WHERE user_id = ? AND quiz_id = ? AND status IN ('pending','approved') LIMIT 1");
        $dup->execute([$me['id'], $att['quiz_id']]);
        if ($dup->fetch()) {
            $rrErrors[] = 'You already have an active pending or approved retake request for this examination.';
        } else {
            $pdo->prepare('INSERT INTO retake_requests (user_id, quiz_id, attempt_id, reason, status) VALUES (?, ?, ?, ?, ?)')
                ->execute([$me['id'], $att['quiz_id'], $attemptId, $reason, 'pending']);
            audit_log($me, 'retake_requested', 'attempt', $attemptId, null, ['quiz_id' => (int) $att['quiz_id']], $reason);
            flash('success', 'Your retake request has been submitted for Teacher Admin review.');
            redirect('result.php?id=' . $attemptId);
        }
    }
}

// ==================== STUDENT VIEW: FINAL SCORE ONLY ====================
if (!$isStaff) {
    $existingRR = null;
    if (db_has_table('retake_requests')) {
        $rrStmt = $pdo->prepare('SELECT * FROM retake_requests WHERE user_id = ? AND quiz_id = ? ORDER BY created_at DESC LIMIT 1');
        $rrStmt->execute([$me['id'], $att['quiz_id']]);
        $existingRR = $rrStmt->fetch() ?: null;
    }

    $pageTitle = 'Examination Score';
    $activeNav = 'exams';
    include __DIR__ . '/includes/header.php';
    ?>
    <div class="container py-5">
      <div class="row justify-content-center">
        <div class="col-md-8 col-lg-6">
          <div class="card card-elevated p-4 p-md-5 text-center anim-pop border-top border-4" style="border-top-color:var(--dypp-maroon) !important">
            <div class="mb-3">
              <span class="dypp-logo-wrap">
                <img src="<?= e(base_url('assets/img/DYPatilLogo.jpeg')) ?>" alt="DY Patil Polytechnic, Ambi" class="dypp-logo-img" style="height:38px">
              </span>
            </div>
            <div class="dypp-eyebrow justify-content-center mb-1"><?= e($att['course_code'] ?: APP_COURSE_CODE) ?> &middot; Examination Submitted</div>
            <h4 class="fw-bold mb-1"><?= e($att['quiz_title']) ?></h4>
            <p class="small text-muted mb-4">
              <?= e($att['student_name']) ?>
              <?php if (!empty($att['student_roll'])): ?> &middot; Roll: <strong class="tabular-nums"><?= e($att['student_roll']) ?></strong><?php endif; ?>
            </p>

            <div class="rounded p-4 mb-4" style="background:var(--dypp-bg);border:1px solid var(--dypp-border)">
              <div class="stat-label mb-1">Your Score</div>
              <div class="display-4 fw-bold tabular-nums text-maroon mb-0">
                <?= e(format_score($att['score'])) ?> / <?= e(format_score($att['total_marks'])) ?>
              </div>
            </div>

            <div class="small text-muted mb-4">
              Attempt #<?= (int) ($att['attempt_number'] ?? 1) ?>
              &middot; Submitted <?= e(date('d M Y, H:i', strtotime($att['submitted_at']))) ?>
              <?php if (($att['status'] ?? '') === 'auto_submitted'): ?>
                <br><span class="badge bg-warning text-dark mt-1">Automatically Submitted</span>
              <?php endif; ?>
            </div>

            <div class="alert alert-light border small text-muted text-start mb-4">
              <i class="bi bi-pc-display me-1"></i>
              If you are on a shared laboratory computer, please click <strong>Sign out securely</strong> right away so the next student cannot access your session.
            </div>

            <div class="d-flex flex-wrap justify-content-center gap-2">
              <a href="<?= e(base_url('dashboard.php')) ?>" class="btn btn-outline-secondary">Back to Dashboard</a>
              <a href="<?= e(base_url('logout.php')) ?>" class="btn btn-primary"><i class="bi bi-box-arrow-right me-1"></i> Sign out securely</a>
            </div>
          </div>

          <?php if (get_setting('allow_student_retake_request', '1') === '1'): ?>
            <div class="card p-4 mt-4 anim-fade-up">
              <h6 class="fw-bold mb-2"><i class="bi bi-arrow-repeat text-maroon me-1"></i> Retake Request</h6>
              <?php foreach ($rrErrors as $err): ?>
                <div class="alert alert-danger py-2 small"><?= e($err) ?></div>
              <?php endforeach; ?>

              <?php if ($existingRR && in_array($existingRR['status'], ['pending', 'approved'], true)): ?>
                <div class="alert alert-info py-2 small mb-0">
                  Status: <strong><?= e(ucfirst($existingRR['status'])) ?></strong>
                  <?php if ($existingRR['status'] === 'approved'): ?>
                    — You may start a new attempt from the Examination page.
                  <?php else: ?>
                    — Awaiting Teacher Admin review.
                  <?php endif; ?>
                </div>
              <?php else: ?>
                <?php if ($existingRR && $existingRR['status'] === 'rejected'): ?>
                  <div class="alert alert-secondary py-2 small mb-3">
                    Previous request rejected<?= $existingRR['decision_note'] ? ': ' . e($existingRR['decision_note']) : '.' ?>
                  </div>
                <?php endif; ?>
                <form method="post">
                  <?= csrf_field() ?>
                  <input type="hidden" name="action" value="request_retake">
                  <div class="mb-2">
                    <label class="form-label small">Reason for requesting a retake *</label>
                    <textarea name="reason" class="form-control form-control-sm" rows="2" required minlength="10" placeholder="Briefly explain the technical or academic reason…"></textarea>
                  </div>
                  <button type="submit" class="btn btn-outline-primary btn-sm">Submit Retake Request</button>
                </form>
              <?php endif; ?>
            </div>
          <?php endif; ?>
        </div>
      </div>
    </div>
    <?php include __DIR__ . '/includes/footer.php';
    exit;
}

// ==================== STAFF VIEW (Teacher Admin vs Super Admin) ====================
// PRIVACY: Original/corrected answer metadata, correction markers, and audit trails
// are strictly restricted to SUPER ADMIN ONLY — never queried or shown to Teacher Admin.
$showAudit = $isSuperAdminUser && db_has_column('attempt_answers', 'original_option_id');
$extraSelect = $showAudit ? ', aa.original_option_id, aa.original_is_correct, aa.is_corrected, aa.corrected_at, orig.text AS original_text' : '';
$extraSelect .= db_has_column('questions', 'explanation') ? ', q.explanation' : '';
$extraJoin = $showAudit ? ' LEFT JOIN options orig ON orig.id = aa.original_option_id' : '';

$brk = $pdo->prepare("
    SELECT aa.question_id, aa.selected_option_id, aa.is_correct,
           q.text AS qtext, q.marks AS qmarks,
           sel.text AS selected_text,
           (SELECT GROUP_CONCAT(text SEPARATOR '||') FROM options WHERE question_id = q.id AND is_correct = 1) AS correct_texts
           {$extraSelect}
    FROM attempt_answers aa
    JOIN questions q ON q.id = aa.question_id
    LEFT JOIN options sel ON sel.id = aa.selected_option_id
    {$extraJoin}
    WHERE aa.attempt_id = ?
    ORDER BY q.position, q.id
");
$brk->execute([$attemptId]);
$breakdown = $brk->fetchAll();

$pct = $att['total_marks'] > 0 ? round($att['score'] * 100 / $att['total_marks'], 1) : 0.0;
$pfEval = evaluate_pass_fail((float) $att['score'], (float) $att['total_marks'], $att);
$passed = $pfEval['passed'];
$grade = grade_letter($pct);

$interruptions = [];
if (db_has_table('exam_interruptions')) {
    $iStmt = $pdo->prepare('SELECT * FROM exam_interruptions WHERE attempt_id = ? ORDER BY created_at ASC');
    $iStmt->execute([$attemptId]);
    $interruptions = $iStmt->fetchAll();
}

$isSuperAdminView = $isSuperAdminUser;
$pageTitle = 'Faculty Result View · Attempt #' . $attemptId;
include __DIR__ . '/includes/header.php';
?>
<div class="container py-4">
  <div class="d-flex justify-content-between align-items-center mb-3 no-print">
    <a href="<?= e(base_url($isSuperAdminView ? 'superadmin/corrections.php?attempt=' . $attemptId : 'admin/attempts.php')) ?>" class="small text-decoration-none text-muted">&larr; Back</a>
    <?php if ($isSuperAdminView && !empty($att['has_admin_correction'])): ?>
      <span class="dypp-tag dypp-tag-gold"><i class="bi bi-pencil-square"></i> Administratively Corrected</span>
    <?php endif; ?>
    <?php if ($isSuperAdminView && ($att['attempt_type'] ?? 'OFFICIAL') === 'ADMIN_TEST'): ?>
      <span class="badge bg-dark">ADMIN_TEST</span>
    <?php endif; ?>
  </div>

  <div class="card card-elevated p-4 mb-4">
    <div class="row align-items-center g-4">
      <div class="col-md-3 text-center">
        <div class="score-ring mx-auto <?= $passed ? 'passed' : '' ?>" data-value="<?= $pct ?>">
          <span><?= $pct ?>%</span>
        </div>
        <div class="mt-2"><span class="badge bg-<?= $passed ? 'success' : 'danger' ?>"><?= $passed ? 'PASSED' : 'NOT PASSED' ?> &middot; <?= e($grade) ?></span></div>
      </div>
      <div class="col-md-9">
        <h4 class="fw-bold mb-1"><?= e($att['quiz_title']) ?> (Attempt #<?= (int) ($att['attempt_number'] ?? 1) ?>)</h4>
        <p class="small text-muted mb-3">
          Student: <strong><?= e($att['student_name']) ?></strong>
          <?php if (!empty($att['student_roll'])): ?> &middot; Roll: <strong><?= e($att['student_roll']) ?></strong><?php endif; ?>
          &middot; Submitted: <?= e(date('d M Y, H:i', strtotime($att['submitted_at']))) ?>
          &middot; Time: <?= e(format_duration_seconds((int) $att['time_taken_sec'])) ?>
        </p>
        <div class="row g-2 mb-3">
          <div class="col-3"><div class="bg-soft p-2 rounded text-center"><div class="stat-label">Score</div><div class="fs-5 fw-bold tabular-nums"><?= e(format_score($att['score'])) ?>/<?= e(format_score($att['total_marks'])) ?></div></div></div>
          <div class="col-3"><div class="bg-soft p-2 rounded text-center"><div class="stat-label">Correct</div><div class="fs-5 fw-bold text-success tabular-nums"><?= (int) $att['correct_count'] ?></div></div></div>
          <div class="col-3"><div class="bg-soft p-2 rounded text-center"><div class="stat-label">Wrong</div><div class="fs-5 fw-bold text-danger tabular-nums"><?= (int) $att['wrong_count'] ?></div></div></div>
          <div class="col-3"><div class="bg-soft p-2 rounded text-center"><div class="stat-label">Skipped</div><div class="fs-5 fw-bold text-warning tabular-nums"><?= (int) $att['unanswered_count'] ?></div></div></div>
        </div>
        <div class="d-flex flex-wrap gap-2 no-print">
          <a class="btn btn-sm btn-outline-primary" href="<?= e(base_url('export.php?type=pdf&attempt=' . $attemptId)) ?>" target="_blank"><i class="bi bi-file-earmark-pdf me-1"></i>PDF Report</a>
          <a class="btn btn-sm btn-outline-secondary" href="<?= e(base_url('export.php?type=csv&attempt=' . $attemptId)) ?>"><i class="bi bi-filetype-csv me-1"></i>CSV Export</a>
          <?php if ($isSuperAdminView): ?>
            <a class="btn btn-sm btn-charcoal" href="<?= e(base_url('superadmin/corrections.php?attempt=' . $attemptId)) ?>"><i class="bi bi-pencil-square me-1"></i>Correct Answer</a>
          <?php endif; ?>
        </div>
      </div>
    </div>
  </div>

  <?php if ($interruptions): ?>
    <div class="card p-4 mb-4">
      <h6 class="fw-bold mb-2"><i class="bi bi-eye text-maroon me-1"></i> Interruption Events (<?= count($interruptions) ?>)</h6>
      <div class="table-responsive">
        <table class="table table-sm mb-0">
          <thead><tr><th>Time</th><th>Event</th><th>Details</th></tr></thead>
          <tbody>
            <?php foreach ($interruptions as $ev): ?>
              <tr>
                <td class="small text-muted tabular-nums"><?= e(date('d M Y, H:i:s', strtotime($ev['created_at']))) ?></td>
                <td><span class="badge text-bg-warning"><?= e($ev['event_type']) ?></span></td>
                <td class="small"><?= e($ev['details'] ?: '—') ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>
  <?php endif; ?>

  <div class="card p-4">
    <h6 class="fw-bold mb-3"><i class="bi bi-list-check text-maroon me-1"></i> Administrative Answer Breakdown (Confidential)</h6>
    <div class="vstack gap-2">
      <?php foreach ($breakdown as $i => $b):
        $correctTxts = $b['correct_texts'] ? explode('||', $b['correct_texts']) : [];
        $status = $b['selected_option_id'] === null ? 'skipped' : ($b['is_correct'] ? 'correct' : 'wrong');
        $color  = $status === 'correct' ? 'success' : ($status === 'wrong' ? 'danger' : 'warning');
      ?>
        <div class="border rounded p-3 <?= ($showAudit && !empty($b['is_corrected'])) ? 'border-warning bg-warning-subtle bg-opacity-25' : '' ?>">
          <div class="d-flex justify-content-between gap-2">
            <div class="small fw-semibold">
              Q<?= $i + 1 ?>. <?= e($b['qtext']) ?>
              <?php if ($showAudit && !empty($b['is_corrected'])): ?><span class="badge text-bg-warning ms-1">Admin Corrected</span><?php endif; ?>
            </div>
            <span class="badge bg-<?= $color ?> text-nowrap align-self-start"><?= ucfirst($status) ?></span>
          </div>
          <div class="small mt-1">
            <?php if ($showAudit && !empty($b['is_corrected'])): ?>
              <span class="text-muted">Original: <?= e($b['original_text'] ?? 'skipped') ?></span> &middot;
            <?php endif; ?>
            Evaluated: <strong><?= e($b['selected_text'] ?? '— skipped —') ?></strong>
            <?php if ($status !== 'correct' && $correctTxts): ?>
              &middot; <span class="text-success">Key: <strong><?= e(implode(' / ', $correctTxts)) ?></strong></span>
            <?php endif; ?>
            <?php if (!empty($b['explanation'])): ?>
              <div class="text-muted mt-1"><em><?= e($b['explanation']) ?></em></div>
            <?php endif; ?>
          </div>
        </div>
      <?php endforeach; ?>
    </div>
  </div>
</div>
<?php include __DIR__ . '/includes/footer.php'; ?>
