<?php
/**
 * Transactional, server-authoritative examination submission & grading endpoint.
 * Uses shared `finalize_exam_attempt()` helper for exact-once grading by original IDs.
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
    // Never blindly trust client-supplied auto_submit_reason except 'time_expired'
    $autoReason = '';
}

if ($quizId <= 0 || $attemptIdPosted <= 0) {
    flash('error', 'Invalid submission.');
    redirect('exams.php');
}

try {
    $res = finalize_exam_attempt($pdo, $attemptIdPosted, (int) $me['id'], $quizId, $answers, $autoReason, false, $me);
    if (!$res['ok']) {
        flash('error', 'Attempt not found.');
        redirect('exams.php');
    }
    if (!empty($res['already_submitted'])) {
        redirect('result.php?id=' . (int) $res['attempt_id']);
    }
    if (($res['auto_reason'] ?? '') === 'time_expired') {
        flash('success', 'Examination submitted automatically as time expired.');
    } else {
        flash('success', 'Examination submitted successfully.');
    }
    redirect('result.php?id=' . (int) $res['attempt_id']);
} catch (Throwable $e) {
    error_log('submit-exam: ' . $e->getMessage());
    flash('error', 'Could not finalize submission. Your saved answers are safe — please click Submit again.');
    redirect('take-exam.php?quiz=' . $quizId);
}
