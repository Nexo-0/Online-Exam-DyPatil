<?php
/**
 * Repeatable Local QA Regression Suite (CLI-only, disposable DB `oes_qa_reg_tmp`).
 * NEVER touches `online_exam_system`.
 *
 * Usage:
 *   php tests/qa_regression.php
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    die('CLI access only.');
}

$root = dirname(__DIR__);
$tmpDb = 'oes_qa_reg_tmp';
$pass = 0; $fail = 0;

function t(string $id, bool $cond, string $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "PASS [{$id}]" . ($detail ? " {$detail}" : '') . "\n"; }
    else       { $fail++; echo "FAIL [{$id}]" . ($detail ? " {$detail}" : '') . "\n"; }
}

$rootPdo = new PDO('mysql:host=127.0.0.1;port=3306;charset=utf8mb4', 'root', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$rootPdo->exec("DROP DATABASE IF EXISTS `{$tmpDb}`");
$rootPdo->exec("CREATE DATABASE `{$tmpDb}` DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

putenv('OES_DB_HOST=127.0.0.1');
putenv('OES_DB_PORT=3306');
putenv("OES_DB_NAME={$tmpDb}");
putenv('OES_DB_USER=root');
putenv('OES_DB_PASS=');
putenv('OES_DB_MIGRATION_USER=root');
putenv('OES_DB_MIGRATION_PASS=');
putenv('OES_ALLOWED_HOSTS=exam.example.edu,localhost');

try {
    // 1. Fresh DB bootstrap including Migration 011 & 012 (empty academic slate)
    $proc = proc_open([PHP_BINARY, $root . '/cli/init-fresh-db.php'], [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']], $pipes, $root, getenv());
    fclose($pipes[0]); $initOut = (string) stream_get_contents($pipes[1]); fclose($pipes[1]); fclose($pipes[2]); $initCode = proc_close($proc);
    t('MIG_001_012', $initCode === 0 && str_contains($initOut, '011_decimal_question_marks.sql: applied') && str_contains($initOut, '012_remove_unreferenced_seeded_subject.sql: applied'), "exit={$initCode}");

    require_once $root . '/includes/auth.php';
    require_once $root . '/includes/functions.php';
    require_once $root . '/includes/sql_runner.php';

    $pdo = db();
    // Verify decimal(6,2) on both questions.marks and master_questions.marks
    $qmType = (string) $pdo->query("SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA='{$tmpDb}' AND TABLE_NAME='questions' AND COLUMN_NAME='marks'")->fetchColumn();
    $mqType = (string) $pdo->query("SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA='{$tmpDb}' AND TABLE_NAME='master_questions' AND COLUMN_NAME='marks'")->fetchColumn();
    t('MIG_011_DECIMAL', strtolower($qmType) === 'decimal(6,2)' && strtolower($mqType) === 'decimal(6,2)', "q={$qmType}, mq={$mqType}");

    // Test Migration 011 rollback & re-apply
    $downSql = (string) file_get_contents($root . '/database/migrations/011_decimal_question_marks_down.sql');
    foreach (sql_split_statements($downSql) as $st) $pdo->exec($st);
    $qmDown = (string) $pdo->query("SELECT DATA_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA='{$tmpDb}' AND TABLE_NAME='questions' AND COLUMN_NAME='marks'")->fetchColumn();
    $upSql = (string) file_get_contents($root . '/database/migrations/011_decimal_question_marks.sql');
    foreach (sql_split_statements($upSql) as $st) $pdo->exec($st);
    $qmUp = (string) $pdo->query("SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA='{$tmpDb}' AND TABLE_NAME='questions' AND COLUMN_NAME='marks'")->fetchColumn();
    t('MIG_011_ROLLBACK', strtolower($qmDown) === 'tinyint' && strtolower($qmUp) === 'decimal(6,2)', "down={$qmDown}, reup={$qmUp}");

    // Verify fresh DB contains ZERO predefined subjects or syllabus units (Migration 012)
    $freshSubCnt = (int) $pdo->query('SELECT COUNT(*) FROM subjects')->fetchColumn();
    $freshUnitCnt = (int) $pdo->query('SELECT COUNT(*) FROM subject_units')->fetchColumn();
    t('MIG_012_EMPTY_ACADEMIC', $freshSubCnt === 0 && $freshUnitCnt === 0, "subjects={$freshSubCnt}, units={$freshUnitCnt}");

    // Verify cli/reset-fresh-db.php --dry-run clears subjects/subject_units & preserves schema_migrations/system_settings
    $rpDry = proc_open([PHP_BINARY, $root . '/cli/reset-fresh-db.php', '--dry-run'], [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']], $dryPipes, $root, getenv());
    fclose($dryPipes[0]); $dryOut = (string) stream_get_contents($dryPipes[1]); fclose($dryPipes[1]); fclose($dryPipes[2]);
    t('RESET_EMPTY_ACADEMIC_DRYRUN', proc_close($rpDry) === 0 && str_contains($dryOut, 'Dry run complete') && str_contains($dryOut, 'subject_units') && str_contains($dryOut, 'subjects'));

    // 2. Seed regression test fixture subject & syllabus units (do NOT rely on predefined 316313)
    $testCode = 'CS901';
    $pdo->prepare("INSERT INTO subjects (course_code, name, department, semester, scheme, is_active) VALUES (?, 'Regression Test Subject', 'Computer Engineering', 'Semester 6', 'K Scheme', 1)")
        ->execute([$testCode]);
    $subId = (int) $pdo->lastInsertId();
    $pdo->prepare("INSERT INTO subject_units (subject_id, unit_name, weightage_marks, sort_order, is_active, syllabus_enabled, allowed_topics_json) VALUES (?, 'Unit I - Introduction of AI and ML', 14.00, 1, 1, 1, NULL)")
        ->execute([$subId]);
    $pdo->prepare("INSERT INTO subject_units (subject_id, unit_name, weightage_marks, sort_order, is_active, syllabus_enabled, allowed_topics_json) VALUES (?, 'Unit III - Blockchain Technology', 12.00, 2, 1, 1, ?)")
        ->execute([$subId, json_encode(['3.1 Basics of Blockchain', '3.2 Blockchain Architecture', '3.3 Types of Blockchain'])]);
    $subRow = $pdo->query("SELECT id, course_code, name FROM subjects WHERE id = {$subId}")->fetch();

    // BUG-SUB-02: Case-insensitive unit & topic eligibility
    $rules = get_subject_syllabus_rules($pdo, $subId);
    t('SUB_UNIT_CASE', is_question_syllabus_eligible($rules, 'unit i - introduction of ai and ml', '1.1 Intro') === true);
    t('SUB_U3_EXCL', is_question_syllabus_eligible($rules, 'Unit III - Blockchain Technology', '3.4 Blockchain Applications') === false);

    // 3. BUG-SUB-01: Topic newline-only split keeps commas intact
    $subSrc = (string) file_get_contents($root . '/admin/subjects.php');
    t('SUB_NEWLINE_SPLIT', str_contains($subSrc, "preg_split('/\\r\\n|\\r|\\n/'") && str_contains($subSrc, "'edit_subject'"));

    // 4. BUG-CSV-01/02/03: Extract real importer helpers
    $impSrc = (string) file_get_contents($root . '/admin/import-questions.php');
    preg_match('/function normalize_csv_header[\s\S]*?function validate_subject_csv[\s\S]*?\n\}\n/', $impSrc, $m);
    $fnTmp = sys_get_temp_dir() . '/_oes_reg_imp.php';
    file_put_contents($fnTmp, "<?php\n" . $m[0]);
    require_once $fnTmp;

    $mkCsv = function(array $rows, bool $bom = false): string {
        $f = tempnam(sys_get_temp_dir(), 'regcsv_');
        $fp = fopen($f, 'w');
        if ($bom) fwrite($fp, "\xEF\xBB\xBF");
        foreach ($rows as $r) fputcsv($fp, $r);
        fclose($fp);
        return $f;
    };
    $hdr = ['question','option_a','option_b','option_c','option_d','correct_answer','explanation','subject','unit','topic','difficulty','marks','status'];
    $u1 = 'Unit I - Introduction of AI and ML';
    $qA = ['What is machine learning in AI?', 'Data-driven models', 'Static rules', 'BIOS', 'Cable', 'A', 'Exp A', $testCode, $u1, '1.1 Intro', 'easy', '1.5', 'active'];
    $qB = ['Which algorithm classifies labeled data?', 'Supervised learning', 'DNS', 'ICMP', 'ARP', 'A', 'Exp B', $testCode, $u1, '1.1 Intro', 'medium', '0.5', 'active'];
    $qC = ['Define reinforcement learning reward?', 'Feedback signal', 'HTML tag', 'CSS rule', 'SQL join', 'A', 'Exp C', $testCode, $u1, '1.1 Intro', 'hard', '2', 'active'];

    // Wrong subject rejected (BUG-CSV-02)
    $wrong = $qA; $wrong[7] = '316314 Software Testing';
    $f = $mkCsv([$hdr, $wrong]);
    $rw = validate_subject_csv($f, $pdo, $subRow, 'merge'); unlink($f);
    t('CSV_SUBJECT_MISMATCH', count($rw['rejected']) === 1 && str_contains($rw['rejected'][0]['errors'][0], 'Subject mismatch'));

    // Invalid diff, marks, status rejected (BUG-CSV-03)
    $invD = $qA; $invD[10] = 'extreme';
    $invM = $qA; $invM[11] = '-5';
    $invS = $qA; $invS[12] = 'draft';
    $invN = $qA; $invN[12] = 'inactive';
    $f = $mkCsv([$hdr, $invD, $invM, $invS, $invN]);
    $ri = validate_subject_csv($f, $pdo, $subRow, 'merge'); unlink($f);
    t('CSV_STRICT_FIELDS', count($ri['new_valid']) === 0 && count($ri['rejected']) === 4, 'rej=' . count($ri['rejected']));

    // Punctuation near-duplicate WARNING (not silently dropped!)
    $qAp = $qA; $qAp[0] = 'What is machine learning in AI';
    $f = $mkCsv([$hdr, $qA, $qAp]);
    $rp = validate_subject_csv($f, $pdo, $subRow, 'merge'); unlink($f);
    t('CSV_NEAR_DUP_WARN', count($rp['new_valid']) === 2 && count($rp['warnings']) === 1, 'new=' . count($rp['new_valid']) . ' warn=' . count($rp['warnings']));

    // Seed qA & qB active (with fractional marks 1.5 and 0.5)
    $ins = $pdo->prepare('INSERT INTO master_questions (subject_id,course_code,question,option_a,option_b,option_c,option_d,correct_answer,explanation,subject,unit,topic,difficulty,marks,status,content_hash) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
    foreach ([$qA, $qB] as $r) {
        $ins->execute([$subId,$testCode,$r[0],$r[1],$r[2],$r[3],$r[4],$r[5],$r[6],$testCode,$r[8],$r[9],$r[10],(float)$r[11],'active',normalize_question_hash($r[0])]);
    }
    $idA = (int) $pdo->query("SELECT id FROM master_questions WHERE question='" . $qA[0] . "'")->fetchColumn();
    $savedMarkA = (float) $pdo->query("SELECT marks FROM master_questions WHERE id={$idA}")->fetchColumn();
    t('CSV_FRAC_MARKS_DB', $savedMarkA === 1.5, "marks={$savedMarkA}");

    // BUG-CSV-01 Replace mode: (a) ONLY existing, (b) ONLY new, (c) MIXED (keep qA, retire qB, add qC)
    $f = $mkCsv([$hdr, $qA, $qB]);
    $rOnlyEx = validate_subject_csv($f, $pdo, $subRow, 'replace'); unlink($f);
    t('CSV_REPLACE_ONLY_EXIST', count($rOnlyEx['keep_active']) === 2 && count($rOnlyEx['new_valid']) === 0 && $rOnlyEx['retire_absent_count'] === 0);

    $f = $mkCsv([$hdr, $qC]);
    $rOnlyNew = validate_subject_csv($f, $pdo, $subRow, 'replace'); unlink($f);
    t('CSV_REPLACE_ONLY_NEW', count($rOnlyNew['keep_active']) === 0 && count($rOnlyNew['new_valid']) === 1 && $rOnlyNew['retire_absent_count'] === 2);

    $f = $mkCsv([$hdr, $qA, $qC]);
    $rMixed = validate_subject_csv($f, $pdo, $subRow, 'replace'); unlink($f);
    t('CSV_REPLACE_MIXED', count($rMixed['keep_active']) === 1 && count($rMixed['new_valid']) === 1 && $rMixed['retire_absent_count'] === 1);

    // Transaction rollback verification
    $pdo->beginTransaction();
    $pdo->exec("UPDATE master_questions SET status='inactive' WHERE id={$idA}");
    $pdo->rollBack();
    $stillActive = (string) $pdo->query("SELECT status FROM master_questions WHERE id={$idA}")->fetchColumn();
    t('TX_ROLLBACK', $stillActive === 'active');

    // 5. BUG-QUIZ-01, BUG-MB-03, BUG-MB-01, BUG-UI-02 static checks
    $qzSrc = (string) file_get_contents($root . '/admin/quizzes.php');
    $nv = substr($qzSrc, (int) strpos($qzSrc, "if (\$action === 'new_version'"), 1600);
    t('QUIZ_NEW_VERSION_PM', str_contains($nv, 'passing_marks'));
    t('QUIZ_LIST_ACTIVE_ONLY', str_contains($qzSrc, 'WHERE quiz_id = q.id AND is_active = 1) AS qcount'));

    $mbSrc = (string) file_get_contents($root . '/admin/master-bank.php');
    t('MB_DEFER_SAFE', str_contains($mbSrc, 'bootstrap.Modal.getOrCreateInstance') && !str_contains($mbSrc, 'new window.bootstrap.Modal'));
    t('MB_FRAC_MARKS_CODE', !str_contains($mbSrc, 'max(1, (int) round((float) ($targetQuiz[\'marks_per_question\']'));
    t('MB_MANUAL_PERSIST', str_contains($mbSrc, 'sessionStorage.setItem(storageKey'));

    $usSrc = (string) file_get_contents($root . '/admin/users.php');
    $tcSrc = (string) file_get_contents($root . '/superadmin/teachers.php');
    t('UI_MODALS_DEFER_SAFE', !str_contains($usSrc, 'new window.bootstrap.Modal') && !str_contains($tcSrc, 'new window.bootstrap.Modal'));

    $qsSrc = (string) file_get_contents($root . '/admin/questions.php');
    t('Q_IMPORT_ROUTING', str_contains($qsSrc, "import-questions.php?subject=") && str_contains($qsSrc, '$quizAttemptCount > 0'));
    t('IMP_QUIZ_PARAM', str_contains($impSrc, "\$_GET['quiz']"));

    // 6. BUG-EXAM-01 & BUG-EXAM-02
    $teSrc = (string) file_get_contents($root . '/take-exam.php');
    t('EXAM_DECIMAL_AND_LOCK', str_contains($teSrc, 'SELECT id FROM users WHERE id = ? FOR UPDATE') && str_contains($teSrc, '$displayMarksPerQ'));

    // 7. BUG-SEC-01 & BUG-SEC-02 & BUG-REVIEW-01 (Host allow-list, ports, HTTPS redirect & Docker propagation)
    t('SEC_HOST_VALID', validate_http_host('exam.example.edu') === 'exam.example.edu'
        && validate_http_host('EXAM.EXAMPLE.EDU:443') === 'exam.example.edu:443'
        && validate_http_host('evil.attacker.com') === 'localhost'
        && validate_http_host('evil.attacker.com:443') === 'localhost'
        && validate_http_host('exam.example.edu.evil.com') === 'localhost'
        && validate_http_host('exam.example.edu:0') === 'localhost'
        && validate_http_host('exam.example.edu:99999') === 'localhost'
        && validate_http_host('exam.example.edu:080') === 'localhost'
        && validate_http_host('exam.example.edu:abc') === 'localhost'
        && validate_http_host('user@exam.example.edu') === 'localhost'
        && validate_http_host('exam.example.edu/path') === 'localhost'
        && validate_http_host('-bad.com') === 'localhost'
        && validate_http_host('a..b.com') === 'localhost'
        && validate_http_host("exam.example.edu\r\nX-Injected: 1") === 'localhost');

    t('SEC_HTTPS_REDIRECT_HELPER',
        build_https_redirect_url('exam.example.edu', '/login.php?x=1') === 'https://exam.example.edu/login.php?x=1'
        && build_https_redirect_url('exam.example.edu:8443', '/dashboard.php') === 'https://exam.example.edu:8443/dashboard.php'
        && build_https_redirect_url('exam.example.edu', '//evil.com/phish') === 'https://exam.example.edu/'
        && build_https_redirect_url('exam.example.edu', "/ok\r\nInjected: 1") === 'https://exam.example.edu/'
        && build_https_redirect_url('exam.example.edu', '\\evil') === 'https://exam.example.edu/'
        && build_https_redirect_url('evil.attacker.com', '/login.php') === null
        && build_https_redirect_url('exam.example.edu:99999', '/login.php') === null
        && build_https_redirect_url('', '/login.php') === null);

    // Explicit host:port pinning test in isolated subprocess
    $pinEnv = getenv();
    $pinEnv['OES_ALLOWED_HOSTS'] = 'staging-exam.kunalpetare.in,localhost:8080';
    $pinCode = <<<'PHP'
require 'includes/auth.php';
$ok = is_allowed_http_host('staging-exam.kunalpetare.in')
   && is_allowed_http_host('staging-exam.kunalpetare.in:443')
   && is_allowed_http_host('localhost:8080')
   && !is_allowed_http_host('localhost:9090')
   && !is_allowed_http_host('localhost')
   && !is_allowed_http_host('evil.attacker.com')
   && build_https_redirect_url('staging-exam.kunalpetare.in', '/login.php') === 'https://staging-exam.kunalpetare.in/login.php'
   && build_https_redirect_url('localhost:9090', '/login.php') === null;
exit($ok ? 0 : 1);
PHP;
    $pinProc = proc_open([PHP_BINARY, '-r', $pinCode], [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']], $pinPipes, $root, $pinEnv);
    fclose($pinPipes[0]); fclose($pinPipes[1]); fclose($pinPipes[2]);
    t('SEC_HOST_PORT_PIN', proc_close($pinProc) === 0);

    // Real HTTP integration test for HTTPS redirect & invalid Host rejection (400)
    $hEnv = getenv();
    $hEnv['OES_FORCE_HTTPS'] = 'true';
    $hEnv['OES_TRUST_PROXY'] = 'true';
    $hEnv['OES_ALLOWED_HOSTS'] = 'staging-exam.kunalpetare.in';
    $hPort = 18097;
    $hProc = proc_open([PHP_BINARY, '-S', "127.0.0.1:{$hPort}", '-t', $root], [0=>['pipe','r'],1=>['file','NUL','a'],2=>['file','NUL','a']], $hPipes, $root, $hEnv);
    fclose($hPipes[0]);
    try {
        $ready = false;
        for ($i = 0; $i < 30; $i++) {
            $fp = @fsockopen('127.0.0.1', $hPort, $en, $es, 0.2);
            if ($fp) { fclose($fp); $ready = true; break; }
            usleep(100000);
        }
        $rawHttp = function (string $path, array $hdrs) use ($hPort): array {
            $fp = fsockopen('127.0.0.1', $hPort, $en, $es, 5);
            $req = "GET {$path} HTTP/1.1\r\n" . implode("\r\n", $hdrs) . "\r\nConnection: close\r\n\r\n";
            fwrite($fp, $req);
            $resp = stream_get_contents($fp) ?: '';
            fclose($fp);
            [$head, $body] = array_pad(explode("\r\n\r\n", $resp, 2), 2, '');
            $status = 0;
            if (preg_match('#^HTTP/\d\.\d\s+(\d{3})#', $head, $m)) $status = (int) $m[1];
            $loc = '';
            if (preg_match('/^Location:\s*(.+)$/mi', $head, $m)) $loc = trim($m[1]);
            return ['status' => $status, 'location' => $loc, 'body' => $body];
        };
        $rValidRedir = $rawHttp('/login.php', ['Host: staging-exam.kunalpetare.in']);
        $rEvilHttp   = $rawHttp('/login.php', ['Host: evil.attacker.com']);
        $rEvilHttps  = $rawHttp('/login.php', ['Host: evil.attacker.com', 'X-Forwarded-Proto: https']);
        $rBadPort    = $rawHttp('/login.php', ['Host: staging-exam.kunalpetare.in:99999']);
        $rValidHttps = $rawHttp('/login.php', ['Host: staging-exam.kunalpetare.in', 'X-Forwarded-Proto: https']);
        $rHealth     = $rawHttp('/health.php', ['Host: 127.0.0.1:' . $hPort]);
        $httpOk = $ready
            && $rValidRedir['status'] === 301 && $rValidRedir['location'] === 'https://staging-exam.kunalpetare.in/login.php'
            && $rEvilHttp['status'] === 400 && $rEvilHttp['location'] === ''
            && $rEvilHttps['status'] === 400
            && $rBadPort['status'] === 400
            && $rValidHttps['status'] === 200
            && in_array($rHealth['status'], [200, 503], true) && str_contains($rHealth['body'], '"ok":');
        t('SEC_HTTP_HOST_ENFORCE', $httpOk, "redir={$rValidRedir['status']}:{$rValidRedir['location']} evilH={$rEvilHttp['status']} evilS={$rEvilHttps['status']} badP={$rBadPort['status']} okS={$rValidHttps['status']} hp={$rHealth['status']}");
    } finally {
        $hst = proc_get_status($hProc);
        if ($hst['running']) {
            if (DIRECTORY_SEPARATOR === '\\') exec('taskkill /PID ' . (int) $hst['pid'] . ' /T /F >NUL 2>&1');
            else proc_terminate($hProc);
        }
        proc_close($hProc);
    }

    // Fail-safe check: empty OES_ALLOWED_HOSTS with OES_FORCE_HTTPS=true MUST fail closed (never allow arbitrary hosts)
    $fcEnv = getenv();
    $fcEnv['OES_FORCE_HTTPS'] = 'true';
    $fcEnv['OES_ALLOWED_HOSTS'] = '';
    $fcCode = <<<'PHP'
require 'includes/auth.php';
$ok = !is_allowed_http_host('staging-exam.kunalpetare.in')
   && !is_allowed_http_host('evil.attacker.com')
   && build_https_redirect_url('staging-exam.kunalpetare.in', '/login.php') === null;
exit($ok ? 0 : 1);
PHP;
    $fcProc = proc_open([PHP_BINARY, '-r', $fcCode], [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']], $fcPipes, $root, $fcEnv);
    fclose($fcPipes[0]); fclose($fcPipes[1]); fclose($fcPipes[2]);
    t('SEC_EMPTY_ALLOWLIST_FAIL_CLOSED', proc_close($fcProc) === 0);

    // Local dev compatibility: OES_FORCE_HTTPS=false with empty OES_ALLOWED_HOSTS allows valid localhost
    $devEnv = getenv();
    $devEnv['OES_FORCE_HTTPS'] = 'false';
    $devEnv['OES_ALLOWED_HOSTS'] = '';
    $devCode = "require 'includes/auth.php'; exit(is_allowed_http_host('localhost') && !is_allowed_http_host('evil..com') ? 0 : 1);";
    $devProc = proc_open([PHP_BINARY, '-r', $devCode], [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']], $devPipes, $root, $devEnv);
    fclose($devPipes[0]); fclose($devPipes[1]); fclose($devPipes[2]);
    t('SEC_DEV_EMPTY_ALLOWLIST_OK', proc_close($devProc) === 0);

    // Real HTTP fail-closed test (OES_FORCE_HTTPS=true + empty OES_ALLOWED_HOSTS -> HTTP 500)
    $fcPort = 18096;
    $fcSrv = proc_open([PHP_BINARY, '-S', "127.0.0.1:{$fcPort}", '-t', $root], [0=>['pipe','r'],1=>['file','NUL','a'],2=>['file','NUL','a']], $fcSrvPipes, $root, $fcEnv);
    fclose($fcSrvPipes[0]);
    try {
        $readyFc = false;
        for ($i = 0; $i < 30; $i++) {
            $fp = @fsockopen('127.0.0.1', $fcPort, $en, $es, 0.2);
            if ($fp) { fclose($fp); $readyFc = true; break; }
            usleep(100000);
        }
        $fp = $readyFc ? fsockopen('127.0.0.1', $fcPort, $en, $es, 5) : false;
        $fcStatus = 0; $fcLoc = '';
        if ($fp) {
            fwrite($fp, "GET /login.php HTTP/1.1\r\nHost: staging-exam.kunalpetare.in\r\nConnection: close\r\n\r\n");
            $resp = stream_get_contents($fp) ?: '';
            fclose($fp);
            if (preg_match('#^HTTP/\d\.\d\s+(\d{3})#', $resp, $m)) $fcStatus = (int) $m[1];
            if (preg_match('/^Location:\s*(.+)$/mi', $resp, $m)) $fcLoc = trim($m[1]);
        }
        t('SEC_HTTP_EMPTY_ALLOWLIST_500', $fcStatus === 500 && $fcLoc === '', "status={$fcStatus}");
    } finally {
        $st = proc_get_status($fcSrv);
        if ($st['running']) {
            if (DIRECTORY_SEPARATOR === '\\') exec('taskkill /PID ' . (int) $st['pid'] . ' /T /F >NUL 2>&1');
            else proc_terminate($fcSrv);
        }
        proc_close($fcSrv);
    }

    // Docker / staging env propagation + hardened Nginx static checks
    $envEx = (string) file_get_contents($root . '/.env.example');
    $dcSrc = (string) file_get_contents($root . '/docker-compose.yml');
    $shSrc = (string) file_get_contents($root . '/docker/deploy-staging-ec2.sh');
    $authSrc = (string) file_get_contents($root . '/includes/auth.php');
    t('DOCKER_ALLOWED_HOSTS_WIRE',
        str_contains($envEx, 'OES_ALLOWED_HOSTS=staging-exam.kunalpetare.in')
        && str_contains($dcSrc, 'OES_ALLOWED_HOSTS: ${OES_ALLOWED_HOSTS:-}')
        && str_contains($shSrc, 'OES_ALLOWED_HOSTS=${DOMAIN}')
        && str_contains($shSrc, "CUR_ALLOWED_HOSTS=")
        && !str_contains($authSrc, "header('Location: https://' . \$host"));

    t('NGINX_HOST_HARDENING',
        str_contains($shSrc, 'listen 80 default_server;')
        && str_contains($shSrc, 'listen 443 ssl default_server;')
        && str_contains($shSrc, 'return 301 https://${DOMAIN}\$request_uri;')
        && !str_contains($shSrc, 'return 301 https://\$host')
        && str_contains($shSrc, 'if (\$http_host !~* "^${DOMAIN_RE}(:443)?\$") { return 400; }')
        && str_contains($shSrc, 'proxy_set_header Host ${DOMAIN};')
        && !str_contains($shSrc, 'proxy_set_header Host \$host;')
        && str_contains($shSrc, 'location ^~ /.well-known/acme-challenge/'));

    // Test actual .env update logic from deploy-staging-ec2.sh (missing, empty, quoted-empty, custom)
    $bashBin = is_file('C:\\Program Files\\Git\\bin\\bash.exe') ? 'C:\\Program Files\\Git\\bin\\bash.exe' : 'bash';
    $startPos = strpos($shSrc, '  CUR_ALLOWED_HOSTS=');
    $endPos   = $startPos !== false ? strpos($shSrc, '  chmod 600 "$APP_DIR/.env"', $startPos) : false;
    $snippet  = ($startPos !== false && $endPos !== false) ? substr($shSrc, $startPos, $endPos - $startPos) : '';
    $envTestScript = <<<BASH
set -euo pipefail
DOMAIN="staging-exam.kunalpetare.in"
run_update() {
  local APP_DIR="\$1"
{$snippet}
}
TDIR="\$(mktemp -d)"
trap 'rm -rf "\$TDIR"' EXIT

# 1. Missing key (twice for idempotence)
printf 'OES_DB_PASS=keep_secret_1\nOES_FORCE_HTTPS=true\n' > "\$TDIR/.env"
run_update "\$TDIR" >/dev/null
run_update "\$TDIR" >/dev/null
grep -qx 'OES_DB_PASS=keep_secret_1' "\$TDIR/.env"
test "\$(grep -c '^OES_ALLOWED_HOSTS=' "\$TDIR/.env")" -eq 1
grep -qx 'OES_ALLOWED_HOSTS=staging-exam.kunalpetare.in' "\$TDIR/.env"

# 2. Empty value
printf 'OES_DB_PASS=keep_secret_2\nOES_ALLOWED_HOSTS=\n' > "\$TDIR/.env"
run_update "\$TDIR" >/dev/null
run_update "\$TDIR" >/dev/null
grep -qx 'OES_DB_PASS=keep_secret_2' "\$TDIR/.env"
test "\$(grep -c '^OES_ALLOWED_HOSTS=' "\$TDIR/.env")" -eq 1
grep -qx 'OES_ALLOWED_HOSTS=staging-exam.kunalpetare.in' "\$TDIR/.env"

# 3. Double-quoted empty & single-quoted empty
printf 'OES_DB_PASS=keep_secret_3\nOES_ALLOWED_HOSTS=""\n' > "\$TDIR/.env"
run_update "\$TDIR" >/dev/null
grep -qx 'OES_DB_PASS=keep_secret_3' "\$TDIR/.env"
grep -qx 'OES_ALLOWED_HOSTS=staging-exam.kunalpetare.in' "\$TDIR/.env"

printf "OES_DB_PASS=keep_secret_4\nOES_ALLOWED_HOSTS=''\n" > "\$TDIR/.env"
run_update "\$TDIR" >/dev/null
grep -qx 'OES_DB_PASS=keep_secret_4' "\$TDIR/.env"
grep -qx 'OES_ALLOWED_HOSTS=staging-exam.kunalpetare.in' "\$TDIR/.env"

# 4. Existing non-empty custom allow-list preserved verbatim
printf 'OES_DB_PASS=keep_secret_5\nOES_ALLOWED_HOSTS=custom.example.edu,staging-exam.kunalpetare.in\n' > "\$TDIR/.env"
run_update "\$TDIR" >/dev/null
grep -qx 'OES_DB_PASS=keep_secret_5' "\$TDIR/.env"
grep -qx 'OES_ALLOWED_HOSTS=custom.example.edu,staging-exam.kunalpetare.in' "\$TDIR/.env"
echo "ENV_OK"
BASH;
    $ep = proc_open([$bashBin, '-s'], [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']], $epPipes, $root);
    fwrite($epPipes[0], $envTestScript);
    fclose($epPipes[0]);
    $epOut = trim((string) stream_get_contents($epPipes[1]));
    $epErr = trim((string) stream_get_contents($epPipes[2]));
    fclose($epPipes[1]); fclose($epPipes[2]);
    $epRc = proc_close($ep);
    t('ENV_UPDATE_MISSING_EMPTY_CUSTOM', $snippet !== '' && $epRc === 0 && str_contains($epOut, 'ENV_OK'), "rc={$epRc}" . ($epErr ? " err={$epErr}" : ''));

    t('SEC_REQ_TEACHER_MFA_403', str_contains($authSrc, 'unauthorized_teacher_access') && str_contains($authSrc, "empty(\$_SESSION['super_admin_mfa_ok'])"));

    // 8. Fractional marks/score display & calculation audit (all affected pages)
    t('FRAC_FORMAT_HELPER', format_score(4.5) === '4.5' && format_score(3.00) === '3' && format_score(1.25) === '1.25');
    $fracPages = [
        'exam-instructions.php'   => '$displayTotalMarks',
        'export.php'              => "format_score(\$a['score'])",
        'history.php'             => "format_score(\$r['score'])",
        'leaderboard.php'         => "format_score(\$r['total_score'])",
        'admin/questions.php'     => 'step="0.25"',
        'admin/retakes.php'       => "format_score(\$r['score'])",
        'superadmin/retakes.php'  => "format_score(\$r['score'])",
        'superadmin/test-lab.php' => "format_score(\$th['score'])",
    ];
    $badIntCast = [];
    foreach ($fracPages as $rel => $needle) {
        $src = (string) file_get_contents($root . '/' . $rel);
        if (!str_contains($src, $needle)) {
            $badIntCast[] = "{$rel}:missing";
        }
        if (preg_match('/\(int\)\s*\$\w+\[\'(?:score|total_marks|total_score|marks)\'\]/', $src)) {
            $badIntCast[] = "{$rel}:int_cast";
        }
    }
    $tlSrc = (string) file_get_contents($root . '/superadmin/test-lab.php');
    t('FRAC_NO_INT_CASTS', count($badIntCast) === 0, $badIntCast ? implode(',', $badIntCast) : 'all_clean');
    t('FRAC_TEST_LAB_CALC', str_contains($tlSrc, "marks_per_question") && str_contains($tlSrc, "(float) \$r['marks']") && !str_contains($tlSrc, "(int) \$r['marks']"));

    // 9. Single-button fullscreen flow static assertions
    $eiSrc = (string) file_get_contents($root . '/exam-instructions.php');
    $jsSrc = (string) file_get_contents($root . '/assets/js/app.js');
    t('FS_SINGLE_BUTTON_FLOW',
        str_contains($eiSrc, 'Start Exam in Fullscreen')
        && !str_contains($eiSrc, 'fsHandled = true')
        && str_contains($eiSrc, 'fetch(f.action')
        && str_contains($eiSrc, 'window.initExamEngine')
        && !str_contains($teSrc, 'fsPromptBar')
        && !str_contains($teSrc, 'enterFullscreenBtn')
        && str_contains($jsSrc, 'window.initExamEngine = initExamEngine')
        && str_contains($jsSrc, "sendEvent('fullscreen_exit'"));

    // 10. Timezone synchronization: MariaDB session NOW() MUST match PHP strtotime()/time() even on UTC containers
    $dbNowStr = (string) $pdo->query('SELECT NOW()')->fetchColumn();
    $tzDelta = abs(time() - strtotime($dbNowStr));
    t('DB_TZ_SYNC', $tzDelta <= 5, "db_now={$dbNowStr}, delta_sec={$tzDelta}, offset=" . db_timezone_offset());

    @unlink($fnTmp);
} finally {
    $rootPdo->exec("DROP DATABASE IF EXISTS `{$tmpDb}`");
    echo "Cleaned up disposable DB `{$tmpDb}`.\n";
}

echo "\nREGRESSION SUMMARY: {$pass} PASS, {$fail} FAIL\n";
exit($fail > 0 ? 1 : 0);
