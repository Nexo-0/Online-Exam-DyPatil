<?php
/**
 * Super Admin — Override Retake Decisions & Inspect Attempt History.
 */
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

$sa = require_super_admin();
$pdo = db();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $rrId = (int) ($_POST['request_id'] ?? 0);
    $status = (string) ($_POST['status'] ?? '');
    $note = clean_multiline($_POST['override_note'] ?? '', 500);

    if ($rrId > 0 && in_array($status, ['approved', 'rejected'], true) && mb_strlen($note) >= 5) {
        $pdo->prepare('UPDATE retake_requests SET status = ?, overridden_by = ?, override_note = ?, overridden_at = NOW() WHERE id = ?')
            ->execute([$status, $sa['id'], $note, $rrId]);
        audit_log($sa, 'superadmin_retake_override', 'retake_request', $rrId, null, ['status' => $status], $note);
        flash('success', 'Retake decision overridden.');
    } else {
        flash('error', 'Select a decision and provide a minimum 5-character override note.');
    }
    redirect('superadmin/retakes.php');
}

$rows = $pdo->query('
    SELECT rr.*, u.name AS student_name, u.roll_no, q.title AS quiz_title, a.score, a.total_marks, a.attempt_number
    FROM retake_requests rr
    JOIN users u ON u.id = rr.user_id
    JOIN quizzes q ON q.id = rr.quiz_id
    JOIN attempts a ON a.id = rr.attempt_id
    ORDER BY rr.created_at DESC
')->fetchAll();

$isSuperAdminView = true;
$pageTitle = 'Super Admin · Retake Overrides';
include __DIR__ . '/../includes/header.php';
$saActive = 'retakes';
include __DIR__ . '/_nav.php';
?>
<div class="container">
  <div class="page-header">
    <div>
      <div class="dypp-eyebrow mb-1">Governance Override</div>
      <h2 class="mb-0">Retake Request Overrides</h2>
      <p class="text-muted small mb-0">Override Teacher Admin decisions. Approved retakes preserve earlier attempts and create new attempt IDs.</p>
    </div>
  </div>

  <?php if (!$rows): ?>
    <div class="card p-5 text-center text-muted">No retake requests on record.</div>
  <?php else: ?>
    <div class="vstack gap-3">
      <?php foreach ($rows as $r): ?>
        <div class="card p-4">
          <div class="d-flex justify-content-between align-items-start gap-2 mb-2">
            <div>
              <strong><?= e($r['student_name']) ?></strong> (Roll: <?= e($r['roll_no'] ?: '—') ?>) &middot; <?= e($r['quiz_title']) ?>
              <div class="small text-muted">Attempt #<?= (int) $r['attempt_number'] ?> (ID #<?= (int) $r['attempt_id'] ?>) — Score: <?= e(format_score($r['score'])) ?>/<?= e(format_score($r['total_marks'])) ?></div>
            </div>
            <span class="badge bg-<?= $r['status'] === 'pending' ? 'warning text-dark' : ($r['status'] === 'approved' || $r['status'] === 'used' ? 'success' : 'secondary') ?>"><?= e(ucfirst($r['status'])) ?></span>
          </div>
          <p class="small bg-soft rounded p-2 px-3 mb-2"><strong>Student Reason:</strong> <?= e($r['reason']) ?></p>
          <?php if (!empty($r['decision_note'])): ?><div class="small text-muted mb-2">Teacher note: <?= e($r['decision_note']) ?></div><?php endif; ?>
          <?php if (!empty($r['override_note'])): ?><div class="small text-maroon mb-2">Super Admin override: <?= e($r['override_note']) ?></div><?php endif; ?>
          <?php if ($r['status'] !== 'used'): ?>
            <form method="post" class="row g-2 align-items-center mt-1">
              <?= csrf_field() ?>
              <input type="hidden" name="request_id" value="<?= (int) $r['id'] ?>">
              <div class="col-md-8"><input class="form-control form-control-sm" name="override_note" required minlength="5" placeholder="Super Admin override justification…"></div>
              <div class="col-md-2"><button type="submit" name="status" value="approved" class="btn btn-sm btn-success w-100">Approve</button></div>
              <div class="col-md-2"><button type="submit" name="status" value="rejected" class="btn btn-sm btn-outline-danger w-100">Reject</button></div>
            </form>
          <?php endif; ?>
        </div>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>
</div>
<?php include __DIR__ . '/../includes/footer.php'; ?>
