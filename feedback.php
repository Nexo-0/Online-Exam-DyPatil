<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';

$me = require_login();
if ($me['role'] === 'student') {
    redirect('dashboard.php');
}
$errors = [];
$ok     = false;

$old = [
    'name'    => $me['name'] ?? '',
    'email'   => $me['email'] ?? '',
    'subject' => '',
    'message' => '',
    'rating'  => '5',
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $old['name']    = clean_string($_POST['name'] ?? '', 80);
    $old['email']   = strtolower(clean_string($_POST['email'] ?? '', 120));
    $old['subject'] = clean_string($_POST['subject'] ?? '', 200);
    $old['message'] = clean_multiline($_POST['message'] ?? '', 4000);
    $old['rating']  = (string) max(1, min(5, (int) ($_POST['rating'] ?? 5)));
    $rating         = (int) $old['rating'];

    if (mb_strlen($old['name']) < 2)     $errors[] = 'Full name is required.';
    if (!validate_email($old['email']))  $errors[] = 'Please provide a valid email address.';
    if (mb_strlen($old['subject']) < 3)  $errors[] = 'Subject must be at least 3 characters.';
    if (mb_strlen($old['message']) < 10) $errors[] = 'Please enter at least 10 characters in your message.';

    if (!$errors) {
        $stmt = db()->prepare('INSERT INTO feedback (user_id, name, email, subject, message, rating) VALUES (?, ?, ?, ?, ?, ?)');
        $stmt->execute([$me['id'] ?? null, $old['name'], $old['email'], $old['subject'], $old['message'], $rating]);
        $ok = true;
        $old['subject'] = $old['message'] = '';
    }
}

$pageTitle = 'Feedback';
$activeNav = 'feedback';
include __DIR__ . '/includes/header.php';
?>
<div class="container py-4">
  <div class="row justify-content-center">
    <div class="col-md-9 col-lg-7">
      <div class="card card-elevated p-4 p-md-5">
        <div class="dypp-eyebrow mb-1">Portal Support</div>
        <h3 class="fw-bold mb-1">Submit Feedback</h3>
        <p class="text-muted small mb-4">Share examination portal feedback, technical issues, or suggestions with DY Patil Polytechnic, Ambi.</p>

        <?php if ($ok): ?>
          <div class="alert alert-success d-flex align-items-center gap-2">
            <i class="bi bi-check-circle-fill"></i>
            <span>Thank you. Your feedback has been recorded for faculty review.</span>
          </div>
        <?php endif; ?>
        <?php foreach ($errors as $err): ?>
          <div class="alert alert-danger py-2 small d-flex align-items-center gap-2">
            <i class="bi bi-exclamation-triangle-fill"></i><span><?= e($err) ?></span>
          </div>
        <?php endforeach; ?>

        <form method="post">
          <?= csrf_field() ?>
          <div class="row g-3">
            <div class="col-md-6">
              <label class="form-label">Name</label>
              <input class="form-control" name="name" required value="<?= e($old['name']) ?>">
            </div>
            <div class="col-md-6">
              <label class="form-label">Email</label>
              <input class="form-control" type="email" name="email" required value="<?= e($old['email']) ?>">
            </div>
            <div class="col-12">
              <label class="form-label">Subject</label>
              <input class="form-control" name="subject" required value="<?= e($old['subject']) ?>" placeholder="e.g. Exam timer issue or question clarification">
            </div>
            <div class="col-12">
              <label class="form-label">Message</label>
              <textarea class="form-control" name="message" rows="5" data-autogrow required><?= e($old['message']) ?></textarea>
            </div>
            <div class="col-md-6">
              <label class="form-label">Experience Rating</label>
              <select class="form-select" name="rating">
                <?php for ($i = 5; $i >= 1; $i--): ?>
                  <option value="<?= $i ?>" <?= $old['rating'] === (string) $i ? 'selected' : '' ?>><?= str_repeat('★', $i) . str_repeat('☆', 5 - $i) ?> (<?= $i ?>/5)</option>
                <?php endfor; ?>
              </select>
            </div>
          </div>
          <button class="btn btn-primary btn-lg mt-4 w-100" type="submit">
            <i class="bi bi-send me-1"></i> Submit Feedback
          </button>
        </form>
      </div>
    </div>
  </div>
</div>
<?php include __DIR__ . '/includes/footer.php'; ?>
