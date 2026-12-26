<?php
/**
 * One-time installer for fresh installations ONLY.
 * Refuses to execute if database tables already exist to protect live data.
 * Delete this file after installation.
 */
declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';

$pageTitle = 'Portal Installer';
$errors = [];
$done = false;
$alreadyInstalled = false;

try {
    $pdoCheck = new PDO(sprintf('mysql:host=%s;port=%d;dbname=%s;charset=%s', DB_HOST, DB_PORT, DB_NAME, DB_CHARSET), DB_USER, DB_PASS, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    ]);
    $cnt = (int) $pdoCheck->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users'")->fetchColumn();
    if ($cnt > 0) {
        $alreadyInstalled = true;
    }
} catch (Throwable $e) {
    // Database does not exist yet — safe to install.
}

function run_sql_statements(PDO $pdo, string $path): void
{
    $sql = file_get_contents($path);
    if ($sql === false) {
        throw new RuntimeException('Cannot read SQL file.');
    }
    $sql = preg_replace('/^\s*--.*$/m', '', $sql) ?? '';
    $sql = preg_replace('/\/\*.*?\*\//s', '', $sql) ?? $sql;
    foreach (array_map('trim', explode(';', $sql)) as $stmt) {
        if ($stmt !== '') {
            $pdo->exec($stmt);
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$alreadyInstalled) {
    verify_csrf();
    $saName  = clean_string($_POST['admin_name'] ?? '', 80);
    $saEmail = strtolower(clean_string($_POST['admin_email'] ?? '', 120));
    $saPass  = (string) ($_POST['admin_password'] ?? '');

    if ($saName === '')            $errors[] = 'Administrator name is required.';
    if (!validate_email($saEmail)) $errors[] = 'Please enter a valid email address.';
    $errors = array_merge($errors, validate_password_strength($saPass, 10));

    if (!$errors) {
        try {
            $pdoBoot = new PDO(sprintf('mysql:host=%s;port=%d;charset=%s', DB_HOST, DB_PORT, DB_CHARSET), DB_USER, DB_PASS, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            ]);
            run_sql_statements($pdoBoot, __DIR__ . '/database/schema.sql');
            run_sql_statements($pdoBoot, __DIR__ . '/database/migrations/001_dypatil_upgrade.sql');

            $pdo = db();
            $hash = password_hash($saPass, PASSWORD_ALGO);
            $pdo->prepare("
                INSERT INTO users (name, email, password_hash, role, is_active, college)
                VALUES (?, ?, ?, 'super_admin', 1, 'DY Patil Polytechnic, Ambi')
            ")->execute([$saName, $saEmail, $hash]);

            $done = true;
        } catch (Throwable $e) {
            error_log('install.php: ' . $e->getMessage());
            $errors[] = 'Installation failed. Check database credentials in config/config.local.php.';
        }
    }
}

include __DIR__ . '/includes/header.php';
?>
<div class="container py-5">
  <div class="row justify-content-center">
    <div class="col-lg-6">
      <div class="card card-elevated p-4 p-md-5">
        <div class="dypp-eyebrow mb-1">DY Patil Polytechnic, Ambi</div>
        <h3 class="fw-bold mb-2">Initial Portal Setup</h3>

        <?php if ($alreadyInstalled): ?>
          <div class="alert alert-warning mb-0">
            <strong>Installation blocked for safety:</strong> Existing database tables were detected. To apply new features without losing data, run <code>php database/migrations/migrate.php</code> from the command line, and delete <code>install.php</code>.
          </div>
        <?php elseif ($done): ?>
          <div class="alert alert-success">
            <h5 class="fw-bold">Setup Complete!</h5>
            <p class="small mb-2">Core schema and Upgrade Migration 001 are installed.</p>
            <p class="small mb-0"><strong>Important:</strong> Delete <code>install.php</code> immediately and enroll TOTP MFA on your Super Admin account.</p>
          </div>
        <?php else: ?>
          <p class="small text-muted mb-3">Runs the base schema plus Upgrade Migration 001 and creates your initial Super Admin account.</p>
          <?php foreach ($errors as $err): ?>
            <div class="alert alert-danger py-2 small"><?= e($err) ?></div>
          <?php endforeach; ?>
          <form method="post" autocomplete="off">
            <?= csrf_field() ?>
            <div class="mb-3">
              <label class="form-label">Super Admin Name</label>
              <input class="form-control" name="admin_name" required>
            </div>
            <div class="mb-3">
              <label class="form-label">Super Admin Email</label>
              <input class="form-control" type="email" name="admin_email" required>
            </div>
            <div class="mb-4">
              <label class="form-label">Strong Password (min 10 chars, upper/lower/digit)</label>
              <input class="form-control" type="password" name="admin_password" required minlength="10">
            </div>
            <button class="btn btn-primary btn-lg w-100" type="submit">Run Fresh Installation</button>
          </form>
        <?php endif; ?>
      </div>
    </div>
  </div>
</div>
<?php include __DIR__ . '/includes/footer.php'; ?>
