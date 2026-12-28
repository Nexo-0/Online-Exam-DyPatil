<?php
/**
 * Pre-examination instructions & batch/attempt eligibility gate.
 */
declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';

$me = require_student();
$quizId = (int) ($_GET['quiz'] ?? 0);
if ($quizId <= 0) {
    flash('error', 'Invalid examination selected.');
    redirect('exams.php');
}

$pdo = db();
$stmt = $pdo->prepare('SELECT * FROM quizzes WHERE id = ? LIMIT 1');
$stmt->execute([$quizId]);
$quiz = $stmt->fetch();
if (!$quiz) {
    flash('error', 'Examination not found.');
    redirect('exams.php');
}

$access = check_student_exam_access($pdo, (int) $me['id'], $quiz);
$elig   = check_student_attempt_eligibility($pdo, (int) $me['id'], $quiz);

$qStatsStmt = $pdo->prepare('SELECT COUNT(*) AS qcount, COALESCE(SUM(marks), 0) AS total_marks FROM questions WHERE quiz_id = ? AND is_active = 1');
$qStatsStmt->execute([$quizId]);
$qStats = $qStatsStmt->fetch();

if ((int) $qStats['qcount'] === 0) {
    flash('error', 'This examination has no active questions yet.');
    redirect('exams.php');
}

$displayMarksPerQ = (isset($quiz['marks_per_question']) && (float) $quiz['marks_per_question'] > 0)
    ? round((float) $quiz['marks_per_question'], 2)
    : null;
$displayTotalMarks = $displayMarksPerQ !== null
    ? round((int) $qStats['qcount'] * $displayMarksPerQ, 2)
    : round((float) $qStats['total_marks'], 2);

$maxSwitches = (int) ($quiz['max_tab_switches'] ?? 3);
$policy = (string) ($quiz['integrity_policy'] ?? 'warn');

$pageTitle = 'Instructions · ' . $quiz['title'];
$activeNav = 'exams';
include __DIR__ . '/includes/header.php';
?>
<div class="container py-4">
  <div class="row justify-content-center">
    <div class="col-lg-9">
      <a href="<?= e(base_url('exams.php')) ?>" class="small text-decoration-none text-muted">&larr; Back to examinations</a>

      <div class="card card-elevated mt-2 p-4 p-md-5 anim-fade-up">
        <span class="dypp-tag mb-2"><?= e($quiz['course_code'] ?: ($quiz['tag'] ?: 'Exam')) ?></span>
        <h2 class="fw-bold mb-1"><?= e($quiz['title']) ?></h2>
        <p class="small text-muted mb-3">
          <?= e(APP_NAME) ?> &middot; <?= e(APP_DEPARTMENT) ?>
          <?php if (!empty($access['batch'])): ?>
            &middot; Batch: <strong><?= e($access['batch']['name']) ?></strong>
          <?php endif; ?>
        </p>

        <div class="row g-3 my-3">
          <div class="col-4">
            <div class="p-3 rounded bg-soft text-center">
              <div class="stat-label">Questions</div>
              <div class="fs-4 fw-bold tabular-nums"><?= (int) $qStats['qcount'] ?></div>
            </div>
          </div>
          <div class="col-4">
            <div class="p-3 rounded bg-soft text-center">
              <div class="stat-label">Total Marks</div>
              <div class="fs-4 fw-bold tabular-nums"><?= e(format_score($displayTotalMarks)) ?></div>
            </div>
          </div>
          <div class="col-4">
            <div class="p-3 rounded bg-soft text-center">
              <div class="stat-label">Duration</div>
              <div class="fs-4 fw-bold tabular-nums"><?= !empty($quiz['duration_minutes']) ? (int) $quiz['duration_minutes'] . ' min' : 'TBD' ?></div>
            </div>
          </div>
        </div>

        <?php if (!empty($quiz['instructions'])): ?>
          <div class="p-3 rounded bg-soft mb-4 small" style="white-space:pre-line"><?= e($quiz['instructions']) ?></div>
        <?php endif; ?>

        <h6 class="fw-bold mb-2">Important Examination Rules</h6>
        <ul class="small text-muted vstack gap-2 mb-4">
          <li>Every candidate receives the exact same fixed question set with an independently shuffled question and option order.</li>
          <li>Your independent server-controlled timer starts when you click <strong>Start Exam in Fullscreen</strong> and enter fullscreen mode. It continues even if you refresh, change tabs, or briefly disconnect.</li>
          <li>Answers are saved automatically to the server as you select options.</li>
          <li>Browser interruptions (tab changes, focus loss, fullscreen exits, session closures) are recorded with timestamps.
            <?php if ($policy === 'auto_submit' && $maxSwitches > 0): ?>
              Reaching <strong><?= $maxSwitches ?></strong> recorded interruptions triggers automatic submission.
            <?php elseif ($maxSwitches > 0): ?>
              A warning is shown when leaving the exam window (review threshold: <strong><?= $maxSwitches ?></strong>).
            <?php endif; ?>
          </li>
          <li>After submitting, <strong>only your final score</strong> is displayed. Correct answers and explanations are never shown to students.</li>
          <li>On a shared laboratory computer, always click <strong>Sign out securely</strong> immediately after submitting.</li>
        </ul>

        <?php if (!$access['allowed']): ?>
          <div class="alert alert-warning mb-0"><i class="bi bi-lock-fill me-1"></i><?= e($access['reason']) ?></div>
        <?php elseif (!$elig['allowed']): ?>
          <div class="alert alert-secondary mb-0"><i class="bi bi-info-circle me-1"></i><?= e($elig['reason']) ?></div>
        <?php else: ?>
          <form method="post" action="<?= e(base_url('take-exam.php?quiz=' . (int) $quiz['id'])) ?>" id="beginExamForm" data-require-fs="<?= !empty($quiz['require_fullscreen']) ? '1' : '0' ?>" class="border-top pt-4">
            <?= csrf_field() ?>
            <input type="hidden" name="acknowledge" value="1">
            <div class="form-check mb-3">
              <input class="form-check-input" type="checkbox" id="ackRules" required>
              <label class="form-check-label small fw-medium" for="ackRules">
                I have read and agree to follow the examination rules and supervision policy.
              </label>
            </div>
            <div id="fsStartNotice" class="alert alert-danger small py-2 d-none" role="alert"></div>
            <div class="d-flex justify-content-between align-items-center gap-2">
              <a href="<?= e(base_url('exams.php')) ?>" class="btn btn-outline-secondary">Cancel</a>
              <button type="submit" id="beginExamBtn" class="btn btn-primary btn-lg px-4"><i class="bi bi-arrows-fullscreen me-1"></i> Start Exam in Fullscreen</button>
            </div>
          </form>
          <script>
          (() => {
            const f = document.getElementById('beginExamForm');
            if (!f) return;
            const notice = document.getElementById('fsStartNotice');
            const btn = document.getElementById('beginExamBtn');
            const idleBtnHtml = btn ? btn.innerHTML : '';
            let starting = false;

            const showError = (msg) => {
              if (!notice) return;
              notice.textContent = msg;
              notice.classList.remove('d-none');
            };

            const resetButton = () => {
              starting = false;
              if (btn) {
                btn.disabled = false;
                btn.innerHTML = idleBtnHtml;
              }
            };

            f.addEventListener('submit', async (e) => {
              e.preventDefault();
              if (starting) return;
              starting = true;
              if (notice) {
                notice.textContent = '';
                notice.classList.add('d-none');
              }
              if (btn) {
                btn.disabled = true;
                btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1" aria-hidden="true"></span> Starting…';
              }

              // 1) Request fullscreen FIRST from the user's click gesture.
              //    If denied or unsupported, NEVER start the exam, create an attempt, or start the timer.
              let enteredFsHere = false;
              try {
                if (!document.fullscreenElement) {
                  if (typeof document.documentElement.requestFullscreen !== 'function') {
                    throw new Error('Fullscreen API unavailable');
                  }
                  await document.documentElement.requestFullscreen();
                  enteredFsHere = true;
                }
              } catch (err) {
                showError('Fullscreen mode is required to start the examination and could not be enabled. Please click "Start Exam in Fullscreen" again and allow fullscreen.');
                resetButton();
                return;
              }

              // 2) Start the attempt over fetch inside the SAME document so fullscreen is NOT lost by navigation.
              try {
                const res = await fetch(f.action, {
                  method: 'POST',
                  body: new FormData(f),
                  credentials: 'same-origin',
                  headers: { 'X-Requested-With': 'fetch' },
                });

                if (res.redirected && !res.url.includes('take-exam.php')) {
                  if (enteredFsHere && document.fullscreenElement) {
                    try { await document.exitFullscreen(); } catch (_) {}
                  }
                  window.location.href = res.url;
                  return;
                }

                if (!res.ok) {
                  throw new Error('Server returned HTTP ' + res.status);
                }

                const html = await res.text();
                const doc = new DOMParser().parseFromString(html, 'text/html');
                const nextForm = doc.getElementById('examForm');
                if (!nextForm) {
                  throw new Error('Examination interface could not be loaded.');
                }

                document.body.className = doc.body.className;
                document.body.innerHTML = doc.body.innerHTML;
                document.documentElement.setAttribute('data-bs-theme', 'light');
                if (doc.title) document.title = doc.title;
                if (window.history && typeof window.history.replaceState === 'function') {
                  window.history.replaceState(null, '', res.url);
                }
                window.scrollTo(0, 0);

                if (typeof window.initExamEngine === 'function') {
                  window.initExamEngine();
                }
              } catch (err) {
                if (enteredFsHere && document.fullscreenElement) {
                  try { await document.exitFullscreen(); } catch (_) {}
                }
                showError('Unable to start the examination right now. No attempt was started — please click "Start Exam in Fullscreen" to retry.');
                resetButton();
              }
            });
          })();
          </script>
        <?php endif; ?>
      </div>
    </div>
  </div>
</div>
<?php include __DIR__ . '/includes/footer.php'; ?>
