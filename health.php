<?php
/**
 * Minimal Production Health Check Endpoint (for AWS ALB / CI/CD smoke tests).
 * Returns HTTP 200 {"ok":true} when PHP and MariaDB respond normally.
 * NEVER exposes credentials, schema details, versions, or exception messages.
 */
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('X-Content-Type-Options: nosniff');

try {
    require_once __DIR__ . '/includes/db.php';
    $ok = (int) db()->query('SELECT 1')->fetchColumn() === 1;
    if (!$ok) {
        http_response_code(503);
        echo json_encode(['ok' => false]);
        exit;
    }
    echo json_encode(['ok' => true, 'status' => 'healthy']);
} catch (Throwable $e) {
    error_log('health.php: ' . $e->getMessage());
    http_response_code(503);
    echo json_encode(['ok' => false]);
}
