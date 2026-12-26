<?php
/**
 * Super Admin — Direct Audited Post-Submission Answer Correction.
 *
 * - NO mandatory justification required (direct Super Admin correction).
 * - Automatically records: attempt_id, question_id, original student answer,
 *   corrected answer, previous score, recalculated score, Super Admin ID,
 *   correction timestamp, IP address, and HMAC-SHA256 signature.
 * - Never creates a new attempt or increments resubmission counters.
 * - Recalculates score using exact per-exam marks_per_question & negative marking.
 */
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

$sa = require_super_admin();
$pdo = db();
$errors = [];

$migrationReady = db_has_table('answer_corrections') && db_has_column('attempt_answers', 'original_option_id');

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $migrationReady) {
    verify_csrf();
    $attemptId    = (int) ($_POST['attempt_id'] ?? 0);
    $questionId   = (int) ($_POST['question_id'] ?? 0);
    $newOptionRaw = (string) ($_POST['new_option_id'] ?? '');
    $newOptionId  = $newOptionRaw === 'skipped' ? null : (int) $newOptionRaw;

    if ($attemptId <= 0 || $questionId <= 0) {
        $errors[] = 'Select a valid attempt and question.';
    }

    if (!$errors) {
        $pdo->beginTransaction();
        try {
            $attStmt = $pdo->prepare('SELECT * FROM attempts WHERE id = ? FOR UPDATE');
            $attStmt->execute([$attemptId]);
            $att = $attStmt->fetch();
            if (!$att) throw new RuntimeException('Attempt not found.');

            $qzStmt = $pdo->prepare('SELECT marks_per_question, negative_marking_enabled, negative_marking_value FROM quizzes WHERE id = ? LIMIT 1');
            $qzStmt->execute([(int) $att['quiz_id']]);
            $quizCfg = $qzStmt->fetch() ?: [];

            $aaStmt = $pdo->prepare('SELECT * FROM attempt_answers WHERE attempt_id = ? AND question_id = ? FOR UPDATE');
            $aaStmt->execute([$attemptId, $questionId]);
            $aa = $aaStmt->fetch();
            if (!$aa) throw new RuntimeException('Answer record not found for this attempt.');

            $newIsCorrect = 0;
            if ($newOptionId !== null) {
                $optStmt = $pdo->prepare('SELECT id, is_correct FROM options WHERE id = ? AND question_id = ? LIMIT 1');
                $optStmt->execute([$newOptionId, $questionId]);
                $opt = $optStmt->fetch();
                if (!$opt) throw new RuntimeException('Selected option does not belong to this question.');
                $newIsCorrect = (int) $opt['is_correct'];
            }

            $prevOptionId  = $aa['selected_option_id'] !== null ? (int) $aa['selected_option_id'] : null;
            $prevIsCorrect = (int) $aa['is_correct'];
            $prevScore     = round((float) $att['score'], 2);

            $origOpt  = $aa['original_option_id'] !== null ? $aa['original_option_id'] : $prevOptionId;
            $origCorr = $aa['original_is_correct'] !== null ? $aa['original_is_correct'] : $prevIsCorrect;

            $pdo->prepare('
                UPDATE attempt_answers
                SET selected_option_id = ?, is_correct = ?,
                    original_option_id = ?, original_is_correct = ?,
                    is_corrected = 1, corrected_at = NOW(), corrected_by = ?
                WHERE id = ?
            ')->execute([$newOptionId, $newIsCorrect, $origOpt, $origCorr, $sa['id'], $aa['id']]);

            // Recalculate strictly via shared marks + negative-marking helper
            $allAnsStmt = $pdo->prepare('SELECT question_id, selected_option_id FROM attempt_answers WHERE attempt_id = ?');
            $allAnsStmt->execute([$attemptId]);
            $ansMap = [];
            $qIds = [];
            foreach ($allAnsStmt->fetchAll() as $r) {
                $qid = (int) $r['question_id'];
                $qIds[] = $qid;
                if ($r['selected_option_id'] !== null) $ansMap[$qid] = (int) $r['selected_option_id'];
            }
            $ph = implode(',', array_fill(0, count($qIds), '?'));
            $qRows = $pdo->prepare("SELECT id, marks FROM questions WHERE id IN ($ph)");
            $qRows->execute($qIds);
            $questions = $qRows->fetchAll();

            $oRows = $pdo->prepare("SELECT id, question_id, is_correct FROM options WHERE question_id IN ($ph)");
            $oRows->execute($qIds);
            $validOpts = [];
            foreach ($oRows->fetchAll() as $o) {
                $validOpts[(int) $o['question_id']][(int) $o['id']] = (bool) $o['is_correct'];
            }

            $calc = calculate_attempt_totals($questions, $validOpts, $ansMap, $quizCfg);
            $newScore = $calc['score'];

            $integrityHash = sign_payload([
                'attempt_id' => $attemptId,
                'user_id'    => (int) $att['user_id'],
                'quiz_id'    => (int) $att['quiz_id'],
                'score'      => $newScore,
                'total'      => $calc['total_marks'],
                'correct'    => $calc['correct'],
                'wrong'      => $calc['wrong'],
                'skipped'    => $calc['unanswered'],
            ]);

            $pdo->prepare('
                UPDATE attempts
                SET score = ?, total_marks = ?, correct_count = ?, wrong_count = ?, unanswered_count = ?,
                    has_admin_correction = 1, integrity_hash = ?
                WHERE id = ?
            ')->execute([
                $newScore, $calc['total_marks'], $calc['correct'],
                $calc['wrong'], $calc['unanswered'], $integrityHash, $attemptId,
            ]);

            $sig = sign_payload([
                'attempt_id' => $attemptId,
                'question_id' => $questionId,
                'prev_opt' => $prevOptionId,
                'new_opt' => $newOptionId,
                'prev_score' => $prevScore,
                'new_score' => $newScore,
                'actor' => (int) $sa['id'],
            ]);

            $pdo->prepare('
                INSERT INTO answer_corrections
                    (attempt_id, attempt_answer_id, question_id, previous_option_id, corrected_option_id,
                     previous_is_correct, corrected_is_correct, previous_score, new_score, reason, corrected_by, ip_address, hmac_signature)
                VALUES (?,?,?,?,?,?,?,?,?,NULL,?,?,?)
            ')->execute([
                $attemptId, (int) $aa['id'], $questionId, $prevOptionId, $newOptionId,
                $prevIsCorrect, $newIsCorrect, $prevScore, $newScore, $sa['id'], client_ip(), $sig,
            ]);

            audit_log($sa, 'post_submission_answer_corrected', 'attempt', $attemptId,
                ['question_id' => $questionId, 'option_id' => $prevOptionId, 'score' => $prevScore],
                ['question_id' => $questionId, 'option_id' => $newOptionId, 'score' => $newScore]
            );

            $pdo->commit();
            flash('success', 'Answer corrected and score recalculated (' . format_score($prevScore) . ' → ' . format_score($newScore) . ').');
            redirect('superadmin/corrections.php?attempt=' . $attemptId);
        } catch (Throwable $e) {
            $pdo->rollBack();
            error_log('superadmin/corrections: ' . $e->getMessage());
            $errors[] = 'Correction failed and was rolled back.';
        }
    }
}

$selectedAttemptId = (int) ($_GET['attempt'] ?? 0);
$selectedAttempt = null;
$attemptAnswers = [];

if ($selectedAttemptId > 0) {
    $st = $pdo->prepare('
        SELECT a.*, u.name AS uname, u.roll_no, q.title AS qtitle
        FROM attempts a JOIN users u ON u.id = a.user_id JOIN quizzes q ON q.id = a.quiz_id
        WHERE a.id = ? LIMIT 1
    ');
    $st->execute([$selectedAttemptId]);
    $selectedAttempt = $st->fetch() ?: null;

    if ($selectedAttempt) {
        $extra = $migrationReady ? ', aa.original_option_id, aa.is_corrected, orig.text AS orig_text' : '';
        $join  = $migrationReady ? ' LEFT JOIN options orig ON orig.id = aa.original_option_id' : '';
        $aStmt = $pdo->prepare("
            SELECT aa.*, q.text AS qtext, q.marks, sel.text AS sel_text {$extra}
            FROM attempt_answers aa
            JOIN questions q ON q.id = aa.question_id
            LEFT JOIN options sel ON sel.id = aa.selected_option_id
            {$join}
            WHERE aa.attempt_id = ?
            ORDER BY q.position, q.id
        ");
        $aStmt->execute([$selectedAttemptId]);
        $attemptAnswers = $aStmt->fetchAll();
    }
}

$recentAttempts = $pdo->query("
    SELECT a.id, a.score, a.total_marks, a.submitted_at, a.attempt_type, u.name AS uname, q.title AS qtitle
    FROM attempts a JOIN users u ON u.id = a.user_id JOIN quizzes q ON q.id = a.quiz_id
    WHERE a.status <> 'in_progress'
    ORDER BY a.submitted_at DESC LIMIT 40
")->fetchAll();

$history = $migrationReady
    ? $pdo->query('
        SELECT ac.*, u.name AS actor_name, s.name AS student_name, q.text AS qtext,
               po.text AS prev_text, no.text AS new_text
        FROM answer_corrections ac
        JOIN users u ON u.id = ac.corrected_by
        JOIN attempts a ON a.id = ac.attempt_id
        JOIN users s ON s.id = a.user_id
        JOIN questions q ON q.id = ac.question_id
        LEFT JOIN options po ON po.id = ac.previous_option_id
        LEFT JOIN options no ON no.id = ac.corrected_option_id
        ORDER BY ac.created_at DESC LIMIT 50
    ')->fetchAll()
    : [];

$isSuperAdminView = true;
$pageTitle = 'Super Admin · Answer Corrections';
include __DIR__ . '/../includes/header.php';
$saActive = 'corrections';
include __DIR__ . '/_nav.php';
?>
<div class="container">
  <div class="page-header">
    <div>
      <div class="dypp-eyebrow mb-1">Privileged Control</div>
      <h2 class="mb-0">Post-Submission Answer Correction</h2>
      <p class="text-muted small mb-0">Preserves original student answers permanently, recalculates score transactionally, records HMAC-SHA256 audit history, and never increments resubmission counters.</p>
    </div>
  </div>

  <?php foreach ($errors as $err): ?>
    <div class="alert alert-danger py-2 small"><?= e($err) ?></div>
  <?php endforeach; ?>

  <div class="card p-4 mb-4">
    <form method="get" class="row g-2 align-items-end">
      <div class="col-md-9">
        <label class="form-label">Select Attempt</label>
        <select name="attempt" class="form-select">
          <option value="0">— Choose an attempt —</option>
          <?php foreach ($recentAttempts as $ra): ?>
            <option value="<?= (int) $ra['id'] ?>" <?= $selectedAttemptId === (int) $ra['id'] ? 'selected' : '' ?>>
              #<?= (int) $ra['id'] ?> · <?= e($ra['uname']) ?> — <?= e($ra['qtitle']) ?> (<?= e(format_score($ra['score'])) ?>/<?= e(format_score($ra['total_marks'])) ?> · <?= e($ra['attempt_type']) ?>)
            </option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="col-md-3">
        <button type="submit" class="btn btn-charcoal w-100">Load Attempt</button>
      </div>
    </form>
  </div>

  <?php if ($selectedAttempt): ?>
    <div class="card p-4 mb-4">
      <div class="d-flex flex-wrap justify-content-between align-items-center mb-3 gap-2">
        <div>
          <h5 class="fw-bold mb-0">Attempt #<?= (int) $selectedAttempt['id'] ?> — <?= e($selectedAttempt['uname']) ?></h5>
          <small class="text-muted"><?= e($selectedAttempt['qtitle']) ?> &middot; Score: <strong><?= e(format_score($selectedAttempt['score'])) ?> / <?= e(format_score($selectedAttempt['total_marks'])) ?></strong></small>
        </div>
        <a href="<?= e(base_url('result.php?id=' . (int) $selectedAttempt['id'])) ?>" class="btn btn-sm btn-outline-primary" target="_blank">Preview Result</a>
      </div>

      <div class="vstack gap-3">
        <?php foreach ($attemptAnswers as $idx => $aa):
          $oStmt = $pdo->prepare('SELECT id, text, is_correct FROM options WHERE question_id = ? ORDER BY position, id');
          $oStmt->execute([$aa['question_id']]);
          $opts = $oStmt->fetchAll();
        ?>
          <form method="post" class="border rounded p-3 <?= !empty($aa['is_corrected']) ? 'border-warning bg-warning-subtle bg-opacity-25' : '' ?>">
            <?= csrf_field() ?>
            <input type="hidden" name="attempt_id" value="<?= (int) $selectedAttempt['id'] ?>">
            <input type="hidden" name="question_id" value="<?= (int) $aa['question_id'] ?>">
            <div class="d-flex justify-content-between align-items-start gap-2 mb-2">
              <div>
                <span class="small text-muted">Q<?= $idx + 1 ?></span>
                <?php if (!empty($aa['is_corrected'])): ?>
                  <span class="badge text-bg-warning ms-1">Corrected</span>
                <?php endif; ?>
                <div class="fw-semibold"><?= e($aa['qtext']) ?></div>
                <div class="small text-muted mt-1">
                  Original: <strong><?= e($aa['orig_text'] ?? $aa['sel_text'] ?? '— skipped —') ?></strong>
                  &middot; Current: <strong><?= e($aa['sel_text'] ?? '— skipped —') ?></strong>
                </div>
              </div>
              <span class="badge bg-<?= $aa['is_correct'] ? 'success' : 'danger' ?>"><?= $aa['is_correct'] ? 'Correct' : 'Wrong/Skip' ?></span>
            </div>
            <div class="row g-2 mt-1">
              <div class="col-md-9">
                <select name="new_option_id" class="form-select form-select-sm" required>
                  <option value="skipped">— Mark as skipped —</option>
                  <?php foreach ($opts as $oi => $o): ?>
                    <option value="<?= (int) $o['id'] ?>" <?= (int) $aa['selected_option_id'] === (int) $o['id'] ? 'selected' : '' ?>>
                      <?= chr(65 + $oi) ?>: <?= e($o['text']) ?> <?= $o['is_correct'] ? '✓ (Correct Key)' : '' ?>
                    </option>
                  <?php endforeach; ?>
                </select>
              </div>
              <div class="col-md-3">
                <button type="submit" class="btn btn-sm btn-primary w-100" <?= $migrationReady ? '' : 'disabled' ?>>Apply Correction</button>
              </div>
            </div>
          </form>
        <?php endforeach; ?>
      </div>
    </div>
  <?php endif; ?>

  <div class="card overflow-hidden">
    <div class="card-header fw-bold"><i class="bi bi-clock-history text-maroon me-1"></i> Immutable Correction Audit History (Super Admin Only)</div>
    <?php if (!$history): ?>
      <div class="p-4 text-center text-muted small">No privileged answer corrections recorded.</div>
    <?php else: ?>
      <div class="table-responsive">
        <table class="table table-sm align-middle mb-0">
          <thead><tr><th>When</th><th>Super Admin</th><th>Student / Attempt</th><th>Before &rarr; After</th><th>Score</th><th>Signature</th></tr></thead>
          <tbody>
            <?php foreach ($history as $h): ?>
              <tr>
                <td class="small text-muted tabular-nums"><?= e(date('d M Y, H:i', strtotime($h['created_at']))) ?></td>
                <td class="small fw-semibold"><?= e($h['actor_name']) ?></td>
                <td class="small"><?= e($h['student_name']) ?> (#<?= (int) $h['attempt_id'] ?>)</td>
                <td class="small">
                  <span class="text-muted"><?= e($h['prev_text'] ?? 'skipped') ?></span>
                  &rarr;
                  <strong><?= e($h['new_text'] ?? 'skipped') ?></strong>
                </td>
                <td class="small tabular-nums"><?= e(format_score($h['previous_score'])) ?> &rarr; <strong><?= e(format_score($h['new_score'])) ?></strong></td>
                <td class="small"><code title="HMAC-SHA256: <?= e($h['hmac_signature']) ?>"><?= e(substr((string) $h['hmac_signature'], 0, 10)) ?>…</code></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </div>
</div>
<?php include __DIR__ . '/../includes/footer.php'; ?>
