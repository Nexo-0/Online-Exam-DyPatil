<?php
/**
 * Supervised Student Self-Registration.
 * Only active when Teacher Admin enables the registration window.
 * Minimal fields ONLY: Full Name, Unique Roll Number, Password, Confirm Password.
 * Institution, department, and academic year are fixed by deployment config.
 */
declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';

send_no_cache_headers();
if (current_user()) redirect('dashboard.php');

$regOpen = is_registration_open();
$errors = [];
$old = ['name' => '', 'roll_no' => ''];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    if (!$regOpen) {
        $errors[] = 'Student self-registration is currently closed.';
    } elseif (is_registration_rate_limited()) {
        $errors[] = 'Too many registration requests from this terminal. Please try again later.';
    } else {
        $old['name']    = clean_string($_POST['name'] ?? '', 80);
        $old['roll_no'] = normalize_roll_no($_POST['roll_no'] ?? '');
        $password       = (string) ($_POST['password'] ?? '');
        $confirm        = (string) ($_POST['confirm'] ?? '');

        if (mb_strlen($old['name']) < 2) $errors[] = 'Full name must be at least 2 characters.';
        if (!preg_match('/^[A-Z0-9][A-Z0-9\-_]{1,29}$/', $old['roll_no'])) {
            $errors[] = 'Roll number must be 2–30 alphanumeric characters (hyphens/underscores allowed).';
        }
        $errors = array_merge($errors, validate_password_strength($password, 8));
        if ($password !== $confirm) $errors[] = 'Passwords do not match.';

        if (!$errors) {
            $exists = db()->prepare('SELECT id FROM users WHERE roll_no = ? LIMIT 1');
            $exists->execute([$old['roll_no']]);
            if ($exists->fetch()) {
                record_registration_attempt($old['roll_no'], false);
                $errors[] = 'This roll number is already registered. Please sign in or contact your supervisor.';
            } else {
                $hash = password_hash($password, PASSWORD_ALGO);
                $stmt = db()->prepare("
                    INSERT INTO users (name, roll_no, email, password_hash, role, is_active, college, department, year_semester, registration_source)
                    VALUES (?, ?, NULL, ?, 'student', 1, ?, ?, ?, 'self')
                ");
                $stmt->execute([
                    $old['name'], $old['roll_no'], $hash,
                    APP_NAME, APP_DEPARTMENT, APP_ACADEMIC_YEAR,
                ]);
                $newId = (int) db()->lastInsertId();
                record_registration_attempt($old['roll_no'], true);
                login_user($newId, false);
                audit_log(['id' => $newId, 'role' => 'student'], 'student_self_registered', 'user', $newId, null, ['roll_no' => $old['roll_no']]);
                flash('success', 'Registration successful! Welcome, ' . $old['name'] . '.');
                redirect('dashboard.php');
            }
        }
    }
}

$pageTitle = 'Student Registration';
include __DIR__ . '/includes/header.php';
?>
<div class="container py-5">
  <div class="row justify-content-center">
    <div class="col-md-8 col-lg-6">
      <div class="card card-elevated p-4 p-md-5 anim-fade-up">
        <div class="d-flex align-items-center justify-content-between gap-2 pb-3 mb-4 border-bottom">
          <div>
            <div class="dypp-eyebrow mb-1"><?= e(APP_NAME) ?></div>
            <h3 class="fw-bold mb-0">Student Registration</h3>
          </div>
          <span class="dypp-logo-wrap">
            <img src="<?= e(base_url('assets/img/DYPatilLogo.jpeg')) ?>" alt="DY Patil Polytechnic, Ambi" class="dypp-logo-img" style="height:34px">
          </span>
        </div>

        <?php if (!$regOpen): ?>
          <div class="alert alert-warning mb-3">
            <i class="bi bi-lock-fill me-1"></i> Student self-registration is currently <strong>closed</strong>. Please contact your lab supervisor when the registration window opens.
          </div>
          <a href="<?= e(base_url('login.php')) ?>" class="btn btn-primary w-100">Go to Student Sign In</a>
        <?php else: ?>
          <div class="small text-muted bg-soft rounded p-2 px-3 mb-4">
            <strong><?= e(APP_DEPARTMENT) ?></strong> &middot; Course <?= e(APP_COURSE_CODE) ?> &middot; AY <?= e(APP_ACADEMIC_YEAR) ?>
          </div>

          <?php foreach ($errors as $err): ?>
            <div class="alert alert-danger py-2 small d-flex align-items-center gap-2">
              <i class="bi bi-exclamation-triangle-fill"></i><span><?= e($err) ?></span>
            </div>
          <?php endforeach; ?>

          <form method="post" autocomplete="off">
            <?= csrf_field() ?>
            <div class="mb-3">
              <label class="form-label">Full Name *</label>
              <input type="text" name="name" class="form-control" required minlength="2" value="<?= e($old['name']) ?>" placeholder="As per college roll list">
            </div>
            <div class="mb-3">
              <label class="form-label">Unique Roll Number *</label>
              <input type="text" name="roll_no" class="form-control text-uppercase" required value="<?= e($old['roll_no']) ?>" placeholder="e.g. CO6I-01">
            </div>
            <div class="mb-3">
              <label class="form-label">Password *</label>
              <input type="password" name="password" class="form-control" required minlength="8">
              <div class="form-text">Min 8 characters with uppercase, lowercase, and a digit.</div>
            </div>
            <div class="mb-4">
              <label class="form-label">Confirm Password *</label>
              <input type="password" name="confirm" class="form-control" required minlength="8">
            </div>
            <button class="btn btn-primary w-100 btn-lg" type="submit">
              <i class="bi bi-person-plus me-1"></i> Register Account
            </button>
            <div class="text-center mt-3 small text-muted">
              Already registered? <a href="<?= e(base_url('login.php')) ?>" class="fw-semibold text-decoration-none">Sign in</a>
            </div>
          </form>
        <?php endif; ?>
      </div>
    </div>
  </div>
</div>
<?php include __DIR__ . '/includes/footer.php'; ?>
