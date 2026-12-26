<?php
/**
 * Teacher Admin Sign In (Faculty portal).
 * Note: Does NOT allow Super Admin escalation or advertise private Super Admin console.
 */
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

$current = current_user();
if ($current) {
    if (is_super_admin_role($current['role'])) redirect('superadmin/dashboard.php');
    if (is_teacher_role($current['role'])) redirect('admin/dashboard.php');
    redirect('dashboard.php');
}

$errors = [];
$email  = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $email    = strtolower(clean_string($_POST['email'] ?? '', 120));
    $password = (string) ($_POST['password'] ?? '');

    if (!validate_email($email)) $errors[] = 'Please enter a valid faculty email.';
    if ($password === '')        $errors[] = 'Password is required.';

    if (!$errors && is_login_rate_limited($email, 'teacher')) {
        $errors[] = 'Too many failed attempts. Please wait ' . LOGIN_LOCKOUT_MINUTES . ' minutes.';
    }

    if (!$errors) {
        $stmt = db()->prepare('SELECT id, password_hash, role, is_active FROM users WHERE email = ? LIMIT 1');
        $stmt->execute([$email]);
        $u = $stmt->fetch();

        if (!$u || !is_teacher_role($u['role']) || !password_verify($password, $u['password_hash'])) {
            record_login_attempt($email, 'teacher', false);
            $errors[] = 'Invalid faculty credentials.';
        } elseif (!(int) $u['is_active']) {
            record_login_attempt($email, 'teacher', false);
            $errors[] = 'Your faculty account is suspended. Contact the institution administrator.';
        } else {
            record_login_attempt($email, 'teacher', true);
            login_user((int) $u['id'], false);
            audit_log(['id' => (int) $u['id'], 'role' => $u['role']], 'teacher_login', 'user', (int) $u['id']);
            flash('success', 'Signed in to Teacher Admin portal.');
            redirect('admin/dashboard.php');
        }
    }
}

$pageTitle = 'Teacher Admin Sign In';
include __DIR__ . '/../includes/header.php';
?>
<div class="container py-5">
  <div class="row justify-content-center">
    <div class="col-md-7 col-lg-5">
      <div class="card card-elevated p-4 p-md-5">
        <div class="text-center mb-4">
          <div class="dypp-logo-wrap mb-3">
            <img src="<?= e(base_url('assets/img/DYPatilLogo.jpeg')) ?>" alt="DY Patil Polytechnic, Ambi" class="dypp-logo-img" style="height:40px">
          </div>
          <div class="dypp-eyebrow justify-content-center mb-1">Faculty Portal</div>
          <h4 class="fw-bold mb-1">Teacher Admin Sign In</h4>
          <p class="small text-muted mb-0">Authorized faculty access for question &amp; attempt management.</p>
        </div>

        <?php foreach ($errors as $err): ?>
          <div class="alert alert-danger py-2 small d-flex align-items-center gap-2">
            <i class="bi bi-exclamation-triangle-fill"></i><span><?= e($err) ?></span>
          </div>
        <?php endforeach; ?>

        <form method="post" autocomplete="on">
          <?= csrf_field() ?>
          <div class="mb-3">
            <label class="form-label">Faculty Email</label>
            <input class="form-control" type="email" name="email" required autofocus value="<?= e($email) ?>">
          </div>
          <div class="mb-4">
            <label class="form-label">Password</label>
            <input class="form-control" type="password" name="password" required>
          </div>
          <button class="btn btn-primary w-100 btn-lg" type="submit">
            <i class="bi bi-box-arrow-in-right me-1"></i> Sign In
          </button>
          <div class="text-center mt-4 small">
            <a href="<?= e(base_url('login.php')) ?>" class="text-decoration-none text-muted">&larr; Back to Student Login</a>
          </div>
        </form>
      </div>
    </div>
  </div>
</div>
<?php include __DIR__ . '/../includes/footer.php'; ?>
