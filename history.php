<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';

$me = require_login();
if ($me['role'] === 'student') {
    redirect('dashboard.php');
}
$pdo = db();

$statusCond = db_has_column('attempts', 'status') ? " AND a.status <> 'in_progress'" : '';
$stmt = $pdo->prepare("
    SELECT a.*, q.title AS quiz_title, q.tag AS quiz_tag, q.passing_percent
    FROM attempts a
    JOIN quizzes q ON q.id = a.quiz_id
    WHERE a.user_id = ? {$statusCond}
    ORDER BY a.submitted_at DESC
");
$stmt->execute([$me['id']]);
$rows = $stmt->fetchAll();

$agg = $pdo->prepare("
    SELECT COALESCE(q.tag, 'General') AS tag,
           ROUND(AVG(CASE WHEN a.total_marks > 0 THEN a.score * 100 / a.total_marks END), 1) AS avg_pct,
           COUNT(*) AS attempts
    FROM attempts a
    JOIN quizzes q ON q.id = a.quiz_id
    WHERE a.user_id = ? {$statusCond}
    GROUP BY q.tag
    ORDER BY avg_pct DESC
");
$agg->execute([$me['id']]);
$byTag = $agg->fetchAll();

$pageTitle = 'Examination History';
$activeNav = 'history';
include __DIR__ . '/includes/header.php';
?>
<div class="container py-4">
  <div class="page-header">
    <div>
      <div class="dypp-eyebrow mb-1">Academic Record</div>
      <h2 class="mb-0">My Examination History</h2>
      <p class="text-muted small mb-0"><?= count($rows) ?> submitted attempt(s) on record.</p>
    </div>
    <a href="<?= e(base_url('exams.php')) ?>" class="btn btn-primary"><i class="bi bi-journal-text me-1"></i> Take Another Exam</a>
  </div>

  <?php if ($byTag): ?>
    <div class="card p-4 mb-4">
      <h5 class="fw-bold mb-3"><i class="bi bi-bullseye text-maroon me-1"></i> Average Accuracy by Subject</h5>
      <canvas id="tagChart" height="90"></canvas>
      <script>
        window.addEventListener('DOMContentLoaded', () => {
          new Chart(document.getElementById('tagChart'), {
            type: 'bar',
            data: {
              labels: <?= json_encode(array_column($byTag, 'tag')) ?>,
              datasets: [{
                label: 'Average %',
                data: <?= json_encode(array_map(fn($r) => (float) $r['avg_pct'], $byTag)) ?>,
                backgroundColor: '#8B1020',
                borderRadius: 6,
                maxBarThickness: 56,
              }]
            },
            options: {
              plugins: { legend: { display: false } },
              scales: { y: { beginAtZero: true, max: 100, ticks: { callback: v => v + '%' } } }
            }
          });
        });
      </script>
    </div>
  <?php endif; ?>

  <div class="card overflow-hidden">
    <?php if (!$rows): ?>
      <div class="p-5 text-center text-muted">
        <i class="bi bi-clock-history fs-1 opacity-50"></i>
        <p class="mt-2 mb-3">No examination attempts recorded yet.</p>
        <a href="<?= e(base_url('exams.php')) ?>" class="btn btn-outline-primary btn-sm">Browse Examinations</a>
      </div>
    <?php else: ?>
      <div class="table-responsive">
        <table class="table table-hover align-middle">
          <thead>
            <tr>
              <th>Submitted</th>
              <th>Examination</th>
              <th>Subject</th>
              <th class="text-center">Score</th>
              <th class="text-center">Result</th>
              <th class="text-center">Time</th>
              <th class="text-end">Report</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($rows as $r):
              $pct = $r['total_marks'] > 0 ? round($r['score'] * 100 / $r['total_marks'], 1) : 0;
              $passed = $pct >= (float) $r['passing_percent'];
            ?>
              <tr>
                <td class="small text-muted tabular-nums"><?= e(date('d M Y, H:i', strtotime($r['submitted_at']))) ?></td>
                <td>
                  <span class="fw-semibold"><?= e($r['quiz_title']) ?></span>
                  <?php if (!empty($r['has_admin_correction'])): ?>
                    <span class="badge text-bg-warning ms-1">Corrected</span>
                  <?php endif; ?>
                </td>
                <td><span class="dypp-tag"><?= e($r['quiz_tag'] ?: 'General') ?></span></td>
                <td class="text-center tabular-nums"><?= e(format_score($r['score'])) ?>/<?= e(format_score($r['total_marks'])) ?></td>
                <td class="text-center"><span class="badge bg-<?= $passed ? 'success' : 'danger' ?> tabular-nums"><?= $pct ?>%</span></td>
                <td class="text-center small text-muted tabular-nums"><?= e(format_duration_seconds((int) $r['time_taken_sec'])) ?></td>
                <td class="text-end">
                  <a href="<?= e(base_url('result.php?id=' . (int) $r['id'])) ?>" class="btn btn-sm btn-outline-primary">View Result</a>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </div>
</div>
<?php include __DIR__ . '/includes/footer.php'; ?>
