<?php
/**
 * Teacher Admin — Student Management, Registration Window Toggle,
 * Individual Creation, CSV Bulk Import, Edit, Suspend/Restore, Safe Delete
 * & Roll Number Release for legitimate account replacement.
 *
 * SECURITY:
 *   - NEVER exposes password hashes or plaintext passwords in UI or exports.
 *   - Safe deletion is soft-delete ONLY (`deleted_at`, `is_active=0`, random hash,
 *     `roll_no` released into `original_roll_no`) so historical attempts, scores,
 *     answers, and audit records are NEVER cascade-deleted!
 */
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

$admin = require_teacher();
$pdo   = db();
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'registration_settings') {
        $open = isset($_POST['registration_open']) ? '1' : '0';
        $closes = clean_string($_POST['registration_closes_at'] ?? '', 30);
        set_setting('registration_open', $open, (int) $admin['id']);
        set_setting('registration_closes_at', $closes, (int) $admin['id']);
        audit_log($admin, 'registration_window_updated', 'settings', null, null, ['open' => $open, 'closes_at' => $closes]);
        flash('success', 'Student registration window updated.');
        redirect('admin/users.php');
    }

    if ($action === 'create_student') {
        $name = clean_string($_POST['name'] ?? '', 80);
        $roll = normalize_roll_no($_POST['roll_no'] ?? '');
        $pass = (string) ($_POST['password'] ?? '');

        if (mb_strlen($name) < 2) $errors[] = 'Full name is required.';
        if (!preg_match('/^[A-Z0-9][A-Z0-9\-_]{1,29}$/', $roll)) $errors[] = 'Invalid roll number format.';
        $errors = array_merge($errors, validate_password_strength($pass, 8));

        if (!$errors) {
            $dup = $pdo->prepare('SELECT id FROM users WHERE roll_no = ? LIMIT 1');
            $dup->execute([$roll]);
            if ($dup->fetch()) {
                $errors[] = "Roll number {$roll} is already assigned to an active account.";
            } else {
                $hash = password_hash($pass, PASSWORD_ALGO);
                $pdo->prepare("INSERT INTO users (name, roll_no, email, password_hash, role, is_active, college, department, year_semester, registration_source, must_change_password)
                               VALUES (?, ?, NULL, ?, 'student', 1, ?, ?, ?, 'admin', 1)")
                    ->execute([$name, $roll, $hash, APP_NAME, APP_DEPARTMENT, APP_ACADEMIC_YEAR]);
                audit_log($admin, 'student_created_by_teacher', 'user', (int) $pdo->lastInsertId(), null, ['roll_no' => $roll]);
                flash('success', "Student account created for {$roll}.");
                redirect('admin/users.php');
            }
        }
    }

    if ($action === 'edit_student') {
        $id   = (int) ($_POST['id'] ?? 0);
        $name = clean_string($_POST['name'] ?? '', 80);
        $roll = normalize_roll_no($_POST['roll_no'] ?? '');
        $dept = clean_string($_POST['department'] ?? '', 100);

        $curSt = $pdo->prepare("SELECT id, name, roll_no, department FROM users WHERE id = ? AND role = 'student' AND is_test_account = 0 AND deleted_at IS NULL LIMIT 1");
        $curSt->execute([$id]);
        $cur = $curSt->fetch();

        if (!$cur) {
            $errors[] = 'Student account not found or already deleted.';
        } elseif (mb_strlen($name) < 2) {
            $errors[] = 'Full name is required.';
        } elseif ($roll !== '' && !preg_match('/^[A-Z0-9][A-Z0-9\-_]{1,29}$/', $roll)) {
            $errors[] = 'Invalid roll number format.';
        } else {
            $rollVal = $roll !== '' ? $roll : null;
            if ($rollVal !== null) {
                $dup = $pdo->prepare('SELECT id FROM users WHERE roll_no = ? AND id <> ? LIMIT 1');
                $dup->execute([$rollVal, $id]);
                if ($dup->fetch()) {
                    $errors[] = "Roll number {$rollVal} is already assigned to another active student.";
                }
            }
            if (!$errors) {
                $pdo->prepare("UPDATE users SET name = ?, roll_no = ?, department = ? WHERE id = ? AND role = 'student' AND is_test_account = 0 AND deleted_at IS NULL")
                    ->execute([$name, $rollVal, $dept ?: null, $id]);
                audit_log($admin, 'student_edited_by_teacher', 'user', $id, $cur, ['name' => $name, 'roll_no' => $rollVal, 'department' => $dept]);
                flash('success', 'Student details updated.');
                redirect('admin/users.php');
            }
        }
    }

    if ($action === 'import_students_csv') {
        if (empty($_FILES['student_csv']) || $_FILES['student_csv']['error'] !== UPLOAD_ERR_OK) {
            $errors[] = 'Please upload a valid CSV file (columns: name,roll_no,password).';
        } else {
            $ext = strtolower(pathinfo((string) $_FILES['student_csv']['name'], PATHINFO_EXTENSION));
            if ($ext !== 'csv') {
                $errors[] = 'Only .csv files are permitted.';
            } else {
                $fp = fopen((string) $_FILES['student_csv']['tmp_name'], 'r');
                $hdr = $fp ? fgetcsv($fp) : false;
                $hdr = $hdr ? array_map(fn($h) => strtolower(trim((string) preg_replace('/^\xEF\xBB\xBF/', '', $h))), $hdr) : [];
                if (!in_array('name', $hdr, true) || !in_array('roll_no', $hdr, true) || !in_array('password', $hdr, true)) {
                    $errors[] = 'CSV must contain headers: name, roll_no, password.';
                } else {
                    $idx = array_flip($hdr);
                    $added = 0; $skipped = 0;
                    $pdo->beginTransaction();
                    try {
                        $check = $pdo->prepare('SELECT id FROM users WHERE roll_no = ? LIMIT 1');
                        $ins = $pdo->prepare("INSERT INTO users (name, roll_no, email, password_hash, role, is_active, college, department, year_semester, registration_source, must_change_password)
                                              VALUES (?, ?, NULL, ?, 'student', 1, ?, ?, ?, 'csv', 1)");
                        while (($r = fgetcsv($fp)) !== false) {
                            $name = clean_string($r[$idx['name']] ?? '', 80);
                            $roll = normalize_roll_no($r[$idx['roll_no']] ?? '');
                            $pass = trim((string) ($r[$idx['password']] ?? ''));
                            if ($name === '' || $roll === '' || strlen($pass) < 8) { $skipped++; continue; }
                            $check->execute([$roll]);
                            if ($check->fetch()) { $skipped++; continue; }
                            $ins->execute([$name, $roll, password_hash($pass, PASSWORD_ALGO), APP_NAME, APP_DEPARTMENT, APP_ACADEMIC_YEAR]);
                            $added++;
                        }
                        $pdo->commit();
                        audit_log($admin, 'students_csv_imported', 'user', null, null, ['added' => $added, 'skipped' => $skipped]);
                        flash('success', "Student CSV import complete: {$added} added, {$skipped} skipped (duplicate/invalid).");
                        redirect('admin/users.php');
                    } catch (Throwable $e) {
                        $pdo->rollBack();
                        $errors[] = 'Student import rolled back due to an error.';
                    }
                }
                if ($fp) fclose($fp);
            }
        }
    }

    if ($action === 'reset_password') {
        $id = (int) ($_POST['id'] ?? 0);
        $newPass = (string) ($_POST['new_password'] ?? '');
        $pwErr = validate_password_strength($newPass, 8);
        if ($pwErr) {
            flash('error', implode(' ', $pwErr));
        } else {
            $pdo->prepare("UPDATE users SET password_hash = ?, must_change_password = 1 WHERE id = ? AND role = 'student' AND deleted_at IS NULL")
                ->execute([password_hash($newPass, PASSWORD_ALGO), $id]);
            audit_log($admin, 'student_password_reset', 'user', $id);
            flash('success', 'Student password reset successfully.');
        }
        redirect('admin/users.php');
    }

    if ($action === 'suspend') {
        $id = (int) ($_POST['id'] ?? 0);
        $reason = clean_string($_POST['reason'] ?? '', 255);
        $pdo->prepare("UPDATE users SET is_active = 0, suspended_at = NOW(), suspended_reason = ? WHERE id = ? AND role = 'student' AND deleted_at IS NULL")
            ->execute([$reason ?: null, $id]);
        audit_log($admin, 'student_suspended', 'user', $id, null, ['is_active' => 0], $reason ?: null);
        flash('success', 'Student account suspended. Active sessions revoked.');
        redirect('admin/users.php');
    }

    if ($action === 'restore') {
        $id = (int) ($_POST['id'] ?? 0);
        $pdo->prepare("UPDATE users SET is_active = 1, suspended_at = NULL, suspended_reason = NULL WHERE id = ? AND role = 'student' AND deleted_at IS NULL")
            ->execute([$id]);
        audit_log($admin, 'student_restored', 'user', $id, null, ['is_active' => 1]);
        flash('success', 'Student account restored.');
        redirect('admin/users.php');
    }

    if ($action === 'release_roll') {
        $id = (int) ($_POST['id'] ?? 0);
        $curSt = $pdo->prepare("SELECT id, name, roll_no FROM users WHERE id = ? AND role = 'student' AND is_test_account = 0 AND deleted_at IS NULL AND roll_no IS NOT NULL LIMIT 1");
        $curSt->execute([$id]);
        $cur = $curSt->fetch();
        if ($cur) {
            $pdo->prepare("UPDATE users SET original_roll_no = COALESCE(original_roll_no, roll_no), roll_no = NULL, is_active = 0, suspended_at = COALESCE(suspended_at, NOW()), suspended_reason = COALESCE(suspended_reason, 'Roll number released for replacement') WHERE id = ?")
                ->execute([$id]);
            audit_log($admin, 'student_roll_released', 'user', $id, ['roll_no' => $cur['roll_no']], ['roll_no' => null, 'original_roll_no' => $cur['roll_no']]);
            flash('success', "Roll number '{$cur['roll_no']}' released for legitimate replacement. Historical attempts remain linked to {$cur['name']}.");
        }
        redirect('admin/users.php');
    }

    if ($action === 'delete_student') {
        $id = (int) ($_POST['id'] ?? 0);
        $reason = clean_string($_POST['reason'] ?? '', 255);
        $curSt = $pdo->prepare("SELECT id, name, roll_no, email FROM users WHERE id = ? AND role = 'student' AND is_test_account = 0 AND deleted_at IS NULL LIMIT 1");
        $curSt->execute([$id]);
        $cur = $curSt->fetch();
        if ($cur) {
            $attSt = $pdo->prepare('SELECT COUNT(*) FROM attempts WHERE user_id = ?');
            $attSt->execute([$id]);
            $attCnt = (int) $attSt->fetchColumn();
            $deadHash = password_hash(bin2hex(random_bytes(32)), PASSWORD_ALGO);
            $pdo->prepare("
                UPDATE users
                SET is_active = 0,
                    deleted_at = NOW(),
                    deleted_by = ?,
                    original_roll_no = COALESCE(original_roll_no, roll_no),
                    roll_no = NULL,
                    original_email = COALESCE(original_email, email),
                    email = NULL,
                    password_hash = ?,
                    suspended_reason = COALESCE(?, suspended_reason)
                WHERE id = ? AND role = 'student' AND is_test_account = 0 AND deleted_at IS NULL
            ")->execute([$admin['id'], $deadHash, $reason ?: 'Deleted / replaced safely', $id]);
            audit_log($admin, 'student_account_deleted_safe', 'user', $id,
                ['name' => $cur['name'], 'roll_no' => $cur['roll_no'], 'attempts' => $attCnt],
                ['deleted' => true, 'roll_released' => true, 'history_preserved' => true],
                $reason ?: null
            );
            $rollMsg = $cur['roll_no'] ? " Roll number '{$cur['roll_no']}' released." : '';
            flash('success', "Student '{$cur['name']}' removed safely.{$rollMsg} All {$attCnt} attempt record(s) and audit logs are preserved.");
        }
        redirect('admin/users.php');
    }
}

$search = clean_string($_GET['q'] ?? '', 80);
$sql = "SELECT u.id, u.name, u.roll_no, u.original_roll_no, u.email, u.department, u.is_active, u.suspended_reason, u.registration_source, u.created_at,
               (SELECT COUNT(*) FROM attempts WHERE user_id = u.id AND status <> 'in_progress' AND attempt_type = 'OFFICIAL') AS attempts
        FROM users u WHERE u.role = 'student' AND u.is_test_account = 0 AND u.deleted_at IS NULL";
$args = [];
if ($search !== '') {
    $sql .= ' AND (u.name LIKE ? OR u.roll_no LIKE ? OR u.original_roll_no LIKE ? OR u.email LIKE ?)';
    $args = ["%$search%", "%$search%", "%$search%", "%$search%"];
}
$sql .= ' ORDER BY COALESCE(u.roll_no, u.original_roll_no, u.name) ASC';
$stmt = $pdo->prepare($sql);
$stmt->execute($args);
$rows = $stmt->fetchAll();

$deletedRows = $pdo->query("
    SELECT u.id, u.name, u.original_roll_no, u.original_email, u.deleted_at, u.suspended_reason,
           (SELECT COUNT(*) FROM attempts WHERE user_id = u.id AND status <> 'in_progress' AND attempt_type = 'OFFICIAL') AS attempts
    FROM users u
    WHERE u.role = 'student' AND u.is_test_account = 0 AND u.deleted_at IS NOT NULL
    ORDER BY u.deleted_at DESC
")->fetchAll();

$regOpenVal = get_setting('registration_open', '0') === '1';
$regCloseVal = get_setting('registration_closes_at', '');

$pageTitle = 'Teacher Admin · Students';
include __DIR__ . '/../includes/header.php';
$adminActive = 'users';
include __DIR__ . '/_nav.php';
?>
<div class="container">
  <div class="page-header">
    <div>
      <h3 class="mb-0">Student Accounts &amp; Registration</h3>
      <p class="text-muted small mb-0"><?= count($rows) ?> active/suspended student account(s). Deletions are non-destructive and release roll numbers safely.</p>
    </div>
    <form class="d-flex gap-2" method="get">
      <input class="form-control" type="search" name="q" value="<?= e($search) ?>" placeholder="Search roll no or name…">
      <button class="btn btn-primary" type="submit"><i class="bi bi-search"></i></button>
    </form>
  </div>

  <?php foreach ($errors as $err): ?>
    <div class="alert alert-danger py-2 small"><?= e($err) ?></div>
  <?php endforeach; ?>

  <div class="row g-3 mb-4">
    <!-- Registration Window Control -->
    <div class="col-lg-4">
      <div class="card p-3 h-100">
        <h6 class="fw-bold mb-2">Supervised Self-Registration</h6>
        <form method="post">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="registration_settings">
          <div class="form-check form-switch mb-2">
            <input class="form-check-input" type="checkbox" name="registration_open" id="regOpenSw" <?= $regOpenVal ? 'checked' : '' ?>>
            <label class="form-check-label small fw-semibold" for="regOpenSw">Allow Student Registration</label>
          </div>
          <label class="form-label small">Auto-close Time (Optional)</label>
          <input type="datetime-local" name="registration_closes_at" class="form-control form-control-sm mb-2" value="<?= e($regCloseVal) ?>">
          <button type="submit" class="btn btn-sm btn-charcoal w-100">Save Registration Window</button>
        </form>
      </div>
    </div>

    <!-- Single Create -->
    <div class="col-lg-4">
      <div class="card p-3 h-100">
        <h6 class="fw-bold mb-2">Create Single Student</h6>
        <form method="post" autocomplete="off">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="create_student">
          <input class="form-control form-control-sm mb-2" name="name" required placeholder="Full Name">
          <input class="form-control form-control-sm mb-2 text-uppercase" name="roll_no" required placeholder="Unique Roll No (e.g. CO6I-01)">
          <input type="password" class="form-control form-control-sm mb-2" name="password" required minlength="8" placeholder="Temp Password (8+ chars, A-z, 0-9)">
          <button type="submit" class="btn btn-sm btn-primary w-100">Create Account</button>
        </form>
      </div>
    </div>

    <!-- CSV Bulk Student Import -->
    <div class="col-lg-4">
      <div class="card p-3 h-100">
        <h6 class="fw-bold mb-2">Bulk Student CSV Import</h6>
        <p class="small text-muted mb-2">Columns: <code>name,roll_no,password</code></p>
        <form method="post" enctype="multipart/form-data">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="import_students_csv">
          <input type="file" name="student_csv" accept=".csv,text/csv" class="form-control form-control-sm mb-2" required>
          <button type="submit" class="btn btn-sm btn-outline-primary w-100">Import Students CSV</button>
        </form>
      </div>
    </div>
  </div>

  <div class="card overflow-hidden mb-4">
    <div class="table-responsive">
      <table class="table table-hover align-middle mb-0">
        <thead>
          <tr><th>Roll No</th><th>Name</th><th>Source</th><th class="text-center">Attempts</th><th class="text-center">Status</th><th class="text-end">Actions</th></tr>
        </thead>
        <tbody>
          <?php if (!$rows): ?><tr><td colspan="6" class="text-center text-muted py-4">No students found.</td></tr><?php endif; ?>
          <?php foreach ($rows as $u): ?>
            <tr>
              <td class="fw-semibold tabular-nums">
                <?php if (!empty($u['roll_no'])): ?>
                  <?= e($u['roll_no']) ?>
                <?php elseif (!empty($u['original_roll_no'])): ?>
                  <span class="text-muted text-decoration-line-through"><?= e($u['original_roll_no']) ?></span>
                  <div class="small text-warning">Released</div>
                <?php else: ?>
                  —
                <?php endif; ?>
              </td>
              <td><?= e($u['name']) ?><?php if (empty($u['roll_no']) && !empty($u['email'])): ?><br><small class="text-muted"><?= e($u['email']) ?></small><?php endif; ?></td>
              <td><span class="dypp-tag dypp-tag-neutral"><?= e($u['registration_source'] ?? 'self') ?></span></td>
              <td class="text-center tabular-nums"><?= (int) $u['attempts'] ?></td>
              <td class="text-center">
                <span class="badge bg-<?= $u['is_active'] ? 'success' : 'secondary' ?>"><?= $u['is_active'] ? 'Active' : 'Suspended' ?></span>
              </td>
              <td class="text-end text-nowrap">
                <button type="button" class="btn btn-sm btn-outline-primary edit-student-btn"
                  data-id="<?= (int) $u['id'] ?>"
                  data-name="<?= e($u['name']) ?>"
                  data-roll="<?= e($u['roll_no'] ?? '') ?>"
                  data-dept="<?= e($u['department'] ?? '') ?>"
                  title="Edit student"><i class="bi bi-pencil"></i></button>

                <form method="post" class="d-inline-flex gap-1 align-items-center ms-1">
                  <?= csrf_field() ?>
                  <input type="hidden" name="action" value="reset_password">
                  <input type="hidden" name="id" value="<?= (int) $u['id'] ?>">
                  <input type="password" name="new_password" class="form-control form-control-sm" style="width:105px" placeholder="New pass" minlength="8" required>
                  <button type="submit" class="btn btn-sm btn-outline-secondary" title="Reset Password">Reset</button>
                </form>

                <?php if ($u['is_active']): ?>
                  <form method="post" class="d-inline ms-1" data-confirm-submit="Suspend <?= e($u['name']) ?>? Active login sessions will be revoked.">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="suspend">
                    <input type="hidden" name="id" value="<?= (int) $u['id'] ?>">
                    <button type="submit" class="btn btn-sm btn-outline-warning" title="Suspend"><i class="bi bi-pause-circle"></i></button>
                  </form>
                <?php else: ?>
                  <form method="post" class="d-inline ms-1" data-confirm-submit="Restore <?= e($u['name']) ?>?">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="restore">
                    <input type="hidden" name="id" value="<?= (int) $u['id'] ?>">
                    <button type="submit" class="btn btn-sm btn-outline-success" title="Restore"><i class="bi bi-play-circle"></i></button>
                  </form>
                <?php endif; ?>

                <?php if (!empty($u['roll_no'])): ?>
                  <form method="post" class="d-inline ms-1" data-confirm-submit="Release roll number '<?= e($u['roll_no']) ?>' for legitimate account replacement? This suspends the old account and frees the roll number without deleting any attempts.">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="release_roll">
                    <input type="hidden" name="id" value="<?= (int) $u['id'] ?>">
                    <button type="submit" class="btn btn-sm btn-outline-dark" title="Release Roll Number"><i class="bi bi-unlock"></i></button>
                  </form>
                <?php endif; ?>

                <form method="post" class="d-inline ms-1" data-confirm-submit="SAFELY DELETE '<?= e($u['name']) ?>'<?= !empty($u['roll_no']) ? ' and release roll number ' . e($u['roll_no']) : '' ?>? Login is permanently revoked, while all <?= (int) $u['attempts'] ?> attempt record(s), scores, and audit logs remain preserved.">
                  <?= csrf_field() ?>
                  <input type="hidden" name="action" value="delete_student">
                  <input type="hidden" name="id" value="<?= (int) $u['id'] ?>">
                  <button type="submit" class="btn btn-sm btn-outline-danger" title="Safe Delete & Release Roll #"><i class="bi bi-trash"></i></button>
                </form>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>

  <?php if ($deletedRows): ?>
    <div class="card overflow-hidden">
      <div class="card-header fw-bold small text-muted">Deleted / Replaced Student Accounts (History &amp; Scores Preserved)</div>
      <div class="table-responsive">
        <table class="table table-sm align-middle mb-0">
          <thead><tr><th>Original Roll No</th><th>Name</th><th class="text-center">Preserved Attempts</th><th>Deleted At</th><th>Note</th></tr></thead>
          <tbody>
            <?php foreach ($deletedRows as $dr): ?>
              <tr class="text-muted">
                <td class="tabular-nums"><?= e($dr['original_roll_no'] ?: '—') ?></td>
                <td><?= e($dr['name']) ?></td>
                <td class="text-center tabular-nums"><?= (int) $dr['attempts'] ?></td>
                <td class="small tabular-nums"><?= e(date('d M Y, H:i', strtotime($dr['deleted_at']))) ?></td>
                <td class="small"><?= e($dr['suspended_reason'] ?: '—') ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>
  <?php endif; ?>
</div>

<!-- Edit Student Modal -->
<div class="modal fade" id="editStudentModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered">
    <form method="post" class="modal-content">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="edit_student">
      <input type="hidden" name="id" id="esId">
      <div class="modal-header"><h5 class="modal-title fw-bold">Edit Student Details</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
      <div class="modal-body vstack gap-3">
        <div><label class="form-label">Full Name *</label><input class="form-control" name="name" id="esName" required></div>
        <div><label class="form-label">Roll Number</label><input class="form-control text-uppercase" name="roll_no" id="esRoll" placeholder="Leave blank if released"></div>
        <div><label class="form-label">Department</label><input class="form-control" name="department" id="esDept"></div>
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
  const modalEl = document.getElementById('editStudentModal');
  if (!modalEl) return;
  document.querySelectorAll('.edit-student-btn').forEach(btn => {
    btn.addEventListener('click', () => {
      document.getElementById('esId').value = btn.dataset.id;
      document.getElementById('esName').value = btn.dataset.name;
      document.getElementById('esRoll').value = btn.dataset.roll;
      document.getElementById('esDept').value = btn.dataset.dept;
      if (window.bootstrap && window.bootstrap.Modal) {
        window.bootstrap.Modal.getOrCreateInstance(modalEl).show();
      }
    });
  });
});
</script>
<?php include __DIR__ . '/../includes/footer.php'; ?>
