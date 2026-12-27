<?php
/**
 * CLI-only utility to securely create or promote the designated Super Admin account.
 * NEVER hardcode Super Admin credentials in source files.
 *
 * Usage:
 *   php cli/create-superadmin.php "Your Name" "you@dypatil.edu"
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    die('CLI access only.');
}

require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/security.php';
require_once __DIR__ . '/../includes/functions.php';

$name  = clean_string($argv[1] ?? '', 80);
$email = strtolower(clean_string($argv[2] ?? '', 120));

if ($name === '' || !validate_email($email)) {
    fwrite(STDERR, "Usage: php cli/create-superadmin.php \"Full Name\" \"email@domain.edu\"\n");
    exit(1);
}

fwrite(STDOUT, "Enter strong Super Admin password (min 12 chars, upper/lower/digit/symbol): ");
$password = '';
$envPw = getenv('OES_SA_PASSWORD');
if ($envPw !== false && $envPw !== '') {
    $password = $envPw;
    // Clear from environment immediately inside process
    putenv('OES_SA_PASSWORD');
    fwrite(STDOUT, "(read from environment)\n");
} else {
    $line = fgets(STDIN);
    if ($line === false) {
        fwrite(STDERR, "No password supplied via STDIN.\n");
        exit(1);
    }
    $password = rtrim($line, "\r\n");
    fwrite(STDOUT, "(read from STDIN)\n");
}
$pwErrors = validate_password_strength($password, 12);
if (!preg_match('/[^A-Za-z0-9]/', $password)) {
    $pwErrors[] = 'Password must include at least one special character.';
}
if ($pwErrors) {
    fwrite(STDERR, implode("\n", $pwErrors) . "\n");
    exit(1);
}

$hash = password_hash($password, PASSWORD_ALGO);
$mfaSecret = totp_generate_secret();
$recovery = generate_recovery_codes(8);

$pdo = db();
$stmt = $pdo->prepare("
    INSERT INTO users (name, email, password_hash, role, is_active, college, mfa_secret, mfa_enabled, mfa_recovery_codes)
    VALUES (?, ?, ?, 'super_admin', 1, 'DY Patil Polytechnic, Ambi', ?, 1, ?)
    ON DUPLICATE KEY UPDATE
        name = VALUES(name),
        password_hash = VALUES(password_hash),
        role = 'super_admin',
        is_active = 1,
        mfa_secret = VALUES(mfa_secret),
        mfa_enabled = 1,
        mfa_recovery_codes = VALUES(mfa_recovery_codes)
");
$stmt->execute([$name, $email, $hash, $mfaSecret, json_encode($recovery['hashed'])]);

echo "\nSuper Admin account provisioned successfully.\n";
echo "Email: {$email}\n";
echo "TOTP Secret (add to Authenticator app): {$mfaSecret}\n";
echo "OTPAuth URI: " . totp_provisioning_uri($mfaSecret, $email) . "\n";
echo "\nSave these ONE-TIME recovery codes securely:\n";
foreach ($recovery['plain'] as $c) {
    echo "  - {$c}\n";
}
echo "\nRecommendation: Set SUPERADMIN_EMAIL='{$email}' in config/config.local.php.\n";
