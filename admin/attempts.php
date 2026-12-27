<?php
/**
 * Teacher Admin — Simplified Official Examination Results Dashboard.
 *
 * PRIVACY & INTEGRITY GUARANTEES:
 *   - Displays ONLY official submitted student attempts (excludes ADMIN_TEST & in_progress).
 *   - Evaluates PASS / FAIL using absolute `passing_marks` when configured, preserving
 *     original `passing_percent` rule ONLY for historical exams where `passing_marks` is NULL.
 *   - NO submission timestamps, NO batch clutter, NO correction audit records or HMAC signatures.
 */
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

$admin = require_teacher();
$pdo   = db();

$quizId       = (int) ($_GET['quiz'] ?? 0);
$resultFilter = in_array($_GET['result'] ?? '', ['pass', 'fail'], true) ? $_GET['result'] : '';
$search       = clean_string($_GET['q'] ?? '', 80);
$page         = max(1, (int) ($_GET['page'] ?? 1));
$perPage      = 25;

$where = "WHERE a.status <> 'in_progress' AND a.attempt_type = 'OFFICIAL' AND u.is_test_account = 0";
$args = [];

if ($quizId > 0) {
    $where .= ' AND a.quiz_id = ?';
    $args[] = $quizId;
}
if ($search !== '') {
    $where .= ' AND (u.name LIKE ? OR COALESCE(u.roll_no, u.original_roll_no) LIKE ?)';
    $args[] = "%$search%";
    $args[] = "%$search%";
}

$sql = "
    SELECT a.id, a.score, a.total_marks,
           u.name AS student_name, COALESCE(u.roll_no, u.original_roll_no) AS roll_no,
           q.title AS exam_name, q.passing_marks, q.passing_percent
    FROM attempts a
    JOIN users u ON u.id = a.user_id
    JOIN quizzes q ON q.id = a.quiz_id
    {$where}
    ORDER BY q.title ASC, a.score DESC, u.name ASC
";
$stmt = $pdo->prepare($sql);
$stmt->execute($args);
$allRows = $stmt->fetchAll();

// Evaluate PASS / FAIL using shared helper (absolute marks or legacy % preserved)
$filteredRows = [];
foreach ($allRows as $r) {
    $eval = evaluate_pass_fail((float) $r['score'], (float) $r['total_marks'], $r);
    $r['_passed'] = $eval['passed'];
    $r['_result'] = $eval['label'];
    $r['_threshold_display'] = $eval['threshold_display'];
    if ($resultFilter === 'pass' && !$eval['passed']) continue;
    if ($resultFilter === 'fail' && $eval['passed']) continue;
    $filteredRows[] = $r;
}

$totalRows  = count($filteredRows);
$totalPages = max(1, (int) ceil($totalRows / $perPage));
$page       = min($page, $totalPages);
$rows       = array_slice($filteredRows, ($page - 1) * $perPage, $perPage);

$quizzes = $pdo->query('SELECT id, title FROM quizzes ORDER BY title')->fetchAll();

$exportParams = array_filter([
    'type'   => 'results_csv',
    'quiz'   => $quizId > 0 ? $quizId : null,
    'result' => $resultFilter !== '' ? $resultFilter : null,
    'q'      => $search !== '' ? $search : null,
], fn($v) => $v !== null);

$pageTitle = 'Teacher Admin · Results';
include __DIR__ . '/../includes/header.php';
$adminActive = 'attempts';
include __DIR__ . '/_nav.php';
?>
<div class="container">
  <div class="page-header">
    <div>
      <div class="dypp-eyebrow mb-1">Official Examination Results</div>
      <h3 class="mb-0">Results</h3>
      <p class="text-muted small mb-0">Official submitted student results (<?= $totalRows ?> record<?= $totalRows === 1 ? '' : 's' ?>).</p>
    </div>
    <div class="d-flex flex-wrap gap-2">
      <a class="btn btn-primary btn-sm" href="<?= e(base_url('export.php?' . http_build_query($exportParams))) ?>">
        <i class="bi bi-download me-1"></i> Export CSV
      </a>
    </div>
  </div>

  <!-- Simple Filters -->
  <form class="card p-3 mb-4" method="get">
    <div class="row g-2 align-items-end">
      <div class="col-md-5">
        <label class="form-label small mb-1">Examination</label>
        <select name="quiz" class="form-select form-select-sm" onchange="this.form.submit()">
          <option value="0">All examinations</option>
          <?php foreach ($quizzes as $qz): ?>
            <option value="<?= (int) $qz['id'] ?>" <?= $quizId === (int) $qz['id'] ? 'selected' : '' ?>><?= e($qz['title']) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="col-md-4">
        <label class="form-label small mb-1">Search Student / Roll No</label>
        <input class="form-control form-control-sm" type="search" name="q" value="<?= e($search) ?>" placeholder="Name or roll number…">
      </div>
      <div class="col-md-2">
        <label class="form-label small mb-1">Result</label>
        <select name="result" class="form-select form-select-sm" onchange="this.form.submit()">
          <option value="">All</option>
          <option value="pass" <?= $resultFilter === 'pass' ? 'selected' : '' ?>>PASS</option>
          <option value="fail" <?= $resultFilter === 'fail' ? 'selected' : '' ?>>FAIL</option>
        </select>
      </div>
      <div class="col-md-1">
        <button type="submit" class="btn btn-primary btn-sm w-100"><i class="bi bi-search"></i></button>
      </div>
    </div>
  </form>

  <!-- Simplified Official Results Table -->
  <div class="card overflow-hidden">
    <?php if (!$rows): ?>
      <div class="p-5 text-center text-muted">No official results found.</div>
    <?php else: ?>
      <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
          <thead>
            <tr>
              <th>Student Name</th>
              <th>Roll Number</th>
              <th>Examination</th>
              <th class="text-center">Marks Obtained</th>
              <th class="text-center">Total Marks</th>
              <th class="text-center">Passing</th>
              <th class="text-center">Result</th>
              <th class="text-end">Action</th>
            </tr>
          </thead>
          <tbody>
          <?php foreach ($rows as $r): ?>
            <tr>
              <td class="fw-semibold"><?= e($r['student_name']) ?></td>
              <td class="small tabular-nums"><?= e($r['roll_no'] ?: '—') ?></td>
              <td class="small"><?= e($r['exam_name']) ?></td>
              <td class="text-center tabular-nums fw-bold"><?= e(format_score($r['score'])) ?></td>
              <td class="text-center tabular-nums"><?= e(format_score($r['total_marks'])) ?></td>
              <td class="text-center small text-muted tabular-nums"><?= e($r['_threshold_display']) ?></td>
              <td class="text-center"><span class="badge bg-<?= $r['_passed'] ? 'success' : 'danger' ?>"><?= e($r['_result']) ?></span></td>
              <td class="text-end"><a class="btn btn-sm btn-outline-primary" href="<?= e(base_url('result.php?id=' . (int) $r['id'])) ?>">View Result</a></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>

      <?php if ($totalPages > 1): ?>
        <div class="p-3 border-top d-flex justify-content-between align-items-center small">
          <span class="text-muted">Page <?= $page ?> of <?= $totalPages ?> (<?= $totalRows ?> total)</span>
          <div class="btn-group btn-group-sm">
            <?php for ($p = 1; $p <= $totalPages; $p++):
              $qp = $_GET; $qp['page'] = $p;
            ?>
              <a class="btn <?= $p === $page ? 'btn-primary' : 'btn-outline-secondary' ?>" href="<?= e(base_url('admin/attempts.php?' . http_build_query($qp))) ?>"><?= $p ?></a>
            <?php endfor; ?>
          </div>
        </div>
      <?php endif; ?>
    <?php endif; ?>
  </div>
</div>
<?php include __DIR__ . '/../includes/footer.php'; ?>
