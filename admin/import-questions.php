<?php
/**
 * Teacher Admin — Subject-Isolated Reusable Master Question Bank CSV Import & Replace.
 *
 * Supports two modes:
 *   - merge   : Adds new valid questions and explicitly confirmed eligible retired matches.
 *   - replace : Atomically retires the subject's current active bank (`status = 'inactive'`)
 *               before inserting valid new questions and reactivating confirmed eligible matches.
 *               Rolls back completely on any failure.
 *
 * Safe 3-Case Handling (preserves unique (subject_id, content_hash) & (course_code, content_hash)):
 *   - Case A: Matching ACTIVE question -> skipped as duplicate in merge mode; re-confirmed
 *             in-place without overwriting content/key in replace mode.
 *   - Case B: Matching INACTIVE/RETIRED question -> explicit teacher-confirmed reactivation
 *             if syllabus-eligible (original ID/content/key preserved); rejected if out-of-syllabus.
 *   - Case C: Brand new question -> validated (fields + active syllabus eligibility) and inserted.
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

function normalize_csv_header(string $h): string
{
    $h = preg_replace('/^\xEF\xBB\xBF/', '', $h) ?? $h;
    return strtolower(trim(str_replace([' ', '-'], '_', $h)));
}

function normalize_question_hash(string $q): string
{
    $norm = preg_replace('/\s+/u', ' ', mb_strtolower(trim($q))) ?? '';
    return hash('sha256', $norm);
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
    $currentActiveCount = 0;
    $exStmt = $pdo->prepare('
        SELECT id, status, content_hash, question, option_a, option_b, option_c, option_d,
               correct_answer, unit, topic, difficulty, marks
        FROM master_questions
        WHERE subject_id = ?
    ');
    $exStmt->execute([$subId]);
    foreach ($exStmt->fetchAll() as $ex) {
        if ($ex['status'] === 'active') $currentActiveCount++;
        $existingByHash[(string) $ex['content_hash']] = $ex;
        $normHash = normalize_question_hash((string) $ex['question']);
        if (!isset($existingByHash[$normHash])) {
            $existingByHash[$normHash] = $ex;
        }
    }

    $idx = array_flip($headers);
    $seen = [];
    $newValid = [];
    $activeDupes = [];
    $retiredEligible = [];
    $rejected = [];
    $rowNum = 1;
    $letters = ['A', 'B', 'C', 'D'];
    $letterMap = ['a'=>0,'b'=>1,'c'=>2,'d'=>3,'option_a'=>0,'option_b'=>1,'option_c'=>2,'option_d'=>3,'1'=>0,'2'=>1,'3'=>2,'4'=>3];

    while (($row = fgetcsv($fp)) !== false) {
        $rowNum++;
        if (!array_filter($row, fn($c) => trim((string) $c) !== '')) continue;

        $get = fn(string $c): string => isset($idx[$c], $row[$idx[$c]]) ? trim((string) $row[$idx[$c]]) : '';
        $q = clean_multiline($get('question'), 2000);
        $oa = clean_string($get('option_a'), 500);
        $ob = clean_string($get('option_b'), 500);
        $oc = clean_string($get('option_c'), 500);
        $od = clean_string($get('option_d'), 500);
        $ansRaw = trim($get('correct_answer'));
        $exp = clean_multiline($get('explanation'), 2000);
        $subjectLabel = $subjectRow['name'] . ' (' . $subjectRow['course_code'] . ')';
        $unit = clean_string($get('unit') ?: 'General', 100);
        $topic = clean_string($get('topic') ?: 'General', 150);
        $diff = strtolower(clean_string($get('difficulty') ?: 'medium', 20));
        $marks = max(1, min(100, (int) ($get('marks') ?: 1)));
        $status = in_array(strtolower(clean_string($get('status') ?: 'active', 20)), ['0','inactive','no','disabled'], true) ? 'inactive' : 'active';

        $errs = [];
        if (mb_strlen($q) < 5) $errs[] = 'Question text must be at least 5 characters.';
        if ($oa === '' || $ob === '' || $oc === '' || $od === '') $errs[] = 'All four options (A–D) are required.';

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
        if (!in_array($diff, ['easy', 'medium', 'hard'], true)) $diff = 'medium';
        $cLetter = $cIdx >= 0 ? $letters[$cIdx] : '';

        $hash = normalize_question_hash($q);
        $baseEntry = [
            'row' => $rowNum, 'question' => $q, 'option_a' => $oa, 'option_b' => $ob,
            'option_c' => $oc, 'option_d' => $od, 'correct_answer' => $cLetter,
            'explanation' => $exp, 'subject' => $subjectLabel, 'unit' => $unit, 'topic' => $topic,
            'difficulty' => $diff, 'marks' => $marks, 'status' => $status, 'hash' => $hash,
        ];

        if (isset($seen[$hash])) {
            $baseEntry['errors'] = ['Duplicate within CSV file.'];
            $rejected[] = $baseEntry;
            continue;
        }
        $seen[$hash] = true;

        if ($errs) {
            $baseEntry['errors'] = $errs;
            $rejected[] = $baseEntry;
            continue;
        }

        if (isset($existingByHash[$hash])) {
            $ex = $existingByHash[$hash];
            $exId = (int) $ex['id'];
            $exStatus = (string) $ex['status'];
            $exUnit = (string) $ex['unit'];
            $exTopic = (string) $ex['topic'];
            $isElig = is_question_syllabus_eligible($syllabusRules, $exUnit, $exTopic);

            if ($exStatus === 'active') {
                $baseEntry['existing_id'] = $exId;
                $baseEntry['existing_unit'] = $exUnit;
                $baseEntry['existing_topic'] = $exTopic;
                $baseEntry['is_eligible'] = $isElig;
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
            $retiredEligible[] = $baseEntry;
            continue;
        }

        // Case C: Completely new question -> enforce active syllabus eligibility
        if (!is_question_syllabus_eligible($syllabusRules, $unit, $topic)) {
            $baseEntry['errors'] = ["New question unit/topic ({$unit} / {$topic}) is outside the active syllabus scope."];
            $rejected[] = $baseEntry;
            continue;
        }
        $newValid[] = $baseEntry;
    }
    fclose($fp);

    return [
        'mode'                 => $mode,
        'current_active_count' => $currentActiveCount,
        'total'                => count($newValid) + count($activeDupes) + count($retiredEligible) + count($rejected),
        'new_valid'            => $newValid,
        'active_dupes'         => $activeDupes,
        'retired_eligible'     => $retiredEligible,
        'rejected'             => $rejected,
    ];
}

start_session();
$step = (string) ($_POST['step'] ?? 'form');
$postImportNew = true;
$postConfirmReact = false;
$postConfirmReplace = false;
$postReactIds = null; // null = default all checked on initial preview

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
        $postReactIds       = $submittedReactIds;

        // Whitelist reactivation IDs strictly against previewed eligible retired rows
        $allowedRetiredIds = array_map(fn($r) => (int) $r['existing_id'], $preview['retired_eligible'] ?? []);
        $selectedRetiredIds = array_values(array_intersect($submittedReactIds, $allowedRetiredIds));
        $newRows = ($postImportNew && !empty($preview['new_valid'])) ? $preview['new_valid'] : [];

        // UX + Server-side validation (clear, accurate messages — keep preview visible on error!)
        if (!$newRows && !$selectedRetiredIds) {
            $errors[] = 'Select at least one question to import or reactivate.';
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
                $retiredPrevious = 0;
                $inserted = 0;
                $reactivated = 0;

                // Replace mode: retire ALL current active questions for this subject FIRST (inside transaction!)
                if ($mode === 'replace') {
                    $cntSt = $pdo->prepare("SELECT COUNT(*) FROM master_questions WHERE subject_id = ? AND status = 'active' FOR UPDATE");
                    $cntSt->execute([$subId]);
                    $retiredPrevious = (int) $cntSt->fetchColumn();
                    if ($retiredPrevious > 0) {
                        $pdo->prepare("UPDATE master_questions SET status = 'inactive', updated_by = ? WHERE subject_id = ? AND status = 'active'")
                            ->execute([$admin['id'], $subId]);
                    }
                }

                // Case C: Insert valid new questions (re-verifying syllabus eligibility inside transaction!)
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
                            $it['difficulty'], $it['marks'], $it['status'], $it['hash'], $admin['id'], $admin['id'],
                        ]);
                        $inserted++;
                    }
                }

                // Case B1: Explicitly confirmed reactivation of existing retired rows (NO content/key overwrite!)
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
                    $mode === 'replace' ? ['previous_active' => $retiredPrevious] : null,
                    [
                        'course_code'    => $code,
                        'filename'       => $preview['filename'],
                        'mode'           => $mode,
                        'retired_count'  => $retiredPrevious,
                        'inserted_new'   => $inserted,
                        'reactivated'    => $reactivated,
                        'skipped_active' => count($preview['active_dupes'] ?? []),
                        'rejected'       => count($preview['rejected'] ?? []),
                    ]
                );
                $prefix = $mode === 'replace' ? "Replaced active bank for Subject {$code} ({$retiredPrevious} previous active retired): " : "Committed to Subject {$code}: ";
                flash('success', $prefix . "{$inserted} new inserted, {$reactivated} retired reactivated (content & keys preserved), "
                    . count($preview['active_dupes'] ?? []) . ' active duplicate(s) skipped, '
                    . count($preview['rejected'] ?? []) . ' rejected.');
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
        Handles new inserts, active duplicates, and explicit reactivation of retired in-syllabus questions while preserving unique constraints and historical IDs.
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
              <span class="small"><strong>Replace Active Question Bank</strong> — Atomically retires the subject's current active bank (<code>status = inactive</code>) and applies the new CSV (new inserts + confirmed eligible retired matches). Historical IDs &amp; snapshots remain untouched.</span>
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
    $newCnt = count($preview['new_valid']);
    $retCnt = count($preview['retired_eligible']);
    $dupCnt = count($preview['active_dupes']);
    $rejCnt = count($preview['rejected']);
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

        <div class="row g-3 mb-4">
          <div class="col-6 col-md"><div class="p-3 rounded bg-soft text-center"><div class="stat-label">Total</div><div class="fs-4 fw-bold tabular-nums"><?= (int) $preview['total'] ?></div></div></div>
          <div class="col-6 col-md"><div class="p-3 rounded bg-soft text-center"><div class="stat-label">New Valid</div><div class="fs-4 fw-bold text-success tabular-nums"><?= $newCnt ?></div></div></div>
          <div class="col-6 col-md"><div class="p-3 rounded bg-soft text-center"><div class="stat-label">Retired (Eligible)</div><div class="fs-4 fw-bold text-primary tabular-nums"><?= $retCnt ?></div></div></div>
          <div class="col-6 col-md"><div class="p-3 rounded bg-soft text-center"><div class="stat-label">Active Dupes</div><div class="fs-4 fw-bold text-warning tabular-nums"><?= $dupCnt ?></div></div></div>
          <div class="col-6 col-md"><div class="p-3 rounded bg-soft text-center"><div class="stat-label">Rejected / Out-of-Syllabus</div><div class="fs-4 fw-bold text-danger tabular-nums"><?= $rejCnt ?></div></div></div>
        </div>

        <?php if ($isReplace): ?>
          <div class="alert alert-warning small mb-4">
            <div class="fw-bold mb-1"><i class="bi bi-arrow-repeat me-1"></i> Atomic Replacement Confirmation</div>
            <p class="mb-2">
              Committing will first retire all <strong><?= $curActCnt ?> currently active question(s)</strong> in Subject <?= e($preview['course_code']) ?>
              (setting <code>status = 'inactive'</code> — zero rows deleted, snapshots and historical attempts untouched), then apply your selected new inserts and confirmed eligible retired reactivations in a single transaction.
            </p>
            <div class="form-check">
              <input class="form-check-input" type="checkbox" name="confirm_replace" id="confirmReplaceChk" value="1" <?= $postConfirmReplace ? 'checked' : '' ?>>
              <label class="form-check-label fw-semibold" for="confirmReplaceChk">
                I confirm retiring all <?= $curActCnt ?> currently active question(s) in <?= e($preview['course_code']) ?> and replacing them with my selections below.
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
                          <span class="badge bg-warning text-dark" title="Stored DB content/key differs from CSV; reactivation keeps existing DB record intact.">DB content kept</span>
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

        <?php if ($newCnt > 0 || $retCnt > 0): ?>
          <button type="submit" class="btn btn-primary btn-lg">
            <i class="bi bi-check2-all me-1"></i> <?= $isReplace ? 'Replace Active Bank in ' . e($preview['course_code']) : 'Commit Selected Changes to ' . e($preview['course_code']) ?>
          </button>
        <?php else: ?>
          <div class="alert alert-secondary small mb-0">No new questions or eligible retired questions found to import.</div>
        <?php endif; ?>
      </div>
    </form>

    <script>
    (() => {
      // Strictly targets ONLY eligible retired-question row checkboxes (.ret-chk)
      const chks = () => Array.from(document.querySelectorAll('.ret-chk'));
      document.getElementById('selAllRetBtn')?.addEventListener('click', () => chks().forEach(c => { c.checked = true; }));
      document.getElementById('clrAllRetBtn')?.addEventListener('click', () => chks().forEach(c => { c.checked = false; }));
    })();
    </script>
  <?php endif; ?>
</div>
<?php include __DIR__ . '/../includes/footer.php'; ?>
