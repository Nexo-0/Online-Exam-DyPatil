<?php
/**
 * Distraction-Free Laboratory Examination Engine (250 MCQs, one-question-at-a-time).
 *
 * SECURITY & INTEGRITY GUARANTEES:
 *   - NEVER selects or sends `is_correct` to the client.
 *   - Fixed question set per exam; question & option order shuffled independently per attempt
 *     and persisted in `question_order_json` / `option_order_json` so refresh/reconnect
 *     restores the EXACT original sequence.
 *   - Server-authoritative `deadline_at` (timer continues across refresh, tab switch, or disconnect).
 *   - Strict no-cache headers for shared laboratory computer isolation.
 */
declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';

$me = require_student();
send_no_cache_headers();

$quizId = (int) ($_GET['quiz'] ?? 0);
if ($quizId <= 0) {
    flash('error', 'Invalid examination.');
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

// Check for existing active in-progress attempt first
$ipStmt = $pdo->prepare("SELECT * FROM attempts WHERE user_id = ? AND quiz_id = ? AND status = 'in_progress' ORDER BY id DESC LIMIT 1");
$ipStmt->execute([$me['id'], $quizId]);
$attempt = $ipStmt->fetch() ?: null;

if (!$attempt) {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        redirect('exam-instructions.php?quiz=' . $quizId);
    }
    verify_csrf();

    $access = check_student_exam_access($pdo, (int) $me['id'], $quiz);
    if (!$access['allowed']) {
        flash('error', $access['reason']);
        redirect('exams.php');
    }
    $elig = check_student_attempt_eligibility($pdo, (int) $me['id'], $quiz);
    if (!$elig['allowed']) {
        flash('error', $elig['reason']);
        redirect('exams.php');
    }
}

// Fetch active fixed question set and options (STRICTLY NO is_correct!)
$qStmt = $pdo->prepare('SELECT id, text, marks FROM questions WHERE quiz_id = ? AND is_active = 1 ORDER BY id');
$qStmt->execute([$quizId]);
$rawQuestions = $qStmt->fetchAll();
if (!$rawQuestions) {
    flash('error', 'This examination has no active questions.');
    redirect('exams.php');
}
$qById = [];
$allQIds = [];
foreach ($rawQuestions as $rq) {
    $qid = (int) $rq['id'];
    $qById[$qid] = $rq;
    $allQIds[] = $qid;
}

$placeholders = implode(',', array_fill(0, count($allQIds), '?'));
$oStmt = $pdo->prepare("SELECT id, question_id, text FROM options WHERE question_id IN ($placeholders) ORDER BY id");
$oStmt->execute($allQIds);
$optById = [];
$optIdsByQ = [];
foreach ($oStmt->fetchAll() as $ro) {
    $qid = (int) $ro['question_id'];
    $oid = (int) $ro['id'];
    $optById[$oid] = $ro;
    $optIdsByQ[$qid][] = $oid;
}

$durationMin = (int) ($quiz['duration_minutes'] ?? 0);
if ($durationMin <= 0) {
    flash('error', 'Examination duration has not been configured yet.');
    redirect('exams.php');
}

$displayMarksPerQ = (isset($quiz['marks_per_question']) && (float) $quiz['marks_per_question'] > 0)
    ? round((float) $quiz['marks_per_question'], 2)
    : null;

// Create new attempt with independent persisted shuffle, server-authoritative deadline,
// and user-row locking to prevent duplicate in_progress attempts on double-click (BUG-EXAM-02).
if (!$attempt) {
    $pdo->beginTransaction();
    try {
        // Serialize concurrent start attempts for this student
        $lockUser = $pdo->prepare('SELECT id FROM users WHERE id = ? FOR UPDATE');
        $lockUser->execute([(int) $me['id']]);

        $dupIp = $pdo->prepare("SELECT * FROM attempts WHERE user_id = ? AND quiz_id = ? AND status = 'in_progress' ORDER BY id DESC LIMIT 1 FOR UPDATE");
        $dupIp->execute([$me['id'], $quizId]);
        $existingIp = $dupIp->fetch() ?: null;

        if ($existingIp) {
            $pdo->commit();
            $attempt = $existingIp;
            $attemptId = (int) $attempt['id'];
        } else {
            $access = check_student_exam_access($pdo, (int) $me['id'], $quiz);
            $elig   = check_student_attempt_eligibility($pdo, (int) $me['id'], $quiz);
            if (!$access['allowed']) {
                $pdo->rollBack();
                flash('error', $access['reason']);
                redirect('exams.php');
            }
            if (!$elig['allowed']) {
                $pdo->rollBack();
                flash('error', $elig['reason']);
                redirect('exams.php');
            }

            $shuffle = build_attempt_shuffle($allQIds, $optIdsByQ);
            $qOrderJson = json_encode($shuffle['questions']);
            $oOrderJson = json_encode($shuffle['options']);
            $totalMarks = $displayMarksPerQ !== null
                ? round(count($rawQuestions) * $displayMarksPerQ, 2)
                : round(array_sum(array_map(fn($q) => (float) $q['marks'], $rawQuestions)), 2);

            $numStmt = $pdo->prepare('SELECT COALESCE(MAX(attempt_number), 0) + 1 FROM attempts WHERE user_id = ? AND quiz_id = ?');
            $numStmt->execute([$me['id'], $quizId]);
            $attemptNumber = (int) $numStmt->fetchColumn();

            $sessionToken = bin2hex(random_bytes(24));
            $batchId = $access['batch']['id'] ?? null;
            $retakeReqId = $elig['retake_request_id'];

            $ins = $pdo->prepare("
                INSERT INTO attempts
                    (user_id, quiz_id, batch_id, score, total_marks, correct_count, wrong_count, unanswered_count,
                     time_taken_sec, status, attempt_number, retake_request_id, exam_session_token,
                     question_order_json, option_order_json, started_at, deadline_at, submitted_at)
                VALUES (?, ?, ?, 0, ?, 0, 0, ?, 0, 'in_progress', ?, ?, ?, ?, ?, NOW(), DATE_ADD(NOW(), INTERVAL ? MINUTE), NOW())
            ");
            $ins->execute([
                $me['id'], $quizId, $batchId, $totalMarks, count($allQIds),
                $attemptNumber, $retakeReqId, $sessionToken, $qOrderJson, $oOrderJson, $durationMin,
            ]);
            $attemptId = (int) $pdo->lastInsertId();

            if ($retakeReqId) {
                $pdo->prepare("UPDATE retake_requests SET status = 'used', new_attempt_id = ? WHERE id = ? AND user_id = ?")
                    ->execute([$attemptId, $retakeReqId, $me['id']]);
            }
            $pdo->commit();

            $reStmt = $pdo->prepare('SELECT * FROM attempts WHERE id = ? LIMIT 1');
            $reStmt->execute([$attemptId]);
            $attempt = $reStmt->fetch();
            audit_log($me, 'exam_started', 'attempt', $attemptId, null, ['quiz_id' => $quizId, 'batch_id' => $batchId, 'attempt_number' => $attemptNumber]);
        }
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('take-exam start: ' . $e->getMessage());
        flash('error', 'Could not initialize your examination attempt. Please try again.');
        redirect('exams.php');
    }
}

$attemptId = (int) $attempt['id'];

// Check server-authoritative deadline
$deadlineTs = !empty($attempt['deadline_at'])
    ? strtotime((string) $attempt['deadline_at'])
    : (strtotime((string) $attempt['started_at']) + ($durationMin * 60));
$remainingSec = $deadlineTs - time();

if ($remainingSec <= 0) {
    // Auto-finalize server-side immediately on expired timer
    header('Location: ' . base_url('submit-exam.php?auto_finalize=' . $attemptId));
    exit;
}

// Restore persisted shuffle order (NEVER reshuffle on refresh or reconnect!)
$qOrder = json_decode((string) ($attempt['question_order_json'] ?? ''), true);
$oOrder = json_decode((string) ($attempt['option_order_json'] ?? ''), true);
if (!is_array($qOrder) || empty($qOrder)) {
    $qOrder = $allQIds;
}
if (!is_array($oOrder)) {
    $oOrder = [];
}

// Restore saved answers
$savedAnswers = [];
$saStmt = $pdo->prepare('SELECT question_id, selected_option_id FROM attempt_answers WHERE attempt_id = ?');
$saStmt->execute([$attemptId]);
foreach ($saStmt->fetchAll() as $sa) {
    if ($sa['selected_option_id'] !== null) {
        $savedAnswers[(int) $sa['question_id']] = (int) $sa['selected_option_id'];
    }
}

$orderedQuestions = [];
foreach ($qOrder as $qid) {
    $qid = (int) $qid;
    if (!isset($qById[$qid])) continue;
    $q = $qById[$qid];
    $opts = [];
    $seq = $oOrder[(string) $qid] ?? ($optIdsByQ[$qid] ?? []);
    foreach ($seq as $oid) {
        $oid = (int) $oid;
        if (isset($optById[$oid]) && (int) $optById[$oid]['question_id'] === $qid) {
            $opts[] = $optById[$oid];
        }
    }
    $q['options'] = $opts;
    $orderedQuestions[] = $q;
}

$totalQ = count($orderedQuestions);
$maxSwitches = (int) ($quiz['max_tab_switches'] ?? 3);
$policy = (string) ($quiz['integrity_policy'] ?? 'warn');
$requireFs = !empty($quiz['require_fullscreen']);
$initialInterruptions = (int) ($attempt['interruption_count'] ?? 0);

$isExamFocus = true;
$pageTitle = $quiz['title'];
include __DIR__ . '/includes/header.php';
?>
<div class="container py-3">
  <?php if ($requireFs): ?>
    <div id="fsPromptBar" class="alert alert-warning py-2 px-3 mb-3 d-none d-flex flex-wrap justify-content-between align-items-center gap-2 small">
      <span><i class="bi bi-arrows-fullscreen me-1"></i> This examination requests fullscreen mode. Click to enter fullscreen (exiting fullscreen may count as a violation).</span>
      <button type="button" id="fsPromptEnterBtn" class="btn btn-sm btn-charcoal">Enter Fullscreen</button>
    </div>
  <?php endif; ?>
  <!-- Minimal Fixed Status Header -->
  <div class="card p-3 mb-3">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
      <div>
        <div class="fw-bold"><?= e($quiz['title']) ?></div>
        <div class="small text-muted d-flex flex-wrap gap-3 mt-1">
          <span id="answeredProgress" class="tabular-nums"><?= count($savedAnswers) ?> / <?= $totalQ ?> answered</span>
          <span id="autosaveStatus" data-saved-count="<?= count($savedAnswers) ?>"><?= count($savedAnswers) > 0 ? '<i class="bi bi-cloud-check text-success"></i> ' . count($savedAnswers) . ' restored' : '<i class="bi bi-cloud text-muted"></i> Not yet saved' ?></span>
          <span>Interruptions: <strong id="interruptionCount" class="tabular-nums"><?= $initialInterruptions ?></strong><?= $maxSwitches > 0 ? '/' . $maxSwitches : '' ?></span>
        </div>
      </div>
      <div class="d-flex align-items-center gap-2">
        <button type="button" id="enterFullscreenBtn" class="btn btn-outline-secondary btn-sm" title="Fullscreen mode">
          <i class="bi bi-arrows-fullscreen"></i>
        </button>
        <div id="examTimer" class="exam-timer text-center" data-seconds="<?= (int) $remainingSec ?>" role="timer" aria-live="off">
          <div style="font-size:0.62rem;letter-spacing:0.08em;opacity:0.8;text-transform:uppercase">Time Left</div>
          <span class="fs-4 fw-bold" data-display>Loading…</span>
        </div>
      </div>
    </div>
  </div>

  <form
    id="examForm"
    method="post"
    action="<?= e(base_url('submit-exam.php')) ?>"
    data-quiz-id="<?= $quizId ?>"
    data-attempt-id="<?= $attemptId ?>"
    data-total-questions="<?= $totalQ ?>"
    data-autosave-url="<?= e(base_url('autosave-answer.php')) ?>"
    data-interrupt-url="<?= e(base_url('log-interruption.php')) ?>"
    data-max-switches="<?= $maxSwitches ?>"
    data-integrity-policy="<?= e($policy) ?>"
    data-require-fullscreen="<?= $requireFs ? '1' : '0' ?>"
    data-initial-interruptions="<?= $initialInterruptions ?>"
    data-single-mode="1"
  >
    <?= csrf_field() ?>
    <input type="hidden" name="quiz_id" value="<?= $quizId ?>">
    <input type="hidden" name="attempt_id" value="<?= $attemptId ?>">

    <div class="row g-3">
      <div class="col-lg-8 col-xl-9">
        <?php foreach ($orderedQuestions as $idx => $q):
          $qid = (int) $q['id'];
          $picked = $savedAnswers[$qid] ?? 0;
        ?>
          <div class="card question-card exam-q-panel <?= $idx === 0 ? 'active' : '' ?> <?= $picked > 0 ? 'answered' : '' ?> p-4" id="q-<?= $qid ?>" data-q-index="<?= $idx ?>">
            <div class="d-flex justify-content-between align-items-center mb-3">
              <span class="small fw-semibold text-muted tabular-nums">Question <?= $idx + 1 ?> of <?= $totalQ ?></span>
              <?php $cardMarks = $displayMarksPerQ !== null ? $displayMarksPerQ : (float) $q['marks']; ?>
              <span class="dypp-tag dypp-tag-neutral"><?= e(format_score($cardMarks)) ?> mark<?= $cardMarks != 1.0 ? 's' : '' ?></span>
            </div>
            <h5 class="fw-semibold mb-4" style="line-height:1.5"><?= e($q['text']) ?></h5>
            <?php foreach ($q['options'] as $oi => $o):
              $oid = (int) $o['id'];
            ?>
              <label class="option-label">
                <input type="radio" name="ans[<?= $qid ?>]" value="<?= $oid ?>" data-qid="<?= $qid ?>" data-q-index="<?= $idx ?>" <?= $picked === $oid ? 'checked' : '' ?>>
                <span><strong class="text-muted me-2"><?= chr(65 + $oi) ?>.</strong><?= e($o['text']) ?></span>
              </label>
            <?php endforeach; ?>
          </div>
        <?php endforeach; ?>

        <div class="card p-3 mt-3 d-flex flex-row justify-content-between align-items-center gap-2">
          <button type="button" id="prevQBtn" class="btn btn-outline-secondary" disabled>
            <i class="bi bi-arrow-left me-1"></i> Previous
          </button>
          <button type="button" id="openSubmitModalBtn" class="btn btn-primary px-4">
            <i class="bi bi-check2-circle me-1"></i> Submit Examination
          </button>
          <button type="button" id="nextQBtn" class="btn btn-charcoal">
            Next <i class="bi bi-arrow-right ms-1"></i>
          </button>
        </div>
      </div>

      <div class="col-lg-4 col-xl-3">
        <div class="card p-3">
          <div class="d-flex justify-content-between align-items-center mb-2">
            <h6 class="fw-bold mb-0 small text-uppercase">Question Palette</h6>
            <span class="small text-muted tabular-nums"><?= $totalQ ?> Qs</span>
          </div>
          <div class="palette-grid-250">
            <?php foreach ($orderedQuestions as $idx => $q):
              $qid = (int) $q['id'];
              $isAns = !empty($savedAnswers[$qid]);
            ?>
              <button
                type="button"
                class="btn btn-outline-secondary btn-sm palette-btn <?= $isAns ? 'answered' : '' ?> <?= $idx === 0 ? 'current' : '' ?>"
                data-jump-index="<?= $idx ?>"
                data-jump-question="<?= $qid ?>"
              ><?= $idx + 1 ?></button>
            <?php endforeach; ?>
          </div>
          <div class="small text-muted border-top mt-3 pt-2 d-flex justify-content-between">
            <span><span class="d-inline-block rounded-1 me-1" style="width:10px;height:10px;background:#15803D"></span>Answered</span>
            <span><span class="d-inline-block rounded-1 border me-1" style="width:10px;height:10px"></span>Unanswered</span>
          </div>
        </div>
      </div>
    </div>
  </form>
</div>

<!-- Final Submission Confirmation Modal -->
<div class="modal fade" id="submitConfirmModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered">
    <div class="modal-content">
      <div class="modal-header">
        <h5 class="modal-title fw-bold">Confirm Final Submission</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <div class="modal-body">
        <p class="mb-2" id="submitSummaryText"></p>
        <p class="small text-muted mb-0">Once submitted, you cannot modify your answers. Only your final score will be displayed.</p>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Continue Exam</button>
        <button type="button" class="btn btn-primary" id="confirmFinalSubmitBtn">Yes, Submit Now</button>
      </div>
    </div>
  </div>
</div>

<!-- Interruption Warning Modal -->
<div class="modal fade" id="integrityModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered">
    <div class="modal-content">
      <div class="modal-header bg-warning-subtle">
        <h5 class="modal-title fw-bold text-dark"><i class="bi bi-exclamation-triangle-fill text-warning me-1"></i> Examination Integrity Notice</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <div class="modal-body">
        <p id="integrityModalText" class="mb-2"></p>
        <p class="small text-muted mb-0">Please stay inside the examination window until you submit.</p>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-primary" data-bs-dismiss="modal">Return to Exam</button>
      </div>
    </div>
  </div>
</div>
<?php include __DIR__ . '/includes/footer.php'; ?>
