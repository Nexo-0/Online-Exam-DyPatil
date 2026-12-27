<?php
/**
 * Teacher Admin — Examination Interruption & Incident Review.
 *
 * Strictly scoped to examination monitoring events (tab switch, focus loss, fullscreen exit,
 * reload, offline/online, session termination) for OFFICIAL attempts only.
 * Zero access to Super Admin correction audits, justifications, or HMAC logs.
 */
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

$admin = require_teacher();
$pdo   = db();

$quizId = (int) ($_GET['quiz'] ?? 0);
$eventType = clean_string($_GET['event'] ?? '', 40);
$search = clean_string($_GET['q'] ?? '', 80);

$where = "WHERE a.attempt_type = 'OFFICIAL'";
$args = [];
if ($quizId > 0) { $where .= ' AND ei.quiz_id = ?'; $args[] = $quizId; }
if ($eventType !== '') { $where .= ' AND ei.event_type = ?'; $args[] = $eventType; }
if ($search !== '') {
    $where .= ' AND (u.name LIKE ? OR u.roll_no LIKE ?)';
    $args[] = "%$search%";
    $args[] = "%$search%";
}

$sql = "
    SELECT ei.*, u.name AS student_name, u.roll_no, q.title AS exam_name,
           a.interruption_count, a.is_flagged
    FROM exam_interruptions ei
    JOIN users u ON u.id = ei.user_id
    JOIN quizzes q ON q.id = ei.quiz_id
    JOIN attempts a ON a.id = ei.attempt_id
    {$where}
    ORDER BY ei.created_at DESC
    LIMIT 300
";
$stmt = $pdo->prepare($sql);
$stmt->execute($args);
$events = $stmt->fetchAll();

$quizzes = $pdo->query('SELECT id, title FROM quizzes ORDER BY title')->fetchAll();
$eventTypes = [
    'visibility_hidden' => 'Tab Hidden / Switched',
    'tab_switch'        => 'Tab Switch',
    'window_blur'       => 'Window Lost Focus',
    'window_focus'      => 'Window Regained Focus',
    'fullscreen_exit'   => 'Fullscreen Exit',
    'page_reload'       => 'Page Reloaded',
    'network_offline'   => 'Network Disconnected',
    'network_online'    => 'Network Reconnected',
    'session_terminated'=> 'Session Closed / Left',
];

$pageTitle = 'Teacher Admin · Interruption Incidents';
include __DIR__ . '/../includes/header.php';
$adminActive = 'incidents';
include __DIR__ . '/_nav.php';
?>
<div class="container">
  <div class="page-header">
    <div>
      <div class="dypp-eyebrow mb-1">Examination Monitoring</div>
      <h3 class="mb-0">Interruption Incidents</h3>
      <p class="text-muted small mb-0">Browser-level monitoring events recorded during official examinations. Note: browser monitoring documents interruptions but cannot guarantee prevention of external devices or OS shortcuts.</p>
    </div>
  </div>

  <form class="card p-3 mb-4" method="get">
    <div class="row g-2 align-items-end">
      <div class="col-md-4">
        <label class="form-label small mb-1">Search Student / Roll No</label>
        <input type="search" name="q" class="form-control form-control-sm" value="<?= e($search) ?>" placeholder="Name or roll number…">
      </div>
      <div class="col-md-4">
        <label class="form-label small mb-1">Examination</label>
        <select name="quiz" class="form-select form-select-sm" onchange="this.form.submit()">
          <option value="0">All examinations</option>
          <?php foreach ($quizzes as $qz): ?>
            <option value="<?= (int) $qz['id'] ?>" <?= $quizId === (int) $qz['id'] ? 'selected' : '' ?>><?= e($qz['title']) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="col-md-3">
        <label class="form-label small mb-1">Incident Type</label>
        <select name="event" class="form-select form-select-sm" onchange="this.form.submit()">
          <option value="">All event types</option>
          <?php foreach ($eventTypes as $k => $l): ?>
            <option value="<?= e($k) ?>" <?= $eventType === $k ? 'selected' : '' ?>><?= e($l) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="col-md-1">
        <button type="submit" class="btn btn-primary btn-sm w-100"><i class="bi bi-search"></i></button>
      </div>
    </div>
  </form>

  <div class="card overflow-hidden">
    <?php if (!$events): ?>
      <div class="p-5 text-center text-muted">No examination interruption incidents recorded yet.</div>
    <?php else: ?>
      <div class="table-responsive">
        <table class="table table-sm table-hover align-middle mb-0">
          <thead>
            <tr>
              <th>Timestamp</th>
              <th>Student</th>
              <th>Roll No</th>
              <th>Examination</th>
              <th class="text-center">Attempt</th>
              <th>Incident Type</th>
              <th>Details</th>
              <th class="text-center">Total Incidents</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($events as $ev):
              $isInfo = in_array($ev['event_type'], ['window_focus', 'network_online', 'network_offline', 'session_resumed'], true);
              $isCounted = !isset($ev['counts_as_violation']) || (int) $ev['counts_as_violation'] === 1;
              $badgeClass = $isInfo ? 'info text-dark' : ($isCounted ? 'warning text-dark' : 'secondary');
            ?>
              <tr>
                <td class="small text-muted tabular-nums"><?= e(date('d M Y, H:i:s', strtotime($ev['created_at']))) ?></td>
                <td class="small fw-semibold"><?= e($ev['student_name']) ?></td>
                <td class="small tabular-nums"><?= e($ev['roll_no'] ?: '—') ?></td>
                <td class="small"><?= e($ev['exam_name']) ?></td>
                <td class="text-center small"><a href="<?= e(base_url('result.php?id=' . (int) $ev['attempt_id'])) ?>">#<?= (int) $ev['attempt_id'] ?></a></td>
                <td>
                  <span class="badge bg-<?= $badgeClass ?>"><?= e($eventTypes[$ev['event_type']] ?? $ev['event_type']) ?></span>
                  <?php if (!$isInfo && !$isCounted): ?><span class="small text-muted ms-1">(deduped)</span><?php endif; ?>
                </td>
                <td class="small text-muted"><?= e($ev['details'] ?: '—') ?></td>
                <td class="text-center tabular-nums">
                  <span class="badge bg-<?= !empty($ev['is_flagged']) ? 'danger' : 'secondary' ?>"><?= (int) $ev['interruption_count'] ?></span>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </div>
</div>
<?php include __DIR__ . '/../includes/footer.php'; ?>
