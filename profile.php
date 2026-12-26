<?php
/**
 * Student Account Management (minimal profile + change password + secure logout).
 * No phone, email, institute, department, or year editing for students.
 */
declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';

$me = require_login();
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'change_password') {
        $current = (string) ($_POST['current_password'] ?? '');
        $next    = (string) ($_POST['new_password'] ?? '');
        $confirm = (string) ($_POST['confirm_password'] ?? '');

        $stmt = db()->prepare('SELECT password_hash FROM users WHERE id = ? LIMIT 1');
        $stmt->execute([$me['id']]);
        $row = $stmt->fetch();

        if (!$row || !password_verify($current, $row['password_hash'])) {
            $errors[] = 'Current password is incorrect.';
        }
        $errors = array_merge($errors, validate_password_strength($next, 8));
        if ($next !== $confirm) {
            $errors[] = 'New passwords do not match.';
        }

        if (!$errors) {
            db()->prepare('UPDATE users SET password_hash = ?, must_change_password = 0 WHERE id = ?')
                ->execute([password_hash($next, PASSWORD_ALGO), $me['id']]);
            session_regenerate_id(true);
            audit_log($me, 'password_changed', 'user', (int) $me['id']);
            flash('success', 'Your password has been updated securely.');
            redirect('profile.php');
        }
    }
}

$pageTitle = 'Account Management';
$activeNav = 'account';
include __DIR__ . '/includes/header.php';
?>
<div class="container py-4">
  <div class="page-header">
    <div>
      <div class="dypp-eyebrow mb-1">Account Management</div>
      <h2 class="mb-0"><?= e($me['name']) ?></h2>
      <p class="text-muted small mb-0"><?= e(APP_NAME) ?> &middot; <?= e(role_label($me['role'])) ?></p>
    </div>
    <a href="<?= e(base_url('logout.php')) ?>" class="btn btn-outline-danger"><i class="bi bi-box-arrow-right me-1"></i> Sign out securely</a>
  </div>

  <?php foreach ($errors as $err): ?>
    <div class="alert alert-danger py-2 small"><?= e($err) ?></div>
  <?php endforeach; ?>

  <div class="row g-4">
    <div class="col-lg-6">
      <div class="card p-4 h-100 anim-fade-up">
        <h5 class="fw-bold mb-3"><i class="bi bi-person-vcard text-maroon me-1"></i> Profile Information</h5>
        <dl class="row mb-0 small">
          <dt class="col-sm-5 text-muted py-2 border-bottom">Full Name</dt>
          <dd class="col-sm-7 fw-semibold py-2 border-bottom mb-0"><?= e($me['name']) ?></dd>
          <?php if ($me['role'] === 'student'): ?>
            <dt class="col-sm-5 text-muted py-2 border-bottom">Roll Number</dt>
            <dd class="col-sm-7 fw-semibold tabular-nums py-2 border-bottom mb-0"><?= e($me['roll_no'] ?: '—') ?></dd>
          <?php else: ?>
            <dt class="col-sm-5 text-muted py-2 border-bottom">Email</dt>
            <dd class="col-sm-7 fw-semibold py-2 border-bottom mb-0"><?= e($me['email'] ?: '—') ?></dd>
          <?php endif; ?>
          <dt class="col-sm-5 text-muted py-2 border-bottom">Institution</dt>
          <dd class="col-sm-7 py-2 border-bottom mb-0"><?= e(APP_NAME) ?></dd>
          <dt class="col-sm-5 text-muted py-2 border-bottom">Department</dt>
          <dd class="col-sm-7 py-2 border-bottom mb-0"><?= e(APP_DEPARTMENT) ?></dd>
          <dt class="col-sm-5 text-muted py-2">Academic Year</dt>
          <dd class="col-sm-7 py-2 mb-0"><?= e(APP_ACADEMIC_YEAR) ?></dd>
        </dl>
      </div>
    </div>

    <div class="col-lg-6">
      <div class="card p-4 h-100 anim-fade-up">
        <h5 class="fw-bold mb-3"><i class="bi bi-shield-lock text-maroon me-1"></i> Change Password</h5>
        <form method="post" autocomplete="off">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="change_password">
          <div class="mb-3">
            <label class="form-label">Current Password</label>
            <input type="password" class="form-control" name="current_password" required>
          </div>
          <div class="mb-3">
            <label class="form-label">New Password</label>
            <input type="password" class="form-control" name="new_password" required minlength="8">
            <div class="form-text">Min 8 characters with uppercase, lowercase, and a digit.</div>
          </div>
          <div class="mb-4">
            <label class="form-label">Confirm New Password</label>
            <input type="password" class="form-control" name="confirm_password" required minlength="8">
          </div>
          <button class="btn btn-primary w-100" type="submit"><i class="bi bi-shield-check me-1"></i> Update Password</button>
        </form>
      </div>
    </div>
  </div>
</div>
<?php include __DIR__ . '/includes/footer.php'; ?>
