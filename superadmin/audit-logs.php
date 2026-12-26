<?php
/**
 * Super Admin — Audit Logs, Failed Logins, Interruption Monitoring & Import History.
 */
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

$sa = require_super_admin();
$pdo = db();
$tab = (string) ($_GET['tab'] ?? 'audit');

$auditRows = db_has_table('audit_logs')
    ? $pdo->query('SELECT al.*, u.name AS actor_name FROM audit_logs al LEFT JOIN users u ON u.id = al.actor_id ORDER BY al.created_at DESC LIMIT 200')->fetchAll()
    : [];

$loginRows = db_has_table('login_attempts')
    ? $pdo->query('SELECT * FROM login_attempts ORDER BY created_at DESC LIMIT 150')->fetchAll()
    : [];

$interruptRows = db_has_table('exam_interruptions')
    ? $pdo->query('SELECT ei.*, u.name AS student_name, q.title AS qtitle FROM exam_interruptions ei JOIN users u ON u.id = ei.user_id JOIN quizzes q ON q.id = ei.quiz_id ORDER BY ei.created_at DESC LIMIT 150')->fetchAll()
    : [];

$importRows = db_has_table('import_batches')
    ? $pdo->query('SELECT ib.*, u.name AS actor_name, q.title AS qtitle FROM import_batches ib LEFT JOIN users u ON u.id = ib.uploaded_by JOIN quizzes q ON q.id = ib.quiz_id ORDER BY ib.created_at DESC LIMIT 50')->fetchAll()
    : [];

$isSuperAdminView = true;
$pageTitle = 'Super Admin · Audit & Security';
include __DIR__ . '/../includes/header.php';
$saActive = 'audit';
include __DIR__ . '/_nav.php';
?>
<div class="container">
  <div class="page-header">
    <div>
      <div class="dypp-eyebrow mb-1">Security Telemetry</div>
      <h2 class="mb-0">Audit Logs &amp; Security Events</h2>
    </div>
    <div class="btn-group">
      <?php foreach (['audit' => 'Audit Log', 'logins' => 'Login Events', 'interrupts' => 'Interruptions', 'imports' => 'CSV Imports'] as $tk => $tl): ?>
        <a href="<?= e(base_url('superadmin/audit-logs.php?tab=' . $tk)) ?>" class="btn btn-sm <?= $tab === $tk ? 'btn-charcoal' : 'btn-outline-secondary' ?>"><?= $tl ?></a>
      <?php endforeach; ?>
    </div>
  </div>

  <div class="card overflow-hidden">
    <?php if ($tab === 'audit'): ?>
      <div class="table-responsive">
        <table class="table table-sm align-middle">
          <thead><tr><th>Timestamp</th><th>Actor</th><th>Action</th><th>Entity</th><th>Reason</th><th>IP</th></tr></thead>
          <tbody>
            <?php if (!$auditRows): ?><tr><td colspan="6" class="text-center text-muted py-4">No audit logs yet.</td></tr><?php endif; ?>
            <?php foreach ($auditRows as $r): ?>
              <tr>
                <td class="small text-muted tabular-nums"><?= e(date('d M Y, H:i:s', strtotime($r['created_at']))) ?></td>
                <td class="small"><?= e($r['actor_name'] ?: $r['actor_role']) ?></td>
                <td><code class="small"><?= e($r['action']) ?></code></td>
                <td class="small"><?= e($r['entity_type']) ?><?= $r['entity_id'] ? ' #' . (int) $r['entity_id'] : '' ?></td>
                <td class="small"><?= e($r['reason'] ?: '—') ?></td>
                <td class="small text-muted tabular-nums"><?= e($r['ip_address'] ?: '—') ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php elseif ($tab === 'logins'): ?>
      <div class="table-responsive">
        <table class="table table-sm align-middle">
          <thead><tr><th>Timestamp</th><th>Portal</th><th>Email</th><th>Status</th><th>IP Address</th></tr></thead>
          <tbody>
            <?php if (!$loginRows): ?><tr><td colspan="5" class="text-center text-muted py-4">No login events recorded.</td></tr><?php endif; ?>
            <?php foreach ($loginRows as $r): ?>
              <tr>
                <td class="small text-muted tabular-nums"><?= e(date('d M Y, H:i:s', strtotime($r['created_at']))) ?></td>
                <td class="small"><?= e($r['portal']) ?></td>
                <td class="small"><?= e($r['email']) ?></td>
                <td><span class="badge bg-<?= $r['succeeded'] ? 'success' : 'danger' ?>"><?= $r['succeeded'] ? 'Success' : 'Failed' ?></span></td>
                <td class="small text-muted tabular-nums"><?= e($r['ip_address']) ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php elseif ($tab === 'interrupts'): ?>
      <div class="table-responsive">
        <table class="table table-sm align-middle">
          <thead><tr><th>Timestamp</th><th>Student</th><th>Examination</th><th>Event</th><th>Details</th><th>Attempt</th></tr></thead>
          <tbody>
            <?php if (!$interruptRows): ?><tr><td colspan="6" class="text-center text-muted py-4">No examination interruptions recorded.</td></tr><?php endif; ?>
            <?php foreach ($interruptRows as $r): ?>
              <tr>
                <td class="small text-muted tabular-nums"><?= e(date('d M Y, H:i:s', strtotime($r['created_at']))) ?></td>
                <td class="small fw-semibold"><?= e($r['student_name']) ?></td>
                <td class="small"><?= e($r['qtitle']) ?></td>
                <td><span class="badge text-bg-warning"><?= e($r['event_type']) ?></span></td>
                <td class="small"><?= e($r['details'] ?: '—') ?></td>
                <td class="small"><a href="<?= e(base_url('result.php?id=' . (int) $r['attempt_id'])) ?>">#<?= (int) $r['attempt_id'] ?></a></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php else: ?>
      <div class="table-responsive">
        <table class="table table-sm align-middle">
          <thead><tr><th>When</th><th>File</th><th>Examination</th><th>By</th><th>Total</th><th>Inserted</th><th>Dupes</th><th>Failed</th></tr></thead>
          <tbody>
            <?php if (!$importRows): ?><tr><td colspan="8" class="text-center text-muted py-4">No import batches recorded.</td></tr><?php endif; ?>
            <?php foreach ($importRows as $r): ?>
              <tr>
                <td class="small text-muted tabular-nums"><?= e(date('d M Y, H:i', strtotime($r['created_at']))) ?></td>
                <td class="small fw-semibold"><?= e($r['filename']) ?></td>
                <td class="small"><?= e($r['qtitle']) ?></td>
                <td class="small"><?= e($r['actor_name'] ?: '—') ?></td>
                <td class="small tabular-nums"><?= (int) $r['total_rows'] ?></td>
                <td class="small tabular-nums text-success fw-bold"><?= (int) $r['inserted_rows'] ?></td>
                <td class="small tabular-nums"><?= (int) $r['duplicate_rows'] ?></td>
                <td class="small tabular-nums"><?= (int) $r['failed_rows'] ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </div>
</div>
<?php include __DIR__ . '/../includes/footer.php'; ?>
