<?php
require_once __DIR__ . '/includes/auth.php';

$current = current_user();
if ($current) {
    if (is_super_admin_role($current['role'])) redirect('superadmin/dashboard.php');
    redirect(is_teacher_role($current['role']) ? 'admin/dashboard.php' : 'dashboard.php');
}

$regOpen = is_registration_open();
$pageTitle = 'Online Examination Portal';
include __DIR__ . '/includes/header.php';
?>
<section class="container pt-4 pt-md-5 pb-4">
  <div class="dypp-hero p-4 p-md-5 anim-fade-up">
    <div class="row align-items-center g-4 g-lg-5">
      <div class="col-lg-7">
        <div class="dypp-eyebrow mb-2">
          <i class="bi bi-award-fill" style="color:var(--dypp-gold)"></i>
          <?= e(APP_NAME) ?> &middot; <?= e(APP_DEPARTMENT) ?>
        </div>
        <h1 class="display-6 fw-bold mb-2"><?= e(APP_SUBJECT_NAME) ?></h1>
        <p class="mb-3"><span class="dypp-tag">Course Code: <?= e(APP_COURSE_CODE) ?></span> <span class="dypp-tag dypp-tag-neutral ms-1">AY <?= e(APP_ACADEMIC_YEAR) ?></span></p>
        <p class="text-muted mb-4">
          Supervised laboratory MCQ examination portal for registered students. Sign in with your roll number when your scheduled batch window is open.
        </p>
        <div class="d-flex flex-wrap gap-2">
          <a class="btn btn-primary btn-lg px-4" href="<?= e(base_url('login.php')) ?>">
            <i class="bi bi-box-arrow-in-right me-1"></i> Student Sign In
          </a>
          <?php if ($regOpen): ?>
            <a class="btn btn-outline-primary btn-lg px-4" href="<?= e(base_url('register.php')) ?>">
              <i class="bi bi-person-plus me-1"></i> Student Registration
            </a>
          <?php endif; ?>
        </div>
      </div>

      <div class="col-lg-5">
        <div class="card card-elevated p-4">
          <div class="text-center pb-3 mb-3 border-bottom">
            <span class="dypp-logo-wrap">
              <img src="<?= e(base_url('assets/img/DYPatilLogo.jpeg')) ?>" alt="DY Patil Polytechnic, Ambi" class="dypp-logo-lg">
            </span>
          </div>
          <div class="vstack gap-2 small">
            <div class="d-flex justify-content-between p-2 px-3 rounded bg-soft">
              <span class="text-muted">Institution</span>
              <strong class="text-end">DY Patil Polytechnic, Ambi</strong>
            </div>
            <div class="d-flex justify-content-between p-2 px-3 rounded bg-soft">
              <span class="text-muted">Course Code</span>
              <strong><?= e(APP_COURSE_CODE) ?></strong>
            </div>
            <div class="d-flex justify-content-between p-2 px-3 rounded bg-soft">
              <span class="text-muted">Registration Status</span>
              <strong class="text-<?= $regOpen ? 'success' : 'secondary' ?>"><?= $regOpen ? 'Open' : 'Closed' ?></strong>
            </div>
          </div>
          <div class="mt-3 pt-3 border-top text-center small">
            <span class="text-muted">Faculty supervisor?</span>
            <a href="<?= e(base_url('admin/login.php')) ?>" class="fw-semibold text-decoration-none ms-1">Teacher Admin Login &rarr;</a>
          </div>
        </div>
      </div>
    </div>
  </div>
</section>

<section class="container pb-5" id="guidelines">
  <div class="card p-4 p-md-5 anim-fade-up">
    <div class="dypp-eyebrow mb-1">Laboratory Examination Instructions</div>
    <h4 class="fw-bold mb-3">Guidelines for Students</h4>
    <div class="row g-3 small anim-stagger">
      <div class="col-md-3 anim-fade-up">
        <div class="p-3 rounded bg-soft h-100">
          <div class="fw-bold mb-1"><span class="text-maroon">01.</span> Batch Timing</div>
          <p class="text-muted mb-0">Log in only during your assigned batch schedule using your unique roll number.</p>
        </div>
      </div>
      <div class="col-md-3 anim-fade-up">
        <div class="p-3 rounded bg-soft h-100">
          <div class="fw-bold mb-1"><span class="text-maroon">02.</span> Independent Order</div>
          <p class="text-muted mb-0">Every student gets the same fixed questions with independently shuffled order and options.</p>
        </div>
      </div>
      <div class="col-md-3 anim-fade-up">
        <div class="p-3 rounded bg-soft h-100">
          <div class="fw-bold mb-1"><span class="text-maroon">03.</span> Auto-Save &amp; Timer</div>
          <p class="text-muted mb-0">Answers save continuously to the server. Refreshes restore your saved answers and remaining time.</p>
        </div>
      </div>
      <div class="col-md-3 anim-fade-up">
        <div class="p-3 rounded bg-soft h-100">
          <div class="fw-bold mb-1"><span class="text-maroon">04.</span> Shared Computers</div>
          <p class="text-muted mb-0">Always click <strong>Sign out</strong> immediately after submitting your examination.</p>
        </div>
      </div>
    </div>
  </div>
</section>
<?php include __DIR__ . '/includes/footer.php'; ?>
