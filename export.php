<?php
/**
 * Export endpoint (DY Patil Polytechnic, Ambi).
 *  - ?type=results_csv[&quiz=N&batch=N&result=pass|fail&q=...]  Teacher/Super Admin official results CSV (NO timestamps, NO audit data, NO ADMIN_TEST)
 *  - ?type=attempts_csv[&quiz=N]                                alias redirected cleanly to results_csv format
 *  - ?type=csv&attempt=N                                        single attempt detailed CSV (staff only; correction audit strictly Super Admin only)
 *  - ?type=pdf&attempt=N                                        single attempt printable report (staff only; correction audit strictly Super Admin only)
 *
 * SECURITY: Neutralizes CSV formula injection via csv_safe().
 */
declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';

$me   = require_login();
$type = (string) ($_GET['type'] ?? '');
$pdo  = db();

$isStaff = is_any_staff_role($me['role']);
$isSuperAdmin = is_super_admin_role($me['role']);

function csv_header(string $filename): void
{
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . preg_replace('/[^a-zA-Z0-9._-]/', '', $filename) . '"');
    header('X-Content-Type-Options: nosniff');
    send_no_cache_headers();
}

// ==================== OFFICIAL RESULTS CSV (9 EXACT COLUMNS, NO TIMESTAMPS, NO AUDIT) ====================
if ($type === 'results_csv' || $type === 'attempts_csv') {
    if (!$isStaff) {
        http_response_code(403);
        die('Authorized faculty only.');
    }

    $quizId  = (int) ($_GET['quiz'] ?? 0);
    $batchId = (int) ($_GET['batch'] ?? 0);
    $resultFilter = in_array($_GET['result'] ?? '', ['pass', 'fail'], true) ? $_GET['result'] : '';
    $search  = clean_string($_GET['q'] ?? '', 80);

    $sql = "
        SELECT u.name AS student_name, COALESCE(u.roll_no, u.original_roll_no) AS roll_no, q.title AS exam_name,
               COALESCE(b.name, 'Unassigned') AS batch_name,
               a.total_marks, a.score, q.passing_percent,
               ROUND(CASE WHEN a.total_marks > 0 THEN (a.score * 100.0 / a.total_marks) ELSE 0 END, 2) AS pct
        FROM attempts a
        JOIN users u ON u.id = a.user_id
        JOIN quizzes q ON q.id = a.quiz_id
        LEFT JOIN exam_batches b ON b.id = a.batch_id
        WHERE a.status <> 'in_progress'
          AND a.attempt_type = 'OFFICIAL'
          AND u.is_test_account = 0
    ";
    $args = [];
    if ($quizId > 0)  { $sql .= ' AND a.quiz_id = ?';  $args[] = $quizId; }
    if ($batchId > 0) { $sql .= ' AND a.batch_id = ?'; $args[] = $batchId; }
    if ($search !== '') {
        $sql .= ' AND (u.name LIKE ? OR u.roll_no LIKE ?)';
        $args[] = "%$search%";
        $args[] = "%$search%";
    }
    if ($resultFilter === 'pass') {
        $sql .= ' HAVING pct >= q.passing_percent';
    } elseif ($resultFilter === 'fail') {
        $sql .= ' HAVING pct < q.passing_percent';
    }
    $sql .= ' ORDER BY q.title ASC, batch_name ASC, u.roll_no ASC, u.name ASC';

    $stmt = $pdo->prepare($sql);
    $stmt->execute($args);

    $suffix = $resultFilter ? '-' . $resultFilter : '';
    csv_header('dypp-results' . $suffix . '-' . date('Ymd') . '.csv');
    $out = fopen('php://output', 'w');
    fputcsv($out, [
        'Student Name',
        'Roll Number',
        'Examination',
        'Batch',
        'Total Marks',
        'Marks Obtained',
        'Percentage',
        'Passing Percentage',
        'Result',
    ]);
    foreach ($stmt as $r) {
        $pct = (float) $r['pct'];
        $passPct = (float) $r['passing_percent'];
        $status = $pct >= $passPct ? 'PASS' : 'FAIL';
        fputcsv($out, [
            csv_safe($r['student_name']),
            csv_safe($r['roll_no'] ?? ''),
            csv_safe($r['exam_name']),
            csv_safe($r['batch_name']),
            format_score($r['total_marks']),
            format_score($r['score']),
            number_format($pct, 2) . '%',
            number_format($passPct, 0) . '%',
            $status,
        ]);
    }
    fclose($out);
    exit;
}

// ==================== SINGLE ATTEMPT DETAILED CSV (STAFF ONLY) ====================
if ($type === 'csv') {
    if (!$isStaff) {
        http_response_code(403);
        die('Detailed answer exports are restricted to authorized faculty administrators.');
    }
    $attemptId = (int) ($_GET['attempt'] ?? 0);
    $stmt = $pdo->prepare('
        SELECT a.*, u.name AS uname, u.roll_no, q.title AS qtitle
        FROM attempts a JOIN users u ON u.id = a.user_id JOIN quizzes q ON q.id = a.quiz_id
        WHERE a.id = ? LIMIT 1
    ');
    $stmt->execute([$attemptId]);
    $a = $stmt->fetch();
    if (!$a || ((($a['attempt_type'] ?? 'OFFICIAL') === 'ADMIN_TEST') && !$isSuperAdmin)) {
        http_response_code(403);
        die('Not authorized.');
    }

    // Correction metadata is STRICTLY Super Admin only; justifications & HMAC never exported here.
    $showCorr = $isSuperAdmin && db_has_column('attempt_answers', 'is_corrected');
    $extra = $showCorr ? ', aa.is_corrected, orig.text AS orig_text' : '';
    $join  = $showCorr ? ' LEFT JOIN options orig ON orig.id = aa.original_option_id' : '';

    $brk = $pdo->prepare("
        SELECT q.text AS qtext, aa.is_correct, sel.text AS picked,
               (SELECT GROUP_CONCAT(text SEPARATOR ' / ') FROM options WHERE question_id = q.id AND is_correct = 1) AS correct
               {$extra}
        FROM attempt_answers aa
        JOIN questions q ON q.id = aa.question_id
        LEFT JOIN options sel ON sel.id = aa.selected_option_id
        {$join}
        WHERE aa.attempt_id = ?
        ORDER BY q.position, q.id
    ");
    $brk->execute([$attemptId]);

    csv_header('dypp-attempt-' . $attemptId . '.csv');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['DY Patil Polytechnic, Ambi – Examination Breakdown']);
    fputcsv($out, []);
    fputcsv($out, ['Student', csv_safe($a['uname']), 'Roll Number', csv_safe($a['roll_no'] ?? '')]);
    fputcsv($out, ['Examination', csv_safe($a['qtitle'])]);
    $pct = $a['total_marks'] > 0 ? round($a['score'] * 100 / $a['total_marks'], 1) : 0;
    fputcsv($out, ['Score', $a['score'] . '/' . $a['total_marks'], 'Percent', $pct . '%']);
    fputcsv($out, []);
    $hdr = ['#', 'Question', 'Evaluated Answer', 'Correct Answer', 'Result'];
    if ($showCorr) $hdr[] = 'Admin Corrected';
    fputcsv($out, $hdr);
    $i = 1;
    foreach ($brk as $b) {
        $result = $b['is_correct'] ? 'Correct' : ($b['picked'] !== null ? 'Wrong' : 'Skipped');
        $row = [$i++, csv_safe($b['qtext']), csv_safe($b['picked'] ?? '— skipped —'), csv_safe($b['correct'] ?? ''), $result];
        if ($showCorr) $row[] = !empty($b['is_corrected']) ? 'Yes (Orig: ' . csv_safe($b['orig_text'] ?? 'skipped') . ')' : 'No';
        fputcsv($out, $row);
    }
    fclose($out);
    exit;
}

// ==================== SINGLE ATTEMPT PRINTABLE PDF (STAFF ONLY) ====================
if ($type === 'pdf') {
    if (!$isStaff) {
        http_response_code(403);
        die('Detailed answer exports are restricted to authorized faculty administrators.');
    }
    $attemptId = (int) ($_GET['attempt'] ?? 0);
    $stmt = $pdo->prepare('
        SELECT a.*, u.name AS uname, u.roll_no, q.title AS qtitle, q.passing_percent
        FROM attempts a JOIN users u ON u.id = a.user_id JOIN quizzes q ON q.id = a.quiz_id
        WHERE a.id = ? LIMIT 1
    ');
    $stmt->execute([$attemptId]);
    $a = $stmt->fetch();
    if (!$a || ((($a['attempt_type'] ?? 'OFFICIAL') === 'ADMIN_TEST') && !$isSuperAdmin)) {
        http_response_code(403);
        die('Not authorized.');
    }

    $showCorr = $isSuperAdmin && db_has_column('attempt_answers', 'is_corrected');
    $extra = $showCorr ? ', aa.is_corrected, orig.text AS orig_text' : '';
    $join  = $showCorr ? ' LEFT JOIN options orig ON orig.id = aa.original_option_id' : '';

    $brk = $pdo->prepare("
        SELECT q.text AS qtext, aa.is_correct, sel.text AS picked, q.marks,
               (SELECT GROUP_CONCAT(text SEPARATOR ' / ') FROM options WHERE question_id = q.id AND is_correct = 1) AS correct
               {$extra}
        FROM attempt_answers aa
        JOIN questions q ON q.id = aa.question_id
        LEFT JOIN options sel ON sel.id = aa.selected_option_id
        {$join}
        WHERE aa.attempt_id = ?
        ORDER BY q.position, q.id
    ");
    $brk->execute([$attemptId]);
    $rows = $brk->fetchAll();

    $pct = $a['total_marks'] > 0 ? round($a['score'] * 100 / $a['total_marks'], 1) : 0;
    $passed = $pct >= (float) $a['passing_percent'];
    ?><!doctype html>
    <html lang="en"><head>
      <meta charset="utf-8">
      <title>Result Report · <?= e($a['qtitle']) ?> · DY Patil Polytechnic, Ambi</title>
      <style>
        @page { size: A4; margin: 1.2cm; }
        body { font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif; color: #171717; margin: 0; padding: 20px; }
        .header { display: flex; justify-content: space-between; align-items: center; border-bottom: 3px solid #8B1020; padding-bottom: 12px; margin-bottom: 18px; }
        .header img { height: 48px; width: auto; object-fit: contain; }
        h1 { font-size: 19px; margin: 0; color: #8B1020; }
        .sub { color: #5C6370; font-size: 12.5px; }
        .grid { display: grid; grid-template-columns: repeat(4, 1fr); gap: 10px; margin: 16px 0; }
        .box { border: 1px solid #E5E5E7; border-top: 3px solid #8B1020; border-radius: 8px; padding: 10px 12px; }
        .lbl { font-size: 10px; color: #5C6370; text-transform: uppercase; letter-spacing: 0.05em; font-weight: 700; }
        .val { font-size: 18px; font-weight: 700; margin-top: 3px; }
        .badge { display: inline-block; padding: 2px 9px; border-radius: 999px; font-size: 11px; font-weight: 700; }
        .ok { background: #DCFCE7; color: #166534; }
        .bad { background: #FEE2E2; color: #991B1B; }
        .warn { background: #FEF3C7; color: #92400E; }
        table { width: 100%; border-collapse: collapse; margin-top: 12px; font-size: 12.5px; }
        th, td { border-bottom: 1px solid #E5E5E7; padding: 7px 8px; text-align: left; vertical-align: top; }
        th { background: #F7F7F8; text-transform: uppercase; font-size: 10.5px; letter-spacing: 0.04em; color: #5C6370; }
        .toolbar { margin-bottom: 14px; }
        .toolbar button { background: #8B1020; color: #fff; border: 0; padding: 8px 14px; border-radius: 6px; font-size: 13px; cursor: pointer; font-weight: 600; }
        @media print { .toolbar { display: none; } body { padding: 0; } }
      </style>
    </head>
    <body>
      <div class="toolbar"><button onclick="window.print()">Print / Save as PDF</button></div>
      <div class="header">
        <div>
          <h1>Examination Result Report</h1>
          <div class="sub"><?= e($a['qtitle']) ?></div>
        </div>
        <img src="<?= e(base_url('assets/img/DYPatilLogo.jpeg')) ?>" alt="DY Patil Polytechnic, Ambi">
      </div>
      <div class="grid">
        <div class="box"><div class="lbl">Student</div><div class="val" style="font-size:14px"><?= e($a['uname']) ?></div><div class="sub"><?= e($a['roll_no'] ?: '—') ?></div></div>
        <div class="box"><div class="lbl">Score</div><div class="val"><?= (int) $a['score'] ?> / <?= (int) $a['total_marks'] ?></div></div>
        <div class="box"><div class="lbl">Percentage</div><div class="val"><?= $pct ?>%</div></div>
        <div class="box"><div class="lbl">Result (Pass <?= (int) $a['passing_percent'] ?>%)</div><div class="val"><span class="badge <?= $passed ? 'ok' : 'bad' ?>"><?= $passed ? 'PASS' : 'FAIL' ?></span></div></div>
      </div>
      <table>
        <thead><tr><th style="width:28px">#</th><th>Question</th><th>Evaluated Answer</th><th>Correct Answer</th><th>Result</th></tr></thead>
        <tbody>
        <?php $i = 1; foreach ($rows as $r): ?>
          <tr>
            <td><?= $i++ ?></td>
            <td><?= e($r['qtext']) ?></td>
            <td>
              <?= e($r['picked'] ?? '— skipped —') ?>
              <?php if ($showCorr && !empty($r['is_corrected'])): ?>
                <br><span class="sub"><em>[Admin corrected; orig: <?= e($r['orig_text'] ?? 'skipped') ?>]</em></span>
              <?php endif; ?>
            </td>
            <td><?= e($r['correct'] ?? '') ?></td>
            <td><span class="badge <?= $r['is_correct'] ? 'ok' : ($r['picked'] !== null ? 'bad' : 'warn') ?>"><?= $r['is_correct'] ? 'Correct' : ($r['picked'] !== null ? 'Wrong' : 'Skipped') ?></span></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
      <script>window.onload = () => setTimeout(() => window.print(), 350);</script>
    </body></html>
    <?php
    exit;
}

http_response_code(400);
echo 'Unknown export type.';
