<?php
/**
 * Teacher Admin — Official Examination Results Dashboard.
 *
 * PRIVACY & INTEGRITY GUARANTEES:
 *   - Displays ONLY official submitted student attempts (excludes ADMIN_TEST & in_progress).
 *   - NO submission timestamps shown in the table or CSV export (DB timestamps remain intact).
 *   - NO Super Admin correction audit flags, justifications, original answers, or HMAC signatures.
 *   - Uses configured `quizzes.passing_percent` from Super Admin settings (never hardcoded).
 */
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

$admin = require_teacher();
$pdo   = db();

$quizId  = (int) ($_GET['quiz'] ?? 0);
$batchId = (int) ($_GET['batch'] ?? 0);
$resultFilter = in_array($_GET['result'] ?? '', ['pass', 'fail'], true) ? $_GET['result'] : '';
$search  = clean_string($_GET['q'] ?? '', 80);
$sort    = (string) ($_GET['sort'] ?? 'score_desc');
$page    = max(1, (int) ($_GET['page'] ?? 1));
$perPage = 25;

$orderBy = match ($sort) {
    'score_asc' => 'a.score ASC, u.name ASC',
    'pct_desc'  => 'pct DESC, u.name ASC',
    'pct_asc'   => 'pct ASC, u.name ASC',
    'name_asc'  => 'u.name ASC, a.id DESC',
    'roll_asc'  => 'u.roll_no ASC, u.name ASC',
    default     => 'a.score DESC, u.name ASC',
};

$where = "WHERE a.status <> 'in_progress' AND a.attempt_type = 'OFFICIAL' AND u.is_test_account = 0";
$args = [];

if ($quizId > 0) {
    $where .= ' AND a.quiz_id = ?';
    $args[] = $quizId;
}
if ($batchId > 0) {
    $where .= ' AND a.batch_id = ?';
    $args[] = $batchId;
}
if ($search !== '') {
    $where .= ' AND (u.name LIKE ? OR u.roll_no LIKE ?)';
    $args[] = "%$search%";
    $args[] = "%$search%";
}

$having = '';
if ($resultFilter === 'pass') {
    $having = 'HAVING pct >= q.passing_percent';
} elseif ($resultFilter === 'fail') {
    $having = 'HAVING pct < q.passing_percent';
}

$baseSelect = "
    SELECT a.id, a.score, a.total_marks, a.interruption_count, a.is_flagged,
           u.name AS student_name, COALESCE(u.roll_no, u.original_roll_no) AS roll_no,
           q.title AS exam_name, q.passing_percent,
           b.name AS batch_name,
           ROUND(CASE WHEN a.total_marks > 0 THEN (a.score * 100.0 / a.total_marks) ELSE 0 END, 2) AS pct
    FROM attempts a
    JOIN users u ON u.id = a.user_id
    JOIN quizzes q ON q.id = a.quiz_id
    LEFT JOIN exam_batches b ON b.id = a.batch_id
    {$where}
    {$having}
";

// Count total matching rows for pagination
$cntStmt = $pdo->prepare("SELECT COUNT(*) FROM ({$baseSelect}) AS res");
$cntStmt->execute($args);
$totalRows = (int) $cntStmt->fetchColumn();
$totalPages = max(1, (int) ceil($totalRows / $perPage));
$page = min($page, $totalPages);
$offset = ($page - 1) * $perPage;

$stmt = $pdo->prepare("{$baseSelect} ORDER BY {$orderBy} LIMIT {$perPage} OFFSET {$offset}");
$stmt->execute($args);
$rows = $stmt->fetchAll();

// Overall summary for current filter (excluding ADMIN_TEST)
$sumStmt = $pdo->prepare("
    SELECT COUNT(*) AS appeared,
           COALESCE(SUM(CASE WHEN pct >= passing_percent THEN 1 ELSE 0 END), 0) AS passed_cnt,
           COALESCE(SUM(CASE WHEN pct < passing_percent THEN 1 ELSE 0 END), 0) AS failed_cnt,
           COALESCE(ROUND(AVG(pct), 2), 0) AS avg_pct
    FROM ({$baseSelect}) AS s
");
$sumStmt->execute($args);
$summary = $sumStmt->fetch();

// Batch-wise summaries (strictly official submitted attempts)
$batchWhere = "WHERE a.status <> 'in_progress' AND a.attempt_type = 'OFFICIAL' AND u.is_test_account = 0";
$batchArgs = [];
if ($quizId > 0) {
    $batchWhere .= ' AND a.quiz_id = ?';
    $batchArgs[] = $quizId;
}
$batchSumStmt = $pdo->prepare("
    SELECT COALESCE(b.name, 'Unassigned') AS batch_name,
           q.title AS exam_name,
           COUNT(*) AS appeared,
           SUM(CASE WHEN (CASE WHEN a.total_marks > 0 THEN a.score * 100.0 / a.total_marks ELSE 0 END) >= q.passing_percent THEN 1 ELSE 0 END) AS passed_cnt,
           SUM(CASE WHEN (CASE WHEN a.total_marks > 0 THEN a.score * 100.0 / a.total_marks ELSE 0 END) < q.passing_percent THEN 1 ELSE 0 END) AS failed_cnt,
           ROUND(AVG(CASE WHEN a.total_marks > 0 THEN a.score * 100.0 / a.total_marks ELSE 0 END), 1) AS avg_pct
    FROM attempts a
    JOIN users u ON u.id = a.user_id
    JOIN quizzes q ON q.id = a.quiz_id
    LEFT JOIN exam_batches b ON b.id = a.batch_id
    {$batchWhere}
    GROUP BY a.quiz_id, a.batch_id
    ORDER BY q.title ASC, batch_name ASC
");
$batchSumStmt->execute($batchArgs);
$batchSummaries = $batchSumStmt->fetchAll();

$quizzes = $pdo->query('SELECT id, title FROM quizzes ORDER BY title')->fetchAll();
$batches = $quizId > 0
    ? $pdo->prepare('SELECT id, name FROM exam_batches WHERE quiz_id = ? ORDER BY starts_at ASC')
    : $pdo->prepare('SELECT b.id, CONCAT(b.name, " — ", q.title) AS name FROM exam_batches b JOIN quizzes q ON q.id = b.quiz_id ORDER BY b.starts_at ASC');
$quizId > 0 ? $batches->execute([$quizId]) : $batches->execute();
$batchList = $batches->fetchAll();

// Build export query string preserving filters
$exportParams = array_filter([
    'type'   => 'results_csv',
    'quiz'   => $quizId > 0 ? $quizId : null,
    'batch'  => $batchId > 0 ? $batchId : null,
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
      <h3 class="mb-0">Results Dashboard</h3>
      <p class="text-muted small mb-0">Official student results only. Test runs are excluded automatically.</p>
    </div>
    <div class="d-flex flex-wrap gap-2">
      <a class="btn btn-primary btn-sm" href="<?= e(base_url('export.php?' . http_build_query($exportParams))) ?>">
        <i class="bi bi-download me-1"></i> Export CSV
      </a>
      <a class="btn btn-outline-success btn-sm" href="<?= e(base_url('export.php?' . http_build_query(array_merge($exportParams, ['result' => 'pass'])))) ?>">
        Pass Only CSV
      </a>
      <a class="btn btn-outline-danger btn-sm" href="<?= e(base_url('export.php?' . http_build_query(array_merge($exportParams, ['result' => 'fail'])))) ?>">
        Fail Only CSV
      </a>
    </div>
  </div>

  <!-- Summary KPIs -->
  <div class="row g-3 mb-4">
    <div class="col-6 col-md-3"><div class="card stat-card"><div class="stat-label">Appeared</div><div class="stat-value mt-1"><?= (int) $summary['appeared'] ?></div></div></div>
    <div class="col-6 col-md-3"><div class="card stat-card accent-success"><div class="stat-label">Passed</div><div class="stat-value mt-1 text-success"><?= (int) $summary['passed_cnt'] ?></div></div></div>
    <div class="col-6 col-md-3"><div class="card stat-card"><div class="stat-label">Failed</div><div class="stat-value mt-1 text-danger"><?= (int) $summary['failed_cnt'] ?></div></div></div>
    <div class="col-6 col-md-3"><div class="card stat-card accent-gold"><div class="stat-label">Average %</div><div class="stat-value mt-1"><?= number_format((float) $summary['avg_pct'], 1) ?>%</div></div></div>
  </div>

  <!-- Filters -->
  <form class="card p-3 mb-4" method="get">
    <div class="row g-2 align-items-end">
      <div class="col-md-3">
        <label class="form-label small mb-1">Search Name / Roll No</label>
        <input class="form-control form-control-sm" type="search" name="q" value="<?= e($search) ?>" placeholder="e.g. CO6I-01 or name…">
      </div>
      <div class="col-md-3">
        <label class="form-label small mb-1">Examination</label>
        <select name="quiz" class="form-select form-select-sm" onchange="this.form.submit()">
          <option value="0">All examinations</option>
          <?php foreach ($quizzes as $qz): ?>
            <option value="<?= (int) $qz['id'] ?>" <?= $quizId === (int) $qz['id'] ? 'selected' : '' ?>><?= e($qz['title']) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="col-md-2">
        <label class="form-label small mb-1">Batch</label>
        <select name="batch" class="form-select form-select-sm" onchange="this.form.submit()">
          <option value="0">All batches</option>
          <?php foreach ($batchList as $bt): ?>
            <option value="<?= (int) $bt['id'] ?>" <?= $batchId === (int) $bt['id'] ? 'selected' : '' ?>><?= e($bt['name']) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="col-md-2">
        <label class="form-label small mb-1">Result</label>
        <select name="result" class="form-select form-select-sm" onchange="this.form.submit()">
          <option value="">All (Pass + Fail)</option>
          <option value="pass" <?= $resultFilter === 'pass' ? 'selected' : '' ?>>PASS only</option>
          <option value="fail" <?= $resultFilter === 'fail' ? 'selected' : '' ?>>FAIL only</option>
        </select>
      </div>
      <div class="col-md-2">
        <label class="form-label small mb-1">Sort By</label>
        <select name="sort" class="form-select form-select-sm" onchange="this.form.submit()">
          <option value="score_desc" <?= $sort === 'score_desc' ? 'selected' : '' ?>>Score High &rarr; Low</option>
          <option value="score_asc" <?= $sort === 'score_asc' ? 'selected' : '' ?>>Score Low &rarr; High</option>
          <option value="pct_desc" <?= $sort === 'pct_desc' ? 'selected' : '' ?>>Percentage High &rarr; Low</option>
          <option value="pct_asc" <?= $sort === 'pct_asc' ? 'selected' : '' ?>>Percentage Low &rarr; High</option>
          <option value="roll_asc" <?= $sort === 'roll_asc' ? 'selected' : '' ?>>Roll No A &rarr; Z</option>
          <option value="name_asc" <?= $sort === 'name_asc' ? 'selected' : '' ?>>Name A &rarr; Z</option>
        </select>
      </div>
    </div>
  </form>

  <!-- Batch-wise Result Summary -->
  <?php if ($batchSummaries): ?>
    <div class="card overflow-hidden mb-4">
      <div class="card-header fw-bold"><i class="bi bi-pc-display text-maroon me-1"></i> Batch-Wise Result Summary</div>
      <div class="table-responsive">
        <table class="table table-sm align-middle mb-0">
          <thead><tr><th>Examination</th><th>Batch</th><th class="text-center">Appeared</th><th class="text-center">Passed</th><th class="text-center">Failed</th><th class="text-center">Pass %</th><th class="text-center">Avg %</th></tr></thead>
          <tbody>
            <?php foreach ($batchSummaries as $bs):
              $passRate = $bs['appeared'] > 0 ? round($bs['passed_cnt'] * 100 / $bs['appeared'], 1) : 0;
            ?>
              <tr>
                <td class="small fw-semibold"><?= e($bs['exam_name']) ?></td>
                <td class="small"><?= e($bs['batch_name']) ?></td>
                <td class="text-center tabular-nums small"><?= (int) $bs['appeared'] ?></td>
                <td class="text-center tabular-nums small text-success fw-semibold"><?= (int) $bs['passed_cnt'] ?></td>
                <td class="text-center tabular-nums small text-danger fw-semibold"><?= (int) $bs['failed_cnt'] ?></td>
                <td class="text-center tabular-nums small"><?= $passRate ?>%</td>
                <td class="text-center tabular-nums small"><?= e((string) $bs['avg_pct']) ?>%</td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>
  <?php endif; ?>

  <!-- Official Results Table (NO timestamps, NO audit markers) -->
  <div class="card overflow-hidden">
    <?php if (!$rows): ?>
      <div class="p-5 text-center text-muted">No official results match the selected filters.</div>
    <?php else: ?>
      <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
          <thead>
            <tr>
              <th>Student Name</th>
              <th>Roll No</th>
              <th>Examination</th>
              <th>Batch</th>
              <th class="text-center">Total Marks</th>
              <th class="text-center">Marks Obtained</th>
              <th class="text-center">Percentage</th>
              <th class="text-center">Passing %</th>
              <th class="text-center">Result</th>
              <th class="text-end">View</th>
            </tr>
          </thead>
          <tbody>
          <?php foreach ($rows as $r):
            $pct = (float) $r['pct'];
            $passPct = (float) $r['passing_percent'];
            $isPass = $pct >= $passPct;
          ?>
            <tr>
              <td class="fw-semibold"><?= e($r['student_name']) ?></td>
              <td class="small tabular-nums"><?= e($r['roll_no'] ?: '—') ?></td>
              <td class="small"><?= e($r['exam_name']) ?></td>
              <td class="small text-muted"><?= e($r['batch_name'] ?: 'Unassigned') ?></td>
              <td class="text-center tabular-nums"><?= (int) $r['total_marks'] == (float) $r['total_marks'] ? (int) $r['total_marks'] : e(format_score($r['total_marks'])) ?></td>
              <td class="text-center tabular-nums fw-bold"><?= e(format_score($r['score'])) ?></td>
              <td class="text-center tabular-nums"><?= number_format($pct, 2) ?>%</td>
              <td class="text-center tabular-nums text-muted"><?= number_format($passPct, 0) ?>%</td>
              <td class="text-center"><span class="badge bg-<?= $isPass ? 'success' : 'danger' ?>"><?= $isPass ? 'PASS' : 'FAIL' ?></span></td>
              <td class="text-end"><a class="btn btn-sm btn-outline-primary" href="<?= e(base_url('result.php?id=' . (int) $r['id'])) ?>">View</a></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>

      <?php if ($totalPages > 1): ?>
        <div class="p-3 border-top d-flex justify-content-between align-items-center small">
          <span class="text-muted">Showing page <?= $page ?> of <?= $totalPages ?> (<?= $totalRows ?> total results)</span>
          <div class="btn-group btn-group-sm">
            <?php for ($p = 1; $p <= $totalPages; $p++):
              $qp = $_GET;
              $qp['page'] = $p;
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
