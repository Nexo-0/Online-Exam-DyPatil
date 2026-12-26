<?php
/**
 * Downloads an EMPTY CSV template with validated column headers only (NO fabricated questions).
 */
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_teacher();

header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="dypp-question-bank-template.csv"');
header('X-Content-Type-Options: nosniff');

$out = fopen('php://output', 'w');
fputcsv($out, [
    'question',
    'option_a',
    'option_b',
    'option_c',
    'option_d',
    'correct_answer',
    'explanation',
    'subject',
    'unit',
    'topic',
    'difficulty',
    'marks',
    'status',
]);
fclose($out);
exit;
