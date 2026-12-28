<?php
/**
 * Teacher Admin — Subject-Isolated Reusable Master Question Bank CSV Import & Replace.
 *
 * Modes:
 *   - merge   : Adds new valid questions and explicitly confirmed eligible retired matches.
 *               Matching active questions are reported as duplicates and skipped.
 *   - replace : Atomically keeps confirmed overlapping active questions in-place (content/key
 *               preserved), inserts valid new questions, reactivates confirmed eligible retired
 *               questions, and retires ONLY active questions absent from the replacement CSV.
 *               Rolls back completely on any failure.
 */
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

$admin = require_teacher();
$pdo   = db();
$errors = [];
$preview = null;

$subjects = $pdo->query('SELECT id, course_code, name FROM subjects WHERE is_active = 1 ORDER BY course_code ASC')->fetchAll();
$selectedSubjectId = (int) ($_GET['subject'] ?? $_POST['subject_id'] ?? 0);
$selectedMode = (($_GET['mode'] ?? $_POST['mode'] ?? 'merge') === 'replace') ? 'replace' : 'merge';

// Support ?quiz=<id> routing by resolving the exam's subject_id automatically (BUG-Q-01)
if ($selectedSubjectId <= 0 && !empty($_GET['quiz'])) {
    $qLook = $pdo->prepare('SELECT subject_id FROM quizzes WHERE id = ? LIMIT 1');
    $qLook->execute([(int) $_GET['quiz']]);
    $resolvedSid = (int) $qLook->fetchColumn();
    if ($resolvedSid > 0) {
        $selectedSubjectId = $resolvedSid;
    }
}

function normalize_csv_header(string $h): string
{
    $h = preg_replace('/^\xEF\xBB\xBF/', '', $h) ?? $h;
    return strtolower(trim(str_replace([' ', '-'], '_', $h)));
}

function strip_utf8_bom(string $s): string
{
    return preg_replace('/^\xEF\xBB\xBF/', '', $s) ?? $s;
}

function normalize_question_hash(string $q): string
{
    $norm = preg_replace('/\s+/u', ' ', mb_strtolower(trim($q))) ?? '';
    return hash('sha256', $norm);
}

/**
 * Secondary punctuation/smart-quote-collapsed hash used strictly to flag
 * possible near-duplicates for human review (never silently drops questions).
 */
function normalize_question_punct_hash(string $q): string
{
    $s = str_replace(
        ["\xE2\x80\x98", "\xE2\x80\x99", "\xE2\x80\x9C", "\xE2\x80\x9D", "\xC2\xA0"],
        ["'", "'", '"', '"', ' '],
        mb_strtolower(trim($q))
    );
    $s = preg_replace('/[^a-z0-9]+/u', ' ', $s) ?? '';
    $s = trim(preg_replace('/\s+/u', ' ', $s) ?? '');
    return hash('sha256', $s);
}

function csv_subject_matches(string $rawSubject, array $subjectRow): bool
{
    $s = mb_strtolower(trim($rawSubject));
    if ($s === '') {
        return true; // Optional column when blank — inherits selected canonical subject
    }
    $code = mb_strtolower(trim((string) $subjectRow['course_code']));
    $name = mb_strtolower(trim((string) $subjectRow['name']));
    $combined = $name . ' (' . $code . ')';
    $combinedRev = $code . ' - ' . $name;

    if ($s === $code || $s === $name || $s === $combined || $s === $combinedRev) {
        return true;
    }
    // Accept strings that explicitly contain this exact course code as a whole token
    if ($code !== '' && preg_match('/(?<![a-z0-9])' . preg_quote($code, '/') . '(?![a-z0-9])/i', $s)) {
        return true;
    }
    return false;
}

function validate_subject_csv(string $tmpPath, PDO $pdo, array $subjectRow, string $mode = 'merge'): array
{
    $fp = fopen($tmpPath, 'r');
    if (!$fp) return ['error' => 'Could not read uploaded CSV file.'];

    $hdrRow = fgetcsv($fp);
    if (!$hdrRow) { fclose($fp); return ['error' => 'Uploaded CSV file is empty.']; }

    $headers = array_map('normalize_csv_header', $hdrRow);
    $required = ['question', 'option_a', 'option_b', 'option_c', 'option_d', 'correct_answer'];
    $missing = array_diff($required, $headers);
    if ($missing) {
        fclose($fp);
        return ['error' => 'Missing required CSV columns: ' . implode(', ', $missing)];
    }

    $subId = (int) $subjectRow['id'];
    $syllabusRules = get_subject_syllabus_rules($pdo, $subId);

    $existingByHash = [];
    $existingByPunct = [];
    $currentActiveIds = [];
    $exStmt = $pdo->prepare('
        SELECT id, status, content_hash, question, option_a, option_b, option_c, option_d,
               correct_answer, unit, topic, difficulty, marks
        FROM master_questions
        WHERE subject_id = ?
    ');
    $exStmt->execute([$subId]);
    foreach ($exStmt->fetchAll() as $ex) {
        $eid = (int) $ex['id'];
        if ($ex['status'] === 'active') {
            $currentActiveIds[$eid] = true;
        }
        $existingByHash[(string) $ex['content_hash']] = $ex;
        $normHash = normalize_question_hash((string) $ex['question']);
        if (!isset($existingByHash[$normHash])) {
            $existingByHash[$normHash] = $ex;
        }
        $pHash = normalize_question_punct_hash((string) $ex['question']);
        if (!isset($existingByPunct[$pHash])) {
            $existingByPunct[$pHash] = $ex;
        }
    }

    $idx = array_flip($headers);
    $seenExact = [];
    $seenPunct = [];
    $newValid = [];
    $keepActive = [];
    $activeDupes = [];
    $retiredEligible = [];
    $rejected = [];
    $warnings = [];
    $rowNum = 1;
    $letters = ['A', 'B', 'C', 'D'];
    $letterMap = ['a'=>0,'b'=>1,'c'=>2,'d'=>3,'option_a'=>0,'option_b'=>1,'option_c'=>2,'option_d'=>3,'1'=>0,'2'=>1,'3'=>2,'4'=>3];
    $validActiveStatus = ['1', 'active', 'yes', 'enabled'];
    $validInactiveStatus = ['0', 'inactive', 'no', 'disabled'];

    while (($row = fgetcsv($fp)) !== false) {
        $rowNum++;
        if (!array_filter($row, fn($c) => trim(strip_utf8_bom((string) $c)) !== '')) continue;

        $get = fn(string $c): string => isset($idx[$c], $row[$idx[$c]]) ? trim(strip_utf8_bom((string) $row[$idx[$c]])) : '';
        $q = clean_multiline($get('question'), 2000);
        $oa = clean_string($get('option_a'), 500);
        $ob = clean_string($get('option_b'), 500);
        $oc = clean_string($get('option_c'), 500);
        $od = clean_string($get('option_d'), 500);
        $ansRaw = trim($get('correct_answer'));
        $exp = clean_multiline($get('explanation'), 2000);
        $csvSubjectRaw = $get('subject');
        $subjectLabel = $subjectRow['name'] . ' (' . $subjectRow['course_code'] . ')';
        $unit = clean_string($get('unit') ?: 'General', 100);
        $topic = clean_string($get('topic') ?: 'General', 150);
        $diffRaw = strtolower(trim($get('difficulty')));
        $marksRaw = trim($get('marks'));
        $statusRaw = strtolower(trim($get('status')));

        $errs = [];
        $rowWarns = [];

        if (mb_strlen($q) < 5) $errs[] = 'Question text must be at least 5 characters.';
        if ($oa === '' || $ob === '' || $oc === '' || $od === '') $errs[] = 'All four options (A–D) are required.';

        // Validate subject column when supplied (BUG-CSV-02)
        if ($csvSubjectRaw !== '' && !csv_subject_matches($csvSubjectRaw, $subjectRow)) {
            $errs[] = "Subject mismatch: CSV specifies '{$csvSubjectRaw}', expected {$subjectRow['course_code']} ({$subjectRow['name']}).";
        }

        // Strict validation for difficulty, marks, and status (no silent coercion — BUG-CSV-03)
        $diff = 'medium';
        if ($diffRaw !== '') {
            if (!in_array($diffRaw, ['easy', 'medium', 'hard'], true)) {
                $errs[] = "Invalid difficulty '{$diffRaw}' (use easy, medium, or hard).";
            } else {
                $diff = $diffRaw;
            }
        }

        $marks = 1.00;
        if ($marksRaw !== '') {
            if (!is_numeric($marksRaw) || (float) $marksRaw < 0.25 || (float) $marksRaw > 100.0) {
                $errs[] = "Invalid marks '{$marksRaw}' (use a number between 0.25 and 100).";
            } else {
                $marks = round((float) $marksRaw, 2);
            }
        }

        $status = 'active';
        if ($statusRaw !== '') {
            if (in_array($statusRaw, $validActiveStatus, true)) {
                $status = 'active';
            } elseif (in_array($statusRaw, $validInactiveStatus, true)) {
                $status = 'inactive';
            } else {
                $errs[] = "Invalid status '{$statusRaw}' (use active or inactive).";
            }
        }

        $opts = [$oa, $ob, $oc, $od];
        $cIdx = -1;
        $key = strtolower($ansRaw);
        if (array_key_exists($key, $letterMap)) {
            $cIdx = $letterMap[$key];
        } else {
            foreach ($opts as $oi => $ot) {
                if ($ot !== '' && strcasecmp($ot, $ansRaw) === 0) { $cIdx = $oi; break; }
            }
        }
        if ($cIdx < 0) $errs[] = 'Invalid correct_answer (use A, B, C, D or exact option text).';
        $cLetter = $cIdx >= 0 ? $letters[$cIdx] : '';

        $hash = normalize_question_hash($q);
        $pHash = normalize_question_punct_hash($q);
        $baseEntry = [
            'row' => $rowNum, 'question' => $q, 'option_a' => $oa, 'option_b' => $ob,
            'option_c' => $oc, 'option_d' => $od, 'correct_answer' => $cLetter,
            'explanation' => $exp, 'subject' => $subjectLabel, 'unit' => $unit, 'topic' => $topic,
            'difficulty' => $diff, 'marks' => $marks, 'status' => $status, 'hash' => $hash,
            'warnings' => [],
        ];

        if (isset($seenExact[$hash])) {
            $baseEntry['errors'] = ['Duplicate within CSV file (exact match to row ' . $seenExact[$hash] . ').'];
            $rejected[] = $baseEntry;
            continue;
        }
        $seenExact[$hash] = $rowNum;

        if ($errs) {
            $baseEntry['errors'] = $errs;
            $rejected[] = $baseEntry;
            continue;
        }

        // Flag near-duplicate (punctuation / smart-quote variation) for human review WITHOUT discarding!
        if (isset($seenPunct[$pHash])) {
            $w = "Possible near-duplicate of CSV row {$seenPunct[$pHash]} (differs only by punctuation/quotes).";
            $rowWarns[] = $w;
            $warnings[] = "Row {$rowNum}: {$w}";
        } else {
            $seenPunct[$pHash] = $rowNum;
        }

        if (isset($existingByHash[$hash])) {
            $ex = $existingByHash[$hash];
            $exId = (int) $ex['id'];
            $exStatus = (string) $ex['status'];
            $exUnit = (string) $ex['unit'];
            $exTopic = (string) $ex['topic'];
            $isElig = is_question_syllabus_eligible($syllabusRules, $exUnit, $exTopic);

            if ($exStatus === 'active') {
                $contentDiffers = (
                    trim((string) $ex['option_a']) !== $oa
                    || trim((string) $ex['option_b']) !== $ob
                    || trim((string) $ex['option_c']) !== $oc
                    || trim((string) $ex['option_d']) !== $od
                    || strtoupper(trim((string) $ex['correct_answer'])) !== $cLetter
                );
                $baseEntry['existing_id'] = $exId;
                $baseEntry['existing_unit'] = $exUnit;
                $baseEntry['existing_topic'] = $exTopic;
                $baseEntry['is_eligible'] = $isElig;
                $baseEntry['content_differs'] = $contentDiffers;
                $baseEntry['warnings'] = $rowWarns;

                if ($mode === 'replace') {
                    // BUG-CSV-01 FIX: in Replace mode, matching active questions are RETAINED in-place!
                    if (!$isElig) {
                        $baseEntry['errors'] = ["Matches active question #{$exId}, but {$exUnit} / {$exTopic} is outside the active syllabus scope (will be retired if not eligible)."];
                        $rejected[] = $baseEntry;
                    } else {
                        $keepActive[] = $baseEntry;
                    }
                    continue;
                }

                $baseEntry['errors'] = ["Active duplicate already exists in this subject bank (ID #{$exId})."];
                $activeDupes[] = $baseEntry;
                continue;
            }

            // Case B: Matching inactive / retired record
            if (!$isElig) {
                $baseEntry['existing_id'] = $exId;
                $baseEntry['unit'] = $exUnit;
                $baseEntry['topic'] = $exTopic;
                $baseEntry['errors'] = ["Matches retired question #{$exId}, but {$exUnit} / {$exTopic} is outside the active syllabus scope."];
                $rejected[] = $baseEntry;
                continue;
            }

            $contentDiffers = (
                trim((string) $ex['option_a']) !== $oa
                || trim((string) $ex['option_b']) !== $ob
                || trim((string) $ex['option_c']) !== $oc
                || trim((string) $ex['option_d']) !== $od
                || strtoupper(trim((string) $ex['correct_answer'])) !== $cLetter
            );
            $baseEntry['existing_id'] = $exId;
            $baseEntry['existing_unit'] = $exUnit;
            $baseEntry['existing_topic'] = $exTopic;
            $baseEntry['existing_key'] = strtoupper((string) $ex['correct_answer']);
            $baseEntry['content_differs'] = $contentDiffers;
            $baseEntry['warnings'] = $rowWarns;
            $retiredEligible[] = $baseEntry;
            continue;
        }

        // Brand-new question checks
        if ($status === 'inactive') {
            $baseEntry['errors'] = ["New question marked 'inactive'. Brand new imports must have status 'active' (use Retire in Subjects to archive existing questions)."];
            $rejected[] = $baseEntry;
            continue;
        }
        if (!is_question_syllabus_eligible($syllabusRules, $unit, $topic)) {
            $baseEntry['errors'] = ["New question unit/topic ({$unit} / {$topic}) is outside the active syllabus scope."];
            $rejected[] = $baseEntry;
            continue;
        }
        if (isset($existingByPunct[$pHash])) {
            $exP = $existingByPunct[$pHash];
            $w = "Possible near-duplicate of existing DB question #{$exP['id']} ({$exP['status']}, differs only by punctuation/quotes).";
            $rowWarns[] = $w;
            $warnings[] = "Row {$rowNum}: {$w}";
        }
        $baseEntry['warnings'] = $rowWarns;
        $newValid[] = $baseEntry;
    }
    fclose($fp);

    $keepIds = array_map(fn($r) => (int) $r['existing_id'], $keepActive);
    $retireAbsentIds = $mode === 'replace'
        ? array_values(array_diff(array_keys($currentActiveIds), $keepIds))
        : [];

    return [
        'mode'                 => $mode,
        'current_active_count' => count($currentActiveIds),
        'retire_absent_count'  => count($retireAbsentIds),
        'total'                => count($newValid) + count($keepActive) + count($activeDupes) + count($retiredEligible) + count($rejected),
        'new_valid'            => $newValid,
        'keep_active'          => $keepActive,
        'active_dupes'         => $activeDupes,
        'retired_eligible'     => $retiredEligible,
        'rejected'             => $rejected,
        'warnings'             => $warnings,
    ];
}

start_session();
$step = (string) ($_POST['step'] ?? 'form');
$postImportNew = true;
$postConfirmReact = false;
$postConfirmReplace = false;
$postReactIds = null;
$postKeepIds = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $step === 'preview') {
    verify_csrf();
    $subStmt = $pdo->prepare('SELECT id, course_code, name FROM subjects WHERE id = ? AND is_active = 1 LIMIT 1');
    $subStmt->execute([$selectedSubjectId]);
    $subjectRow = $subStmt->fetch();

    if (!$subjectRow) {
        $errors[] = 'Please select an active target Subject before uploading.';
    } elseif (empty($_FILES['csv_file']) || $_FILES['csv_file']['error'] !== UPLOAD_ERR_OK) {
        $errors[] = 'Please select a valid CSV file to upload.';
    } else {
        $file = $_FILES['csv_file'];
        $ext = strtolower(pathinfo((string) $file['name'], PATHINFO_EXTENSION));
        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mime = (string) $finfo->file((string) $file['tmp_name']);
        $allowedMimes = ['text/plain', 'text/csv', 'application/csv', 'application/vnd.ms-excel', 'text/x-csv'];

        if ($ext !== 'csv' || !in_array($mime, $allowedMimes, true)) {
            $errors[] = 'Invalid file type. Upload a valid UTF-8 .csv file.';
        } elseif ((int) $file['size'] > 10 * 1024 * 1024) {
            $errors[] = 'CSV file size must not exceed 10 MB.';
        } else {
            $res = validate_subject_csv((string) $file['tmp_name'], $pdo, $subjectRow, $selectedMode);
            if (!empty($res['error'])) {
                $errors[] = $res['error'];
            } else {
                $preview = $res;
                $preview['subject_id'] = (int) $subjectRow['id'];
                $preview['course_code'] = (string) $subjectRow['course_code'];
                $preview['subject_name'] = (string) $subjectRow['name'];
                $preview['filename'] = clean_string((string) $file['name'], 255);
                $_SESSION['_master_csv_preview'] = $preview;
            }
        }
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && $step === 'commit') {
    verify_csrf();
    $preview = $_SESSION['_master_csv_preview'] ?? null;

    if (!$preview || empty($preview['subject_id'])) {
        $errors[] = 'No active CSV preview found. Please upload your CSV file again.';
    } else {
        $subId = (int) $preview['subject_id'];
        $code  = (string) $preview['course_code'];
        $mode  = ($preview['mode'] ?? 'merge') === 'replace' ? 'replace' : 'merge';

        $postImportNew      = !empty($_POST['import_new']);
        $postConfirmReact   = !empty($_POST['confirm_reactivate']);
        $postConfirmReplace = !empty($_POST['confirm_replace']);
        $submittedReactIds  = array_values(array_unique(array_map('intval', $_POST['reactivate_ids'] ?? [])));
        $submittedKeepIds   = array_values(array_unique(array_map('intval', $_POST['keep_active_ids'] ?? [])));
        $postReactIds       = $submittedReactIds;
        $postKeepIds        = $submittedKeepIds;

        $allowedRetiredIds = array_map(fn($r) => (int) $r['existing_id'], $preview['retired_eligible'] ?? []);
        $selectedRetiredIds = array_values(array_intersect($submittedReactIds, $allowedRetiredIds));
        $allowedKeepIds = array_map(fn($r) => (int) $r['existing_id'], $preview['keep_active'] ?? []);
        $selectedKeepIds = array_values(array_intersect($submittedKeepIds, $allowedKeepIds));
        $newRows = ($postImportNew && !empty($preview['new_valid'])) ? $preview['new_valid'] : [];

        if (!$newRows && !$selectedRetiredIds && !$selectedKeepIds) {
            $errors[] = 'Select at least one question to import, keep active, or reactivate.';
        } elseif ($selectedRetiredIds && !$postConfirmReact) {
            $rc = count($selectedRetiredIds);
            $noun = $rc === 1 ? 'retired question' : 'retired questions';
            $errors[] = "You selected {$rc} {$noun}. Confirm reactivation using the checkbox above before committing.";
        } elseif ($mode === 'replace' && !$postConfirmReplace) {
            $errors[] = 'Confirm replacing the current active question bank using the replacement checkbox above before committing.';
        } else {
            $syllabusRules = get_subject_syllabus_rules($pdo, $subId);
            $pdo->beginTransaction();
            try {
                $retiredAbsent = 0;
                $inserted = 0;
                $reactivated = 0;
                $keptActive = 0;

                // Replace mode: retire ONLY active questions NOT selected to keep (preserves matching active IDs/keys!)
                if ($mode === 'replace') {
                    $lockSt = $pdo->prepare("SELECT id FROM master_questions WHERE subject_id = ? AND status = 'active' FOR UPDATE");
                    $lockSt->execute([$subId]);
                    $activeNowIds = array_map('intval', $lockSt->fetchAll(PDO::FETCH_COLUMN));
                    $keptActive = count(array_intersect($activeNowIds, $selectedKeepIds));
                    $toRetire = array_values(array_diff($activeNowIds, $selectedKeepIds));
                    if ($toRetire) {
                        $phR = implode(',', array_fill(0, count($toRetire), '?'));
                        $updRet = $pdo->prepare("UPDATE master_questions SET status = 'inactive', updated_by = ? WHERE subject_id = ? AND id IN ($phR)");
                        $updRet->execute(array_merge([$admin['id'], $subId], $toRetire));
                        $retiredAbsent = count($toRetire);
                    }
                }

                if ($newRows) {
                    $ins = $pdo->prepare('
                        INSERT INTO master_questions
                            (subject_id, course_code, question, option_a, option_b, option_c, option_d, correct_answer,
                             explanation, subject, unit, topic, difficulty, marks, status, content_hash, created_by, updated_by)
                        VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)
                    ');
                    foreach ($newRows as $it) {
                        if (!is_question_syllabus_eligible($syllabusRules, (string) $it['unit'], (string) $it['topic'])) {
                            throw new RuntimeException('Out-of-syllabus new question blocked during commit.');
                        }
                        $ins->execute([
                            $subId, $code, $it['question'], $it['option_a'], $it['option_b'], $it['option_c'], $it['option_d'],
                            $it['correct_answer'], $it['explanation'] ?: null, $it['subject'], $it['unit'], $it['topic'],
                            $it['difficulty'], (float) $it['marks'], 'active', $it['hash'], $admin['id'], $admin['id'],
                        ]);
                        $inserted++;
                    }
                }

                if ($selectedRetiredIds) {
                    $selRetired = $pdo->prepare("SELECT id, unit, topic, status FROM master_questions WHERE id = ? AND subject_id = ? FOR UPDATE");
                    $updReact = $pdo->prepare("UPDATE master_questions SET status = 'active', updated_by = ? WHERE id = ? AND subject_id = ? AND status = 'inactive'");
                    foreach ($selectedRetiredIds as $rid) {
                        $selRetired->execute([$rid, $subId]);
                        $dbRow = $selRetired->fetch();
                        if (!$dbRow || $dbRow['status'] !== 'inactive') {
                            throw new RuntimeException("Question #{$rid} is not an inactive record in subject {$code}.");
                        }
                        if (!is_question_syllabus_eligible($syllabusRules, (string) $dbRow['unit'], (string) $dbRow['topic'])) {
                            throw new RuntimeException("Question #{$rid} is outside the active syllabus scope and cannot be reactivated.");
                        }
                        $updReact->execute([$admin['id'], $rid, $subId]);
                        $reactivated++;
                    }
                }

                $pdo->commit();
                unset($_SESSION['_master_csv_preview']);
                $auditAction = $mode === 'replace' ? 'subject_bank_replaced' : 'subject_csv_committed';
                audit_log($admin, $auditAction, 'subject', $subId,
                    $mode === 'replace' ? ['previous_active' => (int) ($preview['current_active_count'] ?? 0)] : null,
                    [
                        'course_code'    => $code,
                        'filename'       => $preview['filename'],
                        'mode'           => $mode,
                        'kept_active'    => $keptActive,
                        'retired_count'  => $retiredAbsent,
                        'inserted_new'   => $inserted,
                        'reactivated'    => $reactivated,
                        'skipped_active' => count($preview['active_dupes'] ?? []),
                        'rejected'       => count($preview['rejected'] ?? []),
                    ]
                );
                if ($mode === 'replace') {
                    flash('success', "Replaced active bank for Subject {$code}: {$keptActive} kept active, {$inserted} new inserted, {$reactivated} retired reactivated, {$retiredAbsent} absent active retired, " . count($preview['rejected'] ?? []) . ' rejected.');
                } else {
                    flash('success', "Committed to Subject {$code}: {$inserted} new inserted, {$reactivated} retired reactivated (content & keys preserved), "
                        . count($preview['active_dupes'] ?? []) . ' active duplicate(s) skipped, '
                        . count($preview['rejected'] ?? []) . ' rejected.');
                }
                redirect('admin/subjects.php?subject=' . $subId);
            } catch (Throwable $e) {
                $pdo->rollBack();
                error_log('subject csv commit rollback: ' . $e->getMessage());
                $errors[] = 'Operation failed and rolled back completely — previous active question bank and all records remain unchanged.';
            }
        }
    }
}

$pageTitle = $selectedMode === 'replace' ? 'Replace Subject Question Bank' : 'Subject-Specific CSV Import';
include __DIR__ . '/../includes/header.php';
$adminActive = 'import';
include __DIR__ . '/_nav.php';
?>
<div class="container">
  <div class="page-header">
    <div>
      <div class="dypp-eyebrow mb-1">Subject-Isolated Repository</div>
      <h3 class="mb-0"><?= $selectedMode === 'replace' ? 'Replace Subject Question Bank' : 'CSV Question Bank Import' ?></h3>
      <p class="text-muted small mb-0">
        Populates the reusable master bank with strict validation, near-duplicate review warnings, and safe merge/replace handling.
      </p>
    </div>
    <a href="<?= e(base_url('admin/template-csv.php')) ?>" class="btn btn-outline-primary">
      <i class="bi bi-download me-1"></i> Download 13-Column Template
    </a>
  </div>

  <?php foreach ($errors as $err): ?>
    <div class="alert alert-danger py-2 small"><?= e($err) ?></div>
  <?php endforeach; ?>

  <?php if (!$preview): ?>
    <div class="card p-4" style="max-width:680px">
      <h5 class="fw-bold mb-3">1. Select Subject, Mode &amp; Upload CSV</h5>
      <form method="post" enctype="multipart/form-data">
        <?= csrf_field() ?>
        <input type="hidden" name="step" value="preview">
        <div class="mb-3">
          <label class="form-label">Target Subject *</label>
          <select name="subject_id" class="form-select" required>
            <option value="">— Select target subject —</option>
            <?php foreach ($subjects as $s): ?>
              <option value="<?= (int) $s['id'] ?>" <?= $selectedSubjectId === (int) $s['id'] ? 'selected' : '' ?>>
                <?= e($s['course_code']) ?> — <?= e($s['name']) ?>
              </option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="mb-3">
          <label class="form-label">Operation Mode</label>
          <div class="d-flex flex-column gap-2">
            <label class="p-2 px-3 rounded border d-flex align-items-start gap-2">
              <input type="radio" class="form-check-input mt-1" name="mode" value="merge" <?= $selectedMode === 'merge' ? 'checked' : '' ?>>
              <span class="small"><strong>Import / Add to Active Bank</strong> — Keeps currently active questions; inserts new eligible questions and offers explicit reactivation for eligible retired matches.</span>
            </label>
            <label class="p-2 px-3 rounded border border-warning d-flex align-items-start gap-2">
              <input type="radio" class="form-check-input mt-1" name="mode" value="replace" <?= $selectedMode === 'replace' ? 'checked' : '' ?>>
              <span class="small"><strong>Replace Active Question Bank</strong> — Retains matching active questions in-place, inserts new eligible questions, reactivates confirmed eligible retired matches, and retires ONLY active questions absent from the uploaded CSV.</span>
            </label>
          </div>
        </div>
        <div class="mb-3">
          <label class="form-label">CSV File *</label>
          <input type="file" name="csv_file" class="form-control" accept=".csv,text/csv" required>
          <div class="form-text">UTF-8 CSV (max 10 MB). Nothing is modified until you confirm on the preview screen.</div>
        </div>
        <button class="btn btn-primary btn-lg" type="submit"><i class="bi bi-eye me-1"></i> Validate &amp; Preview</button>
      </form>
    </div>
  <?php else:
    $isReplace = ($preview['mode'] ?? 'merge') === 'replace';
    $curActCnt = (int) ($preview['current_active_count'] ?? 0);
    $retAbsCnt = (int) ($preview['retire_absent_count'] ?? 0);
    $newCnt = count($preview['new_valid'] ?? []);
    $keepCnt = count($preview['keep_active'] ?? []);
    $retCnt = count($preview['retired_eligible'] ?? []);
    $dupCnt = count($preview['active_dupes'] ?? []);
    $rejCnt = count($preview['rejected'] ?? []);
    $warns = $preview['warnings'] ?? [];
  ?>
    <form method="post" id="csvCommitForm">
      <?= csrf_field() ?>
      <input type="hidden" name="step" value="commit">

      <div class="card p-4 mb-4">
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
          <div>
            <span class="dypp-tag mb-1"><?= e($preview['course_code']) ?></span>
            <?php if ($isReplace): ?><span class="badge bg-warning text-dark ms-1">Replace Mode</span><?php endif; ?>
            <h5 class="fw-bold mb-0">2. Preview — <?= e($preview['filename']) ?> → <?= e($preview['subject_name']) ?></h5>
          </div>
          <a href="<?= e(base_url('admin/import-questions.php?subject=' . (int) $preview['subject_id'] . ($isReplace ? '&mode=replace' : ''))) ?>" class="btn btn-sm btn-outline-secondary">Upload Different File</a>
        </div>

        <div class="row g-2 mb-4">
          <div class="col-6 col-md"><div class="p-3 rounded bg-soft text-center"><div class="stat-label">Total</div><div class="fs-4 fw-bold tabular-nums"><?= (int) $preview['total'] ?></div></div></div>
          <div class="col-6 col-md"><div class="p-3 rounded bg-soft text-center"><div class="stat-label">New to Insert</div><div class="fs-4 fw-bold text-success tabular-nums"><?= $newCnt ?></div></div></div>
          <?php if ($isReplace): ?>
            <div class="col-6 col-md"><div class="p-3 rounded bg-soft text-center"><div class="stat-label">Keep Active</div><div class="fs-4 fw-bold text-info tabular-nums"><?= $keepCnt ?></div></div></div>
          <?php endif; ?>
          <div class="col-6 col-md"><div class="p-3 rounded bg-soft text-center"><div class="stat-label">Retired (Reactivate)</div><div class="fs-4 fw-bold text-primary tabular-nums"><?= $retCnt ?></div></div></div>
          <?php if ($isReplace): ?>
            <div class="col-6 col-md"><div class="p-3 rounded bg-soft text-center"><div class="stat-label">Will Retire (Absent)</div><div class="fs-4 fw-bold text-warning tabular-nums"><?= $retAbsCnt ?></div></div></div>
          <?php else: ?>
            <div class="col-6 col-md"><div class="p-3 rounded bg-soft text-center"><div class="stat-label">Active Dupes</div><div class="fs-4 fw-bold text-warning tabular-nums"><?= $dupCnt ?></div></div></div>
          <?php endif; ?>
          <div class="col-6 col-md"><div class="p-3 rounded bg-soft text-center"><div class="stat-label">Rejected</div><div class="fs-4 fw-bold text-danger tabular-nums"><?= $rejCnt ?></div></div></div>
        </div>

        <?php if ($warns): ?>
          <div class="alert alert-warning small mb-4">
            <div class="fw-bold mb-1"><i class="bi bi-exclamation-circle me-1"></i> Near-Duplicate Review Warnings (<?= count($warns) ?>)</div>
            <div class="text-muted mb-1">These rows were <strong>not</strong> auto-rejected — review them before committing.</div>
            <ul class="mb-0 ps-3">
              <?php foreach (array_slice($warns, 0, 15) as $w): ?><li><?= e($w) ?></li><?php endforeach; ?>
              <?php if (count($warns) > 15): ?><li>…and <?= count($warns) - 15 ?> more warning(s).</li><?php endif; ?>
            </ul>
          </div>
        <?php endif; ?>

        <?php if ($isReplace): ?>
          <div class="alert alert-warning small mb-4">
            <div class="fw-bold mb-1"><i class="bi bi-arrow-repeat me-1"></i> Atomic Replacement Confirmation</div>
            <p class="mb-2">
              Current active bank: <strong><?= $curActCnt ?></strong>.
              Committing will <strong>retain <?= $keepCnt ?> matching active question(s)</strong> in-place,
              <strong>retire <?= $retAbsCnt ?> absent active question(s)</strong> (<code>status = 'inactive'</code> — zero rows deleted),
              and apply your selected new inserts and confirmed retired reactivations in one transaction.
            </p>
            <div class="form-check">
              <input class="form-check-input" type="checkbox" name="confirm_replace" id="confirmReplaceChk" value="1" <?= $postConfirmReplace ? 'checked' : '' ?>>
              <label class="form-check-label fw-semibold" for="confirmReplaceChk">
                I confirm executing this atomic replacement for Subject <?= e($preview['course_code']) ?>.
              </label>
            </div>
          </div>
        <?php endif; ?>

        <?php if ($newCnt > 0): ?>
          <div class="mb-4 p-3 rounded border border-success border-opacity-25 bg-soft">
            <div class="form-check">
              <input class="form-check-input" type="checkbox" name="import_new" id="importNewChk" value="1" <?= $postImportNew ? 'checked' : '' ?>>
              <label class="form-check-label fw-semibold" for="importNewChk">
                Insert <?= $newCnt ?> brand new eligible question(s) into Subject <?= e($preview['course_code']) ?>
              </label>
            </div>
          </div>
        <?php endif; ?>

        <?php if ($isReplace && $keepCnt > 0): ?>
          <div class="mb-4">
            <h6 class="fw-bold text-info small mb-2">Existing Active Questions to Retain In-Place (<?= $keepCnt ?>)</h6>
            <div class="table-responsive border rounded" style="max-height:240px">
              <table class="table table-sm align-middle mb-0">
                <thead class="sticky-top"><tr><th style="width:36px"></th><th>Row</th><th>DB ID</th><th>Question</th><th>Note</th></tr></thead>
                <tbody>
                  <?php foreach ($preview['keep_active'] as $ka):
                    $kid = (int) $ka['existing_id'];
                    $kChecked = ($postKeepIds === null) ? true : in_array($kid, $postKeepIds, true);
                  ?>
                    <tr>
                      <td><input type="checkbox" class="form-check-input keep-chk" name="keep_active_ids[]" value="<?= $kid ?>" <?= $kChecked ? 'checked' : '' ?>></td>
                      <td class="small tabular-nums"><?= (int) $ka['row'] ?></td>
                      <td class="small tabular-nums fw-semibold">#<?= $kid ?></td>
                      <td class="small"><?= e(mb_substr($ka['question'], 0, 95)) ?></td>
                      <td class="small"><?= !empty($ka['content_differs']) ? '<span class="badge bg-warning text-dark">DB content kept</span>' : '<span class="badge bg-light text-dark border">Exact match</span>' ?></td>
                    </tr>
                  <?php endforeach; ?>
                </tbody>
              </table>
            </div>
          </div>
        <?php endif; ?>

        <?php if ($retCnt > 0): ?>
          <div class="mb-4">
            <div class="alert alert-info small mb-2">
              <i class="bi bi-arrow-counterclockwise me-1"></i>
              <strong><?= $retCnt ?> matching retired/inactive question(s)</strong> fall inside the active syllabus scope.
              Reactivation preserves their original database IDs, historical links, stored text, and stored answer keys (CSV content is <strong>never</strong> silently overwritten).
            </div>
            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
              <div class="form-check">
                <input class="form-check-input" type="checkbox" name="confirm_reactivate" id="confirmReactChk" value="1" <?= $postConfirmReact ? 'checked' : '' ?>>
                <label class="form-check-label fw-semibold small" for="confirmReactChk">
                  I explicitly confirm reactivating the selected retired question(s) below (without overwriting their stored content/keys).
                </label>
              </div>
              <div class="btn-group btn-group-sm">
                <button type="button" class="btn btn-outline-secondary" id="selAllRetBtn">Select All</button>
                <button type="button" class="btn btn-outline-secondary" id="clrAllRetBtn">Clear</button>
              </div>
            </div>
            <div class="table-responsive border rounded" style="max-height:280px">
              <table class="table table-sm align-middle mb-0">
                <thead class="sticky-top"><tr><th style="width:36px"></th><th>Row</th><th>DB ID</th><th>Question</th><th>Stored Unit / Topic</th><th>Note</th></tr></thead>
                <tbody>
                  <?php foreach ($preview['retired_eligible'] as $re):
                    $rid = (int) $re['existing_id'];
                    $isChecked = ($postReactIds === null) ? true : in_array($rid, $postReactIds, true);
                  ?>
                    <tr>
                      <td><input type="checkbox" class="form-check-input ret-chk" name="reactivate_ids[]" value="<?= $rid ?>" <?= $isChecked ? 'checked' : '' ?>></td>
                      <td class="small tabular-nums"><?= (int) $re['row'] ?></td>
                      <td class="small tabular-nums fw-semibold">#<?= $rid ?></td>
                      <td class="small"><?= e(mb_substr($re['question'], 0, 95)) ?></td>
                      <td class="small text-muted"><?= e(explode(' - ', $re['existing_unit'])[0]) ?> · <?= e($re['existing_topic']) ?></td>
                      <td class="small">
                        <?php if (!empty($re['content_differs'])): ?>
                          <span class="badge bg-warning text-dark">DB content kept</span>
                        <?php else: ?>
                          <span class="badge bg-light text-dark border">Exact match</span>
                        <?php endif; ?>
                      </td>
                    </tr>
                  <?php endforeach; ?>
                </tbody>
              </table>
            </div>
          </div>
        <?php endif; ?>

        <?php if ($dupCnt > 0): ?>
          <div class="mb-4">
            <h6 class="fw-bold text-warning small mb-2">Active Duplicates (Skipped — Not Inserted)</h6>
            <div class="table-responsive border rounded" style="max-height:200px">
              <table class="table table-sm align-middle mb-0">
                <thead><tr><th>Row</th><th>Existing ID</th><th>Question</th><th>Reason</th></tr></thead>
                <tbody>
                  <?php foreach ($preview['active_dupes'] as $ad): ?>
                    <tr class="table-warning">
                      <td class="small tabular-nums"><?= (int) $ad['row'] ?></td>
                      <td class="small tabular-nums fw-bold">#<?= (int) $ad['existing_id'] ?></td>
                      <td class="small"><?= e(mb_substr($ad['question'], 0, 95)) ?></td>
                      <td class="small"><?= e(implode(' | ', $ad['errors'])) ?></td>
                    </tr>
                  <?php endforeach; ?>
                </tbody>
              </table>
            </div>
          </div>
        <?php endif; ?>

        <?php if ($rejCnt > 0): ?>
          <div class="mb-4">
            <h6 class="fw-bold text-danger small mb-2">Rejected / Invalid / Out-of-Syllabus Rows (Blocked)</h6>
            <div class="table-responsive border rounded" style="max-height:240px">
              <table class="table table-sm align-middle mb-0">
                <thead><tr><th>Row</th><th>Question</th><th>Issues</th></tr></thead>
                <tbody>
                  <?php foreach ($preview['rejected'] as $b): ?>
                    <tr class="table-danger">
                      <td class="small tabular-nums fw-bold"><?= (int) $b['row'] ?></td>
                      <td class="small"><?= e(mb_substr($b['question'], 0, 95)) ?></td>
                      <td class="small"><?= e(implode(' | ', $b['errors'])) ?></td>
                    </tr>
                  <?php endforeach; ?>
                </tbody>
              </table>
            </div>
          </div>
        <?php endif; ?>

        <?php if ($newCnt > 0 || $retCnt > 0 || ($isReplace && $keepCnt > 0)): ?>
          <button type="submit" class="btn btn-primary btn-lg">
            <i class="bi bi-check2-all me-1"></i> <?= $isReplace ? 'Replace Active Bank in ' . e($preview['course_code']) : 'Commit Selected Changes to ' . e($preview['course_code']) ?>
          </button>
        <?php else: ?>
          <div class="alert alert-secondary small mb-0">No new, retained, or eligible retired questions found to apply.</div>
        <?php endif; ?>
      </div>
    </form>

    <script>
    window.addEventListener('DOMContentLoaded', () => {
      const chks = () => Array.from(document.querySelectorAll('.ret-chk'));
      document.getElementById('selAllRetBtn')?.addEventListener('click', () => chks().forEach(c => { c.checked = true; }));
      document.getElementById('clrAllRetBtn')?.addEventListener('click', () => chks().forEach(c => { c.checked = false; }));
    });
    </script>
  <?php endif; ?>
</div>
<?php include __DIR__ . '/../includes/footer.php'; ?>
