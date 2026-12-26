<?php
/**
 * Records examination interruption events (tab switch, focus loss, fullscreen exit,
 * visibility change, unexpected session termination).
 */
declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';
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

$allowedTypes = [
    'tab_switch', 'window_blur', 'window_focus', 'fullscreen_exit',
    'visibility_hidden', 'session_terminated', 'session_resumed',
    'page_reload', 'network_offline', 'network_online', 'copy_attempt',
];
$infoOnlyTypes = ['window_focus', 'network_online', 'session_resumed'];

$attemptId  = (int) ($_POST['attempt_id'] ?? 0);
$quizId     = (int) ($_POST['quiz_id'] ?? 0);
$eventType  = (string) ($_POST['event_type'] ?? '');
$details    = clean_string($_POST['details'] ?? '', 255);
$clientTime = clean_string($_POST['client_time'] ?? '', 40);

if ($attemptId <= 0 || $quizId <= 0 || !in_array($eventType, $allowedTypes, true)) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Invalid event payload']);
    exit;
}

if (!db_has_table('exam_interruptions')) {
    echo json_encode(['ok' => false, 'error' => 'Interruption logging migration pending']);
    exit;
}

$pdo = db();
$aStmt = $pdo->prepare("
    SELECT a.id, a.interruption_count, q.max_tab_switches, q.integrity_policy
    FROM attempts a
    JOIN quizzes q ON q.id = a.quiz_id
    WHERE a.id = ? AND a.user_id = ? AND a.quiz_id = ? AND a.status = 'in_progress'
    LIMIT 1
");
$aStmt->execute([$attemptId, $me['id'], $quizId]);
$attempt = $aStmt->fetch();

if (!$attempt) {
    echo json_encode(['ok' => false, 'error' => 'Attempt not active']);
    exit;
}

try {
    $ins = $pdo->prepare('
        INSERT INTO exam_interruptions (attempt_id, user_id, quiz_id, event_type, details, client_time, ip_address)
        VALUES (?, ?, ?, ?, ?, ?, ?)
    ');
    $ins->execute([$attemptId, $me['id'], $quizId, $eventType, $details ?: null, $clientTime ?: null, client_ip()]);

    $isPenalty = !in_array($eventType, $infoOnlyTypes, true);
    $newCount = (int) $attempt['interruption_count'] + ($isPenalty ? 1 : 0);
    $maxSwitches = (int) ($attempt['max_tab_switches'] ?? 3);
    $shouldFlag = ($isPenalty && $maxSwitches > 0 && $newCount >= $maxSwitches) ? 1 : 0;

    if ($isPenalty) {
        $pdo->prepare('UPDATE attempts SET interruption_count = ?, is_flagged = GREATEST(is_flagged, ?) WHERE id = ?')
            ->execute([$newCount, $shouldFlag, $attemptId]);
    }

    echo json_encode(['ok' => true, 'count' => $newCount, 'flagged' => (bool) $shouldFlag]);
} catch (Throwable $e) {
    error_log('log-interruption: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'Could not record event']);
}
