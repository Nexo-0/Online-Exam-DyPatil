<?php
/**
 * Teacher Admin — Student Feedback inbox (POST-only actions + CSRF).
 */
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

$admin = require_teacher();
$pdo   = db();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = (string) ($_POST['action'] ?? '');
    $id     = (int) ($_POST['id'] ?? 0);
    if ($action === 'mark' && $id > 0) {
        $pdo->prepare('UPDATE feedback SET is_read = 1 - is_read WHERE id = ?')->execute([$id]);
        redirect('admin/feedback.php');
    }
    if ($action === 'delete' && $id > 0) {
        $pdo->prepare('DELETE FROM feedback WHERE id = ?')->execute([$id]);
        audit_log($admin, 'feedback_deleted', 'feedback', $id);
        flash('success', 'Feedback entry deleted.');
        redirect('admin/feedback.php');
    }
}

$rows = $pdo->query('SELECT * FROM feedback ORDER BY is_read ASC, created_at DESC')->fetchAll();

$pageTitle = 'Teacher Admin · Feedback';
include __DIR__ . '/../includes/header.php';
$adminActive = 'feedback';
include __DIR__ . '/_nav.php';
?>
<div class="container">
  <div class="page-header">
    <div>
      <h3 class="mb-0">Feedback Inbox</h3>
      <p class="text-muted small mb-0"><?= count($rows) ?> submission(s) received.</p>
    </div>
  </div>

  <?php if (!$rows): ?>
    <div class="card p-5 text-center text-muted">No feedback received yet.</div>
  <?php else: ?>
    <div class="vstack gap-3">
      <?php foreach ($rows as $f): ?>
        <div class="card p-4 <?= $f['is_read'] ? '' : 'border-start border-4' ?>" style="<?= $f['is_read'] ? '' : 'border-left-color:var(--dypp-maroon) !important' ?>">
          <div class="d-flex flex-wrap justify-content-between align-items-start gap-2">
            <div>
              <h6 class="fw-bold mb-1">
                <?= e($f['subject']) ?>
                <?php if (!$f['is_read']): ?><span class="dypp-tag ms-1">New</span><?php endif; ?>
              </h6>
              <small class="text-muted"><?= e($f['name']) ?> &middot; <?= e($f['email']) ?> &middot; <?= e(date('d M Y, H:i', strtotime($f['created_at']))) ?></small>
            </div>
            <div style="color:var(--dypp-gold)">
              <?= str_repeat('★', (int) $f['rating']) ?><span class="text-muted"><?= str_repeat('☆', max(0, 5 - (int) $f['rating'])) ?></span>
            </div>
          </div>
          <p class="mt-3 mb-3 small" style="white-space:pre-wrap"><?= e($f['message']) ?></p>
          <div class="d-flex justify-content-end gap-2">
            <form method="post" class="d-inline">
              <?= csrf_field() ?>
              <input type="hidden" name="action" value="mark">
              <input type="hidden" name="id" value="<?= (int) $f['id'] ?>">
              <button type="submit" class="btn btn-sm btn-outline-secondary"><?= $f['is_read'] ? 'Mark unread' : 'Mark read' ?></button>
            </form>
            <form method="post" class="d-inline" data-confirm-submit="Delete this feedback message?">
              <?= csrf_field() ?>
              <input type="hidden" name="action" value="delete">
              <input type="hidden" name="id" value="<?= (int) $f['id'] ?>">
              <button type="submit" class="btn btn-sm btn-outline-danger">Delete</button>
            </form>
          </div>
        </div>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>
</div>
<?php include __DIR__ . '/../includes/footer.php'; ?>
