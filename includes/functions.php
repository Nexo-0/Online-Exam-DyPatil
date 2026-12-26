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
