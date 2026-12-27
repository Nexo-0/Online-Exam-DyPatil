<?php
/**
 * High-concurrency idempotent answer autosave endpoint (supports 30+ simultaneous lab PCs).
 * SECURITY: Student-owned active attempt only; server-authoritative deadline; NEVER exposes `is_correct`.
 */
declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';
send_no_cache_headers();
header('Content-Type: application/json; charset=utf-8');

$me = current_user();
if (!$me || $me['role'] !== 'student') {
    http_response_code(401);
    echo json_encode(['ok' => false, 'error' => 'Unauthorized']);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'Method not allowed']);
    exit;
}

verify_csrf();

$attemptId  = (int) ($_POST['attempt_id'] ?? 0);
$quizId     = (int) ($_POST['quiz_id'] ?? 0);
$questionId = (int) ($_POST['question_id'] ?? 0);
$optionId   = (int) ($_POST['option_id'] ?? 0);

if ($attemptId <= 0 || $quizId <= 0 || $questionId <= 0 || $optionId <= 0) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Invalid parameters']);
    exit;
}

$pdo = db();
$aStmt = $pdo->prepare('SELECT id, status, deadline_at FROM attempts WHERE id = ? AND user_id = ? AND quiz_id = ? LIMIT 1');
$aStmt->execute([$attemptId, $me['id'], $quizId]);
$att = $aStmt->fetch();

if (!$att) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'Attempt is no longer active']);
    exit;
}

if ($att['status'] !== 'in_progress') {
    http_response_code(409);
    echo json_encode([
        'ok'           => false,
        'finalized'    => true,
        'status'       => (string) $att['status'],
        'redirect_url' => base_url('result.php?id=' . $attemptId),
        'error'        => 'Attempt has already been finalized',
    ]);
    exit;
}

// Enforce server-authoritative timer deadline (small 5s clock grace for in-flight requests)
if (!empty($att['deadline_at']) && time() > (strtotime((string) $att['deadline_at']) + 5)) {
    http_response_code(409);
    echo json_encode(['ok' => false, 'expired' => true, 'error' => 'Time limit expired']);
    exit;
}

// Validate original option_id belongs to original question_id & quiz_id (NEVER query is_correct)
$vStmt = $pdo->prepare('
    SELECT o.id FROM options o
    JOIN questions q ON q.id = o.question_id
    WHERE o.id = ? AND q.id = ? AND q.quiz_id = ?
    LIMIT 1
');
$vStmt->execute([$optionId, $questionId, $quizId]);
if (!$vStmt->fetch()) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Invalid option']);
    exit;
}

try {
    // Atomic upsert backed by UNIQUE(attempt_id, question_id)
    $pdo->prepare('
        INSERT INTO attempt_answers (attempt_id, question_id, selected_option_id, original_option_id, is_correct, saved_at)
        VALUES (?, ?, ?, ?, 0, NOW())
        ON DUPLICATE KEY UPDATE
            selected_option_id = VALUES(selected_option_id),
            original_option_id = VALUES(original_option_id),
            saved_at = NOW()
    ')->execute([$attemptId, $questionId, $optionId, $optionId]);

    $pdo->prepare('UPDATE attempts SET last_saved_at = NOW() WHERE id = ?')->execute([$attemptId]);

    echo json_encode(['ok' => true, 'saved_at' => date('c')]);
} catch (Throwable $e) {
    error_log('autosave-answer: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'Temporary save error']);
}
