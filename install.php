<?php
/**
 * One-Time Production Installer — DY Patil Polytechnic, Ambi Online Examination System.
 *
 * Security & Safety Guarantees:
 * - Reads DB credentials exclusively from config/config.php (env vars / config.local.php).
 * - Validates PHP version and required extensions before connecting.
 * - Enforces a persistent lock file (config/.installed.lock) AND database state checks.
 * - Never executes DROP TABLE, never seeds sample quizzes, and never resets live data.
 * - Applies base DDL (CREATE TABLE IF NOT EXISTS) + Migrations 001..010 in order,
 *   tracking every applied migration in `schema_migrations`.
 * - Prevents duplicate Super Admin creation; enforces strong password policy (12+ chars).
 * - Offers immediate offline TOTP MFA enrollment before locking installation.
 * - Delete install.php from the public web root after setup completes.
 */
declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/qrcode.php';

send_no_cache_headers();
start_session();

const INSTALL_LOCK_FILE = __DIR__ . '/config/.installed.lock';
const REQUIRED_EXTENSIONS = ['pdo', 'pdo_mysql', 'mbstring', 'json', 'openssl', 'fileinfo'];

$migrationFiles = [
    __DIR__ . '/database/migrations/001_dypatil_upgrade.sql',
    __DIR__ . '/database/migrations/002_lab_exam_system.sql',
    __DIR__ . '/database/migrations/003_snapshot_links.sql',
    __DIR__ . '/database/migrations/004_admin_test_and_results.sql',
    __DIR__ . '/database/migrations/005_dynamic_exam_and_optional_reason.sql',
    __DIR__ . '/database/migrations/006_subject_question_banks.sql',
    __DIR__ . '/database/migrations/007_admin_cleanup.sql',
    __DIR__ . '/database/migrations/008_syllabus_scope.sql',
    __DIR__ . '/database/migrations/009_interruption_idempotency.sql',
    __DIR__ . '/database/migrations/010_passing_marks_and_subject_fix.sql',
];

function installer_write_lock(int $migrationCount): void
{
    $payload = json_encode([
        'installed_at'            => gmdate('c'),
        'app_version'             => APP_VERSION,
        'schema_migrations_count' => $migrationCount,
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);

    $tmp = INSTALL_LOCK_FILE . '.tmp';
    if (@file_put_contents($tmp, (string) $payload, LOCK_EX) === false || !@rename($tmp, INSTALL_LOCK_FILE)) {
        @unlink($tmp);
        throw new RuntimeException('Unable to write installation lock file in config/.');
    }
    @chmod(INSTALL_LOCK_FILE, 0640);
}

function installer_connect_db(): PDO
{
    $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=%s', DB_HOST, DB_PORT, DB_NAME, DB_CHARSET);
    return new PDO($dsn, DB_USER, DB_PASS, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
        PDO::MYSQL_ATTR_INIT_COMMAND => "SET NAMES " . DB_CHARSET . " COLLATE utf8mb4_unicode_ci, sql_mode='STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION'",
    ]);
}

function installer_split_sql(string $sql): array
{
    $sql = preg_replace('/^\s*--.*$/m', '', $sql) ?? '';
    $sql = preg_replace('/\/\*.*?\*\//s', '', $sql) ?? $sql;
    return array_values(array_filter(array_map('trim', explode(';', $sql)), static fn(string $s): bool => $s !== ''));
}

function installer_apply_base_schema(PDO $pdo, string $schemaPath): void
{
    $raw = file_get_contents($schemaPath);
    if ($raw === false) {
        throw new RuntimeException('Cannot read base database schema file.');
    }
    // Strip sample content completely — fresh production DB must have zero demo quizzes.
    $cut = strpos($raw, '-- SAMPLE CONTENT');
    if ($cut !== false) {
        $raw = substr($raw, 0, $cut);
    }

    foreach (installer_split_sql($raw) as $stmt) {
        if (preg_match('/^(CREATE\s+DATABASE|USE|DROP\s+TABLE)\b/i', $stmt)) {
            continue;
        }
        $stmt = preg_replace('/^CREATE\s+TABLE\s+(?!IF\s+NOT\s+EXISTS)/i', 'CREATE TABLE IF NOT EXISTS ', $stmt) ?? $stmt;
        $pdo->exec($stmt);
    }
}

function installer_apply_migrations(PDO $pdo, array $files): int
{
    $pdo->exec('
        CREATE TABLE IF NOT EXISTS `schema_migrations` (
          `filename`   VARCHAR(120) NOT NULL,
          `applied_at` TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
          PRIMARY KEY (`filename`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ');

    $applied = array_flip($pdo->query('SELECT filename FROM schema_migrations')->fetchAll(PDO::FETCH_COLUMN));
    $recStmt = $pdo->prepare('INSERT IGNORE INTO schema_migrations (filename) VALUES (?)');
    $executed = 0;

    foreach ($files as $sqlFile) {
        $name = basename($sqlFile);
        if (!is_file($sqlFile)) {
            throw new RuntimeException("Required migration file is missing: {$name}");
        }
        if (isset($applied[$name])) {
            continue;
        }
        $sql = file_get_contents($sqlFile);
        if ($sql === false) {
            throw new RuntimeException("Unable to read migration file: {$name}");
        }
        foreach (installer_split_sql($sql) as $stmt) {
            try {
                $pdo->exec($stmt);
            } catch (Throwable $e) {
                $msg = $e->getMessage();
                if (str_contains($msg, 'Duplicate key name')
                    || str_contains($msg, 'already exists')
                    || str_contains($msg, 'Duplicate foreign key')
                    || str_contains($msg, 'Duplicate key on write or update')
                    || str_contains($msg, 'errno: 121')
                    || str_contains($msg, 'CONSTRAINT `fk_')) {
                    continue;
                }
                throw new RuntimeException("Migration {$name} failed.");
            }
        }
        $recStmt->execute([$name]);
        $executed++;
    }
    return (int) $pdo->query('SELECT COUNT(*) FROM schema_migrations')->fetchColumn();
}

function installer_strong_password_errors(string $password): array
{
    $errs = validate_password_strength($password, 12);
    if (!preg_match('/[^A-Za-z0-9]/', $password)) {
        $errs[] = 'Password must include at least one special character (e.g. !@#$%&*).';
    }
    return $errs;
}

// ---------- 1) Lock check (always takes priority) ----------
$state = 'fresh'; // locked | already_installed | incomplete | fresh | invalid | mfa_step | complete
$errors = [];
$checks = [];
$missingExtensions = [];
$dbReady = false;
$tableCount = 0;
$appliedCount = 0;
$superAdminCount = 0;
$expectedMigrations = count($migrationFiles);
$mfaData = null;
$lockWritten = is_file(INSTALL_LOCK_FILE);

if (is_file(INSTALL_LOCK_FILE)) {
    http_response_code(403);
    $state = 'locked';
} else {
    // ---------- 2) Environment & extension validation ----------
    $phpOk = version_compare(PHP_VERSION, '8.0.0', '>=');
    $checks[] = ['label' => 'PHP 8.0+ (detected ' . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . ')', 'ok' => $phpOk];
    foreach (REQUIRED_EXTENSIONS as $ext) {
        $ok = extension_loaded($ext);
        if (!$ok) {
            $missingExtensions[] = $ext;
        }
        $checks[] = ['label' => 'Extension: ' . $ext, 'ok' => $ok];
    }
    $configWritable = is_dir(__DIR__ . '/config') && is_writable(__DIR__ . '/config');
    $checks[] = ['label' => 'config/ directory writable (for lock file)', 'ok' => $configWritable];

    if (!$phpOk || $missingExtensions || !$configWritable) {
        $state = 'invalid';
        if (!$phpOk) {
            $errors[] = 'PHP 8.0 or newer is required.';
        }
        if ($missingExtensions) {
            $errors[] = 'Missing required PHP extensions: ' . implode(', ', $missingExtensions) . '.';
        }
        if (!$configWritable) {
            $errors[] = 'The config/ directory must be writable by the web server so the installer can write .installed.lock.';
        }
    } else {
        // ---------- 3) Database connectivity & state detection ----------
        try {
            $pdo = installer_connect_db();
            $dbReady = true;
            $checks[] = ['label' => 'Database connectivity', 'ok' => true];

            $tableCount = (int) $pdo->query(
                "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()"
            )->fetchColumn();

            $hasUsers = (int) $pdo->query(
                "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users'"
            )->fetchColumn() > 0;
            $hasMigrations = (int) $pdo->query(
                "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'schema_migrations'"
            )->fetchColumn() > 0;

            if ($hasMigrations) {
                $appliedCount = (int) $pdo->query('SELECT COUNT(*) FROM schema_migrations')->fetchColumn();
            }
            if ($hasUsers) {
                $superAdminCount = (int) $pdo->query("SELECT COUNT(*) FROM users WHERE role = 'super_admin'")->fetchColumn();
            }

            if (!empty($_SESSION['_installer_mfa']['user_id'])) {
                $state = 'mfa_step';
            } elseif ($superAdminCount > 0 && $appliedCount >= $expectedMigrations) {
                http_response_code(403);
                $state = 'already_installed';
            } elseif ($tableCount > 0) {
                $state = 'incomplete';
            } else {
                $state = 'fresh';
            }
        } catch (Throwable $e) {
            error_log('install.php DB check failed: ' . $e->getMessage());
            $checks[] = ['label' => 'Database connectivity', 'ok' => false];
            $state = 'invalid';
            $errors[] = 'Cannot connect to the configured database. Verify OES_DB_* environment variables or config/config.local.php and ensure the target database already exists.';
        }
    }
}

// ---------- 4) Handle POST actions ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($state, ['fresh', 'incomplete', 'mfa_step'], true)) {
    verify_csrf();
    $action = (string) ($_POST['action'] ?? 'install');

    if ($action === 'install' && in_array($state, ['fresh', 'incomplete'], true) && $dbReady) {
        $pdo = installer_connect_db();
        $saName  = clean_string($_POST['admin_name'] ?? '', 80);
        $saEmail = strtolower(clean_string($_POST['admin_email'] ?? '', 120));
        $saPass  = (string) ($_POST['admin_password'] ?? '');
        $saConf  = (string) ($_POST['admin_password_confirm'] ?? '');

        if ($saName === '') {
            $errors[] = 'Super Admin name is required.';
        }
        if (!validate_email($saEmail)) {
            $errors[] = 'Enter a valid Super Admin email address.';
        }
        $errors = array_merge($errors, installer_strong_password_errors($saPass));
        if ($saPass !== $saConf) {
            $errors[] = 'Password confirmation does not match.';
        }

        if (!$errors) {
            try {
                // Re-check inside execution path to block duplicate Super Admin creation.
                installer_apply_base_schema($pdo, __DIR__ . '/database/schema.sql');
                $totalApplied = installer_apply_migrations($pdo, $migrationFiles);

                $pdo->beginTransaction();
                $existingSa = (int) $pdo->query("SELECT COUNT(*) FROM users WHERE role = 'super_admin' FOR UPDATE")->fetchColumn();
                if ($existingSa > 0) {
                    $pdo->rollBack();
                    http_response_code(403);
                    $state = 'already_installed';
                } else {
                    $hash = password_hash($saPass, PASSWORD_ALGO);
                    $ins = $pdo->prepare("
                        INSERT INTO users (name, email, password_hash, role, is_active, college, mfa_enabled)
                        VALUES (?, ?, ?, 'super_admin', 1, ?, 0)
                    ");
                    $ins->execute([$saName, $saEmail, $hash, APP_NAME]);
                    $saId = (int) $pdo->lastInsertId();
                    $pdo->commit();

                    // Prepare Step 2: offline TOTP MFA enrollment (pending until verified).
                    $secret = totp_generate_secret();
                    $recovery = generate_recovery_codes(8);
                    $_SESSION['_installer_mfa'] = [
                        'user_id'         => $saId,
                        'email'           => $saEmail,
                        'secret'          => $secret,
                        'recovery_plain'  => $recovery['plain'],
                        'recovery_hashed' => $recovery['hashed'],
                        'migrations'      => $totalApplied,
                    ];
                    $state = 'mfa_step';
                }
            } catch (Throwable $e) {
                if (isset($pdo) && $pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log('install.php install failed: ' . $e->getMessage());
                $errors[] = 'Installation could not be completed. Review the server error log for details.';
            }
        }
    } elseif ($action === 'verify_mfa' && $state === 'mfa_step' && !empty($_SESSION['_installer_mfa'])) {
        $sess = $_SESSION['_installer_mfa'];
        $code = preg_replace('/\D+/', '', (string) ($_POST['totp_code'] ?? '')) ?? '';

        if (!totp_verify((string) $sess['secret'], $code, 1)) {
            $errors[] = 'Invalid 6-digit verification code. Confirm your authenticator app time is synced and try again.';
        } else {
            try {
                $pdo = installer_connect_db();
                $pdo->prepare("
                    UPDATE users
                    SET mfa_secret = ?, mfa_enabled = 1, mfa_recovery_codes = ?, mfa_enabled_at = NOW()
                    WHERE id = ? AND role = 'super_admin'
                ")->execute([
                    (string) $sess['secret'],
                    json_encode($sess['recovery_hashed']),
                    (int) $sess['user_id'],
                ]);
                installer_write_lock((int) $sess['migrations']);
                $lockWritten = true;
                unset($_SESSION['_installer_mfa']);
                $state = 'complete';
            } catch (Throwable $e) {
                error_log('install.php MFA finalization failed: ' . $e->getMessage());
                $errors[] = 'Could not finalize MFA setup and lock the installer. Check config/ directory permissions.';
            }
        }
    } elseif ($action === 'skip_mfa_lock' && $state === 'mfa_step' && !empty($_SESSION['_installer_mfa'])) {
        $sess = $_SESSION['_installer_mfa'];
        try {
            installer_write_lock((int) $sess['migrations']);
            $lockWritten = true;
            unset($_SESSION['_installer_mfa']);
            $state = 'complete';
        } catch (Throwable $e) {
            error_log('install.php lock failed: ' . $e->getMessage());
            $errors[] = 'Could not write config/.installed.lock. Ensure config/ is writable, then delete install.php manually.';
        }
    }
}

if ($state === 'mfa_step' && !empty($_SESSION['_installer_mfa'])) {
    $sess = $_SESSION['_installer_mfa'];
    $uri = totp_provisioning_uri((string) $sess['secret'], (string) $sess['email']);
    $mfaData = [
        'email'          => (string) $sess['email'],
        'secret'         => (string) $sess['secret'],
        'uri'            => $uri,
        'qr_svg'         => qr_render_svg($uri, 5, 4),
        'recovery_plain' => (array) $sess['recovery_plain'],
    ];
}

$pageTitle = 'Portal Installer';
$isExamFocus = true;
include __DIR__ . '/includes/header.php';
?>
<div class="container py-5">
  <div class="row justify-content-center">
    <div class="col-lg-7">
      <div class="card card-elevated p-4 p-md-5">
        <div class="dypp-eyebrow mb-1"><?= e(APP_NAME) ?></div>
        <h3 class="fw-bold mb-1">Production Installer</h3>
        <p class="small text-muted mb-4">Version <?= e(APP_VERSION) ?> &middot; Schema + Migrations 001–010 &middot; Developed by <?= e(APP_DEVELOPER) ?></p>

        <?php if ($state === 'locked'): ?>
          <div class="alert alert-warning mb-0">
            <h6 class="fw-bold mb-1"><i class="bi bi-lock-fill me-1"></i> Installer Locked</h6>
            <p class="small mb-0">This installation is already finalized (<code>config/.installed.lock</code> exists). For maximum security, delete <code>install.php</code> from your public web root.</p>
          </div>

        <?php elseif ($state === 'already_installed'): ?>
          <div class="alert alert-warning mb-0">
            <h6 class="fw-bold mb-1"><i class="bi bi-shield-lock-fill me-1"></i> Installation Already Complete</h6>
            <p class="small mb-2">All <?= $expectedMigrations ?> migrations and an existing Super Admin account were detected. The installer refuses to overwrite an existing database.</p>
            <p class="small mb-0">Remove <code>install.php</code> from the web root and use <code>php database/migrations/migrate.php</code> for future upgrades.</p>
          </div>

        <?php elseif ($state === 'complete'): ?>
          <div class="alert alert-success">
            <h5 class="fw-bold mb-2"><i class="bi bi-check-circle-fill me-1"></i> Installation Complete &amp; Locked</h5>
            <ul class="small mb-2 ps-3">
              <li>Fresh schema and all <?= $expectedMigrations ?> migrations applied (zero sample quizzes created).</li>
              <li>Subject <code>316313</code> and its 5 official syllabus units seeded.</li>
              <li>Initial Super Admin account created and installer locked (<code>config/.installed.lock</code>).</li>
            </ul>
            <p class="small mb-0"><strong>Required action on EC2:</strong> Delete <code>install.php</code> from the public web root immediately, then sign in at <code>/superadmin/login.php</code>.</p>
          </div>
          <a href="<?= e(base_url('superadmin/login.php')) ?>" class="btn btn-primary">Go to Super Admin Sign In</a>

        <?php elseif ($state === 'mfa_step' && $mfaData): ?>
          <div class="alert alert-info small">
            <strong>Step 2 of 2 — Enable TOTP MFA &amp; Lock Installer.</strong>
            Your Super Admin account (<strong><?= e($mfaData['email']) ?></strong>) has been created. Scan the QR code with an authenticator app and verify a 6-digit code to activate MFA immediately.
          </div>
          <?php foreach ($errors as $err): ?>
            <div class="alert alert-danger py-2 small"><?= e($err) ?></div>
          <?php endforeach; ?>
          <div class="row g-4 align-items-center mb-4">
            <div class="col-md-5 text-center">
              <div class="d-inline-block p-2 bg-white border rounded"><?= $mfaData['qr_svg'] ?></div>
            </div>
            <div class="col-md-7">
              <div class="small fw-semibold mb-1">Manual Setup Key</div>
              <code class="d-block p-2 bg-light border rounded mb-3 user-select-all"><?= e($mfaData['secret']) ?></code>
              <div class="small fw-semibold mb-1">One-Time Recovery Codes (store offline)</div>
              <div class="p-2 bg-light border rounded small font-monospace">
                <?= e(implode('  ', $mfaData['recovery_plain'])) ?>
              </div>
            </div>
          </div>
          <form method="post" autocomplete="off" class="mb-3">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="verify_mfa">
            <label class="form-label fw-semibold" for="totp_code">6-Digit Authenticator Code</label>
            <div class="input-group">
              <input class="form-control tabular-nums" id="totp_code" name="totp_code" inputmode="numeric" maxlength="6" placeholder="123456" required>
              <button class="btn btn-primary" type="submit">Verify MFA &amp; Lock Installer</button>
            </div>
          </form>
          <form method="post">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="skip_mfa_lock">
            <button class="btn btn-outline-secondary btn-sm" type="submit">Lock Installer Now (Enroll MFA After Sign-In)</button>
          </form>

        <?php else: ?>
          <?php if ($checks): ?>
            <div class="border rounded p-3 mb-4 bg-light">
              <div class="small fw-bold mb-2">Environment Readiness Checks</div>
              <div class="row g-1 small">
                <?php foreach ($checks as $chk): ?>
                  <div class="col-md-6">
                    <i class="bi <?= $chk['ok'] ? 'bi-check-circle-fill text-success' : 'bi-x-circle-fill text-danger' ?> me-1"></i>
                    <?= e($chk['label']) ?>
                  </div>
                <?php endforeach; ?>
              </div>
            </div>
          <?php endif; ?>

          <?php foreach ($errors as $err): ?>
            <div class="alert alert-danger py-2 small"><i class="bi bi-exclamation-triangle-fill me-1"></i><?= e($err) ?></div>
          <?php endforeach; ?>

          <?php if ($state === 'incomplete'): ?>
            <div class="alert alert-warning small">
              <strong>Incomplete installation detected:</strong> <?= $tableCount ?> table(s), <?= $appliedCount ?>/<?= $expectedMigrations ?> migrations applied, and <?= $superAdminCount ?> Super Admin account(s) found. Submitting below will apply missing migrations safely (no tables dropped) and create the single initial Super Admin.
            </div>
          <?php endif; ?>

          <?php if (in_array($state, ['fresh', 'incomplete'], true)): ?>
            <form method="post" autocomplete="off">
              <?= csrf_field() ?>
              <input type="hidden" name="action" value="install">
              <div class="mb-3">
                <label class="form-label" for="admin_name">Super Admin Full Name</label>
                <input class="form-control" id="admin_name" name="admin_name" required maxlength="80" value="<?= e((string) ($_POST['admin_name'] ?? '')) ?>">
              </div>
              <div class="mb-3">
                <label class="form-label" for="admin_email">Super Admin Email</label>
                <input class="form-control" id="admin_email" type="email" name="admin_email" required maxlength="120" value="<?= e((string) ($_POST['admin_email'] ?? '')) ?>">
              </div>
              <div class="row g-3 mb-4">
                <div class="col-md-6">
                  <label class="form-label" for="admin_password">Strong Password</label>
                  <input class="form-control" id="admin_password" type="password" name="admin_password" required minlength="12">
                  <div class="form-text">Min 12 chars with upper, lower, digit &amp; symbol.</div>
                </div>
                <div class="col-md-6">
                  <label class="form-label" for="admin_password_confirm">Confirm Password</label>
                  <input class="form-control" id="admin_password_confirm" type="password" name="admin_password_confirm" required minlength="12">
                </div>
              </div>
              <button class="btn btn-primary btn-lg w-100" type="submit">
                <i class="bi bi-rocket-takeoff me-1"></i> Install Schema, Migrations &amp; Create Super Admin
              </button>
            </form>
          <?php else: ?>
            <p class="small text-muted mb-0">Resolve the environment errors above, ensure your MySQL/MariaDB database exists and credentials are set via environment variables or <code>config/config.local.php</code>, then reload this page.</p>
          <?php endif; ?>
        <?php endif; ?>
      </div>
    </div>
  </div>
</div>
<?php include __DIR__ . '/includes/footer.php'; ?>
