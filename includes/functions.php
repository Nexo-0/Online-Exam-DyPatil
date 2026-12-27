<?php
/**
 * Shared formatting, validation, and CSV safety helpers.
 */
declare(strict_types=1);

function validate_email(string $email): bool
{
    return (bool) filter_var($email, FILTER_VALIDATE_EMAIL);
}

function clean_string(?string $s, int $maxLen = 255): string
{
    $s = trim((string) $s);
    $s = preg_replace('/\s+/u', ' ', $s) ?? '';
    if (mb_strlen($s) > $maxLen) {
        $s = mb_substr($s, 0, $maxLen);
    }
    return $s;
}

function clean_multiline(?string $s, int $maxLen = 4000): string
{
    $s = trim((string) $s);
    $s = str_replace(["\r\n", "\r"], "\n", $s);
    if (mb_strlen($s) > $maxLen) {
        $s = mb_substr($s, 0, $maxLen);
    }
    return $s;
}

function format_duration_seconds(int $seconds): string
{
    $seconds = max(0, $seconds);
    if ($seconds < 60) {
        return $seconds . 's';
    }
    $h = intdiv($seconds, 3600);
    $m = intdiv($seconds % 3600, 60);
    $s = $seconds % 60;
    if ($h > 0) {
        return sprintf('%dh %02dm %02ds', $h, $m, $s);
    }
    return $m . 'm ' . $s . 's';
}

function grade_letter(float $percent): string
{
    return match (true) {
        $percent >= 90 => 'A+',
        $percent >= 80 => 'A',
        $percent >= 70 => 'B+',
        $percent >= 60 => 'B',
        $percent >= 50 => 'C',
        $percent >= 40 => 'D',
        default        => 'F',
    };
}

function paginate_offset(int $page, int $perPage): int
{
    $page = max(1, $page);
    return ($page - 1) * $perPage;
}

/**
 * Neutralizes CSV formula injection (Excel/LibreOffice DDE payloads).
 */
function csv_safe(mixed $value): string
{
    $str = (string) ($value ?? '');
    if ($str !== '' && preg_match('/^[=+\-@\t\r]/', $str)) {
        return "'" . $str;
    }
    return $str;
}

/**
 * Normalizes a question text for duplicate detection (case-insensitive, punctuation-collapsed).
 */
function question_content_hash(string $text, int $quizId = 0): string
{
    $norm = mb_strtolower(trim($text));
    $norm = preg_replace('/\s+/u', ' ', $norm) ?? $norm;
    return hash('sha256', $quizId . '|' . $norm);
}

/**
 * Human-readable role badge label.
 */
function role_label(string $role): string
{
    return match ($role) {
        'super_admin' => 'Super Admin',
        'teacher'     => 'Teacher Admin',
        'admin'       => 'Faculty Admin',
        default       => 'Student',
    };
}

/**
 * Formats numeric scores cleanly (e.g. 185 instead of 185.00; 184.50 when fractional).
 */
function format_score(float|int|string $value): string
{
    $num = (float) $value;
    return (abs($num - round($num)) < 0.001)
        ? number_format($num, 0, '.', '')
        : rtrim(rtrim(number_format($num, 2, '.', ''), '0'), '.');
}

/**
 * Evaluates PASS / FAIL consistently using absolute `passing_marks` when configured,
 * falling back to legacy `passing_percent` ONLY for historical exams where `passing_marks` is NULL.
 *
 * @return array{passed:bool,label:string,rule:string,threshold_display:string}
 */
function evaluate_pass_fail(float $score, float $totalMarks, array $quizCfg): array
{
    if (array_key_exists('passing_marks', $quizCfg) && $quizCfg['passing_marks'] !== null && $quizCfg['passing_marks'] !== '') {
        $pm = (float) $quizCfg['passing_marks'];
        $passed = $score >= $pm;
        return [
            'passed'            => $passed,
            'label'             => $passed ? 'PASS' : 'FAIL',
            'rule'              => 'marks',
            'threshold_display' => format_score($pm) . ' / ' . format_score($totalMarks),
        ];
    }
    $pp = (float) ($quizCfg['passing_percent'] ?? 0);
    $pct = $totalMarks > 0 ? round(($score * 100.0) / $totalMarks, 2) : 0.0;
    $passed = $pct >= $pp;
    return [
        'passed'            => $passed,
        'label'             => $passed ? 'PASS' : 'FAIL',
        'rule'              => 'percent',
        'threshold_display' => rtrim(rtrim(number_format($pp, 2, '.', ''), '0'), '.') . '% (legacy)',
    ];
}

/**
 * Computes consistent attempt totals honoring per-exam marks_per_question
 * and optional negative marking. Clamps final score at >= 0.
 */
function calculate_attempt_totals(array $questions, array $validOpts, array $answers, array $quiz): array
{
    $marksPerQ = (isset($quiz['marks_per_question']) && (float) $quiz['marks_per_question'] > 0)
        ? (float) $quiz['marks_per_question']
        : 1.0;
    $negEnabled = !empty($quiz['negative_marking_enabled']);
    $negVal = ($negEnabled && isset($quiz['negative_marking_value'])) ? max(0.0, (float) $quiz['negative_marking_value']) : 0.0;

    $rawScore = 0.0;
    $totalMarks = 0.0;
    $correct = 0;
    $wrong = 0;
    $unanswered = 0;
    $grading = [];

    foreach ($questions as $q) {
        $qid = (int) $q['id'];
        $qMarks = (isset($quiz['marks_per_question']) && (float) $quiz['marks_per_question'] > 0)
            ? $marksPerQ
            : (float) ($q['marks'] ?? 1);
        $totalMarks += $qMarks;

        $picked = isset($answers[$qid]) ? (int) $answers[$qid] : 0;
        if ($picked <= 0 || !isset($validOpts[$qid][$picked])) {
            $grading[$qid] = [null, 0];
            $unanswered++;
        } elseif ($validOpts[$qid][$picked]) {
            $grading[$qid] = [$picked, 1];
            $rawScore += $qMarks;
            $correct++;
        } else {
            $grading[$qid] = [$picked, 0];
            $rawScore -= $negVal;
            $wrong++;
        }
    }

    return [
        'score'       => round(max(0.0, $rawScore), 2),
        'total_marks' => round($totalMarks, 2),
        'correct'     => $correct,
        'wrong'       => $wrong,
        'unanswered'  => $unanswered,
        'grading'     => $grading,
    ];
}

/**
 * Cryptographically secure Fisher-Yates shuffle using PHP random_int().
 */
function crypto_shuffle(array $items): array
{
    $arr = array_values($items);
    for ($i = count($arr) - 1; $i > 0; $i--) {
        $j = random_int(0, $i);
        [$arr[$i], $arr[$j]] = [$arr[$j], $arr[$i]];
    }
    return $arr;
}

/**
 * Hamilton (largest-remainder) integer apportionment subject to per-key capacity caps.
 *
 * @param array<string,float> $weights   Positive weight per bucket
 * @param array<string,int>   $caps      Maximum available items per bucket
 * @param int                 $total     Target total to allocate
 * @return array<string,int>
 */
function hamilton_apportion(array $weights, array $caps, int $total): array
{
    $alloc = [];
    foreach ($caps as $k => $_) {
        $alloc[$k] = 0;
    }
    if ($total <= 0) {
        return $alloc;
    }

    $active = [];
    foreach ($caps as $k => $cap) {
        if ($cap > 0) {
            $active[$k] = max(0.0001, (float) ($weights[$k] ?? 1.0));
        }
    }

    $remaining = $total;
    while ($remaining > 0 && !empty($active)) {
        $weightSum = array_sum($active);
        if ($weightSum <= 0) {
            break;
        }

        $floors = [];
        $rems = [];
        $floorSum = 0;
        $cappedAny = false;

        foreach ($active as $k => $w) {
            $exact = ($w / $weightSum) * $remaining;
            $capLeft = $caps[$k] - $alloc[$k];
            if ($exact >= $capLeft) {
                $alloc[$k] += $capLeft;
                $remaining -= $capLeft;
                unset($active[$k]);
                $cappedAny = true;
            } else {
                $fl = (int) floor($exact);
                $floors[$k] = $fl;
                $rems[$k] = $exact - $fl;
                $floorSum += $fl;
            }
        }

        if ($cappedAny) {
            continue;
        }

        foreach ($floors as $k => $fl) {
            $alloc[$k] += $fl;
        }
        $leftover = $remaining - $floorSum;

        // Sort keys by largest remainder descending; random_int breaks exact ties securely
        $keys = array_keys($rems);
        $tieSalt = [];
        foreach ($keys as $k) {
            $tieSalt[$k] = random_int(1, 1000000);
        }
        usort($keys, function ($a, $b) use ($rems, $tieSalt) {
            $cmp = $rems[$b] <=> $rems[$a];
            return $cmp !== 0 ? $cmp : ($tieSalt[$b] <=> $tieSalt[$a]);
        });

        foreach ($keys as $k) {
            if ($leftover <= 0) {
                break;
            }
            if ($alloc[$k] < $caps[$k]) {
                $alloc[$k]++;
                $leftover--;
            }
        }
        $remaining = 0;
    }

    return $alloc;
}

/**
 * Balanced server-side question selection using Hamilton largest-remainder
 * allocation across subject units and Easy/Medium/Hard difficulties with CSPRNG shuffling.
 *
 * @param array<int,array{id:int,unit:string,difficulty:string}> $candidates
 * @param array<string,float> $unitWeights  Optional official unit weightages from subject_units
 * @param array<string,float> $diffWeights  Defaults to MSBTE 40/40/20 (easy/medium/hard)
 * @return array{ids:int[],unit_counts:array<string,int>,diff_counts:array<string,int>,shortfall:int}
 */
function allocate_hamilton_balanced(
    array $candidates,
    int $targetCount,
    array $unitWeights = [],
    array $diffWeights = ['easy' => 40.0, 'medium' => 40.0, 'hard' => 20.0]
): array {
    $pool = []; // unit => difficulty => int[]
    $unitCaps = [];
    foreach ($candidates as $c) {
        $u = (string) $c['unit'];
        $d = (string) $c['difficulty'];
        $pool[$u][$d][] = (int) $c['id'];
        $unitCaps[$u] = ($unitCaps[$u] ?? 0) + 1;
    }

    $effectiveUnitWeights = [];
    foreach ($unitCaps as $u => $cap) {
        $effectiveUnitWeights[$u] = (isset($unitWeights[$u]) && (float) $unitWeights[$u] > 0)
            ? (float) $unitWeights[$u]
            : (float) $cap;
    }

    $unitTargets = hamilton_apportion($effectiveUnitWeights, $unitCaps, $targetCount);

    $picked = [];
    $unitCounts = [];
    $diffCounts = ['easy' => 0, 'medium' => 0, 'hard' => 0];

    foreach ($unitTargets as $u => $uNeed) {
        if ($uNeed <= 0) {
            continue;
        }
        $dCaps = [
            'easy'   => count($pool[$u]['easy'] ?? []),
            'medium' => count($pool[$u]['medium'] ?? []),
            'hard'   => count($pool[$u]['hard'] ?? []),
        ];
        $dTargets = hamilton_apportion($diffWeights, $dCaps, $uNeed);
        foreach ($dTargets as $d => $dNeed) {
            if ($dNeed <= 0) {
                continue;
            }
            $shuffled = crypto_shuffle($pool[$u][$d] ?? []);
            $take = array_slice($shuffled, 0, $dNeed);
            foreach ($take as $id) {
                $picked[] = $id;
                $unitCounts[$u] = ($unitCounts[$u] ?? 0) + 1;
                $diffCounts[$d] = ($diffCounts[$d] ?? 0) + 1;
            }
        }
    }

    $picked = crypto_shuffle($picked);
    return [
        'ids'         => $picked,
        'unit_counts' => $unitCounts,
        'diff_counts' => $diffCounts,
        'shortfall'   => max(0, $targetCount - count($picked)),
    ];
}

/**
 * Transactional, exact-once server-authoritative attempt finalizer.
 * Reused by both manual/timer submission (`submit-exam.php`) and server-enforced
 * interruption `auto_submit` (`log-interruption.php`).
 *
 * When `$alreadyInTransaction` is true, caller holds the transaction and row lock.
 *
 * @return array{ok:bool,already_submitted:bool,attempt_id:int,status:string,score?:float,total_marks?:float,auto_reason?:string}
 */
function finalize_exam_attempt(
    PDO $pdo,
    int $attemptId,
    int $userId,
    int $quizId,
    array $submittedAnswers = [],
    string $autoReason = '',
    bool $alreadyInTransaction = false,
    ?array $actor = null
): array {
    $ownTx = !$alreadyInTransaction;
    if ($ownTx) {
        $pdo->beginTransaction();
    }
    try {
        $attStmt = $pdo->prepare('SELECT * FROM attempts WHERE id = ? AND user_id = ? AND quiz_id = ? FOR UPDATE');
        $attStmt->execute([$attemptId, $userId, $quizId]);
        $att = $attStmt->fetch();

        if (!$att) {
            if ($ownTx) $pdo->rollBack();
            return ['ok' => false, 'already_submitted' => false, 'attempt_id' => $attemptId, 'status' => 'not_found'];
        }

        // Exact-once guarantee: never re-grade or duplicate an already-finalized attempt
        if ($att['status'] !== 'in_progress') {
            if ($ownTx) $pdo->commit();
            return [
                'ok'                => true,
                'already_submitted' => true,
                'attempt_id'        => (int) $att['id'],
                'status'            => (string) $att['status'],
                'score'             => (float) $att['score'],
                'total_marks'       => (float) $att['total_marks'],
                'auto_reason'       => (string) ($att['auto_submit_reason'] ?? ''),
            ];
        }

        if (!empty($att['deadline_at']) && time() > strtotime((string) $att['deadline_at']) && $autoReason === '') {
            $autoReason = 'time_expired';
        }

        // Server-saved answers always take precedence over missing POST fields
        $merged = [];
        $saStmt = $pdo->prepare('SELECT question_id, selected_option_id FROM attempt_answers WHERE attempt_id = ?');
        $saStmt->execute([$attemptId]);
        foreach ($saStmt->fetchAll() as $sa) {
            if ($sa['selected_option_id'] !== null) {
                $merged[(int) $sa['question_id']] = (int) $sa['selected_option_id'];
            }
        }
        foreach ($submittedAnswers as $k => $v) {
            $qk = (int) $k;
            $ov = (int) $v;
            if ($qk > 0 && $ov > 0 && !isset($merged[$qk])) {
                $merged[$qk] = $ov;
            }
        }

        $frozenIds = json_decode((string) ($att['question_order_json'] ?? ''), true);
        if (is_array($frozenIds) && $frozenIds) {
            $ph = implode(',', array_fill(0, count($frozenIds), '?'));
            $qStmt = $pdo->prepare("SELECT id, marks FROM questions WHERE quiz_id = ? AND id IN ($ph)");
            $qStmt->execute(array_merge([$quizId], array_map('intval', $frozenIds)));
        } else {
            $qStmt = $pdo->prepare('SELECT id, marks FROM questions WHERE quiz_id = ? AND is_active = 1');
            $qStmt->execute([$quizId]);
        }
        $questions = $qStmt->fetchAll();
        if (!$questions) {
            throw new RuntimeException('No questions found for grading.');
        }

        $qIds = array_column($questions, 'id');
        $phO = implode(',', array_fill(0, count($qIds), '?'));
        $oStmt = $pdo->prepare("SELECT id, question_id, is_correct FROM options WHERE question_id IN ($phO)");
        $oStmt->execute($qIds);

        $validOpts = [];
        foreach ($oStmt->fetchAll() as $o) {
            $validOpts[(int) $o['question_id']][(int) $o['id']] = (bool) $o['is_correct'];
        }

        $qInfoStmt = $pdo->prepare('SELECT marks_per_question, negative_marking_enabled, negative_marking_value FROM quizzes WHERE id = ? LIMIT 1');
        $qInfoStmt->execute([$quizId]);
        $quizCfg = $qInfoStmt->fetch() ?: [];

        $calc = calculate_attempt_totals($questions, $validOpts, $merged, $quizCfg);
        $score = $calc['score'];
        $totalMarks = $calc['total_marks'];
        $correct = $calc['correct'];
        $wrong = $calc['wrong'];
        $unanswered = $calc['unanswered'];
        $grading = $calc['grading'];

        $startedTs = !empty($att['started_at']) ? strtotime((string) $att['started_at']) : time();
        $timeTaken = max(0, time() - $startedTs);
        if (!empty($att['deadline_at'])) {
            $maxDur = max(0, strtotime((string) $att['deadline_at']) - $startedTs);
            if ($maxDur > 0 && $timeTaken > $maxDur) {
                $timeTaken = $maxDur;
            }
        }

        $status = $autoReason !== '' ? 'auto_submitted' : (!empty($att['is_flagged']) ? 'flagged' : 'submitted');
        $integrityHash = sign_payload([
            'attempt_id' => $attemptId,
            'user_id'    => $userId,
            'quiz_id'    => $quizId,
            'score'      => $score,
            'total'      => $totalMarks,
            'correct'    => $correct,
            'wrong'      => $wrong,
            'skipped'    => $unanswered,
        ]);

        $pdo->prepare('
            UPDATE attempts
            SET score = ?, total_marks = ?, correct_count = ?, wrong_count = ?, unanswered_count = ?,
                time_taken_sec = ?, status = ?, auto_submit_reason = ?, integrity_hash = ?, submitted_at = NOW()
            WHERE id = ?
        ')->execute([
            $score, $totalMarks, $correct, $wrong, $unanswered,
            $timeTaken, $status, $autoReason ?: null, $integrityHash, $attemptId,
        ]);

        $insAns = $pdo->prepare('
            INSERT INTO attempt_answers (attempt_id, question_id, selected_option_id, original_option_id, is_correct, original_is_correct, saved_at)
            VALUES (?, ?, ?, ?, ?, ?, NOW())
            ON DUPLICATE KEY UPDATE
                selected_option_id = VALUES(selected_option_id),
                original_option_id = VALUES(original_option_id),
                is_correct = VALUES(is_correct),
                original_is_correct = VALUES(original_is_correct),
                saved_at = NOW()
        ');
        foreach ($grading as $qid => [$pickedOpt, $isCorr]) {
            $insAns->execute([$attemptId, $qid, $pickedOpt, $pickedOpt, $isCorr, $isCorr]);
        }

        if ($ownTx) {
            $pdo->commit();
        }
        audit_log($actor ?? ['id' => $userId, 'role' => 'student'],
            $autoReason !== '' ? 'exam_auto_submitted' : 'exam_submitted',
            'attempt',
            $attemptId,
            null,
            ['quiz_id' => $quizId, 'score' => $score, 'total' => $totalMarks, 'reason' => $autoReason ?: 'manual']
        );

        return [
            'ok'                => true,
            'already_submitted' => false,
            'attempt_id'        => $attemptId,
            'status'            => $status,
            'score'             => $score,
            'total_marks'       => $totalMarks,
            'auto_reason'       => $autoReason,
        ];
    } catch (Throwable $e) {
        if ($ownTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}
