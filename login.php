<?php
/**
 * Student Sign In (Roll Number or Email for compatibility with legacy accounts).
 */
declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';

send_no_cache_headers();

$current = current_user();
if ($current) {
    if (is_super_admin_role($current['role'])) redirect('superadmin/dashboard.php');
    redirect(is_teacher_role($current['role']) ? 'admin/dashboard.php' : 'dashboard.php');
}

$errors = [];
$identifier = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $identifier = clean_string($_POST['identifier'] ?? '', 120);
    $password   = (string) ($_POST['password'] ?? '');
    $lookupKey  = str_contains($identifier, '@') ? strtolower($identifier) : normalize_roll_no($identifier);

    if ($identifier === '') $errors[] = 'Please enter your roll number.';
    if ($password === '')   $errors[] = 'Password is required.';

    if (!$errors && is_login_rate_limited($lookupKey, 'student')) {
        $errors[] = 'Too many failed sign-in attempts. Please wait ' . LOGIN_LOCKOUT_MINUTES . ' minutes.';
    }

    if (!$errors) {
        if (str_contains($identifier, '@')) {
            $stmt = db()->prepare('SELECT id, password_hash, role, is_active FROM users WHERE email = ? LIMIT 1');
            $stmt->execute([$lookupKey]);
        } else {
            $stmt = db()->prepare('SELECT id, password_hash, role, is_active FROM users WHERE roll_no = ? LIMIT 1');
            $stmt->execute([$lookupKey]);
        }
        $u = $stmt->fetch();

        if (!$u || $u['role'] !== 'student' || !password_verify($password, $u['password_hash'])) {
            record_login_attempt($lookupKey, 'student', false);
            $errors[] = 'Invalid roll number or password.';
        } elseif (!(int) $u['is_active']) {
            record_login_attempt($lookupKey, 'student', false);
            $errors[] = 'Your account is deactivated. Please contact your lab supervisor.';
        } else {
            record_login_attempt($lookupKey, 'student', true);
            login_user((int) $u['id'], false);
            if (password_needs_rehash($u['password_hash'], PASSWORD_ALGO)) {
                db()->prepare('UPDATE users SET password_hash = ? WHERE id = ?')
                    ->execute([password_hash($password, PASSWORD_ALGO), $u['id']]);
            }
            audit_log(['id' => (int) $u['id'], 'role' => 'student'], 'student_login', 'user', (int) $u['id']);
            flash('success', 'Signed in successfully.');
            redirect('dashboard.php');
        }
    }
}

$regOpen = is_registration_open();
$pageTitle = 'Student Sign In';
include __DIR__ . '/includes/header.php';
?>
<div class="container py-5">
  <div class="row justify-content-center">
    <div class="col-lg-9 col-xl-8">
      <div class="card auth-card anim-fade-up">
        <div class="row g-0">
          <div class="col-md-5 auth-aside p-4 p-lg-5 d-flex flex-column justify-content-between">
            <div>
              <div class="dypp-logo-wrap mb-4">
                <img src="<?= e(base_url('assets/img/DYPatilLogo.jpeg')) ?>" alt="DY Patil Polytechnic, Ambi" class="dypp-logo-img" style="height:36px">
              </div>
              <h5 class="fw-bold text-white mb-2">Student Portal</h5>
              <p class="small text-white-50 mb-0">Course Code <?= e(APP_COURSE_CODE) ?><br><?= e(APP_SUBJECT_NAME) ?></p>
            </div>
            <div class="pt-4 mt-4 border-top border-secondary border-opacity-25 small text-white-50">
              <i class="bi bi-pc-display me-1" style="color:var(--dypp-gold)"></i> Shared lab PC: always sign out after finishing your exam.
            </div>
          </div>

          <div class="col-md-7 p-4 p-lg-5">
            <h3 class="fw-bold mb-1">Student Sign In</h3>
            <p class="text-muted small mb-4">Enter your Roll Number and password to begin.</p>

            <?php foreach ($errors as $err): ?>
              <div class="alert alert-danger py-2 small d-flex align-items-center gap-2">
                <i class="bi bi-exclamation-triangle-fill"></i><span><?= e($err) ?></span>
              </div>
            <?php endforeach; ?>

            <form method="post" autocomplete="off" novalidate>
              <?= csrf_field() ?>
              <div class="mb-3">
                <label class="form-label" for="loginIdentifier">Roll Number</label>
                <input id="loginIdentifier" type="text" name="identifier" class="form-control" required autofocus value="<?= e($identifier) ?>" placeholder="e.g. CO6I-01">
                <div class="form-text">Existing legacy accounts may also enter their email address.</div>
              </div>
              <div class="mb-4">
                <label class="form-label" for="loginPassword">Password</label>
                <input id="loginPassword" type="password" name="password" class="form-control" required placeholder="Enter your password">
              </div>
              <button class="btn btn-primary w-100 btn-lg" type="submit">
                <i class="bi bi-box-arrow-in-right me-1"></i> Sign In
              </button>
              <div class="text-center mt-4 small text-muted">
                <?php if ($regOpen): ?>
                  Not registered yet? <a href="<?= e(base_url('register.php')) ?>" class="fw-semibold text-decoration-none">Register here</a>
                <?php else: ?>
                  <span>Self-registration is currently closed.</span>
                <?php endif; ?>
                <span class="mx-2">&middot;</span>
                <a href="<?= e(base_url('admin/login.php')) ?>" class="text-decoration-none">Teacher Admin</a>
              </div>
            </form>
          </div>
        </div>
      </div>
    </div>
  </div>
</div>
<?php include __DIR__ . '/includes/footer.php'; ?>
