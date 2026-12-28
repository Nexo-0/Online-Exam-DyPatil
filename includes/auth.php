<?php
/**
 * Session, CSRF, Role-Based Access Control (Student / Teacher Admin / Super Admin).
 */
declare(strict_types=1);

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/security.php';

send_security_headers();

/**
 * Parses and syntactically validates an HTTP Host header value.
 * Returns ['full' => string, 'host' => string, 'port' => ?int] or null if malformed.
 */
function parse_http_host(string $rawHost): ?array
{
    $host = trim($rawHost);
    if ($host === '' || preg_match('/[\r\n\0\s\/\\\\@]/', $host)) {
        return null;
    }

    $hostOnly = $host;
    $port = null;
    if (str_contains($host, ':')) {
        $parts = explode(':', $host);
        if (count($parts) !== 2) {
            return null;
        }
        [$hostOnly, $portStr] = $parts;
        if ($portStr === '' || !ctype_digit($portStr)) {
            return null;
        }
        $portNum = (int) $portStr;
        if ($portNum < 1 || $portNum > 65535 || (string) $portNum !== $portStr) {
            return null;
        }
        $port = $portNum;
    }

    if ($hostOnly === '' || strlen($hostOnly) > 253) {
        return null;
    }
    if (!preg_match('/^[a-zA-Z0-9](?:[a-zA-Z0-9\-]{0,61}[a-zA-Z0-9])?(?:\.[a-zA-Z0-9](?:[a-zA-Z0-9\-]{0,61}[a-zA-Z0-9])?)*$/', $hostOnly)) {
        return null;
    }

    $normHost = strtolower($hostOnly);
    $full = $port !== null ? "{$normHost}:{$port}" : $normHost;
    return ['full' => $full, 'host' => $normHost, 'port' => $port];
}

/**
 * Checks whether an HTTP Host header is syntactically valid and permitted by APP_ALLOWED_HOSTS.
 */
function is_allowed_http_host(string $rawHost): bool
{
    $parsed = parse_http_host($rawHost);
    if ($parsed === null) {
        return false;
    }
    if (!defined('APP_ALLOWED_HOSTS') || trim(APP_ALLOWED_HOSTS) === '') {
        // Fail closed when HTTPS enforcement is enabled (staging/production) so an empty
        // or missing allow-list can never silently permit arbitrary Host headers.
        return !(defined('APP_FORCE_HTTPS') && APP_FORCE_HTTPS);
    }

    $entries = array_filter(array_map(static fn(string $h): string => strtolower(trim($h)), explode(',', APP_ALLOWED_HOSTS)));
    foreach ($entries as $entry) {
        if ($entry === $parsed['full']) {
            return true;
        }
        // A bare hostname entry (no port) permits that exact host with or without a valid TCP port.
        if (!str_contains($entry, ':') && $entry === $parsed['host']) {
            return true;
        }
    }
    return false;
}

/**
 * Returns a safe, validated HTTP Host value or 'localhost' fallback (never reflects untrusted input).
 */
function validate_http_host(string $rawHost): string
{
    $parsed = parse_http_host($rawHost);
    if ($parsed === null || !is_allowed_http_host($rawHost)) {
        return 'localhost';
    }
    return $parsed['full'];
}

/**
 * Builds a safe HTTPS redirect URL strictly from a validated Host header and sanitized relative URI.
 * Returns null if the Host header is malformed or outside APP_ALLOWED_HOSTS.
 */
function build_https_redirect_url(string $rawHost, string $rawUri = '/'): ?string
{
    if (!is_allowed_http_host($rawHost)) {
        return null;
    }
    $parsed = parse_http_host($rawHost);
    if ($parsed === null) {
        return null;
    }
    $uri = (string) $rawUri;
    if ($uri === '' || $uri[0] !== '/' || str_starts_with($uri, '//') || preg_match('/[\r\n\0\\\\]/', $uri)) {
        $uri = '/';
    }
    return 'https://' . $parsed['full'] . $uri;
}

if (PHP_SAPI !== 'cli') {
    if (APP_FORCE_HTTPS && (!defined('APP_ALLOWED_HOSTS') || trim(APP_ALLOWED_HOSTS) === '')) {
        error_log('Configuration error: OES_ALLOWED_HOSTS must be configured when OES_FORCE_HTTPS=true.');
        http_response_code(500);
        header('Content-Type: text/plain; charset=utf-8');
        exit('Server host allow-list is not configured.');
    }
    $rawHttpHost = (string) ($_SERVER['HTTP_HOST'] ?? '');
    if (!is_allowed_http_host($rawHttpHost)) {
        http_response_code(400);
        header('Content-Type: text/plain; charset=utf-8');
        exit('Invalid Host header.');
    }
    if (APP_FORCE_HTTPS && !is_https_request()) {
        $httpsUrl = build_https_redirect_url($rawHttpHost, (string) ($_SERVER['REQUEST_URI'] ?? '/'));
        if ($httpsUrl === null) {
            http_response_code(400);
            header('Content-Type: text/plain; charset=utf-8');
            exit('Invalid Host header.');
        }
        header('Location: ' . $httpsUrl, true, 301);
        exit;
    }
}

function start_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }

    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');

    session_name(SESSION_NAME);
    session_set_cookie_params([
        'lifetime' => SESSION_LIFETIME,
        'path'     => '/',
        'httponly' => true,
        'samesite' => 'Lax',
        'secure'   => is_https_request(),
    ]);
    session_start();

    $now = time();
    if (isset($_SESSION['_created_at']) && ($now - (int) $_SESSION['_created_at']) > SESSION_LIFETIME) {
        logout_user();
        session_start();
    }
    if (isset($_SESSION['_last_activity']) && ($now - (int) $_SESSION['_last_activity']) > SESSION_IDLE_TIMEOUT) {
        $wasLoggedIn = !empty($_SESSION['user_id']);
        logout_user();
        session_start();
        if ($wasLoggedIn) {
            $_SESSION['_flash']['error'] = 'Your session expired due to inactivity. Please sign in again.';
        }
    }
    if (!isset($_SESSION['_created_at'])) {
        $_SESSION['_created_at'] = $now;
    }
    $_SESSION['_last_activity'] = $now;

    if (!isset($_SESSION[CSRF_TOKEN_KEY])) {
        $_SESSION[CSRF_TOKEN_KEY] = bin2hex(random_bytes(32));
    }
}

function csrf_token(): string
{
    start_session();
    return $_SESSION[CSRF_TOKEN_KEY];
}

function csrf_field(): string
{
    return '<input type="hidden" name="csrf_token" value="' . htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') . '">';
}

function verify_csrf(): void
{
    start_session();
    // Accept token from POST body or X-CSRF-Token header (for fetch/autosave requests).
    $token = $_POST['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    if (!is_string($token) || $token === '' || !hash_equals($_SESSION[CSRF_TOKEN_KEY] ?? '', $token)) {
        http_response_code(403);
        if (str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json')) {
            header('Content-Type: application/json');
            echo json_encode(['ok' => false, 'error' => 'Invalid or expired security token.']);
            exit;
        }
        die('Invalid or expired security token. Please go back, refresh, and try again.');
    }
}

// ---------- Role Helpers ----------
function is_teacher_role(string $role): bool
{
    // Legacy 'admin' accounts are scoped to Teacher Admin privileges by default.
    // Only an explicit 'super_admin' role grants Super Admin access.
    return in_array($role, ['teacher', 'admin'], true);
}

function is_super_admin_role(string $role): bool
{
    return $role === 'super_admin';
}

function is_any_staff_role(string $role): bool
{
    return is_teacher_role($role) || is_super_admin_role($role);
}

// ---------- User auth ----------
function current_user(): ?array
{
    start_session();
    if (empty($_SESSION['user_id'])) {
        return null;
    }
    try {
        $cols = 'id, name, email, gender, college, mobile, role, is_active, created_at';
        if (db_has_column('users', 'roll_no')) {
            $cols .= ', roll_no, department, year_semester, mfa_enabled, last_login_at';
        }
        if (db_has_column('users', 'deleted_at')) {
            $cols .= ', deleted_at';
        }
        $stmt = db()->prepare("SELECT {$cols} FROM users WHERE id = ? LIMIT 1");
        $stmt->execute([(int) $_SESSION['user_id']]);
        $u = $stmt->fetch();
        if (!$u || !(int) ($u['is_active'] ?? 0) || !empty($u['deleted_at'])) {
            // Immediately invalidate sessions for disabled/soft-deleted accounts.
            unset($_SESSION['user_id'], $_SESSION['super_admin_mfa_ok']);
            return null;
        }
        return $u;
    } catch (Throwable $e) {
        return null;
    }
}

function require_login(string $redirect = 'login.php'): array
{
    $u = current_user();
    if (!$u) {
        redirect($redirect);
    }
    send_no_cache_headers();
    return $u;
}

function require_student(): array
{
    $u = require_login('login.php');
    if ($u['role'] !== 'student') {
        if (is_super_admin_role($u['role'])) {
            redirect('superadmin/dashboard.php');
        }
        redirect('admin/dashboard.php');
    }
    return $u;
}

/**
 * Enforces Teacher Admin access on the server (teacher or legacy admin).
 * Super Admin should use the separate /superadmin interface.
 */
function require_teacher(string $redirect = 'admin/login.php'): array
{
    $u = require_login($redirect);
    if (!is_teacher_role($u['role'])) {
        if (is_super_admin_role($u['role'])) {
            // Defense-in-depth: require MFA verification & optional email pin before allowing Super Admin through.
            if (SUPERADMIN_EMAIL !== '' && strcasecmp((string) ($u['email'] ?? ''), SUPERADMIN_EMAIL) !== 0) {
                http_response_code(403);
                audit_log($u, 'superadmin_email_pin_mismatch', 'security', (int) $u['id']);
                die('Access denied.');
            }
            if (!empty($u['mfa_enabled']) && empty($_SESSION['super_admin_mfa_ok'])) {
                redirect('superadmin/login.php');
            }
            return $u;
        }
        http_response_code(403);
        audit_log($u, 'unauthorized_teacher_access', 'security', (int) ($u['id'] ?? 0), null, ['uri' => $_SERVER['REQUEST_URI'] ?? '']);
        if (str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json')) {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['ok' => false, 'error' => 'Access denied.']);
            exit;
        }
        die('<!doctype html><html><head><meta charset="utf-8"><title>403 Forbidden</title></head><body style="font-family:system-ui,sans-serif;text-align:center;padding:6rem 1rem;background:#F7F7F8;color:#171717"><h1>403 — Access Denied</h1><p>Access is restricted to authorized faculty administrators.</p><a href="' . htmlspecialchars(base_url('index.php'), ENT_QUOTES, 'UTF-8') . '" style="color:#8B1020">Return to portal</a></body></html>');
    }
    return $u;
}

/**
 * Backward-compatible alias for legacy includes.
 */
function require_admin(string $redirect = 'admin/login.php'): array
{
    return require_teacher($redirect);
}

/**
 * Strictly enforces Super Admin authorization on every privileged route & action.
 * Never relies on hidden URLs or UI visibility.
 */
function require_super_admin(): array
{
    start_session();
    $u = current_user();
    if (!$u || !is_super_admin_role($u['role'])) {
        http_response_code(403);
        audit_log($u, 'unauthorized_superadmin_access', 'security', null, null, ['uri' => $_SERVER['REQUEST_URI'] ?? '']);
        die('<!doctype html><html><head><meta charset="utf-8"><title>403 Forbidden</title></head><body style="font-family:system-ui,sans-serif;text-align:center;padding:6rem 1rem;background:#F7F7F8;color:#171717"><h1>403 — Access Denied</h1><p>You are not authorized to access this resource.</p><a href="' . htmlspecialchars(base_url('index.php'), ENT_QUOTES, 'UTF-8') . '" style="color:#8B1020">Return to portal</a></body></html>');
    }

    // Optional allow-list pinning to the designated Super Admin email.
    if (SUPERADMIN_EMAIL !== '' && strcasecmp($u['email'], SUPERADMIN_EMAIL) !== 0) {
        http_response_code(403);
        audit_log($u, 'superadmin_email_pin_mismatch', 'security', (int) $u['id']);
        die('Access denied.');
    }

    // If MFA is enabled for this Super Admin, verify MFA session flag.
    if (!empty($u['mfa_enabled']) && empty($_SESSION['super_admin_mfa_ok'])) {
        redirect('superadmin/login.php');
    }

    send_no_cache_headers();
    return $u;
}

function login_user(int $userId, bool $mfaVerified = false): void
{
    start_session();
    session_regenerate_id(true);
    $_SESSION['user_id'] = $userId;
    $_SESSION['_created_at'] = time();
    $_SESSION['_last_activity'] = time();
    $_SESSION['super_admin_mfa_ok'] = $mfaVerified;
    $_SESSION[CSRF_TOKEN_KEY] = bin2hex(random_bytes(32));

    if (db_has_column('users', 'last_login_at')) {
        try {
            db()->prepare('UPDATE users SET last_login_at = NOW(), last_login_ip = ? WHERE id = ?')
                ->execute([client_ip(), $userId]);
        } catch (Throwable $e) {
            // Non-fatal
        }
    }
}

function logout_user(): void
{
    start_session();
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
    }
    session_destroy();
    send_no_cache_headers();
    if (!headers_sent()) {
        header('Clear-Site-Data: "cache", "storage"');
    }
}

// ---------- URL & Output Helpers ----------
function base_url(string $path = ''): string
{
    $scheme = is_https_request() ? 'https' : 'http';
    $host   = validate_http_host((string) ($_SERVER['HTTP_HOST'] ?? 'localhost'));
    $script = $_SERVER['SCRIPT_NAME'] ?? '';
    $base   = rtrim(str_replace('\\', '/', dirname($script)), '/');

    foreach (['/admin', '/superadmin', '/cli'] as $suffix) {
        if (str_ends_with($base, $suffix)) {
            $base = substr($base, 0, -strlen($suffix));
            break;
        }
    }

    return $scheme . '://' . $host . $base . '/' . ltrim($path, '/');
}

function e(?string $s): string
{
    return htmlspecialchars($s ?? '', ENT_QUOTES, 'UTF-8');
}

function flash(string $key, ?string $value = null): ?string
{
    start_session();
    if ($value !== null) {
        $_SESSION['_flash'][$key] = $value;
        return null;
    }
    $v = $_SESSION['_flash'][$key] ?? null;
    if ($v !== null) {
        unset($_SESSION['_flash'][$key]);
    }
    return $v;
}

function redirect(string $path): void
{
    header('Location: ' . base_url($path));
    exit;
}

function require_post(): void
{
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        http_response_code(405);
        die('Method Not Allowed.');
    }
}
