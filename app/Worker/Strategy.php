<?php

namespace App\Worker;

class Strategy
{
    public static function isWin(string $choice, mixed $number): bool
    {
        if (!is_numeric($number)) {
            return false;
        }
        $n = (float)$number;
        if ($choice === 'BIG') {
            return $n >= 5;
        }
        if ($choice === 'SMALL') {
            return $n < 5;
        }
        return false;
    }

    public static function computeTrendStats(array $history): array
    {
        $total = count($history);
        $freq = array_fill(0, 10, 0);
        $big = 0;
        $small = 0;
        $sides = [];

        foreach ($history as $h) {
            $numVal = is_array($h) ? ($h['number'] ?? null) : null;
            if (!is_numeric($numVal)) {
                continue;
            }
            $n = (int)$numVal;
            if ($n < 0 || $n > 9) {
                continue;
            }
            $freq[$n]++;
            if ($n >= 5) {
                $big++;
                $sides[] = 'BIG';
            } else {
                $small++;
                $sides[] = 'SMALL';
            }
        }

        $curSide = $sides[0] ?? null;
        $curStreak = 0;
        if ($curSide !== null) {
            for ($i = 0; $i < count($sides) && $sides[$i] === $curSide; $i++) {
                $curStreak++;
            }
        }

        $maxBigStreak = 0;
        $maxSmallStreak = 0;
        $run = 0;
        $prev = null;
        foreach ($sides as $s) {
            if ($s === $prev) {
                $run++;
            } else {
                $run = 1;
                $prev = $s;
            }
            if ($s === 'BIG' && $run > $maxBigStreak) {
                $maxBigStreak = $run;
            }
            if ($s === 'SMALL' && $run > $maxSmallStreak) {
                $maxSmallStreak = $run;
            }
        }

        $valid = $big + $small;
        $hotNumber = null;
        $coldNumber = null;
        if ($valid > 0) {
            $maxVal = max($freq);
            $minVal = min($freq);
            $hotNumber = array_search($maxVal, $freq, true);
            $coldNumber = array_search($minVal, $freq, true);
        }

        return [
            'total' => $total,
            'big' => $big,
            'small' => $small,
            'bigPct' => $valid > 0 ? round(($big / $valid) * 100, 1) : 50,
            'smallPct' => $valid > 0 ? round(($small / $valid) * 100, 1) : 50,
            'currentStreak' => ['side' => $curSide, 'count' => $curStreak],
            'maxBigStreak' => $maxBigStreak,
            'maxSmallStreak' => $maxSmallStreak,
            'numberFreq' => $freq,
            'hotNumber' => $hotNumber,
            'coldNumber' => $coldNumber,
        ];
    }
}
