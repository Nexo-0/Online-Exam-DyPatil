<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

$admin = require_teacher();
$pdo   = db();

$statusCond = db_has_column('attempts', 'status') ? " AND a.status <> 'in_progress' AND a.attempt_type = 'OFFICIAL'" : '';

$byQuiz = $pdo->query("
    SELECT q.title, q.tag,
           COUNT(a.id) AS attempts,
           ROUND(AVG(CASE WHEN a.total_marks > 0 THEN a.score * 100 / a.total_marks END), 1) AS avg_pct,
           ROUND(AVG(a.time_taken_sec)) AS avg_time
    FROM quizzes q LEFT JOIN attempts a ON a.quiz_id = q.id {$statusCond}
    GROUP BY q.id ORDER BY attempts DESC, avg_pct DESC
")->fetchAll();

$byDay = $pdo->query("
    SELECT DATE(a.submitted_at) AS d, COUNT(*) AS c
    FROM attempts a WHERE a.submitted_at >= (NOW() - INTERVAL 30 DAY) {$statusCond}
    GROUP BY DATE(a.submitted_at) ORDER BY d
")->fetchAll();

$byTag = $pdo->query("
    SELECT COALESCE(q.tag, 'General') AS tag,
           ROUND(AVG(CASE WHEN a.total_marks > 0 THEN a.score * 100 / a.total_marks END), 1) AS avg_pct,
           COUNT(a.id) AS attempts
    FROM attempts a JOIN quizzes q ON q.id = a.quiz_id
    WHERE 1=1 {$statusCond}
    GROUP BY q.tag ORDER BY attempts DESC
")->fetchAll();

$pageTitle = 'Teacher Admin · Analytics';
$loadChartJs = true;
include __DIR__ . '/../includes/header.php';
$adminActive = 'analytics';
include __DIR__ . '/_nav.php';
?>
<div class="container">
  <div class="page-header">
    <div>
      <h3 class="mb-0">Performance Analytics &amp; Reports</h3>
      <p class="text-muted small mb-0">Aggregated examination metrics for DY Patil Polytechnic, Ambi.</p>
    </div>
    <a class="btn btn-outline-primary" href="<?= e(base_url('export.php?type=attempts_csv')) ?>"><i class="bi bi-download me-1"></i> Export All CSV</a>
  </div>

  <div class="row g-4 mb-4">
    <div class="col-lg-7">
      <div class="card p-4 h-100">
        <h5 class="fw-bold mb-3"><i class="bi bi-calendar3 text-maroon me-1"></i> Attempts (Last 30 Days)</h5>
        <?php if (!$byDay): ?>
          <p class="text-muted small py-4 text-center mb-0">No activity recorded in the last 30 days.</p>
        <?php else: ?>
          <canvas id="dayChart" height="125"></canvas>
          <script>
            window.addEventListener('DOMContentLoaded', () => {
              new Chart(document.getElementById('dayChart'), {
                type: 'line',
                data: {
                  labels: <?= json_encode(array_map(fn($r) => date('d M', strtotime($r['d'])), $byDay)) ?>,
                  datasets: [{
                    label: 'Attempts',
                    data: <?= json_encode(array_map(fn($r) => (int) $r['c'], $byDay)) ?>,
                    borderColor: '#8B1020',
                    backgroundColor: 'rgba(139, 16, 32, 0.1)',
                    fill: true,
                    tension: 0.3,
                    pointBackgroundColor: '#8B1020',
                  }]
                },
                options: { plugins: { legend: { display: false } }, scales: { y: { beginAtZero: true, ticks: { precision: 0 } } } }
              });
            });
          </script>
        <?php endif; ?>
      </div>
    </div>

    <div class="col-lg-5">
      <div class="card p-4 h-100">
        <h5 class="fw-bold mb-3"><i class="bi bi-tags text-maroon me-1"></i> Average Accuracy by Subject</h5>
        <?php if (!$byTag): ?>
          <p class="text-muted small py-4 text-center mb-0">No data yet.</p>
        <?php else: ?>
          <canvas id="tagChart" height="165"></canvas>
          <script>
            window.addEventListener('DOMContentLoaded', () => {
              new Chart(document.getElementById('tagChart'), {
                type: 'doughnut',
                data: {
                  labels: <?= json_encode(array_column($byTag, 'tag')) ?>,
                  datasets: [{
                    data: <?= json_encode(array_map(fn($r) => (float) $r['avg_pct'], $byTag)) ?>,
                    backgroundColor: ['#8B1020', '#C6A15B', '#171717', '#15803D', '#6B7280', '#A6823E', '#4B5563'],
                  }]
                },
                options: { plugins: { legend: { position: 'bottom' } } }
              });
            });
          </script>
        <?php endif; ?>
      </div>
    </div>
  </div>

  <div class="card overflow-hidden">
    <div class="card-header fw-bold"><i class="bi bi-list-ul text-maroon me-1"></i> Per-Examination Summary</div>
    <?php if (!$byQuiz): ?>
      <div class="p-4 text-center text-muted small">No examinations yet.</div>
    <?php else: ?>
      <div class="table-responsive">
        <table class="table table-hover align-middle">
          <thead>
            <tr><th>Examination</th><th>Tag</th><th class="text-center">Attempts</th><th class="text-center">Avg %</th><th class="text-center">Avg Time</th></tr>
          </thead>
          <tbody>
          <?php foreach ($byQuiz as $r): ?>
            <tr>
              <td class="fw-semibold"><?= e($r['title']) ?></td>
              <td><span class="dypp-tag"><?= e($r['tag'] ?: 'General') ?></span></td>
              <td class="text-center tabular-nums"><?= (int) $r['attempts'] ?></td>
              <td class="text-center">
                <?php if ($r['avg_pct'] !== null): ?>
                  <span class="badge bg-<?= $r['avg_pct'] >= 70 ? 'success' : ($r['avg_pct'] >= 50 ? 'warning text-dark' : 'danger') ?> tabular-nums"><?= e((string) $r['avg_pct']) ?>%</span>
                <?php else: ?>
                  <span class="text-muted">—</span>
                <?php endif; ?>
              </td>
              <td class="text-center small text-muted tabular-nums"><?= $r['avg_time'] !== null ? e(format_duration_seconds((int) $r['avg_time'])) : '—' ?></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </div>
</div>
<?php include __DIR__ . '/../includes/footer.php'; ?>
