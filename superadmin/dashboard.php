<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

$sa = require_super_admin();
$pdo = db();

$counts = [
    'students'    => (int) $pdo->query("SELECT COUNT(*) FROM users WHERE role = 'student'")->fetchColumn(),
    'teachers'    => (int) $pdo->query("SELECT COUNT(*) FROM users WHERE role IN ('teacher','admin')")->fetchColumn(),
    'quizzes'     => (int) $pdo->query('SELECT COUNT(*) FROM quizzes')->fetchColumn(),
    'questions'   => (int) $pdo->query('SELECT COUNT(*) FROM questions')->fetchColumn(),
    'attempts'    => (int) $pdo->query('SELECT COUNT(*) FROM attempts')->fetchColumn(),
    'corrections' => db_has_table('answer_corrections') ? (int) $pdo->query('SELECT COUNT(*) FROM answer_corrections')->fetchColumn() : 0,
    'failed_24h'  => db_has_table('login_attempts') ? (int) $pdo->query('SELECT COUNT(*) FROM login_attempts WHERE succeeded = 0 AND created_at >= (NOW() - INTERVAL 1 DAY)')->fetchColumn() : 0,
    'flagged'     => db_has_column('attempts', 'is_flagged') ? (int) $pdo->query('SELECT COUNT(*) FROM attempts WHERE is_flagged = 1')->fetchColumn() : 0,
];

$recentAudit = db_has_table('audit_logs')
    ? $pdo->query('SELECT al.*, u.name AS actor_name FROM audit_logs al LEFT JOIN users u ON u.id = al.actor_id ORDER BY al.created_at DESC LIMIT 12')->fetchAll()
    : [];

$isSuperAdminView = true;
$pageTitle = 'Super Admin · Dashboard';
include __DIR__ . '/../includes/header.php';
$saActive = 'dashboard';
include __DIR__ . '/_nav.php';
?>
<div class="container">
  <div class="page-header">
    <div>
      <div class="dypp-eyebrow mb-1">Privileged Control Center</div>
      <h2 class="mb-0">Super Admin Overview</h2>
      <p class="text-muted small mb-0">
        Signed in as <strong><?= e($sa['name']) ?></strong>
        &middot; MFA:
        <?php if (!empty($sa['mfa_enabled'])): ?>
          <span class="text-success fw-semibold">Enabled</span>
        <?php else: ?>
          <a href="<?= e(base_url('superadmin/mfa.php')) ?>" class="text-danger fw-semibold">Not Enabled — Set Up Now</a>
        <?php endif; ?>
      </p>
    </div>
    <div class="d-flex flex-wrap gap-2">
      <a href="<?= e(base_url('superadmin/corrections.php')) ?>" class="btn btn-primary"><i class="bi bi-pencil-square me-1"></i> Answer Correction</a>
      <a href="<?= e(base_url('superadmin/teachers.php')) ?>" class="btn btn-charcoal"><i class="bi bi-person-plus me-1"></i> Manage Teachers</a>
    </div>
  </div>

  <?php if (empty($sa['mfa_enabled'])): ?>
    <div class="alert alert-warning d-flex justify-content-between align-items-center mb-4">
      <span><i class="bi bi-shield-exclamation me-2"></i><strong>Action Required:</strong> Enable TOTP Two-Factor Authentication to protect Super Admin access.</span>
      <a href="<?= e(base_url('superadmin/mfa.php')) ?>" class="btn btn-sm btn-dark">Enable MFA</a>
    </div>
  <?php endif; ?>

  <div class="row g-3 mb-4">
    <div class="col-6 col-lg-3"><div class="card stat-card"><div class="stat-label">Teacher Accounts</div><div class="stat-value mt-1"><?= $counts['teachers'] ?></div></div></div>
    <div class="col-6 col-lg-3"><div class="card stat-card accent-gold"><div class="stat-label">Audited Corrections</div><div class="stat-value mt-1"><?= $counts['corrections'] ?></div></div></div>
    <div class="col-6 col-lg-3"><div class="card stat-card accent-charcoal"><div class="stat-label">Failed Logins (24h)</div><div class="stat-value mt-1"><?= $counts['failed_24h'] ?></div></div></div>
    <div class="col-6 col-lg-3"><div class="card stat-card accent-success"><div class="stat-label">Flagged Attempts</div><div class="stat-value mt-1"><?= $counts['flagged'] ?></div></div></div>
  </div>

  <div class="row g-4">
    <div class="col-lg-8">
      <div class="card overflow-hidden h-100">
        <div class="card-header d-flex justify-content-between align-items-center">
          <span class="fw-bold"><i class="bi bi-journal-lock text-maroon me-1"></i> Recent Security &amp; Admin Audit Log</span>
          <a href="<?= e(base_url('superadmin/audit-logs.php')) ?>" class="small text-decoration-none">View all &rarr;</a>
        </div>
        <?php if (!$recentAudit): ?>
          <div class="p-4 text-center text-muted small">No audit entries recorded yet.</div>
        <?php else: ?>
          <div class="table-responsive">
            <table class="table table-sm align-middle">
              <thead><tr><th>Time</th><th>Actor</th><th>Action</th><th>Entity</th><th>IP</th></tr></thead>
              <tbody>
                <?php foreach ($recentAudit as $al): ?>
                  <tr>
                    <td class="small text-muted tabular-nums"><?= e(date('d M, H:i', strtotime($al['created_at']))) ?></td>
                    <td class="small"><?= e($al['actor_name'] ?: $al['actor_role']) ?></td>
                    <td><span class="dypp-tag dypp-tag-neutral"><?= e($al['action']) ?></span></td>
                    <td class="small text-muted"><?= e($al['entity_type']) ?><?= $al['entity_id'] ? ' #' . (int) $al['entity_id'] : '' ?></td>
                    <td class="small text-muted tabular-nums"><?= e($al['ip_address'] ?: '—') ?></td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        <?php endif; ?>
      </div>
    </div>

    <div class="col-lg-4">
      <div class="card p-4 h-100">
        <h6 class="fw-bold mb-3"><i class="bi bi-cpu text-maroon me-1"></i> Platform Status</h6>
        <ul class="list-unstyled small vstack gap-2 mb-0">
          <li class="d-flex justify-content-between"><span>Students Registered</span><strong class="tabular-nums"><?= $counts['students'] ?></strong></li>
          <li class="d-flex justify-content-between"><span>Examinations</span><strong class="tabular-nums"><?= $counts['quizzes'] ?></strong></li>
          <li class="d-flex justify-content-between"><span>Total Questions</span><strong class="tabular-nums"><?= $counts['questions'] ?></strong></li>
          <li class="d-flex justify-content-between"><span>Total Attempts</span><strong class="tabular-nums"><?= $counts['attempts'] ?></strong></li>
          <li class="d-flex justify-content-between"><span>Password Algorithm</span><strong><?= defined('PASSWORD_ARGON2ID') ? 'Argon2id' : 'bcrypt' ?></strong></li>
          <li class="d-flex justify-content-between"><span>Debug Mode</span><strong class="text-<?= APP_DEBUG ? 'danger' : 'success' ?>"><?= APP_DEBUG ? 'ON (disable!)' : 'OFF' ?></strong></li>
          <li class="d-flex justify-content-between"><span>HTTPS Enforced</span><strong class="text-<?= APP_FORCE_HTTPS ? 'success' : 'warning' ?>"><?= APP_FORCE_HTTPS ? 'Yes' : 'No (dev)' ?></strong></li>
          <li class="d-flex justify-content-between"><span>Migration Tables</span><strong class="text-<?= db_has_table('answer_corrections') ? 'success' : 'danger' ?>"><?= db_has_table('answer_corrections') ? 'Applied' : 'Pending' ?></strong></li>
        </ul>
      </div>
    </div>
  </div>
</div>
<?php include __DIR__ . '/../includes/footer.php'; ?>
