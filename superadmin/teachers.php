<?php
/**
 * Super Admin — Teacher Account Management (create, edit, suspend, restore, safe delete).
 *
 * SECURITY:
 *   - Safe deletion is soft-delete ONLY (`deleted_at`, `is_active=0`, random password,
 *     email released to `original_email`) so login/sessions are immediately revoked
 *     without destroying historical audit logs, created quizzes, or attribution.
 */
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

$sa = require_super_admin();
$pdo = db();
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'create_teacher') {
        $name  = clean_string($_POST['name'] ?? '', 80);
        $email = strtolower(clean_string($_POST['email'] ?? '', 120));
        $dept  = clean_string($_POST['department'] ?? '', 100);
        $pass  = (string) ($_POST['password'] ?? '');

        if (mb_strlen($name) < 2)    $errors[] = 'Full name required.';
        if (!validate_email($email)) $errors[] = 'Valid faculty email required.';
        $errors = array_merge($errors, validate_password_strength($pass, 8));

        if (!$errors) {
            $exists = $pdo->prepare('SELECT id FROM users WHERE email = ? LIMIT 1');
            $exists->execute([$email]);
            if ($exists->fetch()) {
                $errors[] = 'An active account with this email already exists.';
            } else {
                $hash = password_hash($pass, PASSWORD_ALGO);
                $pdo->prepare("INSERT INTO users (name, email, password_hash, role, is_active, college, department) VALUES (?,?,?, 'teacher', 1, ?, ?)")
                    ->execute([$name, $email, $hash, APP_NAME, $dept ?: null]);
                $newId = (int) $pdo->lastInsertId();
                audit_log($sa, 'teacher_account_created', 'user', $newId, null, ['email' => $email, 'department' => $dept]);
                flash('success', 'Teacher Admin account created.');
                redirect('superadmin/teachers.php');
            }
        }
    } elseif ($action === 'edit_teacher') {
        $tid   = (int) ($_POST['id'] ?? 0);
        $name  = clean_string($_POST['name'] ?? '', 80);
        $email = strtolower(clean_string($_POST['email'] ?? '', 120));
        $dept  = clean_string($_POST['department'] ?? '', 100);

        if (mb_strlen($name) < 2)    $errors[] = 'Full name required.';
        if (!validate_email($email)) $errors[] = 'Valid faculty email required.';

        $curSt = $pdo->prepare("SELECT id, name, email, department FROM users WHERE id = ? AND role IN ('teacher','admin') AND deleted_at IS NULL LIMIT 1");
        $curSt->execute([$tid]);
        $cur = $curSt->fetch();

        if (!$cur) {
            $errors[] = 'Teacher account not found or already deleted.';
        } elseif (!$errors) {
            $dup = $pdo->prepare('SELECT id FROM users WHERE email = ? AND id <> ? LIMIT 1');
            $dup->execute([$email, $tid]);
            if ($dup->fetch()) {
                $errors[] = 'Another account already uses this email address.';
            } else {
                $pdo->prepare("UPDATE users SET name = ?, email = ?, department = ? WHERE id = ? AND role IN ('teacher','admin') AND deleted_at IS NULL")
                    ->execute([$name, $email, $dept ?: null, $tid]);
                audit_log($sa, 'teacher_account_edited', 'user', $tid, $cur, ['name' => $name, 'email' => $email, 'department' => $dept]);
                flash('success', 'Teacher details updated.');
                redirect('superadmin/teachers.php');
            }
        }
    } elseif ($action === 'suspend') {
        $tid = (int) ($_POST['id'] ?? 0);
        $reason = clean_string($_POST['reason'] ?? '', 255);
        if ($tid > 0 && $tid !== (int) $sa['id']) {
            $pdo->prepare("UPDATE users SET is_active = 0, suspended_at = NOW(), suspended_reason = ? WHERE id = ? AND role IN ('teacher','admin') AND deleted_at IS NULL")
                ->execute([$reason ?: null, $tid]);
            audit_log($sa, 'teacher_suspended', 'user', $tid, null, ['is_active' => 0], $reason ?: null);
            flash('success', 'Teacher account suspended. Active sessions revoked.');
        }
        redirect('superadmin/teachers.php');
    } elseif ($action === 'restore') {
        $tid = (int) ($_POST['id'] ?? 0);
        if ($tid > 0 && $tid !== (int) $sa['id']) {
            $pdo->prepare("UPDATE users SET is_active = 1, suspended_at = NULL, suspended_reason = NULL WHERE id = ? AND role IN ('teacher','admin') AND deleted_at IS NULL")
                ->execute([$tid]);
            audit_log($sa, 'teacher_restored', 'user', $tid, null, ['is_active' => 1]);
            flash('success', 'Teacher account restored.');
        }
        redirect('superadmin/teachers.php');
    } elseif ($action === 'delete_teacher') {
        $tid = (int) ($_POST['id'] ?? 0);
        $reason = clean_string($_POST['reason'] ?? '', 255);
        if ($tid > 0 && $tid !== (int) $sa['id']) {
            $curSt = $pdo->prepare("SELECT id, name, email, role FROM users WHERE id = ? AND role IN ('teacher','admin') AND deleted_at IS NULL LIMIT 1");
            $curSt->execute([$tid]);
            $cur = $curSt->fetch();
            if ($cur) {
                $deadHash = password_hash(bin2hex(random_bytes(32)), PASSWORD_ALGO);
                $pdo->prepare("
                    UPDATE users
                    SET is_active = 0,
                        deleted_at = NOW(),
                        deleted_by = ?,
                        original_email = COALESCE(original_email, email),
                        email = NULL,
                        password_hash = ?,
                        suspended_reason = COALESCE(?, suspended_reason)
                    WHERE id = ? AND role IN ('teacher','admin') AND deleted_at IS NULL
                ")->execute([$sa['id'], $deadHash, $reason ?: 'Account deleted by Super Admin', $tid]);
                audit_log($sa, 'teacher_account_deleted', 'user', $tid, ['name' => $cur['name'], 'email' => $cur['email']], ['deleted' => true, 'email_released' => true], $reason ?: null);
                flash('success', "Teacher account '{$cur['name']}' deleted safely. Login access revoked and email released; historical audit records preserved.");
            }
        }
        redirect('superadmin/teachers.php');
    }
}

$activeTeachers = $pdo->query("SELECT * FROM users WHERE role IN ('teacher','admin') AND deleted_at IS NULL ORDER BY created_at DESC")->fetchAll();
$deletedTeachers = $pdo->query("SELECT id, name, original_email, department, role, deleted_at, suspended_reason FROM users WHERE role IN ('teacher','admin') AND deleted_at IS NOT NULL ORDER BY deleted_at DESC")->fetchAll();

$isSuperAdminView = true;
$pageTitle = 'Super Admin · Teacher Accounts';
include __DIR__ . '/../includes/header.php';
$saActive = 'teachers';
include __DIR__ . '/_nav.php';
?>
<div class="container">
  <div class="page-header">
    <div>
      <div class="dypp-eyebrow mb-1">Access Control</div>
      <h2 class="mb-0">Teacher Admin Accounts</h2>
      <p class="text-muted small mb-0">Create, edit, suspend, restore, or safely delete faculty accounts without destroying audit history.</p>
    </div>
  </div>

  <?php foreach ($errors as $err): ?>
    <div class="alert alert-danger py-2 small"><?= e($err) ?></div>
  <?php endforeach; ?>

  <div class="card p-4 mb-4">
    <h5 class="fw-bold mb-3">Create Teacher Admin Account</h5>
    <form method="post" class="row g-3 align-items-end">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="create_teacher">
      <div class="col-md-3">
        <label class="form-label">Faculty Name *</label>
        <input class="form-control" name="name" required>
      </div>
      <div class="col-md-3">
        <label class="form-label">Email *</label>
        <input type="email" class="form-control" name="email" required>
      </div>
      <div class="col-md-2">
        <label class="form-label">Department</label>
        <input class="form-control" name="department" placeholder="e.g. CO / IT">
      </div>
      <div class="col-md-2">
        <label class="form-label">Temp Password *</label>
        <input type="password" class="form-control" name="password" required minlength="8">
      </div>
      <div class="col-md-2">
        <button type="submit" class="btn btn-primary w-100"><i class="bi bi-person-plus me-1"></i> Create</button>
      </div>
    </form>
  </div>

  <div class="card overflow-hidden mb-4">
    <div class="table-responsive">
      <table class="table table-hover align-middle mb-0">
        <thead><tr><th>Name</th><th>Email</th><th>Department</th><th>Role</th><th>Status</th><th>Last Login</th><th class="text-end">Actions</th></tr></thead>
        <tbody>
          <?php if (!$activeTeachers): ?>
            <tr><td colspan="7" class="text-center text-muted py-4">No active teacher accounts.</td></tr>
          <?php endif; ?>
          <?php foreach ($activeTeachers as $t): ?>
            <tr>
              <td class="fw-semibold"><?= e($t['name']) ?></td>
              <td class="small"><?= e($t['email']) ?></td>
              <td class="small"><?= e($t['department'] ?: '—') ?></td>
              <td><span class="dypp-tag"><?= e(role_label($t['role'])) ?></span></td>
              <td>
                <span class="badge bg-<?= $t['is_active'] ? 'success' : 'secondary' ?>"><?= $t['is_active'] ? 'Active' : 'Suspended' ?></span>
                <?php if (!$t['is_active'] && !empty($t['suspended_reason'])): ?>
                  <div class="small text-muted"><?= e($t['suspended_reason']) ?></div>
                <?php endif; ?>
              </td>
              <td class="small text-muted tabular-nums"><?= !empty($t['last_login_at']) ? e(date('d M Y, H:i', strtotime($t['last_login_at']))) : '—' ?></td>
              <td class="text-end text-nowrap">
                <button type="button" class="btn btn-sm btn-outline-primary edit-teacher-btn"
                  data-id="<?= (int) $t['id'] ?>"
                  data-name="<?= e($t['name']) ?>"
                  data-email="<?= e($t['email']) ?>"
                  data-dept="<?= e($t['department'] ?? '') ?>"
                  title="Edit"><i class="bi bi-pencil"></i></button>

                <?php if ($t['is_active']): ?>
                  <form method="post" class="d-inline" data-confirm-submit="Suspend <?= e($t['name']) ?>? Their active login session will be revoked immediately.">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="suspend">
                    <input type="hidden" name="id" value="<?= (int) $t['id'] ?>">
                    <button type="submit" class="btn btn-sm btn-outline-warning" title="Suspend">Suspend</button>
                  </form>
                <?php else: ?>
                  <form method="post" class="d-inline" data-confirm-submit="Restore login access for <?= e($t['name']) ?>?">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="restore">
                    <input type="hidden" name="id" value="<?= (int) $t['id'] ?>">
                    <button type="submit" class="btn btn-sm btn-outline-success" title="Restore">Restore</button>
                  </form>
                <?php endif; ?>

                <form method="post" class="d-inline" data-confirm-submit="SAFELY DELETE teacher account '<?= e($t['name']) ?>'? Access will be permanently revoked and email released, while ALL historical audit records remain intact.">
                  <?= csrf_field() ?>
                  <input type="hidden" name="action" value="delete_teacher">
                  <input type="hidden" name="id" value="<?= (int) $t['id'] ?>">
                  <button type="submit" class="btn btn-sm btn-outline-danger" title="Safe Delete"><i class="bi bi-trash"></i></button>
                </form>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>

  <?php if ($deletedTeachers): ?>
    <div class="card overflow-hidden">
      <div class="card-header fw-bold small text-muted">Deleted / Revoked Accounts (Historical Audit Preserved)</div>
      <div class="table-responsive">
        <table class="table table-sm align-middle mb-0">
          <thead><tr><th>Name</th><th>Released Email</th><th>Department</th><th>Deleted At</th><th>Note</th></tr></thead>
          <tbody>
            <?php foreach ($deletedTeachers as $dt): ?>
              <tr class="text-muted">
                <td><?= e($dt['name']) ?></td>
                <td class="small"><?= e($dt['original_email'] ?: '—') ?></td>
                <td class="small"><?= e($dt['department'] ?: '—') ?></td>
                <td class="small tabular-nums"><?= e(date('d M Y, H:i', strtotime($dt['deleted_at']))) ?></td>
                <td class="small"><?= e($dt['suspended_reason'] ?: '—') ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>
  <?php endif; ?>
</div>

<!-- Edit Teacher Modal -->
<div class="modal fade" id="editTeacherModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered">
    <form method="post" class="modal-content">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="edit_teacher">
      <input type="hidden" name="id" id="etId">
      <div class="modal-header"><h5 class="modal-title fw-bold">Edit Teacher Account</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
      <div class="modal-body vstack gap-3">
        <div><label class="form-label">Faculty Name *</label><input class="form-control" name="name" id="etName" required></div>
        <div><label class="form-label">Email *</label><input type="email" class="form-control" name="email" id="etEmail" required></div>
        <div><label class="form-label">Department</label><input class="form-control" name="department" id="etDept"></div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
        <button type="submit" class="btn btn-primary">Save Changes</button>
      </div>
    </form>
  </div>
</div>

<script>
window.addEventListener('DOMContentLoaded', () => {
  const modalEl = document.getElementById('editTeacherModal');
  if (!modalEl) return;
  document.querySelectorAll('.edit-teacher-btn').forEach(btn => {
    btn.addEventListener('click', () => {
      document.getElementById('etId').value = btn.dataset.id;
      document.getElementById('etName').value = btn.dataset.name;
      document.getElementById('etEmail').value = btn.dataset.email;
      document.getElementById('etDept').value = btn.dataset.dept;
      if (window.bootstrap && window.bootstrap.Modal) {
        window.bootstrap.Modal.getOrCreateInstance(modalEl).show();
      }
    });
  });
});
</script>
<?php include __DIR__ . '/../includes/footer.php'; ?>
