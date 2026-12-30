<?php

namespace App\Worker;

class Rules
{
    private static function sidesOf(array $hist): array
    {
        $out = [];
        foreach ($hist as $h) {
            $n = is_array($h) ? ($h['number'] ?? 0) : (float)$h;
            $out[] = ((float)$n >= 5) ? 'B' : 'S';
        }
        return $out;
    }

    private static function buildSignals(array $sides, array $t): array
    {
        $N = count($sides);
        $last = $sides[0];
        $signals = [];

        $add = function (string $name, float $pBig, float $weight, string $detail = '') use (&$signals): void {
            if (!is_finite($pBig) || !is_finite($weight) || $weight <= 0) {
                return;
            }
            $signals[] = [
                'name' => $name,
                'pBig' => max(0.0, min(1.0, $pBig)),
                'weight' => $weight,
                'detail' => $detail,
            ];
        };

        $alt = $t['alternating'] ?? null;
        if (is_array($alt) && !empty($alt['detected']) && ($alt['length'] ?? 0) >= 4 && !empty($alt['expectedNext'])) {
            $len = (int)$alt['length'];
            $strength = min(0.35, 0.08 + ($len - 3) * 0.07);
            $pBig = $alt['expectedNext'] === 'B' ? 0.5 + $strength : 0.5 - $strength;
            $add('alternating', $pBig, min(0.6, 0.2 + ($len - 3) * 0.08), "zigzag x{$len} -> {$alt['expectedNext']}");
        }

        $cur = $t['currentStreak'] ?? null;
        if (is_array($cur) && ($cur['count'] ?? 0) >= 2) {
            $k = min(8, (int)$cur['count']);
            $st = $t['streakStats']["{$last}_{$k}"] ?? null;
            if (is_array($st) && ($st['n'] ?? 0) >= 5) {
                $pSame = $st['pct'] / 100;
                $pBig = $last === 'B' ? $pSame : 1 - $pSame;
                $edge = abs($pSame - 0.5);
                $weight = 0.25 + min(0.2, $edge * 1.2);
                $add("streak_{$last}_{$k}", $pBig, $weight, "same {$st['pct']}% (n={$st['n']})");
            }
        }

        $tr1 = $t['transitions']["from_{$last}"] ?? null;
        if (is_array($tr1) && ($tr1['n'] ?? 0) >= 5) {
            $sf = min(1.0, $tr1['n'] / 25);
            $add('markov1', $tr1['pBig'] / 100, 0.3 * $sf, "after {$last}: BIG {$tr1['pBig']}% (n={$tr1['n']})");
        }

        if ($N >= 2) {
            $key = 'after_' . $sides[0] . $sides[1];
            $tr2 = $t['transitions2'][$key] ?? null;
            if (is_array($tr2) && ($tr2['n'] ?? 0) >= 3) {
                $sf = min(1.0, $tr2['n'] / 12);
                $add('markov2', $tr2['pBig'] / 100, 0.28 * $sf, "{$key}: BIG {$tr2['pBig']}% (n={$tr2['n']})");
            }
        }

        $lp = $t['longestPattern'] ?? null;
        if (is_array($lp) && ($lp['len'] ?? 0) >= 2 && ($lp['samples'] ?? 0) >= 3) {
            $sf = min(1.0, $lp['samples'] / 8);
            $add('pattern', $lp['pBig'] / 100, 0.3 * $sf, "pattern {$lp['pattern']}: BIG {$lp['pBig']}% (n={$lp['samples']})");
        }

        $f = $t['freq'] ?? [];
        $longTrend = function (mixed $val, string $name, float $weight) use ($add): void {
            if (!is_numeric($val)) {
                return;
            }
            $dev = (float)$val - 50;
            if (abs($dev) < 7) {
                return;
            }
            $pBig = $dev > 0 ? 0.5 + min(0.16, $dev / 300) : 0.5 - min(0.16, abs($dev) / 300);
            $add($name, $pBig, $weight, "BIG {$val}%");
        };
        $longTrend($f['last50'] ?? null, 'long50', 0.12);
        $longTrend($f['last100'] ?? null, 'long100', 0.1);
        $longTrend($f['last300'] ?? null, 'long300', 0.06);

        $recentFollow = function (mixed $val, string $name, float $weight) use ($add): void {
            if (!is_numeric($val)) {
                return;
            }
            $dev = (float)$val - 50;
            if (abs($dev) < 10) {
                return;
            }
            $pBig = $dev > 0 ? 0.5 + min(0.18, $dev / 180) : 0.5 - min(0.18, abs($dev) / 180);
            $add($name, $pBig, $weight, "BIG {$val}%");
        };
        $recentFollow($f['last10'] ?? null, 'recent10', 0.14);
        $recentFollow($f['last20'] ?? null, 'recent20', 0.18);

        $g = $t['gaps'] ?? [];
        if (!empty($g['overdueBig']) && empty($g['overdueSmall'])) {
            $add('gap_big', 0.56, 0.1, "BIG overdue gap {$g['currentBigGap']} (avg {$g['avgBigGap']})");
        }
        if (!empty($g['overdueSmall']) && empty($g['overdueBig'])) {
            $add('gap_small', 0.44, 0.1, "SMALL overdue gap {$g['currentSmallGap']} (avg {$g['avgSmallGap']})");
        }

        $rs = $t['runStats'] ?? null;
        if (is_array($rs) && ($rs['currentRun'] ?? 0) >= 3 && ($rs['avgRun'] ?? 0) > 0 && $rs['currentRun'] > $rs['avgRun'] * 1.6) {
            $pBig = $last === 'B' ? 0.44 : 0.56;
            $add('run_reversal', $pBig, 0.12, "run {$rs['currentRun']} > avg {$rs['avgRun']}");
        }

        return $signals;
    }

    public static function predictByRules(array $history, array $opts = []): array
    {
        $minConf = array_key_exists('minConfidence', $opts) ? (float)$opts['minConfidence'] : 0.15;
        $sides = self::sidesOf($history);
        if (count($sides) < 20) {
            return [
                'choice' => null,
                'confidence' => 0,
                'source' => 'rules',
                'skipped' => true,
                'reason' => 'not enough history',
                'breakdown' => new \stdClass(),
            ];
        }

        $t = Trends::analyzeTrends($sides);
        $signals = self::buildSignals($sides, $t);

        if (!$signals) {
            return [
                'choice' => null,
                'confidence' => 0,
                'source' => 'rules',
                'skipped' => true,
                'reason' => 'no trend signals',
                'breakdown' => new \stdClass(),
                'N' => count($sides),
            ];
        }

        $sumW = 0.0;
        $sumP = 0.0;
        $breakdown = [];
        foreach ($signals as $s) {
            $sumW += $s['weight'];
            $sumP += $s['pBig'] * $s['weight'];
            $breakdown[$s['name']] = [
                'pBig' => round($s['pBig'] * 100, 1),
                'samples' => count($sides),
                'weight' => round($s['weight'], 3),
            ];
        }

        $pBig = $sumP / $sumW;
        $conf = min(0.95, abs($pBig - 0.5) * 2);
        $choice = $pBig >= 0.5 ? 'BIG' : 'SMALL';

        $top = $signals;
        usort($top, fn($a, $b) => $b['weight'] <=> $a['weight']);
        $top = array_slice($top, 0, 3);
        $reasoning = implode('; ', array_map(fn($s) => "{$s['name']} ({$s['detail']})", $top));

        $base = [
            'choice' => $choice,
            'confidence' => round($conf, 3),
            'edge' => round($conf, 3),
            'pBig' => round($pBig * 100, 1),
            'reasoning' => substr($reasoning, 0, 200),
            'source' => 'rules',
            'provider' => 'rules',
            'model' => 'trend-engine',
            'latencyMs' => 0,
            'samples' => count($sides),
            'modelCount' => count($signals),
            'breakdown' => $breakdown,
        ];

        if ($conf < $minConf) {
            $base['choice'] = null;
            $base['skipped'] = true;
            $base['reason'] = 'low confidence (' . round($conf * 100) . '%)';
        }
        return $base;
    }
}
