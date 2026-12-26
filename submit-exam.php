<?php
/**
 * Transactional, server-authoritative examination submission & grading endpoint.
 * Grades STRICTLY by original question_id and option_id (immune to option shuffling).
 */
declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';

$me = require_student();
send_no_cache_headers();

$pdo = db();
$autoFinalizeId = (int) ($_GET['auto_finalize'] ?? 0);

if ($autoFinalizeId > 0) {
    $attemptIdPosted = $autoFinalizeId;
    $autoReason = 'time_expired';
    $answers = [];
    $chk = $pdo->prepare('SELECT quiz_id FROM attempts WHERE id = ? AND user_id = ? LIMIT 1');
    $chk->execute([$attemptIdPosted, $me['id']]);
    $quizId = (int) ($chk->fetchColumn() ?: 0);
    if ($quizId <= 0) redirect('exams.php');
} else {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') redirect('exams.php');
    verify_csrf();
    $quizId = (int) ($_POST['quiz_id'] ?? 0);
    $attemptIdPosted = (int) ($_POST['attempt_id'] ?? 0);
    $answers = is_array($_POST['ans'] ?? null) ? $_POST['ans'] : [];
    $autoReason = clean_string($_POST['auto_submit_reason'] ?? '', 40);
}

if ($quizId <= 0 || $attemptIdPosted <= 0) {
    flash('error', 'Invalid submission.');
    redirect('exams.php');
}

$pdo->beginTransaction();
try {
    $attStmt = $pdo->prepare('SELECT * FROM attempts WHERE id = ? AND user_id = ? AND quiz_id = ? FOR UPDATE');
    $attStmt->execute([$attemptIdPosted, $me['id'], $quizId]);
    $att = $attStmt->fetch();

    if (!$att) {
        $pdo->rollBack();
        flash('error', 'Attempt not found.');
        redirect('exams.php');
    }

    // Prevent duplicate submission
    if ($att['status'] !== 'in_progress') {
        $pdo->commit();
        redirect('result.php?id=' . (int) $att['id']);
    }

    // If deadline passed server-side, mark auto-submitted
    if (!empty($att['deadline_at']) && time() > strtotime((string) $att['deadline_at']) && $autoReason === '') {
        $autoReason = 'time_expired';
    }

    // Merge autosaved DB answers (server copy takes precedence over missing POST fields)
    $merged = [];
    $saStmt = $pdo->prepare('SELECT question_id, selected_option_id FROM attempt_answers WHERE attempt_id = ?');
    $saStmt->execute([$attemptIdPosted]);
    foreach ($saStmt->fetchAll() as $sa) {
        if ($sa['selected_option_id'] !== null) {
            $merged[(int) $sa['question_id']] = (int) $sa['selected_option_id'];
        }
    }
    foreach ($answers as $k => $v) {
        $qk = (int) $k;
        $ov = (int) $v;
        if ($qk > 0 && $ov > 0 && !isset($merged[$qk])) {
            $merged[$qk] = $ov;
        }
    }

    // Use the exact question set frozen in question_order_json for fairness
    $frozenIds = json_decode((string) ($att['question_order_json'] ?? ''), true);
    if (is_array($frozenIds) && $frozenIds) {
        $ph = implode(',', array_fill(0, count($frozenIds), '?'));
        $qStmt = $pdo->prepare("SELECT id, marks FROM questions WHERE quiz_id = ? AND id IN ($ph)");
        $qStmt->execute(array_merge([$quizId], array_map('intval', $frozenIds)));
    } else {
        $qStmt = $pdo->prepare('SELECT id, marks FROM questions WHERE quiz_id = ? AND is_active = 1');
        $qStmt->execute([$quizId]);
    }
    $questions = $qStmt->fetchAll();
    if (!$questions) {
        throw new RuntimeException('No questions found for grading.');
    }

    $qIds = array_column($questions, 'id');
    $phO = implode(',', array_fill(0, count($qIds), '?'));
    $oStmt = $pdo->prepare("SELECT id, question_id, is_correct FROM options WHERE question_id IN ($phO)");
    $oStmt->execute($qIds);

    $validOpts = [];
    foreach ($oStmt->fetchAll() as $o) {
        $validOpts[(int) $o['question_id']][(int) $o['id']] = (bool) $o['is_correct'];
    }

    $qInfoStmt = $pdo->prepare('SELECT marks_per_question, negative_marking_enabled, negative_marking_value FROM quizzes WHERE id = ? LIMIT 1');
    $qInfoStmt->execute([$quizId]);
    $quizCfg = $qInfoStmt->fetch() ?: [];

    $calc = calculate_attempt_totals($questions, $validOpts, $merged, $quizCfg);
    $score = $calc['score'];
    $totalMarks = $calc['total_marks'];
    $correct = $calc['correct'];
    $wrong = $calc['wrong'];
    $unanswered = $calc['unanswered'];
    $grading = $calc['grading'];

    $startedTs = !empty($att['started_at']) ? strtotime((string) $att['started_at']) : time();
    $timeTaken = max(0, time() - $startedTs);
    if (!empty($att['deadline_at'])) {
        $maxDur = max(0, strtotime((string) $att['deadline_at']) - $startedTs);
        if ($maxDur > 0 && $timeTaken > $maxDur) {
            $timeTaken = $maxDur;
        }
    }

    $status = $autoReason !== '' ? 'auto_submitted' : (!empty($att['is_flagged']) ? 'flagged' : 'submitted');
    $integrityHash = sign_payload([
        'attempt_id' => $attemptIdPosted,
        'user_id'    => (int) $me['id'],
        'quiz_id'    => $quizId,
        'score'      => $score,
        'total'      => $totalMarks,
        'correct'    => $correct,
        'wrong'      => $wrong,
        'skipped'    => $unanswered,
    ]);

    $pdo->prepare('
        UPDATE attempts
        SET score = ?, total_marks = ?, correct_count = ?, wrong_count = ?, unanswered_count = ?,
            time_taken_sec = ?, status = ?, auto_submit_reason = ?, integrity_hash = ?, submitted_at = NOW()
        WHERE id = ?
    ')->execute([
        $score, $totalMarks, $correct, $wrong, $unanswered,
        $timeTaken, $status, $autoReason ?: null, $integrityHash, $attemptIdPosted,
    ]);

    $insAns = $pdo->prepare('
        INSERT INTO attempt_answers (attempt_id, question_id, selected_option_id, original_option_id, is_correct, original_is_correct, saved_at)
        VALUES (?, ?, ?, ?, ?, ?, NOW())
        ON DUPLICATE KEY UPDATE
            selected_option_id = VALUES(selected_option_id),
            original_option_id = VALUES(original_option_id),
            is_correct = VALUES(is_correct),
            original_is_correct = VALUES(original_is_correct),
            saved_at = NOW()
    ');
    foreach ($grading as $qid => [$pickedOpt, $isCorr]) {
        $insAns->execute([$attemptIdPosted, $qid, $pickedOpt, $pickedOpt, $isCorr, $isCorr]);
    }

    $pdo->commit();
    audit_log($me, $autoReason !== '' ? 'exam_auto_submitted' : 'exam_submitted', 'attempt', $attemptIdPosted, null, [
        'quiz_id' => $quizId,
        'score'   => $score,
        'total'   => $totalMarks,
        'reason'  => $autoReason ?: 'manual',
    ]);
} catch (Throwable $e) {
    $pdo->rollBack();
    error_log('submit-exam: ' . $e->getMessage());
    flash('error', 'Could not finalize submission. Your saved answers are safe — please click Submit again.');
    redirect('take-exam.php?quiz=' . $quizId);
}

flash('success', $autoReason !== '' ? 'Examination submitted automatically as time expired.' : 'Examination submitted successfully.');
redirect('result.php?id=' . $attemptIdPosted);
