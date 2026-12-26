<?php
/**
 * Minimal Student Dashboard (strictly NO leaderboard, accuracy stats, or answer review).
 */
declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';

$me = require_student();
$pdo = db();

$exams = $pdo->query("
    SELECT q.*,
           (SELECT COUNT(*) FROM questions WHERE quiz_id = q.id AND is_active = 1) AS qcount
    FROM quizzes q
    WHERE q.is_published = 1
    ORDER BY q.created_at DESC
")->fetchAll();

// Determine status for each published exam (access + attempt state)
$examCards = [];
foreach ($exams as $ex) {
    $access = check_student_exam_access($pdo, (int) $me['id'], $ex);
    $elig   = check_student_attempt_eligibility($pdo, (int) $me['id'], $ex);

    $ipStmt = $pdo->prepare("SELECT id, deadline_at FROM attempts WHERE user_id = ? AND quiz_id = ? AND status = 'in_progress' ORDER BY id DESC LIMIT 1");
    $ipStmt->execute([$me['id'], $ex['id']]);
    $inProgress = $ipStmt->fetch() ?: null;

    $doneStmt = $pdo->prepare("SELECT id, status, submitted_at FROM attempts WHERE user_id = ? AND quiz_id = ? AND status <> 'in_progress' ORDER BY submitted_at DESC LIMIT 1");
    $doneStmt->execute([$me['id'], $ex['id']]);
    $latestCompleted = $doneStmt->fetch() ?: null;

    $examCards[] = [
        'quiz'       => $ex,
        'access'     => $access,
        'elig'       => $elig,
        'in_prog'    => $inProgress,
        'latest'     => $latestCompleted,
    ];
}

$pageTitle = 'Dashboard';
$activeNav = 'dashboard';
include __DIR__ . '/includes/header.php';
?>
<div class="container py-4">
  <div class="card card-elevated p-4 mb-4 anim-fade-up border-top border-4" style="border-top-color:var(--dypp-maroon) !important">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-3">
      <div>
        <div class="dypp-eyebrow mb-1"><?= e(APP_NAME) ?></div>
        <h2 class="fw-bold mb-1">Welcome, <?= e($me['name']) ?></h2>
        <p class="small mb-1 fw-medium text-body"><?= e(APP_SUBJECT_NAME) ?></p>
        <p class="text-muted small mb-0">
          Roll Number: <strong class="text-body tabular-nums"><?= e($me['roll_no'] ?: 'Not Assigned') ?></strong>
          &middot; <?= e(APP_DEPARTMENT) ?>
          &middot; Course <?= e(APP_COURSE_CODE) ?>
          &middot; AY <?= e(APP_ACADEMIC_YEAR) ?>
        </p>
      </div>
      <div class="d-flex gap-2">
        <a href="<?= e(base_url('exams.php')) ?>" class="btn btn-primary"><i class="bi bi-journal-text me-1"></i> Examination</a>
        <a href="<?= e(base_url('profile.php')) ?>" class="btn btn-outline-secondary"><i class="bi bi-person-gear me-1"></i> Account</a>
      </div>
    </div>
  </div>

  <div class="row g-4">
    <div class="col-lg-8">
      <h5 class="fw-bold mb-3"><i class="bi bi-journal-check text-maroon me-1"></i> Examination Availability</h5>
      <?php if (!$examCards): ?>
        <div class="card p-5 text-center text-muted anim-fade-up">
          <i class="bi bi-hourglass-split fs-1 opacity-50"></i>
          <h6 class="mt-3 mb-1">No examination is currently open</h6>
          <p class="small mb-0">Please wait for your faculty supervisor to publish your scheduled examination.</p>
        </div>
      <?php else: ?>
        <div class="vstack gap-3 anim-stagger">
          <?php foreach ($examCards as $card):
            $q = $card['quiz'];
            $acc = $card['access'];
            $elig = $card['elig'];
            $inProg = $card['in_prog'];
            $latest = $card['latest'];
          ?>
            <div class="card p-4 anim-fade-up">
              <div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-2">
                <div>
                  <span class="dypp-tag mb-1"><?= e($q['course_code'] ?: ($q['tag'] ?: 'Exam')) ?></span>
                  <h5 class="fw-bold mb-1"><?= e($q['title']) ?></h5>
                  <div class="small text-muted">
                    <?= (int) $q['qcount'] ?> Questions
                    &middot; Duration:
                    <?php if (!empty($q['duration_minutes'])): ?>
                      <strong><?= (int) $q['duration_minutes'] ?> minutes</strong>
                    <?php else: ?>
                      <strong class="text-warning">To be configured</strong>
                    <?php endif; ?>
                  </div>
                </div>
                <div>
                  <?php if ($inProg): ?>
                    <span class="badge bg-warning text-dark">In Progress</span>
                  <?php elseif ($acc['allowed'] && $elig['allowed']): ?>
                    <span class="badge bg-success">Ready</span>
                  <?php elseif ($latest && !$elig['allowed']): ?>
                    <span class="badge bg-secondary">Submitted</span>
                  <?php else: ?>
                    <span class="badge bg-light text-dark border">Unavailable</span>
                  <?php endif; ?>
                </div>
              </div>

              <?php if (!empty($acc['batch'])): ?>
                <div class="small bg-soft rounded p-2 px-3 mb-3">
                  <i class="bi bi-people text-maroon me-1"></i>
                  Batch: <strong><?= e($acc['batch']['name']) ?></strong>
                  <?php if (!empty($acc['batch']['lab_name'])): ?> (<?= e($acc['batch']['lab_name']) ?>)<?php endif; ?>
                  &middot; Window: <?= e(date('d M Y, H:i', strtotime($acc['batch']['starts_at']))) ?> – <?= e(date('H:i', strtotime($acc['batch']['ends_at']))) ?>
                </div>
              <?php endif; ?>

              <?php if ($inProg): ?>
                <a href="<?= e(base_url('take-exam.php?quiz=' . (int) $q['id'])) ?>" class="btn btn-primary">
                  <i class="bi bi-play-fill me-1"></i> Resume Examination
                </a>
              <?php elseif ($acc['allowed'] && $elig['allowed']): ?>
                <a href="<?= e(base_url('exam-instructions.php?quiz=' . (int) $q['id'])) ?>" class="btn btn-primary">
                  <i class="bi bi-arrow-right-circle me-1"></i> View Instructions &amp; Start
                </a>
              <?php elseif ($latest): ?>
                <div class="d-flex flex-wrap align-items-center gap-2">
                  <a href="<?= e(base_url('result.php?id=' . (int) $latest['id'])) ?>" class="btn btn-outline-primary btn-sm">
                    <i class="bi bi-clipboard-check me-1"></i> View Final Score
                  </a>
                  <?php if (!empty($elig['reason'])): ?>
                    <span class="small text-muted"><?= e($elig['reason']) ?></span>
                  <?php endif; ?>
                </div>
              <?php else: ?>
                <div class="small text-muted"><i class="bi bi-info-circle me-1"></i><?= e($acc['reason'] ?: $elig['reason']) ?></div>
              <?php endif; ?>
            </div>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </div>

    <div class="col-lg-4">
      <div class="card p-4 anim-fade-up">
        <h6 class="fw-bold mb-3"><i class="bi bi-info-circle text-maroon me-1"></i> Examination Instructions</h6>
        <ul class="small text-muted vstack gap-2 ps-3 mb-0">
          <li>Ensure your roll number matches your hall ticket before starting.</li>
          <li>Each student receives the same fixed questions in an independently shuffled order.</li>
          <li>Answers are saved automatically as you navigate through questions.</li>
          <li>The examination timer is server-controlled and continues across refreshes.</li>
          <li>Switching tabs, exiting fullscreen, or losing focus is logged for review.</li>
          <li>After submission, only your final score is displayed.</li>
          <li>Always click <strong>Sign out</strong> when leaving a shared laboratory computer.</li>
        </ul>
      </div>
    </div>
  </div>
</div>
<?php include __DIR__ . '/includes/footer.php'; ?>
