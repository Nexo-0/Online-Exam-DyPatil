<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

$admin = require_teacher();
$pdo   = db();

$statusCond = db_has_column('attempts', 'status') ? " WHERE status <> 'in_progress' AND attempt_type = 'OFFICIAL'" : '';
$flaggedCount = db_has_column('attempts', 'is_flagged')
    ? (int) $pdo->query("SELECT COUNT(*) FROM attempts WHERE is_flagged = 1 AND attempt_type = 'OFFICIAL'")->fetchColumn()
    : 0;

$counts = [
    'students'  => (int) $pdo->query("SELECT COUNT(*) FROM users WHERE role = 'student'")->fetchColumn(),
    'quizzes'   => (int) $pdo->query('SELECT COUNT(*) FROM quizzes')->fetchColumn(),
    'questions' => (int) $pdo->query('SELECT COUNT(*) FROM questions')->fetchColumn(),
    'attempts'  => (int) $pdo->query("SELECT COUNT(*) FROM attempts {$statusCond}")->fetchColumn(),
    'feedback'  => (int) $pdo->query('SELECT COUNT(*) FROM feedback WHERE is_read = 0')->fetchColumn(),
];

$recent = $pdo->query("
    SELECT a.id, a.score, a.total_marks, a.submitted_at,
           u.name AS uname, u.email AS uemail,
           q.title AS qtitle, q.passing_percent
    FROM attempts a
    JOIN users u ON u.id = a.user_id
    JOIN quizzes q ON q.id = a.quiz_id
    " . (db_has_column('attempts', 'status') ? "WHERE a.status <> 'in_progress' AND a.attempt_type = 'OFFICIAL'" : '') . "
    ORDER BY a.submitted_at DESC LIMIT 8
")->fetchAll();

$series = $pdo->query("
    SELECT DATE(submitted_at) AS d, COUNT(*) AS c
    FROM attempts
    WHERE submitted_at >= (NOW() - INTERVAL 14 DAY)
    " . (db_has_column('attempts', 'status') ? "AND status <> 'in_progress' AND attempt_type = 'OFFICIAL'" : '') . "
    GROUP BY DATE(submitted_at) ORDER BY d
")->fetchAll();

$pageTitle = 'Teacher Admin · Dashboard';
$loadChartJs = !empty($series);
include __DIR__ . '/../includes/header.php';
$adminActive = 'dashboard';
include __DIR__ . '/_nav.php';
?>
<div class="container">
  <div class="page-header">
    <div>
      <div class="dypp-eyebrow mb-1">Teacher Admin Portal</div>
      <h2 class="mb-0">Faculty Dashboard</h2>
      <p class="text-muted small mb-0">Signed in as <?= e($admin['name']) ?> (<?= e(role_label($admin['role'])) ?>).</p>
    </div>
    <div class="d-flex flex-wrap gap-2">
      <a class="btn btn-outline-primary" href="<?= e(base_url('admin/import-questions.php')) ?>"><i class="bi bi-upload me-1"></i> Bulk CSV Import</a>
      <a class="btn btn-primary" href="<?= e(base_url('admin/quizzes.php?action=new')) ?>"><i class="bi bi-plus-lg me-1"></i> New Examination</a>
    </div>
  </div>

  <div class="row g-3 mb-4">
    <?php
    $cards = [
      ['Students',        $counts['students'],  'bi-people',         ''],
      ['Examinations',    $counts['quizzes'],   'bi-journal-text',   'accent-gold'],
      ['Question Bank',   $counts['questions'], 'bi-list-check',     'accent-charcoal'],
      ['Attempts',        $counts['attempts'],  'bi-clipboard-data', 'accent-success'],
    ];
    foreach ($cards as [$label, $value, $icon, $accent]):
    ?>
      <div class="col-6 col-lg-3">
        <div class="card stat-card <?= e($accent) ?>">
          <div class="d-flex justify-content-between align-items-start gap-2">
            <div>
              <div class="stat-label"><?= e($label) ?></div>
              <div class="stat-value mt-1"><?= (int) $value ?></div>
            </div>
            <div class="stat-icon"><i class="bi <?= e($icon) ?>"></i></div>
          </div>
        </div>
      </div>
    <?php endforeach; ?>
  </div>

  <?php if ($flaggedCount > 0 || $counts['feedback'] > 0): ?>
    <div class="row g-3 mb-4">
      <?php if ($flaggedCount > 0): ?>
        <div class="col-md-6">
          <div class="alert integrity-banner d-flex justify-content-between align-items-center mb-0">
            <span><i class="bi bi-flag-fill me-2"></i><strong><?= $flaggedCount ?></strong> attempt(s) flagged for tab/focus interruptions.</span>
            <a href="<?= e(base_url('admin/attempts.php?flagged=1')) ?>" class="btn btn-sm btn-outline-dark">Review</a>
          </div>
        </div>
      <?php endif; ?>
      <?php if ($counts['feedback'] > 0): ?>
        <div class="col-md-6">
          <div class="alert alert-light border d-flex justify-content-between align-items-center mb-0">
            <span><i class="bi bi-chat-square-text text-maroon me-2"></i><strong><?= $counts['feedback'] ?></strong> unread feedback submission(s).</span>
            <a href="<?= e(base_url('admin/feedback.php')) ?>" class="btn btn-sm btn-outline-primary">View</a>
          </div>
        </div>
      <?php endif; ?>
    </div>
  <?php endif; ?>

  <div class="row g-4">
    <div class="col-lg-7">
      <div class="card p-4 h-100">
        <h5 class="fw-bold mb-3"><i class="bi bi-bar-chart text-maroon me-1"></i> Attempts (Last 14 Days)</h5>
        <?php if (!$series): ?>
          <div class="text-center text-muted py-5 small">No examination attempts recorded in the past 14 days.</div>
        <?php else: ?>
          <canvas id="attChart" height="125"></canvas>
          <script>
            window.addEventListener('DOMContentLoaded', () => {
              new Chart(document.getElementById('attChart'), {
                type: 'bar',
                data: {
                  labels: <?= json_encode(array_map(fn($r) => date('d M', strtotime($r['d'])), $series)) ?>,
                  datasets: [{
                    label: 'Attempts',
                    data: <?= json_encode(array_map(fn($r) => (int) $r['c'], $series)) ?>,
                    backgroundColor: '#8B1020',
                    borderRadius: 6,
                    maxBarThickness: 42,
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
        <div class="d-flex justify-content-between align-items-center mb-3">
          <h5 class="fw-bold mb-0"><i class="bi bi-clock-history text-maroon me-1"></i> Recent Attempts</h5>
          <a href="<?= e(base_url('admin/attempts.php')) ?>" class="small text-decoration-none">All &rarr;</a>
        </div>
        <?php if (!$recent): ?>
          <p class="text-muted small mb-0">No submitted attempts yet.</p>
        <?php else: ?>
          <div class="vstack gap-2">
            <?php foreach ($recent as $a):
              $pct = $a['total_marks'] > 0 ? round($a['score'] * 100 / $a['total_marks'], 1) : 0;
              $pass = $pct >= (float) $a['passing_percent'];
            ?>
              <a class="d-flex justify-content-between align-items-center text-decoration-none p-2 px-3 rounded bg-soft" href="<?= e(base_url('result.php?id=' . (int) $a['id'])) ?>">
                <div class="me-2 overflow-hidden">
                  <div class="text-body small fw-semibold text-truncate"><?= e($a['qtitle']) ?></div>
                  <small class="text-muted"><?= e($a['uname']) ?> &middot; <?= e(date('d M, H:i', strtotime($a['submitted_at']))) ?></small>
                </div>
                <span class="badge bg-<?= $pass ? 'success' : 'danger' ?> tabular-nums"><?= $pct ?>%</span>
              </a>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>
      </div>
    </div>
  </div>
</div>
<?php include __DIR__ . '/../includes/footer.php'; ?>
