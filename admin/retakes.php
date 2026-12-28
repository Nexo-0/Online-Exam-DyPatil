<?php
/**
 * Teacher Admin — Retake Request Management.
 * Approving a retake allows the student to start a NEW attempt (preserving earlier attempt).
 */
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

$admin = require_teacher();
$pdo = db();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $rrId = (int) ($_POST['request_id'] ?? 0);
    $decision = (string) ($_POST['decision'] ?? '');
    $note = clean_multiline($_POST['decision_note'] ?? '', 500);

    if ($rrId > 0 && in_array($decision, ['approved', 'rejected'], true)) {
        if (mb_strlen($note) < 5) {
            flash('error', 'Please enter a brief administrative reason (minimum 5 characters).');
        } else {
            $pdo->prepare("UPDATE retake_requests SET status = ?, decided_by = ?, decided_role = ?, decision_note = ?, decided_at = NOW() WHERE id = ? AND status = 'pending'")
                ->execute([$decision, $admin['id'], $admin['role'], $note, $rrId]);
            audit_log($admin, 'retake_' . $decision, 'retake_request', $rrId, null, ['decision' => $decision], $note);
            flash('success', 'Retake request ' . $decision . '.');
        }
    }
    redirect('admin/retakes.php');
}

$rows = $pdo->query("
    SELECT rr.*, u.name AS student_name, u.roll_no, q.title AS quiz_title, a.score, a.total_marks
    FROM retake_requests rr
    JOIN users u ON u.id = rr.user_id
    JOIN quizzes q ON q.id = rr.quiz_id
    JOIN attempts a ON a.id = rr.attempt_id
    ORDER BY (rr.status = 'pending') DESC, rr.created_at DESC
")->fetchAll();

$pageTitle = 'Teacher Admin · Retake Requests';
include __DIR__ . '/../includes/header.php';
$adminActive = 'retakes';
include __DIR__ . '/_nav.php';
?>
<div class="container">
  <div class="page-header">
    <div>
      <div class="dypp-eyebrow mb-1">Attempt Exceptions</div>
      <h3 class="mb-0">Retake Requests</h3>
      <p class="text-muted small mb-0">Approved retakes create a genuinely new attempt while preserving the student's previous attempt untouched.</p>
    </div>
  </div>

  <?php if (!$rows): ?>
    <div class="card p-5 text-center text-muted">No retake requests submitted yet.</div>
  <?php else: ?>
    <div class="vstack gap-3">
      <?php foreach ($rows as $r): ?>
        <div class="card p-4">
          <div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-2">
            <div>
              <h6 class="fw-bold mb-1">
                <?= e($r['student_name']) ?>
                <span class="text-muted fw-normal small">(Roll: <?= e($r['roll_no'] ?: '—') ?>)</span>
              </h6>
              <div class="small text-muted">
                <?= e($r['quiz_title']) ?> &middot; Previous Attempt #<?= (int) $r['attempt_id'] ?> (Score: <?= e(format_score($r['score'])) ?>/<?= e(format_score($r['total_marks'])) ?>)
                &middot; Requested <?= e(date('d M Y, H:i', strtotime($r['created_at']))) ?>
              </div>
            </div>
            <span class="badge bg-<?= $r['status'] === 'pending' ? 'warning text-dark' : ($r['status'] === 'approved' || $r['status'] === 'used' ? 'success' : 'secondary') ?>">
              <?= e(ucfirst($r['status'])) ?>
            </span>
          </div>
          <p class="small bg-soft p-2 px-3 rounded mb-3"><strong>Student reason:</strong> <?= e($r['reason']) ?></p>

          <?php if ($r['status'] === 'pending'): ?>
            <form method="post" class="row g-2 align-items-center">
              <?= csrf_field() ?>
              <input type="hidden" name="request_id" value="<?= (int) $r['id'] ?>">
              <div class="col-md-8">
                <input class="form-control form-control-sm" name="decision_note" required minlength="5" placeholder="Administrative reason for approval or rejection…">
              </div>
              <div class="col-md-2">
                <button type="submit" name="decision" value="approved" class="btn btn-sm btn-success w-100">Approve</button>
              </div>
              <div class="col-md-2">
                <button type="submit" name="decision" value="rejected" class="btn btn-sm btn-outline-danger w-100">Reject</button>
              </div>
            </form>
          <?php elseif (!empty($r['decision_note'])): ?>
            <div class="small text-muted">Decision note: <?= e($r['decision_note']) ?></div>
          <?php endif; ?>
        </div>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>
</div>
<?php include __DIR__ . '/../includes/footer.php'; ?>
