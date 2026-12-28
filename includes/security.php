<?php
/**
 * Security utilities: headers, rate limiting, audit logging, HMAC integrity,
 * and pure-PHP RFC 6238 TOTP MFA (no external dependencies).
 */
declare(strict_types=1);

require_once __DIR__ . '/db.php';

function send_security_headers(): void
{
    if (headers_sent()) {
        return;
    }
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: SAMEORIGIN');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
    header('X-XSS-Protection: 1; mode=block');

    if (is_https_request()) {
        header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
    }
}

/**
 * Prevents shared laboratory computers from caching sensitive exam/auth/result pages
 * or exposing a previous student's answers via browser Back navigation.
 */
function send_no_cache_headers(): void
{
    if (headers_sent()) {
        return;
    }
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0, private');
    header('Pragma: no-cache');
    header('Expires: Thu, 01 Jan 1970 00:00:00 GMT');
}

/**
 * Checks whether student self-registration is currently open (manual toggle + optional auto-close time).
 */
function is_registration_open(): bool
{
    $open = get_setting('registration_open', '0') === '1';
    if (!$open) {
        return false;
    }
    $closesAt = trim(get_setting('registration_closes_at', ''));
    if ($closesAt !== '') {
        $ts = strtotime($closesAt);
        if ($ts !== false && time() > $ts) {
            return false;
        }
    }
    return true;
}

function is_registration_rate_limited(): bool
{
    if (!db_has_table('registration_attempts')) {
        return false;
    }
    $win = (int) REG_WINDOW_MIN;
    $stmt = db()->prepare("SELECT COUNT(*) FROM registration_attempts WHERE ip_address = ? AND created_at >= (NOW() - INTERVAL {$win} MINUTE)");
    $stmt->execute([client_ip()]);
    return ((int) $stmt->fetchColumn()) >= REG_MAX_ATTEMPTS;
}

function record_registration_attempt(?string $rollNo, bool $succeeded): void
{
    if (!db_has_table('registration_attempts')) {
        return;
    }
    try {
        db()->prepare('INSERT INTO registration_attempts (ip_address, roll_no, succeeded) VALUES (?, ?, ?)')
            ->execute([client_ip(), $rollNo ? strtoupper($rollNo) : null, $succeeded ? 1 : 0]);
    } catch (Throwable $e) {
        error_log('record_registration_attempt: ' . $e->getMessage());
    }
}

function normalize_roll_no(string $roll): string
{
    return strtoupper(preg_replace('/\s+/', '', trim($roll)) ?? '');
}

/**
 * Loads active syllabus-eligibility rules configured per unit in `subject_units`.
 * Returns ['unit_name' => ['enabled' => bool, 'allowed_topics' => ?array, 'weightage_marks' => float]].
 */
function get_subject_syllabus_rules(PDO $pdo, int $subjectId): array
{
    if ($subjectId <= 0 || !db_has_table('subject_units')) {
        return [];
    }
    $hasScope = db_has_column('subject_units', 'syllabus_enabled');
    $cols = $hasScope
        ? 'unit_name, weightage_marks, syllabus_enabled, allowed_topics_json'
        : 'unit_name, weightage_marks, 1 AS syllabus_enabled, NULL AS allowed_topics_json';
    $st = $pdo->prepare("SELECT {$cols} FROM subject_units WHERE subject_id = ? AND is_active = 1 ORDER BY sort_order ASC, unit_name ASC");
    $st->execute([$subjectId]);

    $rules = [];
    foreach ($st->fetchAll() as $row) {
        $allowed = null;
        if (!empty($row['allowed_topics_json'])) {
            $decoded = json_decode((string) $row['allowed_topics_json'], true);
            if (is_array($decoded)) {
                $allowed = array_values(array_filter(array_map(fn($t) => trim((string) $t), $decoded), fn($t) => $t !== ''));
            }
        }
        $rules[(string) $row['unit_name']] = [
            'enabled'         => (int) $row['syllabus_enabled'] === 1,
            'allowed_topics'  => $allowed,
            'weightage_marks' => (float) $row['weightage_marks'],
        ];
    }
    return $rules;
}

/**
 * Server-side syllabus eligibility check for a question's unit & topic.
 * - If no unit rules exist yet for a newly added subject, all active questions are eligible.
 * - Once unit rules exist, the unit must be listed & enabled, and if allowed_topics is set,
 *   the question's topic must match one of those topics (case-insensitive trimmed).
 */
function is_question_syllabus_eligible(array $rules, string $unit, string $topic): bool
{
    if (!$rules) {
        return true;
    }
    $u = trim($unit);
    $matchedRule = $rules[$u] ?? null;
    if ($matchedRule === null) {
        // Case-insensitive unit name fallback (consistent with topic matching)
        $uLower = mb_strtolower($u);
        foreach ($rules as $rName => $rCfg) {
            if (mb_strtolower(trim((string) $rName)) === $uLower) {
                $matchedRule = $rCfg;
                break;
            }
        }
    }
    if ($matchedRule === null || !$matchedRule['enabled']) {
        return false;
    }
    $allowed = $matchedRule['allowed_topics'];
    if ($allowed === null) {
        return true;
    }
    if (!$allowed) {
        return false;
    }
    $tLower = mb_strtolower(trim($topic));
    foreach ($allowed as $a) {
        if (mb_strtolower($a) === $tLower) {
            return true;
        }
    }
    return false;
}

/**
 * Generates an independent Fisher-Yates shuffle for question IDs and each question's option IDs.
 * Stored persistently against the attempt so refreshes/reconnects NEVER reshuffle.
 */
function build_attempt_shuffle(array $questionIds, array $optionIdsByQ): array
{
    $qOrder = array_values(array_map('intval', $questionIds));
    for ($i = count($qOrder) - 1; $i > 0; $i--) {
        $j = random_int(0, $i);
        [$qOrder[$i], $qOrder[$j]] = [$qOrder[$j], $qOrder[$i]];
    }
    $oOrder = [];
    foreach ($qOrder as $qid) {
        $opts = array_values(array_map('intval', $optionIdsByQ[$qid] ?? []));
        for ($i = count($opts) - 1; $i > 0; $i--) {
            $j = random_int(0, $i);
            [$opts[$i], $opts[$j]] = [$opts[$j], $opts[$i]];
        }
        $oOrder[(string) $qid] = $opts;
    }
    return ['questions' => $qOrder, 'options' => $oOrder];
}

/**
 * Evaluates whether a student can access a given examination based on its direct
 * publication status, archival flag, duration, and per-exam availability window.
 * (Batch management is retired; availability is configured directly on each exam.)
 * Returns ['allowed' => bool, 'batch' => ?array, 'reason' => string].
 */
function check_student_exam_access(PDO $pdo, int $userId, array $quiz): array
{
    if (!empty($quiz['is_archived'])) {
        return ['allowed' => false, 'batch' => null, 'reason' => 'This examination has been archived and is no longer available.'];
    }
    if (!(int) $quiz['is_published']) {
        return ['allowed' => false, 'batch' => null, 'reason' => 'This examination is not currently published.'];
    }
    if (empty($quiz['duration_minutes']) || (int) $quiz['duration_minutes'] <= 0) {
        return ['allowed' => false, 'batch' => null, 'reason' => 'The examination duration has not yet been configured by the department.'];
    }

    $now = time();
    if (!empty($quiz['starts_at']) && $now < strtotime((string) $quiz['starts_at'])) {
        return ['allowed' => false, 'batch' => null, 'reason' => 'This examination opens on ' . date('d M Y, H:i', strtotime((string) $quiz['starts_at'])) . '.'];
    }
    if (!empty($quiz['ends_at']) && $now > strtotime((string) $quiz['ends_at'])) {
        return ['allowed' => false, 'batch' => null, 'reason' => 'This examination window has closed.'];
    }
    return ['allowed' => true, 'batch' => null, 'reason' => ''];
}

/**
 * Checks whether a student may start a new attempt (honors each exam's own max_attempts
 * without silently overriding it with a global default, plus approved retake requests).
 * max_attempts = 0 means unlimited; > 0 enforces the exact per-exam limit.
 * Returns ['allowed' => bool, 'retake_request_id' => ?int, 'reason' => string].
 */
function check_student_attempt_eligibility(PDO $pdo, int $userId, array $quiz): array
{
    $quizId = (int) $quiz['id'];
    if (!empty($quiz['is_archived'])) {
        return ['allowed' => false, 'retake_request_id' => null, 'reason' => 'This examination has been archived.'];
    }
    // Active in-progress attempt always resumes
    if (db_has_column('attempts', 'status')) {
        $ip = $pdo->prepare("SELECT id FROM attempts WHERE user_id = ? AND quiz_id = ? AND status = 'in_progress' LIMIT 1");
        $ip->execute([$userId, $quizId]);
        if ($ip->fetch()) {
            return ['allowed' => true, 'retake_request_id' => null, 'reason' => ''];
        }
    }

    $maxAttempts = (int) ($quiz['max_attempts'] ?? 1);
    if ($maxAttempts === 0) {
        return ['allowed' => true, 'retake_request_id' => null, 'reason' => ''];
    }

    $cond = db_has_column('attempts', 'status') ? " AND status <> 'in_progress'" : '';
    if (db_has_column('attempts', 'attempt_type')) {
        $cond .= " AND attempt_type = 'OFFICIAL'";
    }
    $cntStmt = $pdo->prepare("SELECT COUNT(*) FROM attempts WHERE user_id = ? AND quiz_id = ? {$cond}");
    $cntStmt->execute([$userId, $quizId]);
    $completed = (int) $cntStmt->fetchColumn();

    if ($completed < $maxAttempts) {
        return ['allowed' => true, 'retake_request_id' => null, 'reason' => ''];
    }

    // Check for an approved unused retake request
    if (db_has_table('retake_requests')) {
        $rr = $pdo->prepare("SELECT id FROM retake_requests WHERE user_id = ? AND quiz_id = ? AND status = 'approved' ORDER BY decided_at DESC LIMIT 1");
        $rr->execute([$userId, $quizId]);
        $rrId = $rr->fetchColumn();
        if ($rrId) {
            return ['allowed' => true, 'retake_request_id' => (int) $rrId, 'reason' => ''];
        }
    }

    return ['allowed' => false, 'retake_request_id' => null, 'reason' => 'You have already completed your permitted attempt for this examination.'];
}

function is_https_request(): bool
{
    if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
        return true;
    }
    if (!empty($_SERVER['SERVER_PORT']) && (int) $_SERVER['SERVER_PORT'] === 443) {
        return true;
    }
    if (defined('APP_TRUST_PROXY') && APP_TRUST_PROXY) {
        $xfp = strtolower(trim((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')));
        if ($xfp === 'https') {
            return true;
        }
    }
    return false;
}

function client_ip(): string
{
    $ip = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
    return filter_var($ip, FILTER_VALIDATE_IP) ? $ip : '0.0.0.0';
}

function client_user_agent(): string
{
    return mb_substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255);
}

/**
 * Returns the HMAC signing key for tamper-evident audit/result records.
 * Configure APP_HMAC_SECRET in config/config.local.php for production.
 */
function app_hmac_key(): string
{
    if (APP_HMAC_SECRET !== '') {
        return APP_HMAC_SECRET;
    }
    // Deterministic per-install fallback key stored outside web-accessible extensions.
    $keyFile = __DIR__ . '/../config/.hmac.key';
    if (is_file($keyFile)) {
        $k = trim((string) file_get_contents($keyFile));
        if (strlen($k) >= 32) {
            return $k;
        }
    }
    $generated = bin2hex(random_bytes(32));
    @file_put_contents($keyFile, $generated);
    return $generated;
}

function sign_payload(array $data): string
{
    ksort($data);
    return hash_hmac('sha256', json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '', app_hmac_key());
}

function verify_payload_signature(array $data, string $signature): bool
{
    if ($signature === '') {
        return false;
    }
    return hash_equals(sign_payload($data), $signature);
}

// ---------- Password validation ----------
function validate_password_strength(string $password, int $minLen = 8): array
{
    $errs = [];
    if (strlen($password) < $minLen) {
        $errs[] = "Password must be at least {$minLen} characters long.";
    }
    if (!preg_match('/[A-Z]/', $password) || !preg_match('/[a-z]/', $password)) {
        $errs[] = 'Password must include both uppercase and lowercase letters.';
    }
    if (!preg_match('/[0-9]/', $password)) {
        $errs[] = 'Password must include at least one digit.';
    }
    return $errs;
}

// ---------- Login Rate Limiting ----------
function is_login_rate_limited(string $email, string $portal = 'student'): bool
{
    if (!db_has_table('login_attempts')) {
        return false;
    }
    $window = (int) LOGIN_LOCKOUT_MINUTES;
    $stmt = db()->prepare("
        SELECT COUNT(*) FROM login_attempts
        WHERE succeeded = 0
          AND portal = ?
          AND (email = ? OR ip_address = ?)
          AND created_at >= (NOW() - INTERVAL {$window} MINUTE)
    ");
    $stmt->execute([strtolower($portal), strtolower($email), client_ip()]);
    return ((int) $stmt->fetchColumn()) >= LOGIN_MAX_ATTEMPTS;
}

function record_login_attempt(string $email, string $portal, bool $succeeded): void
{
    if (!db_has_table('login_attempts')) {
        return;
    }
    try {
        $stmt = db()->prepare('INSERT INTO login_attempts (email, ip_address, portal, succeeded) VALUES (?, ?, ?, ?)');
        $stmt->execute([strtolower($email), client_ip(), strtolower($portal), $succeeded ? 1 : 0]);
    } catch (Throwable $e) {
        error_log('record_login_attempt: ' . $e->getMessage());
    }
}

// ---------- Audit Logging ----------
function audit_log(
    ?array $actor,
    string $action,
    string $entityType,
    ?int $entityId = null,
    ?array $before = null,
    ?array $after = null,
    ?string $reason = null
): void {
    if (!db_has_table('audit_logs')) {
        return;
    }
    try {
        $stmt = db()->prepare('
            INSERT INTO audit_logs (actor_id, actor_role, action, entity_type, entity_id, before_json, after_json, reason, ip_address, user_agent)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ');
        $stmt->execute([
            $actor['id'] ?? null,
            $actor['role'] ?? 'system',
            mb_substr($action, 0, 100),
            mb_substr($entityType, 0, 60),
            $entityId,
            $before !== null ? json_encode($before, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null,
            $after !== null ? json_encode($after, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null,
            $reason !== null ? mb_substr($reason, 0, 1000) : null,
            client_ip(),
            client_user_agent(),
        ]);
    } catch (Throwable $e) {
        error_log('audit_log: ' . $e->getMessage());
    }
}

// ---------- System Settings ----------
function get_setting(string $key, string $default = ''): string
{
    if (!db_has_table('system_settings')) {
        return $default;
    }
    static $cache = [];
    if (array_key_exists($key, $cache)) {
        return $cache[$key];
    }
    try {
        $stmt = db()->prepare('SELECT setting_value FROM system_settings WHERE setting_key = ? LIMIT 1');
        $stmt->execute([$key]);
        $val = $stmt->fetchColumn();
        $cache[$key] = $val !== false ? (string) $val : $default;
    } catch (Throwable $e) {
        $cache[$key] = $default;
    }
    return $cache[$key];
}

function set_setting(string $key, string $value, ?int $updatedBy = null): void
{
    if (!db_has_table('system_settings')) {
        return;
    }
    $stmt = db()->prepare('
        INSERT INTO system_settings (setting_key, setting_value, updated_by)
        VALUES (?, ?, ?)
        ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_by = VALUES(updated_by)
    ');
    $stmt->execute([$key, $value, $updatedBy]);
}

// ---------- TOTP MFA (RFC 6238, pure PHP) ----------
function base32_alphabet(): string
{
    return 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
}

function totp_generate_secret(int $length = 20): string
{
    $bytes = random_bytes($length);
    $alpha = base32_alphabet();
    $bits  = '';
    for ($i = 0; $i < strlen($bytes); $i++) {
        $bits .= str_pad(decbin(ord($bytes[$i])), 8, '0', STR_PAD_LEFT);
    }
    $out = '';
    foreach (str_split($bits, 5) as $chunk) {
        if (strlen($chunk) < 5) {
            $chunk = str_pad($chunk, 5, '0', STR_PAD_RIGHT);
        }
        $out .= $alpha[bindec($chunk)];
    }
    return $out;
}

function base32_decode_safe(string $secret): string
{
    $secret = strtoupper(preg_replace('/[^A-Z2-7]/', '', $secret) ?? '');
    $alpha  = base32_alphabet();
    $bits   = '';
    for ($i = 0; $i < strlen($secret); $i++) {
        $pos = strpos($alpha, $secret[$i]);
        if ($pos === false) continue;
        $bits .= str_pad(decbin($pos), 5, '0', STR_PAD_LEFT);
    }
    $out = '';
    foreach (str_split($bits, 8) as $byte) {
        if (strlen($byte) === 8) {
            $out .= chr(bindec($byte));
        }
    }
    return $out;
}

function totp_code(string $secret, ?int $timestamp = null, int $period = 30, int $digits = 6): string
{
    $counter = intdiv($timestamp ?? time(), $period);
    $binCounter = pack('N*', 0) . pack('N*', $counter);
    $key = base32_decode_safe($secret);
    $hash = hash_hmac('sha1', $binCounter, $key, true);
    $offset = ord($hash[strlen($hash) - 1]) & 0x0F;
    $value = ((ord($hash[$offset]) & 0x7F) << 24)
           | ((ord($hash[$offset + 1]) & 0xFF) << 16)
           | ((ord($hash[$offset + 2]) & 0xFF) << 8)
           | (ord($hash[$offset + 3]) & 0xFF);
    return str_pad((string) ($value % (10 ** $digits)), $digits, '0', STR_PAD_LEFT);
}

function totp_verify(string $secret, string $code, int $window = 1): bool
{
    $code = preg_replace('/\D/', '', $code) ?? '';
    if (strlen($code) !== 6 || $secret === '') {
        return false;
    }
    $now = time();
    for ($i = -$window; $i <= $window; $i++) {
        if (hash_equals(totp_code($secret, $now + ($i * 30)), $code)) {
            return true;
        }
    }
    return false;
}

function totp_provisioning_uri(string $secret, string $accountEmail, string $issuer = 'DY Patil Polytechnic Ambi'): string
{
    $label = rawurlencode($issuer . ':' . $accountEmail);
    return "otpauth://totp/{$label}?secret=" . rawurlencode($secret)
        . '&issuer=' . rawurlencode($issuer) . '&algorithm=SHA1&digits=6&period=30';
}

function generate_recovery_codes(int $count = 8): array
{
    $plain = [];
    $hashed = [];
    for ($i = 0; $i < $count; $i++) {
        $raw = strtoupper(bin2hex(random_bytes(4)));
        $code = substr($raw, 0, 4) . '-' . substr($raw, 4, 4);
        $plain[] = $code;
        $hashed[] = password_hash($code, PASSWORD_ALGO);
    }
    return ['plain' => $plain, 'hashed' => $hashed];
}
