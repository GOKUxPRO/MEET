<?php

namespace App\Worker;

class Trends
{
    public static function sideOf(mixed $n): string
    {
        return ((float)$n >= 5) ? 'B' : 'S';
    }

    public static function norm(mixed $s): ?string
    {
        if ($s === 'BIG' || $s === 'B') {
            return 'B';
        }
        if ($s === 'SMALL' || $s === 'S') {
            return 'S';
        }
        if (is_int($s) || is_float($s) || (is_string($s) && preg_match('/^\d+$/', $s))) {
            return ((float)$s >= 5) ? 'B' : 'S';
        }
        return null;
    }

    public static function analyzeTrends(array $rawSides): array
    {
        $sides = [];
        foreach ($rawSides as $rs) {
            $n = self::norm($rs);
            if ($n !== null) {
                $sides[] = $n;
            }
        }
        $N = count($sides);
        if ($N < 10) {
            return ['N' => $N, 'error' => 'not enough history'];
        }

        $big = 0;
        foreach ($sides as $s) {
            if ($s === 'B') {
                $big++;
            }
        }
        $small = $N - $big;

        $pctIn = function (int $w) use ($sides, $N): float {
            $slice = array_slice($sides, 0, min($w, $N));
            if (!$slice) {
                return 50.0;
            }
            $b = 0;
            foreach ($slice as $s) {
                if ($s === 'B') {
                    $b++;
                }
            }
            return round(($b / count($slice)) * 100, 1);
        };

        $freq = [
            'last10' => $pctIn(10),
            'last20' => $pctIn(20),
            'last30' => $pctIn(30),
            'last50' => $pctIn(50),
            'last100' => $pctIn(100),
            'last200' => $pctIn(200),
            'last300' => $pctIn(300),
            'overall' => round(($big / $N) * 100, 1),
        ];

        $curStreak = 1;
        $streakSide = $sides[0];
        for ($i = 1; $i < $N && $sides[$i] === $streakSide; $i++) {
            $curStreak++;
        }

        $streakStats = [];
        foreach (['B', 'S'] as $target) {
            for ($k = 1; $k <= 8; $k++) {
                $same = 0;
                $total = 0;
                for ($i = 0; $i < $N - $k; $i++) {
                    $ok = true;
                    for ($j = 0; $j < $k; $j++) {
                        if ($sides[$i + $j] !== $target) {
                            $ok = false;
                            break;
                        }
                    }
                    if (!$ok) {
                        continue;
                    }
                    $total++;
                    if ($sides[$i + $k] === $target) {
                        $same++;
                    }
                }
                if ($total >= 3) {
                    $streakStats["{$target}_{$k}"] = [
                        'pct' => round(($same / $total) * 100, 1),
                        'n' => $total,
                    ];
                }
            }
        }

        $tr = ['BB' => 0, 'BS' => 0, 'SB' => 0, 'SS' => 0];
        for ($i = 0; $i < $N - 1; $i++) {
            $pair = $sides[$i] . $sides[$i + 1];
            $tr[$pair]++;
        }
        $transitions = [];
        foreach (['B', 'S'] as $from) {
            $tB = $tr[$from . 'B'];
            $tS = $tr[$from . 'S'];
            $tot = $tB + $tS;
            if ($tot >= 5) {
                $transitions["from_{$from}"] = [
                    'pBig' => round(($tB / $tot) * 100, 1),
                    'pSmall' => round(($tS / $tot) * 100, 1),
                    'n' => $tot,
                ];
            }
        }

        $tr2 = [];
        for ($i = 0; $i < $N - 2; $i++) {
            $k = $sides[$i] . $sides[$i + 1];
            if (!isset($tr2[$k])) {
                $tr2[$k] = ['B' => 0, 'S' => 0];
            }
            $tr2[$k][$sides[$i + 2]]++;
        }
        $transitions2 = [];
        foreach ($tr2 as $k => $v) {
            $tot = $v['B'] + $v['S'];
            if ($tot >= 3) {
                $transitions2["after_{$k}"] = [
                    'pBig' => round(($v['B'] / $tot) * 100, 1),
                    'pSmall' => round(($v['S'] / $tot) * 100, 1),
                    'n' => $tot,
                ];
            }
        }

        $altLen = 1;
        for ($i = 1; $i < $N && $sides[$i] !== $sides[$i - 1]; $i++) {
            $altLen++;
        }
        $altDetected = $altLen >= 4;
        $altExpectedNext = $altDetected ? ($sides[0] === 'B' ? 'S' : 'B') : null;

        $bestMatch = ['len' => 0, 'pattern' => '', 'pBig' => 50, 'pSmall' => 50, 'samples' => 0];
        for ($len = 6; $len >= 2; $len--) {
            if ($N < $len + 3) {
                continue;
            }
            $pat = implode('', array_slice($sides, 0, $len));
            $bC = 0;
            $sC = 0;
            for ($i = 1; $i < $N - $len; $i++) {
                $sub = implode('', array_slice($sides, $i, $len));
                if ($sub === $pat && $i + $len < $N) {
                    if ($sides[$i + $len] === 'B') {
                        $bC++;
                    } else {
                        $sC++;
                    }
                }
            }
            $tot = $bC + $sC;
            if ($tot >= 2) {
                $bestMatch = [
                    'len' => $len,
                    'pattern' => $pat,
                    'pBig' => round(($bC / $tot) * 100, 1),
                    'pSmall' => round(($sC / $tot) * 100, 1),
                    'samples' => $tot,
                ];
                break;
            }
        }

        $lastPos = ['B' => -1, 'S' => -1];
        $gaps = ['B' => [], 'S' => []];
        for ($i = 0; $i < $N; $i++) {
            $s = $sides[$i];
            if ($lastPos[$s] !== -1) {
                $gaps[$s][] = $i - $lastPos[$s];
            }
            $lastPos[$s] = $i;
        }
        $avg = fn(array $arr): float => $arr ? round(array_sum($arr) / count($arr), 1) : 0.0;
        $avgBig = $avg($gaps['B']);
        $avgSmall = $avg($gaps['S']);
        $gapsStats = [
            'avgBigGap' => $avgBig,
            'avgSmallGap' => $avgSmall,
            'currentBigGap' => $lastPos['B'],
            'currentSmallGap' => $lastPos['S'],
            'overdueBig' => count($gaps['B']) > 0 && $lastPos['B'] > 0 && $lastPos['B'] > $avgBig * 1.5,
            'overdueSmall' => count($gaps['S']) > 0 && $lastPos['S'] > 0 && $lastPos['S'] > $avgSmall * 1.5,
        ];

        $runs = [];
        $c = 1;
        for ($i = 1; $i < $N; $i++) {
            if ($sides[$i] === $sides[$i - 1]) {
                $c++;
            } else {
                $runs[] = $c;
                $c = 1;
            }
        }
        $runs[] = $c;
        $runStats = [
            'avgRun' => round(array_sum($runs) / count($runs), 2),
            'maxRun' => max($runs),
            'currentRun' => $curStreak,
            'runsOver3' => count(array_filter($runs, fn($r) => $r > 3)),
            'runsOver5' => count(array_filter($runs, fn($r) => $r > 5)),
        ];

        $suggestion = null;
        $stKey = "{$streakSide}_{$curStreak}";
        if ($altDetected && $altLen >= 6) {
            $suggestion = ['choice' => $altExpectedNext, 'reason' => "alternating × {$altLen}"];
        } elseif ($curStreak >= 4 && isset($streakStats[$stKey]) && $streakStats[$stKey]['pct'] < 42) {
            $suggestion = [
                'choice' => $streakSide === 'B' ? 'S' : 'B',
                'reason' => "{$streakSide} streak × {$curStreak}, continuation weak",
            ];
        } elseif ($gapsStats['overdueBig'] && $freq['last30'] < 45) {
            $suggestion = ['choice' => 'B', 'reason' => 'BIG overdue + last30 biased small'];
        } elseif ($gapsStats['overdueSmall'] && $freq['last30'] > 55) {
            $suggestion = ['choice' => 'S', 'reason' => 'SMALL overdue + last30 biased big'];
        }

        return [
            'N' => $N,
            'big' => $big,
            'small' => $small,
            'bigPct' => round(($big / $N) * 100, 1),
            'smallPct' => round(($small / $N) * 100, 1),
            'freq' => $freq,
            'currentStreak' => ['side' => $streakSide, 'count' => $curStreak],
            'streakStats' => $streakStats,
            'transitions' => $transitions,
            'transitions2' => $transitions2,
            'alternating' => [
                'detected' => $altDetected,
                'length' => $altLen,
                'expectedNext' => $altExpectedNext,
            ],
            'longestPattern' => $bestMatch,
            'gaps' => $gapsStats,
            'runStats' => $runStats,
            'suggestion' => $suggestion,
        ];
    }
}
