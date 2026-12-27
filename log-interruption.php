<?php
/**
 * Server-Authoritative Examination Interruption Monitoring & Policy Enforcement.
 *
 * GUARANTEES:
 *   - Uses DB transaction + `SELECT ... FOR UPDATE` on the attempt row so concurrent
 *     requests can NEVER race `interruption_count` or bypass `auto_submit`.
 *   - Idempotent deduplication via `client_event_id` (unique per attempt) AND
 *     server-side departure-burst / reload coalescing so `pagehide` + `visibilitychange`
 *     + `page_reload` belonging to the same departure count as ONE violation.
 *   - Strict policy-specific enforcement:
 *       * `log`         : records & counts; NO warning, NO flag, NO auto-submit.
 *       * `warn`        : records & counts; returns `warn: true`; NO flag, NO auto-submit.
 *       * `flag`        : records & counts; flags `is_flagged = 1` at threshold; NO auto-submit.
 *       * `auto_submit` : records & counts; flags AND finalizes attempt on server via
 *                         `finalize_exam_attempt()` when threshold is reached (even with JS disabled!).
 *   - Informational events (`window_focus`, `network_online`, `network_offline`, `session_resumed`)
 *     are recorded for monitoring without counting as tab-switch violations.
 */
declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';
header('Content-Type: application/json; charset=utf-8');
send_no_cache_headers();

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
// Informational events never increment violation count or trigger flags/auto_submit
$infoOnlyTypes = ['window_focus', 'network_online', 'network_offline', 'session_resumed'];
// Browser departure/reload cascade events that coalesce when occurring together
$departureTypes = ['visibility_hidden', 'tab_switch', 'window_blur', 'session_terminated', 'page_reload'];

$attemptId     = (int) ($_POST['attempt_id'] ?? 0);
$quizId        = (int) ($_POST['quiz_id'] ?? 0);
$eventType     = (string) ($_POST['event_type'] ?? '');
$details       = clean_string($_POST['details'] ?? '', 255);
$clientTime    = clean_string($_POST['client_time'] ?? '', 40);
$clientEventId = preg_replace('/[^a-zA-Z0-9\-_]/', '', (string) ($_POST['client_event_id'] ?? '')) ?? '';
if (strlen($clientEventId) > 64) {
    $clientEventId = substr($clientEventId, 0, 64);
}
$clientEventId = $clientEventId !== '' ? $clientEventId : null;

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
$hasIdemp = db_has_column('exam_interruptions', 'client_event_id');

$pdo->beginTransaction();
try {
    // Row-level lock serializes ALL concurrent interruption requests for this attempt
    $aStmt = $pdo->prepare('
        SELECT a.id, a.status, a.interruption_count, a.is_flagged, a.deadline_at,
               q.max_tab_switches, q.integrity_policy
        FROM attempts a
        JOIN quizzes q ON q.id = a.quiz_id
        WHERE a.id = ? AND a.user_id = ? AND a.quiz_id = ?
        FOR UPDATE
    ');
    $aStmt->execute([$attemptId, $me['id'], $quizId]);
    $attempt = $aStmt->fetch();

    if (!$attempt) {
        $pdo->rollBack();
        http_response_code(404);
        echo json_encode(['ok' => false, 'error' => 'Attempt not found']);
        exit;
    }

    // Already finalized (e.g. concurrent auto_submit already won!)
    if ($attempt['status'] !== 'in_progress') {
        $pdo->commit();
        echo json_encode([
            'ok'             => true,
            'already_closed' => true,
            'auto_submitted' => $attempt['status'] === 'auto_submitted',
            'status'         => (string) $attempt['status'],
            'count'          => (int) $attempt['interruption_count'],
            'flagged'        => (bool) $attempt['is_flagged'],
            'redirect_url'   => base_url('result.php?id=' . $attemptId),
        ]);
        exit;
    }

    $currentCount = (int) $attempt['interruption_count'];
    $currentFlag  = (int) $attempt['is_flagged'];
    $maxSwitches  = (int) ($attempt['max_tab_switches'] ?? 3);
    $policy       = (string) ($attempt['integrity_policy'] ?? 'warn');

    // 1) Exact idempotency check via (attempt_id, client_event_id)
    if ($hasIdemp && $clientEventId !== null) {
        $dupSt = $pdo->prepare('SELECT id FROM exam_interruptions WHERE attempt_id = ? AND client_event_id = ? LIMIT 1');
        $dupSt->execute([$attemptId, $clientEventId]);
        if ($dupSt->fetch()) {
            $pdo->commit();
            echo json_encode([
                'ok'             => true,
                'duplicate'      => true,
                'counted'        => false,
                'count'          => $currentCount,
                'max'            => $maxSwitches,
                'policy'         => $policy,
                'warn'           => false,
                'flagged'        => (bool) $currentFlag,
                'auto_submitted' => false,
            ]);
            exit;
        }
    }

    // 2) Determine whether this event counts as a NEW violation (server-side coalescing)
    $countsAsViolation = 0;
    $coalescedReason = null;
    if (!in_array($eventType, $infoOnlyTypes, true)) {
        $countsAsViolation = 1;

        if ($hasIdemp) {
            $lastSt = $pdo->prepare('
                SELECT event_type, TIMESTAMPDIFF(MICROSECOND, created_at, NOW()) AS age_us
                FROM exam_interruptions
                WHERE attempt_id = ? AND counts_as_violation = 1
                ORDER BY id DESC LIMIT 1
            ');
            $lastSt->execute([$attemptId]);
            $last = $lastSt->fetch();
        } else {
            $last = false;
        }

        if ($last) {
            $ageSec = ((int) $last['age_us']) / 1000000.0;
            $lastType = (string) $last['event_type'];

            if ($eventType === $lastType && $ageSec < 2.0) {
                // Rapid duplicate of the exact same event type within 2 seconds
                $countsAsViolation = 0;
                $coalescedReason = 'duplicate_burst';
            } elseif ($eventType === 'page_reload' && in_array($lastType, $departureTypes, true) && $ageSec < 5.0) {
                // Same reload sequence: departure/pagehide fired right before reload navigation entry
                $countsAsViolation = 0;
                $coalescedReason = 'reload_pair';
            } elseif ($eventType === 'session_terminated' && in_array($lastType, $departureTypes, true) && $ageSec < 2.5) {
                // Departure cascade: visibility/blur already counted just before pagehide
                $countsAsViolation = 0;
                $coalescedReason = 'departure_cascade';
            } elseif (in_array($eventType, ['visibility_hidden', 'window_blur', 'tab_switch'], true)
                && in_array($lastType, ['session_terminated', 'page_reload', 'visibility_hidden', 'window_blur', 'tab_switch'], true)
                && $ageSec < 1.8) {
                // Same physical departure firing blur + visibility_hidden (or hidden right after reload)
                $countsAsViolation = 0;
                $coalescedReason = 'departure_cascade';
            }
        }
    }

    // Record the event transparently for audit (with counts_as_violation flag)
    if ($hasIdemp) {
        $ins = $pdo->prepare('
            INSERT INTO exam_interruptions
                (attempt_id, user_id, quiz_id, event_type, client_event_id, counts_as_violation, details, client_time, ip_address)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
        ');
        $ins->execute([
            $attemptId, $me['id'], $quizId, $eventType, $clientEventId, $countsAsViolation,
            $details ?: null, $clientTime ?: null, client_ip(),
        ]);
    } else {
        $pdo->prepare('
            INSERT INTO exam_interruptions (attempt_id, user_id, quiz_id, event_type, details, client_time, ip_address)
            VALUES (?, ?, ?, ?, ?, ?, ?)
        ')->execute([$attemptId, $me['id'], $quizId, $eventType, $details ?: null, $clientTime ?: null, client_ip()]);
    }

    $newCount = $currentCount + $countsAsViolation;
    $newFlag  = $currentFlag;
    $autoSubmitted = false;
    $redirectUrl = null;
    $shouldWarn = ($countsAsViolation === 1 && in_array($policy, ['warn', 'flag', 'auto_submit'], true));

    if ($countsAsViolation === 1) {
        $thresholdReached = ($maxSwitches > 0 && $newCount >= $maxSwitches);

        // Policy-specific server enforcement
        if ($policy === 'flag' && $thresholdReached) {
            $newFlag = 1;
        } elseif ($policy === 'auto_submit' && $thresholdReached) {
            $newFlag = 1;
        }

        $pdo->prepare('UPDATE attempts SET interruption_count = ?, is_flagged = ? WHERE id = ?')
            ->execute([$newCount, $newFlag, $attemptId]);

        if ($policy === 'auto_submit' && $thresholdReached) {
            $fin = finalize_exam_attempt($pdo, $attemptId, (int) $me['id'], $quizId, [], 'interruption_limit', true, $me);
            $autoSubmitted = !empty($fin['ok']);
            $redirectUrl = base_url('result.php?id=' . $attemptId);
            $shouldWarn = false;
        }
    }

    $pdo->commit();

    echo json_encode([
        'ok'             => true,
        'duplicate'      => $coalescedReason === 'duplicate_burst',
        'coalesced'      => $coalescedReason,
        'counted'        => ($countsAsViolation === 1),
        'count'          => $newCount,
        'max'            => $maxSwitches,
        'policy'         => $policy,
        'warn'           => $shouldWarn,
        'flagged'        => (bool) $newFlag,
        'auto_submitted' => $autoSubmitted,
        'redirect_url'   => $redirectUrl,
    ]);
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('log-interruption: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'Could not record event']);
}
