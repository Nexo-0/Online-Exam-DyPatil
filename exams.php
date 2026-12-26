<?php
/**
 * Student Examination Entry Page (minimal, batch-aware).
 */
declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';

$me = require_student();
$pdo = db();

$exams = $pdo->query("
    SELECT q.*, (SELECT COUNT(*) FROM questions WHERE quiz_id = q.id AND is_active = 1) AS qcount
    FROM quizzes q
    WHERE q.is_published = 1 AND q.is_archived = 0
    ORDER BY q.created_at DESC
")->fetchAll();

$pageTitle = 'Examination';
$activeNav = 'exams';
include __DIR__ . '/includes/header.php';
?>
<div class="container py-4">
  <div class="page-header">
    <div>
      <div class="dypp-eyebrow mb-1">Assessment Portal</div>
      <h2 class="mb-0">Scheduled Examinations</h2>
      <p class="text-muted small mb-0">View active examinations and availability windows.</p>
    </div>
  </div>

  <?php if (!$exams): ?>
    <div class="card p-5 text-center text-muted anim-fade-up">
      <i class="bi bi-journal-x fs-1 opacity-50"></i>
      <p class="mt-2 mb-0">No examination is currently published.</p>
    </div>
  <?php else: ?>
    <div class="row g-3">
      <?php foreach ($exams as $q):
        $access = check_student_exam_access($pdo, (int) $me['id'], $q);
        $elig   = check_student_attempt_eligibility($pdo, (int) $me['id'], $q);

        $ipStmt = $pdo->prepare("SELECT id FROM attempts WHERE user_id = ? AND quiz_id = ? AND status = 'in_progress' ORDER BY id DESC LIMIT 1");
        $ipStmt->execute([$me['id'], $q['id']]);
        $inProg = $ipStmt->fetch();

        $doneStmt = $pdo->prepare("SELECT id FROM attempts WHERE user_id = ? AND quiz_id = ? AND status <> 'in_progress' ORDER BY submitted_at DESC LIMIT 1");
        $doneStmt->execute([$me['id'], $q['id']]);
        $done = $doneStmt->fetch();
      ?>
        <div class="col-md-6">
          <div class="card exam-card h-100 p-4 d-flex flex-column anim-fade-up">
            <div class="d-flex justify-content-between align-items-center mb-2">
              <span class="dypp-tag"><?= e($q['course_code'] ?: ($q['tag'] ?: 'Exam')) ?></span>
              <span class="small text-muted tabular-nums">
                <?= !empty($q['duration_minutes']) ? (int) $q['duration_minutes'] . ' min' : 'Duration pending' ?>
              </span>
            </div>
            <h5 class="fw-bold mb-2"><?= e($q['title']) ?></h5>
            <p class="small text-muted flex-grow-1 mb-3"><?= (int) $q['qcount'] ?> questions &middot; Independent shuffle per student.</p>

            <?php if (!empty($access['batch'])): ?>
              <div class="small bg-soft rounded p-2 px-3 mb-3">
                <strong><?= e($access['batch']['name']) ?></strong>:
                <?= e(date('d M Y, H:i', strtotime($access['batch']['starts_at']))) ?> – <?= e(date('H:i', strtotime($access['batch']['ends_at']))) ?>
              </div>
            <?php endif; ?>

            <div class="pt-3 border-top">
              <?php if ($inProg): ?>
                <a href="<?= e(base_url('take-exam.php?quiz=' . (int) $q['id'])) ?>" class="btn btn-primary w-100">Resume Examination</a>
              <?php elseif ($access['allowed'] && $elig['allowed']): ?>
                <a href="<?= e(base_url('exam-instructions.php?quiz=' . (int) $q['id'])) ?>" class="btn btn-primary w-100">View Instructions &amp; Start</a>
              <?php elseif ($done): ?>
                <a href="<?= e(base_url('result.php?id=' . (int) $done['id'])) ?>" class="btn btn-outline-primary w-100">View Final Score</a>
              <?php else: ?>
                <div class="small text-muted"><i class="bi bi-lock me-1"></i><?= e($access['reason'] ?: $elig['reason']) ?></div>
              <?php endif; ?>
            </div>
          </div>
        </div>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>
</div>
<?php include __DIR__ . '/includes/footer.php'; ?>
