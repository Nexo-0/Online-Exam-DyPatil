<?php
/**
 * Private Super Admin Sign In (with rate limiting + TOTP MFA + optional email allow-list).
 * NOTE: Not linked from public pages or Teacher Admin. Security is enforced strictly
 * on the server via role + password + MFA + CSRF + rate limiting, NOT URL secrecy.
 */
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

start_session();
$current = current_user();
if ($current && is_super_admin_role($current['role']) && (!empty($_SESSION['super_admin_mfa_ok']) || empty($current['mfa_enabled']))) {
    redirect('superadmin/dashboard.php');
}

$errors = [];
$email = '';
$mfaStep = !empty($_SESSION['pending_sa_uid']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $step = (string) ($_POST['step'] ?? 'password');

    if ($step === 'password') {
        $email    = strtolower(clean_string($_POST['email'] ?? '', 120));
        $password = (string) ($_POST['password'] ?? '');

        if (!validate_email($email)) $errors[] = 'Valid email is required.';
        if ($password === '')        $errors[] = 'Password is required.';

        if (!$errors && is_login_rate_limited($email, 'super_admin')) {
            $errors[] = 'Account temporarily locked due to repeated failed attempts. Wait ' . LOGIN_LOCKOUT_MINUTES . ' minutes.';
        }

        if (!$errors) {
            $cols = 'id, email, password_hash, role, is_active';
            if (db_has_column('users', 'mfa_enabled')) {
                $cols .= ', mfa_enabled, mfa_secret';
            }
            $stmt = db()->prepare("SELECT {$cols} FROM users WHERE email = ? LIMIT 1");
            $stmt->execute([$email]);
            $u = $stmt->fetch();

            $emailAllowed = (SUPERADMIN_EMAIL === '' || ($u && strcasecmp($u['email'], SUPERADMIN_EMAIL) === 0));

            if (!$u || !is_super_admin_role($u['role']) || !$emailAllowed || !password_verify($password, $u['password_hash'])) {
                record_login_attempt($email, 'super_admin', false);
                audit_log(null, 'superadmin_login_failed', 'security', null, null, ['email' => $email]);
                $errors[] = 'Authentication failed.';
            } elseif (!(int) $u['is_active']) {
                record_login_attempt($email, 'super_admin', false);
                $errors[] = 'This account is inactive.';
            } elseif (!empty($u['mfa_enabled']) && !empty($u['mfa_secret'])) {
                $_SESSION['pending_sa_uid'] = (int) $u['id'];
                $_SESSION['pending_sa_email'] = $u['email'];
                $mfaStep = true;
            } else {
                record_login_attempt($email, 'super_admin', true);
                login_user((int) $u['id'], false);
                audit_log(['id' => (int) $u['id'], 'role' => 'super_admin'], 'superadmin_login', 'security', (int) $u['id']);
                redirect('superadmin/dashboard.php');
            }
        }
    } elseif ($step === 'mfa') {
        $uid = (int) ($_SESSION['pending_sa_uid'] ?? 0);
        $pendingEmail = (string) ($_SESSION['pending_sa_email'] ?? '');
        $code = trim((string) ($_POST['mfa_code'] ?? ''));

        if ($uid <= 0) {
            $mfaStep = false;
            $errors[] = 'Session expired. Please sign in again.';
        } elseif (is_login_rate_limited($pendingEmail, 'super_admin')) {
            $errors[] = 'Too many failed verification attempts. Wait ' . LOGIN_LOCKOUT_MINUTES . ' minutes.';
            $mfaStep = true;
        } else {
            $stmt = db()->prepare('SELECT id, email, mfa_secret, mfa_recovery_codes FROM users WHERE id = ? AND role = ? LIMIT 1');
            $stmt->execute([$uid, 'super_admin']);
            $u = $stmt->fetch();

            $verified = false;
            if ($u && totp_verify((string) $u['mfa_secret'], $code, 1)) {
                $verified = true;
            } elseif ($u && !empty($u['mfa_recovery_codes'])) {
                // Allow single-use recovery code
                $codes = json_decode((string) $u['mfa_recovery_codes'], true) ?: [];
                $normCode = strtoupper(trim($code));
                foreach ($codes as $idx => $hashedCode) {
                    if (password_verify($normCode, (string) $hashedCode)) {
                        $verified = true;
                        unset($codes[$idx]);
                        db()->prepare('UPDATE users SET mfa_recovery_codes = ? WHERE id = ?')
                            ->execute([json_encode(array_values($codes)), $uid]);
                        audit_log(['id' => $uid, 'role' => 'super_admin'], 'superadmin_recovery_code_used', 'security', $uid);
                        break;
                    }
                }
            }

            if ($verified) {
                unset($_SESSION['pending_sa_uid'], $_SESSION['pending_sa_email']);
                record_login_attempt((string) $u['email'], 'super_admin', true);
                login_user($uid, true);
                audit_log(['id' => $uid, 'role' => 'super_admin'], 'superadmin_mfa_verified', 'security', $uid);
                redirect('superadmin/dashboard.php');
            } else {
                record_login_attempt((string) ($_SESSION['pending_sa_email'] ?? ''), 'super_admin', false);
                $errors[] = 'Invalid verification code.';
                $mfaStep = true;
            }
        }
    }
}

$isSuperAdminView = true;
$pageTitle = 'Super Admin Authentication';
include __DIR__ . '/../includes/header.php';
?>
<div class="container py-5">
  <div class="row justify-content-center">
    <div class="col-md-7 col-lg-5">
      <div class="card card-elevated p-4 p-md-5 border-top border-4" style="border-top-color:var(--dypp-gold) !important">
        <div class="text-center mb-4">
          <span class="dypp-sa-badge bg-dark text-warning mb-3"><i class="bi bi-shield-lock-fill"></i> Privileged Console</span>
          <h4 class="fw-bold mb-1"><?= $mfaStep ? 'Two-Factor Verification' : 'Super Admin Sign In' ?></h4>
          <p class="small text-muted mb-0">
            <?= $mfaStep ? 'Enter the 6-digit code from your authenticator app or a recovery code.' : 'Designated institutional administrator access only.' ?>
          </p>
        </div>

        <?php foreach ($errors as $err): ?>
          <div class="alert alert-danger py-2 small"><?= e($err) ?></div>
        <?php endforeach; ?>

        <?php if ($mfaStep): ?>
          <form method="post" autocomplete="off">
            <?= csrf_field() ?>
            <input type="hidden" name="step" value="mfa">
            <div class="mb-3">
              <label class="form-label">Authenticator / Recovery Code</label>
              <input class="form-control form-control-lg text-center tabular-nums" name="mfa_code" required autofocus placeholder="000000">
            </div>
            <button class="btn btn-charcoal w-100 btn-lg" type="submit"><i class="bi bi-shield-check me-1"></i> Verify &amp; Enter Console</button>
          </form>
        <?php else: ?>
          <form method="post" autocomplete="off">
            <?= csrf_field() ?>
            <input type="hidden" name="step" value="password">
            <div class="mb-3">
              <label class="form-label">Administrator Email</label>
              <input class="form-control" type="email" name="email" required autofocus value="<?= e($email) ?>">
            </div>
            <div class="mb-4">
              <label class="form-label">Password</label>
              <input class="form-control" type="password" name="password" required>
            </div>
            <button class="btn btn-charcoal w-100 btn-lg" type="submit"><i class="bi bi-lock-fill me-1"></i> Continue</button>
          </form>
        <?php endif; ?>
      </div>
    </div>
  </div>
</div>
<?php include __DIR__ . '/../includes/footer.php'; ?>
