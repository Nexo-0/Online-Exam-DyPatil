<?php
/**
 * Retired Module: Laboratory Batch Management.
 * Availability windows are now configured directly on each examination.
 * Historical batch tables/records remain intact in MariaDB (no destructive drops).
 */
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

$admin = require_teacher();

$pageTitle = 'Teacher Admin · Batches Retired';
include __DIR__ . '/../includes/header.php';
$adminActive = 'quizzes';
include __DIR__ . '/_nav.php';
?>
<div class="container py-4">
  <div class="card p-4 p-md-5 text-center mx-auto" style="max-width:680px">
    <div class="mb-3"><i class="bi bi-calendar-check fs-1 text-maroon"></i></div>
    <h3 class="fw-bold mb-2">Batch Management Has Been Retired</h3>
    <p class="text-muted mb-4">
      Examination availability windows are now configured directly on each individual examination inside <strong>Exams &rarr; Create / Edit</strong>.
      No student records or historical examination records were deleted.
    </p>
    <div>
      <a href="<?= e(base_url('admin/quizzes.php')) ?>" class="btn btn-primary">
        <i class="bi bi-journal-text me-1"></i> Go to Examinations
      </a>
    </div>
  </div>
</div>
<?php include __DIR__ . '/../includes/footer.php'; ?>
