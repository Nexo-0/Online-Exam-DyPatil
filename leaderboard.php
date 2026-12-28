<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';

$me = require_login();
if ($me['role'] === 'student') {
    redirect('dashboard.php');
}
$pdo = db();

$statusCond = db_has_column('attempts', 'status') ? " AND a.status <> 'in_progress'" : '';
$rows = $pdo->query("
    SELECT u.id, u.name, u.college,
           SUM(a.score) AS total_score,
           SUM(a.total_marks) AS total_marks,
           COUNT(*) AS attempts,
           MAX(a.submitted_at) AS last_attempt
    FROM attempts a
    JOIN users u ON u.id = a.user_id
    WHERE u.role = 'student' {$statusCond}
    GROUP BY u.id
    ORDER BY total_score DESC, (SUM(a.score) / NULLIF(SUM(a.total_marks), 0)) DESC, attempts ASC
    LIMIT 50
")->fetchAll();

$pageTitle = 'Leaderboard';
$activeNav = 'leaderboard';
include __DIR__ . '/includes/header.php';
?>
<div class="container py-4">
  <div class="page-header">
    <div>
      <div class="dypp-eyebrow mb-1">Academic Standings</div>
      <h2 class="mb-0"><i class="bi bi-trophy-fill me-2" style="color:var(--dypp-gold)"></i>Leaderboard</h2>
      <p class="text-muted small mb-0">Top 50 performers across DY Patil Polytechnic, Ambi examinations.</p>
    </div>
  </div>

  <div class="card overflow-hidden">
    <?php if (!$rows): ?>
      <div class="p-5 text-center text-muted">
        <i class="bi bi-trophy fs-1 opacity-50"></i>
        <p class="mt-2 mb-0">No examination results recorded yet.</p>
      </div>
    <?php else: ?>
      <div class="table-responsive">
        <table class="table table-hover align-middle">
          <thead>
            <tr>
              <th style="width:76px">Rank</th>
              <th>Student</th>
              <th>Institution</th>
              <th class="text-center">Attempts</th>
              <th class="text-center">Accuracy</th>
              <th class="text-end">Total Marks</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($rows as $i => $r):
              $acc = $r['total_marks'] > 0 ? round($r['total_score'] * 100 / $r['total_marks'], 1) : 0;
              $isMe = (int) $r['id'] === (int) $me['id'];
            ?>
              <tr class="<?= $isMe ? 'table-active fw-semibold' : '' ?>">
                <td class="tabular-nums fw-bold">
                  <?php if ($i === 0): ?>
                    <i class="bi bi-trophy-fill" style="color:#C6A15B"></i> 1
                  <?php elseif ($i === 1): ?>
                    <i class="bi bi-award-fill text-secondary"></i> 2
                  <?php elseif ($i === 2): ?>
                    <i class="bi bi-award-fill" style="color:#9A623A"></i> 3
                  <?php else: ?>
                    <?= $i + 1 ?>
                  <?php endif; ?>
                </td>
                <td>
                  <?= e($r['name']) ?>
                  <?php if ($isMe): ?><span class="dypp-tag ms-1">You</span><?php endif; ?>
                </td>
                <td class="small text-muted"><?= e($r['college'] ?: 'DY Patil Polytechnic, Ambi') ?></td>
                <td class="text-center tabular-nums"><?= (int) $r['attempts'] ?></td>
                <td class="text-center"><span class="badge bg-<?= $acc >= 70 ? 'success' : ($acc >= 50 ? 'warning text-dark' : 'danger') ?> tabular-nums"><?= $acc ?>%</span></td>
                <td class="text-end fw-bold tabular-nums"><?= e(format_score($r['total_score'])) ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </div>
</div>
<?php include __DIR__ . '/includes/footer.php'; ?>
