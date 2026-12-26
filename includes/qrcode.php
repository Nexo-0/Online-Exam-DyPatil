<?php
/**
 * Minimal Pure-PHP QR Code SVG Generator (ISO/IEC 18004, Byte mode, ECC Level L, Versions 1–10).
 * ZERO external dependencies and ZERO network calls — keeps TOTP secrets strictly local.
 */
declare(strict_types=1);

function qr_gf_exp(int $n): int
{
    static $exp = null;
    if ($exp === null) {
        $exp = array_fill(0, 512, 0);
        $x = 1;
        for ($i = 0; $i < 255; $i++) {
            $exp[$i] = $x;
            $x <<= 1;
            if ($x & 0x100) $x ^= 0x11D;
        }
        for ($i = 255; $i < 512; $i++) $exp[$i] = $exp[$i - 255];
    }
    return $exp[$n];
}

function qr_gf_log(int $n): int
{
    static $log = null;
    if ($log === null) {
        $log = array_fill(0, 256, 0);
        for ($i = 0; $i < 255; $i++) $log[qr_gf_exp($i)] = $i;
    }
    return $log[$n];
}

function qr_poly_mul(array $p, array $q): array
{
    $r = array_fill(0, count($p) + count($q) - 1, 0);
    foreach ($p as $i => $pv) {
        foreach ($q as $j => $qv) {
            if ($pv && $qv) $r[$i + $j] ^= qr_gf_exp(qr_gf_log($pv) + qr_gf_log($qv));
        }
    }
    return $r;
}

function qr_rs_gen(int $deg): array
{
    $g = [1];
    for ($i = 0; $i < $deg; $i++) {
        $g = qr_poly_mul($g, [1, qr_gf_exp($i)]);
    }
    return $g;
}

function qr_rs_encode(array $data, int $ecLen): array
{
    $gen = qr_rs_gen($ecLen);
    $res = array_merge($data, array_fill(0, $ecLen, 0));
    $n = count($data);
    for ($i = 0; $i < $n; $i++) {
        $coef = $res[$i];
        if ($coef !== 0) {
            for ($j = 0; $j < count($gen); $j++) {
                $res[$i + $j] ^= qr_gf_exp(qr_gf_log($gen[$j]) + qr_gf_log($coef));
            }
        }
    }
    return array_slice($res, $n);
}

/**
 * ECC Level L specs for Versions 1–10:
 *   [maxBytes, totalDataCW, ecPerBlock, [[blockCount, dataCWPerBlock], ...], alignmentCenters]
 */
function qr_version_specs(): array
{
    return [
        1  => [17,  19,  7,  [[1, 19]],                []],
        2  => [32,  34,  10, [[1, 34]],                [6, 18]],
        3  => [53,  55,  15, [[1, 55]],                [6, 22]],
        4  => [78,  80,  20, [[1, 80]],                [6, 26]],
        5  => [106, 108, 26, [[1, 108]],               [6, 30]],
        6  => [134, 136, 18, [[2, 68]],                [6, 34]],
        7  => [154, 156, 20, [[2, 78]],                [6, 22, 38]],
        8  => [192, 194, 24, [[2, 97]],                [6, 24, 42]],
        9  => [230, 232, 30, [[2, 116]],               [6, 26, 46]],
        10 => [271, 274, 18, [[2, 68], [2, 69]],       [6, 28, 50]],
    ];
}

function qr_bch_format(int $data5): int
{
    $d = $data5 << 10;
    while (strlen(decbin($d)) >= 11) {
        $d ^= (0x537 << (strlen(decbin($d)) - 11));
    }
    return (($data5 << 10) | $d) ^ 0x5412;
}

function qr_bch_version(int $ver): int
{
    $d = $ver << 12;
    while (strlen(decbin($d)) >= 13) {
        $d ^= (0x1F25 << (strlen(decbin($d)) - 13));
    }
    return ($ver << 12) | $d;
}

function qr_encode_matrix(string $text): array
{
    $bytes = array_values(unpack('C*', $text));
    $len = count($bytes);
    $specs = qr_version_specs();
    $ver = 0;
    foreach ($specs as $v => $sp) {
        if ($len <= $sp[0]) { $ver = $v; break; }
    }
    if ($ver === 0) {
        throw new InvalidArgumentException('QR payload too large (max 271 bytes).');
    }
    [, $totalDataCW, $ecPerBlock, $groups, $align] = $specs[$ver];

    // Bit buffer: Mode 0100 (byte), length (8 bits for V1-9, 16 bits for V10)
    $bits = '0100' . str_pad(decbin($len), $ver >= 10 ? 16 : 8, '0', STR_PAD_LEFT);
    foreach ($bytes as $b) {
        $bits .= str_pad(decbin($b), 8, '0', STR_PAD_LEFT);
    }
    $capBits = $totalDataCW * 8;
    $bits .= str_repeat('0', min(4, $capBits - strlen($bits)));
    $rem = strlen($bits) % 8;
    if ($rem !== 0) $bits .= str_repeat('0', 8 - $rem);

    $dataCW = [];
    for ($i = 0; $i < strlen($bits); $i += 8) {
        $dataCW[] = bindec(substr($bits, $i, 8));
    }
    $padBytes = [0xEC, 0x11];
    $pi = 0;
    while (count($dataCW) < $totalDataCW) {
        $dataCW[] = $padBytes[$pi % 2];
        $pi++;
    }

    // Split into RS blocks & interleave
    $dataBlocks = [];
    $ecBlocks = [];
    $offset = 0;
    foreach ($groups as [$cnt, $bLen]) {
        for ($i = 0; $i < $cnt; $i++) {
            $blk = array_slice($dataCW, $offset, $bLen);
            $offset += $bLen;
            $dataBlocks[] = $blk;
            $ecBlocks[] = qr_rs_encode($blk, $ecPerBlock);
        }
    }
    $stream = [];
    $maxDLen = max(array_map('count', $dataBlocks));
    for ($i = 0; $i < $maxDLen; $i++) {
        foreach ($dataBlocks as $blk) if (isset($blk[$i])) $stream[] = $blk[$i];
    }
    for ($i = 0; $i < $ecPerBlock; $i++) {
        foreach ($ecBlocks as $eb) if (isset($eb[$i])) $stream[] = $eb[$i];
    }
    $bitStream = '';
    foreach ($stream as $cw) $bitStream .= str_pad(decbin($cw), 8, '0', STR_PAD_LEFT);

    $size = 17 + 4 * $ver;
    $mod = array_fill(0, $size, array_fill(0, $size, null));
    $res = array_fill(0, $size, array_fill(0, $size, false));

    $place = function (int $r, int $c, bool $val, bool $reserve = true) use (&$mod, &$res, $size): void {
        if ($r < 0 || $c < 0 || $r >= $size || $c >= $size) return;
        $mod[$r][$c] = $val;
        if ($reserve) $res[$r][$c] = true;
    };

    // Finder patterns + separators
    foreach ([[0, 0], [0, $size - 7], [$size - 7, 0]] as [$fr, $fc]) {
        for ($r = -1; $r <= 7; $r++) {
            for ($c = -1; $c <= 7; $c++) {
                $dark = ($r >= 0 && $r <= 6 && $c >= 0 && $c <= 6) && (
                    $r === 0 || $r === 6 || $c === 0 || $c === 6 ||
                    ($r >= 2 && $r <= 4 && $c >= 2 && $c <= 4)
                );
                $place($fr + $r, $fc + $c, $dark, true);
            }
        }
    }

    // Alignment patterns
    foreach ($align as $ar) {
        foreach ($align as $ac) {
            if ($res[$ar][$ac]) continue;
            for ($r = -2; $r <= 2; $r++) {
                for ($c = -2; $c <= 2; $c++) {
                    $dark = (max(abs($r), abs($c)) !== 1);
                    $place($ar + $r, $ac + $c, $dark, true);
                }
            }
        }
    }

    // Timing patterns
    for ($i = 8; $i < $size - 8; $i++) {
        $dark = ($i % 2 === 0);
        if (!$res[6][$i]) $place(6, $i, $dark, true);
        if (!$res[$i][6]) $place($i, 6, $dark, true);
    }

    // Dark module + reserve format areas
    $place(4 * $ver + 9, 8, true, true);
    for ($i = 0; $i < 9; $i++) {
        if (!$res[8][$i]) $res[8][$i] = true;
        if (!$res[$i][8]) $res[$i][8] = true;
    }
    for ($i = 0; $i < 8; $i++) {
        $res[8][$size - 1 - $i] = true;
        $res[$size - 1 - $i][8] = true;
    }

    // Version info (V7+)
    if ($ver >= 7) {
        $vi = qr_bch_version($ver);
        for ($i = 0; $i < 18; $i++) {
            $bit = (($vi >> $i) & 1) === 1;
            $r = intdiv($i, 3);
            $c = $size - 11 + ($i % 3);
            $place($r, $c, $bit, true);
            $place($c, $r, $bit, true);
        }
    }

    // Place data bits (zigzag upwards from bottom-right)
    $bi = 0;
    $bLen = strlen($bitStream);
    $up = true;
    for ($col = $size - 1; $col > 0; $col -= 2) {
        if ($col === 6) $col--;
        for ($i = 0; $i < $size; $i++) {
            $r = $up ? ($size - 1 - $i) : $i;
            foreach ([$col, $col - 1] as $c) {
                if (!$res[$r][$c]) {
                    $bit = ($bi < $bLen) && $bitStream[$bi] === '1';
                    $bi++;
                    $mod[$r][$c] = $bit;
                }
            }
        }
        $up = !$up;
    }

    // Evaluate all 8 mask patterns and choose lowest penalty
    $bestMask = 0;
    $bestScore = PHP_INT_MAX;
    $bestGrid = null;

    for ($m = 0; $m < 8; $m++) {
        $g = $mod;
        for ($r = 0; $r < $size; $r++) {
            for ($c = 0; $c < $size; $c++) {
                if ($res[$r][$c]) continue;
                $inv = match ($m) {
                    0 => (($r + $c) % 2) === 0,
                    1 => ($r % 2) === 0,
                    2 => ($c % 3) === 0,
                    3 => (($r + $c) % 3) === 0,
                    4 => ((intdiv($r, 2) + intdiv($c, 3)) % 2) === 0,
                    5 => (($r * $c) % 2 + ($r * $c) % 3) === 0,
                    6 => ((($r * $c) % 2 + ($r * $c) % 3) % 2) === 0,
                    7 => ((($r + $c) % 2 + ($r * $c) % 3) % 2) === 0,
                };
                if ($inv) $g[$r][$c] = !$g[$r][$c];
            }
        }

        // Write format info (ECC L = 01)
        $fi = qr_bch_format((0b01 << 3) | $m);
        for ($i = 0; $i < 15; $i++) {
            $bit = (($fi >> $i) & 1) === 1;
            // Around top-left
            if ($i < 6)      $g[$i][8] = $bit;
            elseif ($i < 8)  $g[$i + 1][8] = $bit;
            else             $g[8][$i < 9 ? 7 : (14 - $i)] = $bit;
            // Split copy
            if ($i < 8)      $g[8][$size - 1 - $i] = $bit;
            else             $g[$size - 15 + $i][8] = $bit;
        }
        $g[4 * $ver + 9][8] = true;

        // Simple effective penalty (runs + 2x2 blocks + balance)
        $score = 0;
        $darks = 0;
        for ($r = 0; $r < $size; $r++) {
            $runR = 1; $runC = 1;
            for ($c = 1; $c < $size; $c++) {
                if ($g[$r][$c] === $g[$r][$c - 1]) $runR++; else { if ($runR >= 5) $score += $runR - 2; $runR = 1; }
                if ($g[$c][$r] === $g[$c - 1][$r]) $runC++; else { if ($runC >= 5) $score += $runC - 2; $runC = 1; }
            }
            if ($runR >= 5) $score += $runR - 2;
            if ($runC >= 5) $score += $runC - 2;
            for ($c = 0; $c < $size; $c++) {
                if ($g[$r][$c]) $darks++;
                if ($r < $size - 1 && $c < $size - 1) {
                    $v = $g[$r][$c];
                    if ($v === $g[$r][$c + 1] && $v === $g[$r + 1][$c] && $v === $g[$r + 1][$c + 1]) $score += 3;
                }
            }
        }
        $pct = ($darks * 100.0) / ($size * $size);
        $score += (int) (floor(abs($pct - 50) / 5) * 10);

        if ($score < $bestScore) {
            $bestScore = $score;
            $bestMask = $m;
            $bestGrid = $g;
        }
    }

    return $bestGrid;
}

/**
 * Renders a crisp, quiet-zone-padded inline SVG QR code.
 */
function qr_render_svg(string $text, int $modulePx = 5, int $quiet = 4): string
{
    $grid = qr_encode_matrix($text);
    $n = count($grid);
    $dim = ($n + 2 * $quiet) * $modulePx;
    $paths = '';
    for ($r = 0; $r < $n; $r++) {
        for ($c = 0; $c < $n; $c++) {
            if ($grid[$r][$c]) {
                $x = ($c + $quiet) * $modulePx;
                $y = ($r + $quiet) * $modulePx;
                $paths .= "M{$x},{$y}h{$modulePx}v{$modulePx}h-{$modulePx}z";
            }
        }
    }
    return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' . $dim . ' ' . $dim . '" width="' . $dim . '" height="' . $dim . '" role="img" aria-label="TOTP Authenticator QR Code" shape-rendering="crispEdges">'
        . '<rect width="' . $dim . '" height="' . $dim . '" fill="#FFFFFF"/>'
        . '<path d="' . $paths . '" fill="#171717"/></svg>';
}
