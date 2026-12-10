<?php
declare(strict_types=1);

namespace App\Core;

use RuntimeException;

/**
 * Pure-PHP ISO/IEC 18004 QR Code SVG Renderer (Byte Mode, EC Level M, Versions 1–10)
 * Generates scannable TOTP QR codes locally without leaking secrets to external APIs.
 */
final class QrCodeSvg
{
    private const ALIGN_COORDS = [
        1 => [],
        2 => [6, 18],
        3 => [6, 22],
        4 => [6, 26],
        5 => [6, 30],
        6 => [6, 34],
        7 => [6, 22, 38],
        8 => [6, 24, 42],
        9 => [6, 26, 46],
        10 => [6, 28, 50],
    ];

    /**
     * EC Level M parameters per version: [maxBytes, blocks: [[count, dataCw, ecCw], ...]]
     */
    private const EC_M_SPECS = [
        1  => [14,  [[1, 16, 10]]],
        2  => [26,  [[1, 28, 16]]],
        3  => [42,  [[1, 44, 26]]],
        4  => [62,  [[2, 32, 18]]],
        5  => [84,  [[2, 43, 24]]],
        6  => [106, [[4, 27, 16]]],
        7  => [122, [[4, 31, 18]]],
        8  => [152, [[2, 38, 22], [2, 39, 22]]],
        9  => [180, [[3, 36, 22], [2, 37, 22]]],
        10 => [213, [[4, 43, 26], [1, 44, 26]]],
    ];

    public static function render(string $text, int $sizePx = 220): string
    {
        $matrix = self::encode($text);
        $n = count($matrix);
        $quiet = 4;
        $total = $n + $quiet * 2;
        $paths = [];

        for ($r = 0; $r < $n; $r++) {
            for ($c = 0; $c < $n; $c++) {
                if ($matrix[$r][$c] === 1) {
                    $x = $c + $quiet;
                    $y = $r + $quiet;
                    $paths[] = "M{$x},{$y}h1v1h-1z";
                }
            }
        }

        $d = implode('', $paths);
        return sprintf(
            '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 %d %d" width="%d" height="%d" shape-rendering="crispEdges" role="img" aria-label="TOTP Authenticator QR Code"><rect width="100%%" height="100%%" fill="#ffffff"/><path d="%s" fill="#0f172a"/></svg>',
            $total,
            $total,
            $sizePx,
            $sizePx,
            $d
        );
    }

    public static function encode(string $text): array
    {
        $len = strlen($text);
        $version = 0;
        foreach (self::EC_M_SPECS as $v => [$maxBytes, $_]) {
            if ($len <= $maxBytes) {
                $version = $v;
                break;
            }
        }
        if ($version === 0) {
            throw new RuntimeException('Payload too long for QR V1-V10 M.');
        }

        $blocksSpec = self::EC_M_SPECS[$version][1];
        $totalDataCw = 0;
        foreach ($blocksSpec as [$cnt, $dc, $_]) {
            $totalDataCw += $cnt * $dc;
        }

        // Build bitstream: Mode 0100 (Byte), Char count (8 bits for V1-9, 16 bits for V10)
        $bits = '0100';
        $countBits = $version <= 9 ? 8 : 16;
        $bits .= str_pad(decbin($len), $countBits, '0', STR_PAD_LEFT);
        for ($i = 0; $i < $len; $i++) {
            $bits .= str_pad(decbin(ord($text[$i])), 8, '0', STR_PAD_LEFT);
        }

        $maxBits = $totalDataCw * 8;
        $termLen = min(4, $maxBits - strlen($bits));
        $bits .= str_repeat('0', $termLen);
        while (strlen($bits) % 8 !== 0) {
            $bits .= '0';
        }
        $padBytes = ['11101100', '00010001']; // 0xEC, 0x11
        $padIdx = 0;
        while (strlen($bits) < $maxBits) {
            $bits .= $padBytes[$padIdx % 2];
            $padIdx++;
        }

        $dataCodewords = [];
        for ($i = 0; $i < $maxBits; $i += 8) {
            $dataCodewords[] = bindec(substr($bits, $i, 8));
        }

        // Split into blocks and compute Reed-Solomon EC codewords
        $dataBlocks = [];
        $ecBlocks = [];
        $offset = 0;
        foreach ($blocksSpec as [$cnt, $dc, $ecCount]) {
            for ($b = 0; $b < $cnt; $b++) {
                $blk = array_slice($dataCodewords, $offset, $dc);
                $offset += $dc;
                $dataBlocks[] = $blk;
                $ecBlocks[] = self::rsEncode($blk, $ecCount);
            }
        }

        // Interleave data codewords, then EC codewords
        $interleaved = [];
        $maxDataLen = max(array_map('count', $dataBlocks));
        for ($i = 0; $i < $maxDataLen; $i++) {
            foreach ($dataBlocks as $blk) {
                if (isset($blk[$i])) {
                    $interleaved[] = $blk[$i];
                }
            }
        }
        $maxEcLen = max(array_map('count', $ecBlocks));
        for ($i = 0; $i < $maxEcLen; $i++) {
            foreach ($ecBlocks as $blk) {
                if (isset($blk[$i])) {
                    $interleaved[] = $blk[$i];
                }
            }
        }

        $finalBits = '';
        foreach ($interleaved as $cw) {
            $finalBits .= str_pad(decbin($cw), 8, '0', STR_PAD_LEFT);
        }

        [$baseMatrix, $isFunction] = self::initMatrix($version);
        self::placeDataBits($baseMatrix, $isFunction, $finalBits);

        $bestMask = 0;
        $bestScore = PHP_INT_MAX;
        $bestMatrix = $baseMatrix;

        for ($mask = 0; $mask < 8; $mask++) {
            $cand = self::applyMask($baseMatrix, $isFunction, $mask);
            self::writeFormatInfo($cand, $mask);
            if ($version >= 7) {
                self::writeVersionInfo($cand, $version);
            }
            $score = self::penaltyScore($cand);
            if ($score < $bestScore) {
                $bestScore = $score;
                $bestMask = $mask;
                $bestMatrix = $cand;
            }
        }

        return $bestMatrix;
    }

    private static function initMatrix(int $version): array
    {
        $n = 17 + 4 * $version;
        $m = array_fill(0, $n, array_fill(0, $n, 0));
        $fn = array_fill(0, $n, array_fill(0, $n, false));

        $setFn = static function (int $r, int $c, int $val) use (&$m, &$fn, $n): void {
            if ($r >= 0 && $r < $n && $c >= 0 && $c < $n) {
                $m[$r][$c] = $val;
                $fn[$r][$c] = true;
            }
        };

        // 3 Finder patterns + separators
        foreach ([[0, 0], [0, $n - 7], [$n - 7, 0]] as [$fr, $fc]) {
            for ($dr = -1; $dr <= 7; $dr++) {
                for ($dc = -1; $dc <= 7; $dc++) {
                    $r = $fr + $dr;
                    $c = $fc + $dc;
                    if ($r < 0 || $r >= $n || $c < 0 || $c >= $n) {
                        continue;
                    }
                    $inOuter = $dr >= 0 && $dr <= 6 && $dc >= 0 && $dc <= 6;
                    $isBorder = $dr === 0 || $dr === 6 || $dc === 0 || $dc === 6;
                    $isCenter = $dr >= 2 && $dr <= 4 && $dc >= 2 && $dc <= 4;
                    $val = ($inOuter && ($isBorder || $isCenter)) ? 1 : 0;
                    $setFn($r, $c, $val);
                }
            }
        }

        // Timing patterns
        for ($i = 8; $i < $n - 8; $i++) {
            $val = ($i % 2 === 0) ? 1 : 0;
            $setFn(6, $i, $val);
            $setFn($i, 6, $val);
        }

        // Alignment patterns
        $coords = self::ALIGN_COORDS[$version];
        foreach ($coords as $ar) {
            foreach ($coords as $ac) {
                if (
                    ($ar <= 8 && $ac <= 8) ||
                    ($ar <= 8 && $ac >= $n - 8) ||
                    ($ar >= $n - 8 && $ac <= 8)
                ) {
                    continue;
                }
                for ($dr = -2; $dr <= 2; $dr++) {
                    for ($dc = -2; $dc <= 2; $dc++) {
                        $val = (abs($dr) === 2 || abs($dc) === 2 || ($dr === 0 && $dc === 0)) ? 1 : 0;
                        $setFn($ar + $dr, $ac + $dc, $val);
                    }
                }
            }
        }

        // Dark module
        $setFn($n - 8, 8, 1);

        // Reserve format info areas
        for ($i = 0; $i <= 8; $i++) {
            if ($i !== 6) {
                $setFn(8, $i, 0);
                $setFn($i, 8, 0);
            }
        }
        for ($i = 0; $i < 8; $i++) {
            $setFn(8, $n - 1 - $i, 0);
            if ($i < 7) {
                $setFn($n - 1 - $i, 8, 0);
            }
        }

        // Reserve version info areas (V7+)
        if ($version >= 7) {
            for ($i = 0; $i < 6; $i++) {
                for ($j = 0; $j < 3; $j++) {
                    $setFn($i, $n - 11 + $j, 0);
                    $setFn($n - 11 + $j, $i, 0);
                }
            }
        }

        return [$m, $fn];
    }

    private static function placeDataBits(array &$m, array $fn, string $bits): void
    {
        $n = count($m);
        $bitIdx = 0;
        $bitLen = strlen($bits);
        $dir = -1;

        for ($col = $n - 1; $col > 0; $col -= 2) {
            if ($col === 6) {
                $col--;
            }
            for ($step = 0; $step < $n; $step++) {
                $row = ($dir === -1) ? ($n - 1 - $step) : $step;
                for ($cOffset = 0; $cOffset < 2; $cOffset++) {
                    $c = $col - $cOffset;
                    if (!$fn[$row][$c]) {
                        $m[$row][$c] = ($bitIdx < $bitLen && $bits[$bitIdx] === '1') ? 1 : 0;
                        $bitIdx++;
                    }
                }
            }
            $dir = -$dir;
        }
    }

    private static function applyMask(array $m, array $fn, int $mask): array
    {
        $n = count($m);
        for ($r = 0; $r < $n; $r++) {
            for ($c = 0; $c < $n; $c++) {
                if ($fn[$r][$c]) {
                    continue;
                }
                $invert = match ($mask) {
                    0 => (($r + $c) % 2) === 0,
                    1 => ($r % 2) === 0,
                    2 => ($c % 3) === 0,
                    3 => (($r + $c) % 3) === 0,
                    4 => ((intdiv($r, 2) + intdiv($c, 3)) % 2) === 0,
                    5 => ((($r * $c) % 2) + (($r * $c) % 3)) === 0,
                    6 => (((($r * $c) % 2) + (($r * $c) % 3)) % 2) === 0,
                    7 => (((($r + $c) % 2) + (($r * $c) % 3)) % 2) === 0,
                    default => false,
                };
                if ($invert) {
                    $m[$r][$c] ^= 1;
                }
            }
        }
        return $m;
    }

    private static function writeFormatInfo(array &$m, int $mask): void
    {
        $n = count($m);
        // EC Level M = 00
        $data = (0b00 << 3) | ($mask & 0x7);
        $rem = $data << 10;
        $gen = 0x537;
        for ($i = 14; $i >= 10; $i--) {
            if (($rem & (1 << $i)) !== 0) {
                $rem ^= ($gen << ($i - 10));
            }
        }
        $bits = (($data << 10) | $rem) ^ 0x5412;

        // Top-left copy (bit 14 -> bit 0)
        $coords1 = [
            [8, 0], [8, 1], [8, 2], [8, 3], [8, 4], [8, 5], [8, 7], [8, 8],
            [7, 8], [5, 8], [4, 8], [3, 8], [2, 8], [1, 8], [0, 8],
        ];
        // Split copy (bit 14 -> bit 0)
        $coords2 = [
            [$n - 1, 8], [$n - 2, 8], [$n - 3, 8], [$n - 4, 8], [$n - 5, 8], [$n - 6, 8], [$n - 7, 8],
            [8, $n - 8], [8, $n - 7], [8, $n - 6], [8, $n - 5], [8, $n - 4], [8, $n - 3], [8, $n - 2], [8, $n - 1],
        ];

        for ($i = 0; $i < 15; $i++) {
            $bit = ($bits >> (14 - $i)) & 1;
            $m[$coords1[$i][0]][$coords1[$i][1]] = $bit;
            $m[$coords2[$i][0]][$coords2[$i][1]] = $bit;
        }
    }

    private static function writeVersionInfo(array &$m, int $version): void
    {
        $n = count($m);
        $rem = $version << 12;
        $gen = 0x1F25;
        for ($i = 17; $i >= 12; $i--) {
            if (($rem & (1 << $i)) !== 0) {
                $rem ^= ($gen << ($i - 12));
            }
        }
        $bits = ($version << 12) | $rem;

        for ($i = 0; $i < 18; $i++) {
            $bit = ($bits >> $i) & 1;
            $a = intdiv($i, 3);
            $b = $n - 11 + ($i % 3);
            $m[$a][$b] = $bit;
            $m[$b][$a] = $bit;
        }
    }

    private static function penaltyScore(array $m): int
    {
        $n = count($m);
        $score = 0;

        // Rule 1: 5+ consecutive same-color modules in row or column
        for ($r = 0; $r < $n; $r++) {
            $run = 1;
            for ($c = 1; $c < $n; $c++) {
                if ($m[$r][$c] === $m[$r][$c - 1]) {
                    $run++;
                } else {
                    if ($run >= 5) {
                        $score += 3 + ($run - 5);
                    }
                    $run = 1;
                }
            }
            if ($run >= 5) {
                $score += 3 + ($run - 5);
            }
        }
        for ($c = 0; $c < $n; $c++) {
            $run = 1;
            for ($r = 1; $r < $n; $r++) {
                if ($m[$r][$c] === $m[$r - 1][$c]) {
                    $run++;
                } else {
                    if ($run >= 5) {
                        $score += 3 + ($run - 5);
                    }
                    $run = 1;
                }
            }
            if ($run >= 5) {
                $score += 3 + ($run - 5);
            }
        }

        // Rule 2: 2x2 blocks
        for ($r = 0; $r < $n - 1; $r++) {
            for ($c = 0; $c < $n - 1; $c++) {
                $v = $m[$r][$c];
                if ($v === $m[$r][$c + 1] && $v === $m[$r + 1][$c] && $v === $m[$r + 1][$c + 1]) {
                    $score += 3;
                }
            }
        }

        // Rule 3: 1:1:3:1:1 finder-like patterns
        $p1 = [1, 0, 1, 1, 1, 0, 1, 0, 0, 0, 0];
        $p2 = [0, 0, 0, 0, 1, 0, 1, 1, 1, 0, 1];
        for ($r = 0; $r < $n; $r++) {
            for ($c = 0; $c <= $n - 11; $c++) {
                $slice = array_slice($m[$r], $c, 11);
                if ($slice === $p1 || $slice === $p2) {
                    $score += 40;
                }
            }
        }
        for ($c = 0; $c < $n; $c++) {
            for ($r = 0; $r <= $n - 11; $r++) {
                $slice = [];
                for ($k = 0; $k < 11; $k++) {
                    $slice[] = $m[$r + $k][$c];
                }
                if ($slice === $p1 || $slice === $p2) {
                    $score += 40;
                }
            }
        }

        // Rule 4: dark ratio balance
        $dark = 0;
        for ($r = 0; $r < $n; $r++) {
            $dark += array_sum($m[$r]);
        }
        $pct = ($dark * 100.0) / ($n * $n);
        $k = (int)floor(abs($pct - 50.0) / 5.0);
        $score += $k * 10;

        return $score;
    }

    private static function rsEncode(array $data, int $ecCount): array
    {
        static $exp = null;
        static $log = null;
        if ($exp === null) {
            $exp = array_fill(0, 512, 0);
            $log = array_fill(0, 256, 0);
            $x = 1;
            for ($i = 0; $i < 255; $i++) {
                $exp[$i] = $x;
                $log[$x] = $i;
                $x <<= 1;
                if (($x & 0x100) !== 0) {
                    $x ^= 0x11D;
                }
            }
            for ($i = 255; $i < 512; $i++) {
                $exp[$i] = $exp[$i - 255];
            }
        }

        $mul = static function (int $a, int $b) use ($exp, $log): int {
            if ($a === 0 || $b === 0) {
                return 0;
            }
            return $exp[$log[$a] + $log[$b]];
        };

        // Build generator polynomial
        $gen = [1];
        for ($i = 0; $i < $ecCount; $i++) {
            $next = array_fill(0, count($gen) + 1, 0);
            for ($j = 0; $j < count($gen); $j++) {
                $next[$j] ^= $gen[$j];
                $next[$j + 1] ^= $mul($gen[$j], $exp[$i]);
            }
            $gen = $next;
        }

        $rem = array_merge($data, array_fill(0, $ecCount, 0));
        $dataLen = count($data);
        for ($i = 0; $i < $dataLen; $i++) {
            $factor = $rem[$i];
            if ($factor !== 0) {
                for ($j = 0; $j <= $ecCount; $j++) {
                    $rem[$i + $j] ^= $mul($gen[$j], $factor);
                }
            }
        }

        return array_slice($rem, $dataLen);
    }
}
