<?php
/**
 * Super Admin — Administrative Examination Testing Facility (ADMIN_TEST).
 *
 * Guarantees:
 *   - Strictly restricted to `super_admin` via server-side `require_super_admin()`.
 *   - Every test run is explicitly tagged `attempt_type = 'ADMIN_TEST'`, `is_admin_test = 1`.
 *   - Completely excluded from official student results, pass/fail stats, analytics,
 *     Teacher Admin CSV exports, batch participation counts, and student attempt limits.
 *   - Accurate real timestamps preserved (never fabricated or disguised as student attempts).
 *   - Only `ADMIN_TEST` rows can be reset/deleted here — official student attempts are untouchable.
 */
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

$sa  = require_super_admin();
$pdo = db();

$quizzes = $pdo->query('
    SELECT q.id, q.title, q.is_published, q.duration_minutes, q.passing_percent,
           (SELECT COUNT(*) FROM questions WHERE quiz_id = q.id AND is_active = 1) AS qcount
    FROM quizzes q
    ORDER BY q.created_at DESC
')->fetchAll();

// ---------- ACTIONS ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'start_test') {
        $quizId = (int) ($_POST['quiz_id'] ?? 0);
        $batchId = (int) ($_POST['batch_id'] ?? 0) ?: null;
        $qStmt = $pdo->prepare('SELECT * FROM quizzes WHERE id = ? LIMIT 1');
        $qStmt->execute([$quizId]);
        $quiz = $qStmt->fetch();

        if (!$quiz) {
            flash('error', 'Examination not found.');
            redirect('superadmin/test-lab.php');
        }
        $qs = $pdo->prepare('SELECT id, marks FROM questions WHERE quiz_id = ? AND is_active = 1 ORDER BY id');
        $qs->execute([$quizId]);
        $qRows = $qs->fetchAll();
        if (!$qRows) {
            flash('error', 'This examination has no active questions to test.');
            redirect('superadmin/test-lab.php');
        }

        $qIds = array_map(fn($r) => (int) $r['id'], $qRows);
        $ph = implode(',', array_fill(0, count($qIds), '?'));
        $oStmt = $pdo->prepare("SELECT id, question_id FROM options WHERE question_id IN ($ph) ORDER BY id");
        $oStmt->execute($qIds);
        $optIdsByQ = [];
        foreach ($oStmt->fetchAll() as $o) {
            $optIdsByQ[(int) $o['question_id']][] = (int) $o['id'];
        }

        $shuffle = build_attempt_shuffle($qIds, $optIdsByQ);
        $marksPerQ = (isset($quiz['marks_per_question']) && (float) $quiz['marks_per_question'] > 0)
            ? round((float) $quiz['marks_per_question'], 2)
            : null;
        $totalMarks = $marksPerQ !== null
            ? round(count($qRows) * $marksPerQ, 2)
            : round(array_sum(array_map(fn($r) => (float) $r['marks'], $qRows)), 2);

        $pdo->prepare("
            INSERT INTO attempts
                (user_id, quiz_id, batch_id, score, total_marks, correct_count, wrong_count, unanswered_count,
                 time_taken_sec, status, attempt_type, is_admin_test, attempt_number,
                 question_order_json, option_order_json, started_at, submitted_at)
            VALUES (?, ?, ?, 0, ?, 0, 0, ?, 0, 'in_progress', 'ADMIN_TEST', 1, 1, ?, ?, NOW(), NOW())
        ")->execute([
            $sa['id'], $quizId, $batchId, $totalMarks, count($qIds),
            json_encode($shuffle['questions']), json_encode($shuffle['options']),
        ]);
        $testAttId = (int) $pdo->lastInsertId();
        audit_log($sa, 'admin_test_started', 'attempt', $testAttId, null, ['quiz_id' => $quizId, 'type' => 'ADMIN_TEST']);
        redirect('superadmin/test-lab.php?run=' . $testAttId);
    }

    if ($action === 'submit_test') {
        $runId = (int) ($_POST['attempt_id'] ?? 0);
        $answers = is_array($_POST['ans'] ?? null) ? $_POST['ans'] : [];

        $aStmt = $pdo->prepare("SELECT * FROM attempts WHERE id = ? AND attempt_type = 'ADMIN_TEST' AND is_admin_test = 1 LIMIT 1");
        $aStmt->execute([$runId]);
        $att = $aStmt->fetch();
        if (!$att) {
            flash('error', 'ADMIN_TEST attempt not found.');
            redirect('superadmin/test-lab.php');
        }

        $quizId = (int) $att['quiz_id'];
        $qs = $pdo->prepare('SELECT id, marks FROM questions WHERE quiz_id = ? AND is_active = 1');
        $qs->execute([$quizId]);
        $qRows = $qs->fetchAll();
        $qIds = array_column($qRows, 'id');
        $ph = implode(',', array_fill(0, count($qIds), '?'));
        $oStmt = $pdo->prepare("SELECT id, question_id, is_correct FROM options WHERE question_id IN ($ph)");
        $oStmt->execute($qIds);
        $validOpts = [];
        foreach ($oStmt->fetchAll() as $o) {
            $validOpts[(int) $o['question_id']][(int) $o['id']] = (bool) $o['is_correct'];
        }

        $qCfgStmt = $pdo->prepare('SELECT marks_per_question, negative_marking_enabled, negative_marking_value FROM quizzes WHERE id = ? LIMIT 1');
        $qCfgStmt->execute([$quizId]);
        $calc = calculate_attempt_totals($qRows, $validOpts, $answers, $qCfgStmt->fetch() ?: []);
        $score = $calc['score']; $totalMarks = $calc['total_marks'];
        $correct = $calc['correct']; $wrong = $calc['wrong']; $skipped = $calc['unanswered'];
        $grading = $calc['grading'];

        $timeTaken = max(0, time() - strtotime((string) $att['started_at']));
        $pdo->beginTransaction();
        try {
            $pdo->prepare("UPDATE attempts SET score=?, total_marks=?, correct_count=?, wrong_count=?, unanswered_count=?, time_taken_sec=?, status='submitted', submitted_at=NOW() WHERE id=? AND attempt_type='ADMIN_TEST'")
                ->execute([$score, $totalMarks, $correct, $wrong, $skipped, $timeTaken, $runId]);
            $ins = $pdo->prepare('INSERT INTO attempt_answers (attempt_id, question_id, selected_option_id, original_option_id, is_correct, original_is_correct, saved_at) VALUES (?,?,?,?,?,?,NOW()) ON DUPLICATE KEY UPDATE selected_option_id=VALUES(selected_option_id), is_correct=VALUES(is_correct)');
            foreach ($grading as $qid => [$optId, $isC]) {
                $ins->execute([$runId, $qid, $optId, $optId, $isC, $isC]);
            }
            $pdo->commit();
            audit_log($sa, 'admin_test_submitted', 'attempt', $runId, null, ['score' => $score, 'total' => $totalMarks, 'type' => 'ADMIN_TEST']);
            flash('success', "ADMIN_TEST run #{$runId} graded: {$score} / {$totalMarks}. Excluded from official statistics.");
        } catch (Throwable $e) {
            $pdo->rollBack();
            flash('error', 'Failed to grade test run.');
        }
        redirect('superadmin/test-lab.php?run=' . $runId);
    }

    if ($action === 'reset_test') {
        $runId = (int) ($_POST['attempt_id'] ?? 0);
        // STRICT guard: ONLY ADMIN_TEST records can ever be deleted here!
        $pdo->prepare("DELETE FROM attempts WHERE id = ? AND attempt_type = 'ADMIN_TEST' AND is_admin_test = 1")->execute([$runId]);
        audit_log($sa, 'admin_test_deleted', 'attempt', $runId, null, ['type' => 'ADMIN_TEST']);
        flash('success', "ADMIN_TEST record #{$runId} removed.");
        redirect('superadmin/test-lab.php');
    }

    if ($action === 'reset_all_tests') {
        $stmt = $pdo->prepare("DELETE FROM attempts WHERE attempt_type = 'ADMIN_TEST' AND is_admin_test = 1");
        $stmt->execute();
        audit_log($sa, 'admin_test_purged_all', 'attempt', null, null, ['deleted' => $stmt->rowCount()]);
        flash('success', "Removed {$stmt->rowCount()} ADMIN_TEST record(s). Official student attempts untouched.");
        redirect('superadmin/test-lab.php');
    }
}

$activeRunId = (int) ($_GET['run'] ?? 0);
$activeRun = null;
$runQuestions = [];

if ($activeRunId > 0) {
    $st = $pdo->prepare("SELECT a.*, q.title AS qtitle, q.passing_percent FROM attempts a JOIN quizzes q ON q.id = a.quiz_id WHERE a.id = ? AND a.attempt_type = 'ADMIN_TEST' LIMIT 1");
    $st->execute([$activeRunId]);
    $activeRun = $st->fetch() ?: null;

    if ($activeRun && $activeRun['status'] === 'in_progress') {
        $qOrder = json_decode((string) $activeRun['question_order_json'], true) ?: [];
        $oOrder = json_decode((string) $activeRun['option_order_json'], true) ?: [];
        if ($qOrder) {
            $ph = implode(',', array_fill(0, count($qOrder), '?'));
            $qs = $pdo->prepare("SELECT id, text, marks FROM questions WHERE id IN ($ph)");
            $qs->execute($qOrder);
            $qMap = [];
            foreach ($qs->fetchAll() as $rq) $qMap[(int) $rq['id']] = $rq;

            $os = $pdo->prepare("SELECT id, question_id, text FROM options WHERE question_id IN ($ph)");
            $os->execute($qOrder);
            $oMap = [];
            foreach ($os->fetchAll() as $ro) $oMap[(int) $ro['id']] = $ro;

            foreach ($qOrder as $qid) {
                $qid = (int) $qid;
                if (!isset($qMap[$qid])) continue;
                $q = $qMap[$qid];
                $opts = [];
                foreach ($oOrder[(string) $qid] ?? [] as $oid) {
                    if (isset($oMap[(int) $oid])) $opts[] = $oMap[(int) $oid];
                }
                $q['options'] = $opts;
                $runQuestions[] = $q;
            }
        }
    }
}

$testHistory = $pdo->query("
    SELECT a.*, q.title AS qtitle, q.passing_percent, b.name AS batch_name
    FROM attempts a
    JOIN quizzes q ON q.id = a.quiz_id
    LEFT JOIN exam_batches b ON b.id = a.batch_id
    WHERE a.attempt_type = 'ADMIN_TEST' AND a.is_admin_test = 1
    ORDER BY a.started_at DESC
    LIMIT 50
")->fetchAll();

$isSuperAdminView = true;
$pageTitle = 'Super Admin · Examination Test Lab';
include __DIR__ . '/../includes/header.php';
$saActive = 'test_lab';
include __DIR__ . '/_nav.php';
?>
<div class="container">
  <div class="page-header">
    <div>
      <div class="dypp-eyebrow mb-1">Isolated Sandbox</div>
      <h2 class="mb-0">Administrative Testing Facility <span class="badge bg-dark align-middle fs-6">ADMIN_TEST</span></h2>
      <p class="text-muted small mb-0">
        Test shuffling, autosave, grading, and scoring before official exam day. All test runs are permanently tagged <code>ADMIN_TEST</code> and excluded from official student results, analytics, Teacher CSV exports, and student attempt limits.
      </p>
    </div>
    <?php if ($testHistory): ?>
      <form method="post" data-confirm-submit="Delete ALL ADMIN_TEST records? Official student attempts are completely unaffected.">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="reset_all_tests">
        <button type="submit" class="btn btn-outline-danger btn-sm"><i class="bi bi-trash me-1"></i> Reset All Test Runs</button>
      </form>
    <?php endif; ?>
  </div>

  <?php if ($activeRun && $activeRun['status'] === 'in_progress'): ?>
    <div class="card p-4 mb-4 border-top border-4" style="border-top-color:var(--dypp-gold) !important">
      <div class="d-flex justify-content-between align-items-center mb-3">
        <div>
          <span class="badge bg-dark me-2">ADMIN_TEST #<?= (int) $activeRun['id'] ?></span>
          <strong><?= e($activeRun['qtitle']) ?></strong>
          <span class="small text-muted ms-2">Shuffled order: <?= count($runQuestions) ?> Qs</span>
        </div>
        <a href="<?= e(base_url('superadmin/test-lab.php')) ?>" class="btn btn-sm btn-outline-secondary">Exit Simulator</a>
      </div>
      <form method="post">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="submit_test">
        <input type="hidden" name="attempt_id" value="<?= (int) $activeRun['id'] ?>">
        <div class="vstack gap-3 mb-3" style="max-height:55vh;overflow-y:auto">
          <?php foreach ($runQuestions as $idx => $q): ?>
            <div class="border rounded p-3">
              <div class="small fw-semibold mb-2">Q<?= $idx + 1 ?>. <?= e($q['text']) ?> <span class="text-muted">(ID #<?= (int) $q['id'] ?>)</span></div>
              <div class="row g-1 small">
                <?php foreach ($q['options'] as $oi => $o): ?>
                  <div class="col-md-6">
                    <label class="d-flex align-items-center gap-2 p-1">
                      <input type="radio" name="ans[<?= (int) $q['id'] ?>]" value="<?= (int) $o['id'] ?>">
                      <span><strong><?= chr(65 + $oi) ?>.</strong> <?= e($o['text']) ?></span>
                    </label>
                  </div>
                <?php endforeach; ?>
              </div>
            </div>
          <?php endforeach; ?>
        </div>
        <button type="submit" class="btn btn-primary btn-lg"><i class="bi bi-check2-circle me-1"></i> Submit &amp; Grade ADMIN_TEST</button>
      </form>
    </div>
  <?php else: ?>
    <div class="card p-4 mb-4">
      <h5 class="fw-bold mb-3">Launch New ADMIN_TEST Run</h5>
      <form method="post" class="row g-3 align-items-end">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="start_test">
        <div class="col-md-8">
          <label class="form-label">Select Examination (Drafts &amp; Published)</label>
          <select name="quiz_id" class="form-select" required>
            <?php foreach ($quizzes as $qz): ?>
              <option value="<?= (int) $qz['id'] ?>">
                #<?= (int) $qz['id'] ?> · <?= e($qz['title']) ?> (<?= (int) $qz['qcount'] ?> active Qs · <?= $qz['is_published'] ? 'Published' : 'Draft' ?>)
              </option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="col-md-4">
          <button type="submit" class="btn btn-charcoal w-100"><i class="bi bi-flask me-1"></i> Start Shuffled Test Run</button>
        </div>
      </form>
    </div>
  <?php endif; ?>

  <div class="card overflow-hidden">
    <div class="card-header fw-bold">ADMIN_TEST History (Isolated from Official Results)</div>
    <div class="table-responsive">
      <table class="table table-sm align-middle mb-0">
        <thead><tr><th>ID</th><th>Examination</th><th>Type</th><th>Status</th><th>Score</th><th>Started</th><th class="text-end">Actions</th></tr></thead>
        <tbody>
          <?php if (!$testHistory): ?><tr><td colspan="7" class="text-center text-muted py-4">No administrative test runs recorded.</td></tr><?php endif; ?>
          <?php foreach ($testHistory as $th): ?>
            <tr>
              <td class="tabular-nums small">#<?= (int) $th['id'] ?></td>
              <td class="small fw-semibold"><?= e($th['qtitle']) ?></td>
              <td><span class="badge bg-dark">ADMIN_TEST</span></td>
              <td><span class="badge bg-<?= $th['status'] === 'submitted' ? 'success' : 'warning text-dark' ?>"><?= e($th['status']) ?></span></td>
              <td class="small tabular-nums"><?= e(format_score($th['score'])) ?> / <?= e(format_score($th['total_marks'])) ?></td>
              <td class="small text-muted tabular-nums"><?= e(date('d M Y, H:i:s', strtotime($th['started_at']))) ?></td>
              <td class="text-end text-nowrap">
                <?php if ($th['status'] === 'in_progress'): ?>
                  <a class="btn btn-sm btn-outline-primary" href="<?= e(base_url('superadmin/test-lab.php?run=' . (int) $th['id'])) ?>">Resume</a>
                <?php else: ?>
                  <a class="btn btn-sm btn-outline-primary" href="<?= e(base_url('result.php?id=' . (int) $th['id'])) ?>">Inspect</a>
                <?php endif; ?>
                <form method="post" class="d-inline" data-confirm-submit="Delete this ADMIN_TEST record?">
                  <?= csrf_field() ?>
                  <input type="hidden" name="action" value="reset_test">
                  <input type="hidden" name="attempt_id" value="<?= (int) $th['id'] ?>">
                  <button type="submit" class="btn btn-sm btn-outline-danger"><i class="bi bi-trash"></i></button>
                </form>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>
</div>
<?php include __DIR__ . '/../includes/footer.php'; ?>
