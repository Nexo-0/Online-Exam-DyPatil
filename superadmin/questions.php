<?php
/**
 * Retired Module: Standalone Answer Keys Page.
 * Correct-answer data remains intact in `options.is_correct` and `master_questions.correct_answer`
 * for grading, question creation, and Super Admin post-submission answer corrections.
 */
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

$sa = require_super_admin();

$isSuperAdminView = true;
$pageTitle = 'Super Admin · Answer Keys Retired';
include __DIR__ . '/../includes/header.php';
$saActive = 'corrections';
include __DIR__ . '/_nav.php';
?>
<div class="container py-4">
  <div class="card p-4 p-md-5 text-center mx-auto" style="max-width:680px">
    <div class="mb-3"><i class="bi bi-key fs-1 text-maroon"></i></div>
    <h3 class="fw-bold mb-2">Standalone Answer Keys Module Retired</h3>
    <p class="text-muted mb-4">
      Correct-answer mappings remain safely preserved for question creation, grading, and audited post-submission corrections.
      To adjust a student's submitted answer with full HMAC audit history, use <strong>Answer Corrections</strong>.
    </p>
    <div class="d-flex justify-content-center gap-2">
      <a href="<?= e(base_url('superadmin/corrections.php')) ?>" class="btn btn-primary">
        <i class="bi bi-pencil-square me-1"></i> Answer Corrections
      </a>
      <a href="<?= e(base_url('superadmin/dashboard.php')) ?>" class="btn btn-outline-secondary">Overview</a>
    </div>
  </div>
</div>
<?php include __DIR__ . '/../includes/footer.php'; ?>
