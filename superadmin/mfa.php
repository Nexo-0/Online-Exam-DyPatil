<?php
/**
 * Super Admin — TOTP MFA Enrollment, Local QR Code, Secret Rotation & Recovery Codes.
 *
 * SECURITY:
 *   - Uses a fresh 160-bit CSPRNG secret (`totp_generate_secret(20)`).
 *   - Renders QR code strictly OFFLINE via pure-PHP SVG (`includes/qrcode.php`) —
 *     the TOTP secret NEVER leaves this server to any third-party QR API.
 *   - Requires valid 6-digit TOTP verification BEFORE storing/activating in DB.
 *   - Never writes the secret to audit logs, error logs, or ordinary dashboard pages.
 *   - Supports password-confirmed secret rotation (invalidates old secret & recovery codes)
 *     and recovery-code regeneration.
 */
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/qrcode.php';

$sa = require_super_admin();
$pdo = db();
$errors = [];
$newRecovery = null;

start_session();
$mfaActive = !empty($sa['mfa_enabled']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = (string) ($_POST['action'] ?? 'activate');

    if ($action === 'regenerate_pending' && !$mfaActive) {
        $_SESSION['_mfa_setup_secret'] = totp_generate_secret(20);
        audit_log($sa, 'superadmin_mfa_pending_rotated', 'security', (int) $sa['id']);
        flash('info', 'Fresh pending MFA secret generated. Scan the updated QR code.');
        redirect('superadmin/mfa.php');
    }

    if ($action === 'activate' && !$mfaActive) {
        $setupSecret = (string) ($_SESSION['_mfa_setup_secret'] ?? '');
        $code = trim((string) ($_POST['totp_code'] ?? ''));

        if ($setupSecret === '') {
            $errors[] = 'Enrollment session expired. A fresh secret has been generated below.';
            $_SESSION['_mfa_setup_secret'] = totp_generate_secret(20);
        } elseif (!totp_verify($setupSecret, $code, 1)) {
            $errors[] = 'Invalid or expired 6-digit verification code. Ensure device time is synchronized and try again.';
            audit_log($sa, 'superadmin_mfa_activation_failed', 'security', (int) $sa['id']);
        } else {
            $recovery = generate_recovery_codes(8);
            $pdo->prepare('UPDATE users SET mfa_secret = ?, mfa_enabled = 1, mfa_enabled_at = NOW(), mfa_recovery_codes = ? WHERE id = ?')
                ->execute([$setupSecret, json_encode($recovery['hashed']), $sa['id']]);
            $_SESSION['super_admin_mfa_ok'] = true;
            unset($_SESSION['_mfa_setup_secret']);
            $newRecovery = $recovery['plain'];
            $mfaActive = true;
            $sa['mfa_enabled'] = 1;
            audit_log($sa, 'superadmin_mfa_enabled', 'security', (int) $sa['id']);
        }
    }

    if ($action === 'reset_secret' && $mfaActive) {
        $pwd = (string) ($_POST['current_password'] ?? '');
        $pwSt = $pdo->prepare('SELECT password_hash FROM users WHERE id = ? LIMIT 1');
        $pwSt->execute([$sa['id']]);
        $pwHash = (string) $pwSt->fetchColumn();

        if ($pwd === '' || !password_verify($pwd, $pwHash)) {
            $errors[] = 'Current Super Admin password is incorrect.';
            audit_log($sa, 'superadmin_mfa_reset_denied', 'security', (int) $sa['id']);
        } else {
            // Invalidate old secret & recovery codes immediately, generate fresh pending secret
            $pdo->prepare('UPDATE users SET mfa_secret = NULL, mfa_enabled = 0, mfa_recovery_codes = NULL, mfa_reset_at = NOW() WHERE id = ?')
                ->execute([$sa['id']]);
            $_SESSION['_mfa_setup_secret'] = totp_generate_secret(20);
            $_SESSION['super_admin_mfa_ok'] = false;
            $mfaActive = false;
            $sa['mfa_enabled'] = 0;
            audit_log($sa, 'superadmin_mfa_secret_reset', 'security', (int) $sa['id']);
            flash('warning', 'Previous MFA secret and recovery codes invalidated. Scan the new QR code and enter a 6-digit code to re-activate MFA.');
        }
    }

    if ($action === 'regen_recovery' && $mfaActive) {
        $pwd = (string) ($_POST['current_password'] ?? '');
        $pwSt = $pdo->prepare('SELECT password_hash FROM users WHERE id = ? LIMIT 1');
        $pwSt->execute([$sa['id']]);
        $pwHash = (string) $pwSt->fetchColumn();

        if ($pwd === '' || !password_verify($pwd, $pwHash)) {
            $errors[] = 'Current Super Admin password is incorrect.';
        } else {
            $recovery = generate_recovery_codes(8);
            $pdo->prepare('UPDATE users SET mfa_recovery_codes = ? WHERE id = ?')
                ->execute([json_encode($recovery['hashed']), $sa['id']]);
            $newRecovery = $recovery['plain'];
            audit_log($sa, 'superadmin_recovery_codes_regenerated', 'security', (int) $sa['id']);
        }
    }
}

$setupSecret = '';
$otpUri = '';
$qrSvg = '';
if (!$mfaActive) {
    if (empty($_SESSION['_mfa_setup_secret'])) {
        $_SESSION['_mfa_setup_secret'] = totp_generate_secret(20);
    }
    $setupSecret = (string) $_SESSION['_mfa_setup_secret'];
    $otpUri = totp_provisioning_uri($setupSecret, (string) $sa['email']);
    $qrSvg = qr_render_svg($otpUri, 4, 3);
}

$remainingRecovery = 0;
if ($mfaActive) {
    $rcSt = $pdo->prepare('SELECT mfa_recovery_codes FROM users WHERE id = ? LIMIT 1');
    $rcSt->execute([$sa['id']]);
    $rcRaw = json_decode((string) $rcSt->fetchColumn(), true);
    $remainingRecovery = is_array($rcRaw) ? count($rcRaw) : 0;
}

$isSuperAdminView = true;
$pageTitle = 'Super Admin · MFA Security';
include __DIR__ . '/../includes/header.php';
$saActive = 'mfa';
include __DIR__ . '/_nav.php';
?>
<div class="container">
  <div class="row justify-content-center">
    <div class="col-lg-8">
      <div class="card p-4 p-md-5">
        <div class="dypp-eyebrow mb-1">Account Protection</div>
        <h3 class="fw-bold mb-2">Two-Factor Authentication (TOTP MFA)</h3>
        <p class="small text-muted mb-4">
          QR codes are rendered locally offline on this server — your secret is never sent to any external service or written to logs.
        </p>

        <?php foreach ($errors as $err): ?>
          <div class="alert alert-danger py-2 small"><?= e($err) ?></div>
        <?php endforeach; ?>

        <?php if ($newRecovery): ?>
          <div class="alert alert-success mb-4">
            <h6 class="fw-bold mb-1"><i class="bi bi-shield-fill-check me-1"></i> Recovery Codes (Shown Once Only)</h6>
            <p class="small mb-2">Store these single-use offline recovery codes securely. They will not be shown again:</p>
            <div class="row g-2">
              <?php foreach ($newRecovery as $rc): ?>
                <div class="col-6 col-md-3"><code class="d-block p-2 bg-white border rounded text-center fw-bold"><?= e($rc) ?></code></div>
              <?php endforeach; ?>
            </div>
          </div>
        <?php endif; ?>

        <?php if ($mfaActive): ?>
          <div class="alert alert-success small mb-4">
            <i class="bi bi-shield-fill-check me-1"></i>
            TOTP Two-Factor Authentication is <strong>active</strong> on your Super Admin account.
            Remaining unused recovery codes: <strong><?= $remainingRecovery ?></strong>.
          </div>

          <div class="row g-3">
            <div class="col-md-6">
              <form method="post" class="p-3 rounded border h-100" autocomplete="off">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="regen_recovery">
                <h6 class="fw-bold mb-1">Regenerate Recovery Codes</h6>
                <p class="small text-muted mb-2">Invalidates all previous recovery codes and generates 8 fresh single-use codes.</p>
                <input type="password" name="current_password" class="form-control form-control-sm mb-2" required placeholder="Confirm current password">
                <button type="submit" class="btn btn-sm btn-outline-primary w-100">Regenerate Codes</button>
              </form>
            </div>
            <div class="col-md-6">
              <form method="post" class="p-3 rounded border border-danger border-opacity-50 h-100" autocomplete="off" data-confirm-submit="Invalidate current MFA secret and recovery codes to enroll a brand new secret?">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="reset_secret">
                <h6 class="fw-bold text-danger mb-1">Reset / Rotate MFA Secret</h6>
                <p class="small text-muted mb-2">Immediately invalidates the current secret and requires fresh 6-digit verification.</p>
                <input type="password" name="current_password" class="form-control form-control-sm mb-2" required placeholder="Confirm current password">
                <button type="submit" class="btn btn-sm btn-outline-danger w-100">Invalidate &amp; Rotate Secret</button>
              </form>
            </div>
          </div>
        <?php else: ?>
          <div class="row g-4 align-items-center mb-4">
            <div class="col-md-5 text-center">
              <div class="p-2 bg-white border rounded d-inline-block shadow-sm">
                <?= $qrSvg ?>
              </div>
              <div class="small text-muted mt-2">Scan with Google / Microsoft Authenticator or Authy</div>
            </div>
            <div class="col-md-7">
              <div class="p-3 rounded bg-soft mb-3">
                <div class="small text-muted mb-1">Manual Setup Key (Base32 · 160-bit):</div>
                <code class="fs-6 fw-bold user-select-all text-break"><?= e($setupSecret) ?></code>
                <div class="small text-muted mt-3 mb-1">Provisioning URI (<code>otpauth://</code>):</div>
                <code class="small user-select-all text-break d-block"><?= e($otpUri) ?></code>
              </div>
              <form method="post" class="d-inline">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="regenerate_pending">
                <button type="submit" class="btn btn-sm btn-outline-secondary">
                  <i class="bi bi-arrow-clockwise me-1"></i> Generate Fresh Secret
                </button>
              </form>
            </div>
          </div>

          <form method="post" autocomplete="off">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="activate">
            <div class="mb-3">
              <label class="form-label fw-semibold">Enter 6-digit code from your authenticator app to activate</label>
              <input class="form-control form-control-lg text-center tabular-nums" name="totp_code" maxlength="6" pattern="\d{6}" inputmode="numeric" required placeholder="000000">
            </div>
            <button type="submit" class="btn btn-primary btn-lg w-100">
              <i class="bi bi-shield-check me-1"></i> Verify &amp; Activate MFA
            </button>
          </form>
        <?php endif; ?>
      </div>
    </div>
  </div>
</div>
<?php include __DIR__ . '/../includes/footer.php'; ?>
