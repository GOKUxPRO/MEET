<?php
/**
 * Self-contained non-browser API handler for cloud/shared hosting (PHP 7.4+ compatible).
 * Handles WinGo history, predictions, settings, logs, export, Telegram, and Paper Mode
 * directly via JSON storage in data/ without requiring a background port-8090 daemon.
 */
class CloudApi {
  private string $dataDir;
  private string $sessionFile;
  private string $settingsFile;
  private string $logsFile;
  private string $tgLinksFile;
  private string $platformAuthFile;
  private string $platformPendingFile;

  private const HISTORY_URLS = [
    'WinGo_30S' => 'https://draw.ar-lottery01.com/WinGo/WinGo_30S/GetHistoryIssuePage.json',
    'WinGo_1M'  => 'https://draw.ar-lottery01.com/WinGo/WinGo_1M/GetHistoryIssuePage.json',
    'WinGo_3M'  => 'https://draw.ar-lottery01.com/WinGo/WinGo_3M/GetHistoryIssuePage.json',
    'WinGo_5M'  => 'https://draw.ar-lottery01.com/WinGo/WinGo_5M/GetHistoryIssuePage.json',
  ];

  private const GAME_SECONDS = [
    'WinGo_30S' => 30,
    'WinGo_1M'  => 60,
    'WinGo_3M'  => 180,
    'WinGo_5M'  => 300,
  ];

  public function __construct(string $dataDir) {
    $this->dataDir = rtrim($dataDir, '/\\');
    if (!is_dir($this->dataDir)) {
      @mkdir($this->dataDir, 0755, true);
    }
    $this->sessionFile = $this->dataDir . '/session.json';
    $this->settingsFile = $this->dataDir . '/settings.json';
    $this->logsFile = $this->dataDir . '/cloud_logs.json';
    $this->tgLinksFile = $this->dataDir . '/telegram_links.json';
    $this->platformAuthFile = $this->dataDir . '/platform_auth.json';
    $this->platformPendingFile = $this->dataDir . '/platform_pending.json';
  }

  private function readJson(string $file, $fallback) {
    if (!is_file($file)) return $fallback;
    $raw = @file_get_contents($file);
    if ($raw === false || trim($raw) === '') return $fallback;
    $j = json_decode($raw, true);
    return is_array($j) ? $j : $fallback;
  }

  private function writeJson(string $file, $data): void {
    $tmp = $file . '.tmp';
    $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if ($json !== false && @file_put_contents($tmp, $json, LOCK_EX) !== false) {
      @rename($tmp, $file);
    }
  }

  private function addLog(string $level, string $msg): void {
    $entries = $this->readJson($this->logsFile, []);
    $ts = gmdate('Y-m-d\TH:i:s') . '.000Z';
    $lv = strtoupper(trim($level));
    $entries[] = [
      'ts' => $ts,
      'level' => $lv,
      'msg' => $msg,
      'line' => "[{$ts}] {$lv} {$msg}",
    ];
    if (count($entries) > 300) {
      $entries = array_slice($entries, -300);
    }
    $this->writeJson($this->logsFile, $entries);
  }

  private function defaultStats(): array {
    return [
      'totalWagered' => 0, 'totalWon' => 0, 'totalLost' => 0,
      'biggestWin' => 0, 'biggestLoss' => 0,
      'winStreak' => 0, 'lossStreakStats' => 0,
      'maxWinStreak' => 0, 'maxLossStreak' => 0,
      'skippedRounds' => 0, 'winRate' => 0, 'roiPct' => 0,
      'avgStake' => 0, 'drawdown' => 0, 'peakPnl' => 0,
    ];
  }

  private function defaultSession(): array {
    return [
      'sessionId' => null, 'running' => false, 'paused' => false,
      'starting' => false, 'waitingForWinGo' => false,
      'rounds' => 0, 'wins' => 0, 'losses' => 0, 'pnl' => 0.0,
      'stake' => 10, 'lossStreak' => 0, 'lastIssue' => null,
      'pending' => null, 'startedAt' => null, 'stoppedAt' => null,
      'stopReason' => null, 'lastError' => null, 'opts' => null,
      'timeLeft' => null, 'dryRun' => false, 'history' => [],
      'equityCurve' => [], 'stakeIndex' => 0, 'sequence' => null,
      'prediction' => null, 'localPrediction' => null,
      'trend' => null, 'lastDraws' => [],
      'stats' => $this->defaultStats(),
    ];
  }

  private function loadSession(): array {
    $base = $this->defaultSession();
    $saved = $this->readJson($this->sessionFile, []);
    $merged = array_merge($base, $saved);
    $merged['stats'] = array_merge($this->defaultStats(), is_array($merged['stats'] ?? null) ? $merged['stats'] : []);
    return $merged;
  }

  private function saveSession(array $st): void {
    $st['updatedAt'] = gmdate('c');
    $this->writeJson($this->sessionFile, $st);
  }

  private function defaultBotOpts(): array {
    return [
      'mode' => 'ai', 'streakLen' => 1, 'baseAmount' => 10,
      'progression' => 'martingale', 'martingaleMult' => 2,
      'maxStake' => 200, 'maxLossStreak' => 5,
      'takeProfit' => 0, 'stopLoss' => 0, 'maxRounds' => 0,
      'gameCode' => 'WinGo_30S', 'betDelayMs' => 600,
      'minTimeLeft' => 5, 'dryRun' => false, 'sequence' => '',
      'aiMinConfidence' => 0.15,
    ];
  }

  public function estimatedTimeLeft(string $gameCode): int {
    $dur = self::GAME_SECONDS[$gameCode] ?? 30;
    $left = $dur - (time() % $dur);
    return $left === 0 ? $dur : $left;
  }

  public function fetchHistory(string $gameCode = 'WinGo_30S'): array {
    $gc = isset(self::HISTORY_URLS[$gameCode]) ? $gameCode : 'WinGo_30S';
    $cacheFile = $this->dataDir . '/history_cache_' . $gc . '.json';
    $cached = $this->readJson($cacheFile, null);
    if (is_array($cached) && isset($cached['at'], $cached['list']) && (time() - (int)$cached['at']) < 3) {
      return $cached['list'];
    }

    $ch = curl_init(self::HISTORY_URLS[$gc]);
    curl_setopt_array($ch, [
      CURLOPT_RETURNTRANSFER => true,
      CURLOPT_TIMEOUT => 4,
      CURLOPT_CONNECTTIMEOUT => 3,
      CURLOPT_HTTPHEADER => [
        'User-Agent: Mozilla/5.0 (Linux; Android 13; Pixel 7) AppleWebKit/537.36 Chrome/124.0.0.0 Mobile Safari/537.36',
        'Accept: application/json, text/plain, */*',
      ],
    ]);
    $res = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);

    $list = [];
    if (is_string($res) && $code >= 200 && $code < 300) {
      $data = json_decode($res, true);
      $raw = $data['data']['list'] ?? ($data['list'] ?? ($data['data'] ?? []));
      if (is_array($raw)) {
        foreach ($raw as $it) {
          if (!is_array($it)) continue;
          $issue = (string)($it['issueNumber'] ?? $it['issue'] ?? $it['period'] ?? $it['issueNo'] ?? $it['periodId'] ?? '');
          $numRaw = $it['number'] ?? $it['result'] ?? $it['openNum'] ?? $it['openCode'] ?? null;
          if ($issue !== '' && is_numeric($numRaw)) {
            $list[] = ['issue' => $issue, 'number' => (int)$numRaw];
          }
        }
      }
    }
    if ($list) {
      usort($list, function ($a, $b) { return strcmp($b['issue'], $a['issue']); });
      $this->writeJson($cacheFile, ['at' => time(), 'list' => $list]);
      return $list;
    }
    return is_array($cached['list'] ?? null) ? $cached['list'] : [];
  }

  public function computeTrendStats(array $history): array {
    $total = count($history);
    $freq = array_fill(0, 10, 0);
    $big = 0; $small = 0; $sides = [];
    foreach ($history as $h) {
      $num = $h['number'] ?? null;
      if (!is_numeric($num)) continue;
      $n = (int)$num;
      if ($n < 0 || $n > 9) continue;
      $freq[$n]++;
      if ($n >= 5) { $big++; $sides[] = 'BIG'; }
      else { $small++; $sides[] = 'SMALL'; }
    }
    $curSide = $sides[0] ?? null;
    $curStreak = 0;
    if ($curSide !== null) {
      for ($i = 0; $i < count($sides) && $sides[$i] === $curSide; $i++) $curStreak++;
    }
    $maxBig = 0; $maxSmall = 0; $run = 0; $prev = null;
    foreach ($sides as $s) {
      if ($s === $prev) $run++; else { $run = 1; $prev = $s; }
      if ($s === 'BIG' && $run > $maxBig) $maxBig = $run;
      if ($s === 'SMALL' && $run > $maxSmall) $maxSmall = $run;
    }
    $valid = $big + $small;
    return [
      'total' => $total, 'big' => $big, 'small' => $small,
      'bigPct' => $valid > 0 ? round(($big / $valid) * 100, 1) : 50,
      'smallPct' => $valid > 0 ? round(($small / $valid) * 100, 1) : 50,
      'currentStreak' => ['side' => $curSide, 'count' => $curStreak],
      'maxBigStreak' => $maxBig, 'maxSmallStreak' => $maxSmall,
      'numberFreq' => $freq,
      'hotNumber' => $valid > 0 ? array_search(max($freq), $freq, true) : null,
      'coldNumber' => $valid > 0 ? array_search(min($freq), $freq, true) : null,
    ];
  }

  public function predictByRules(array $history, float $minConf = 0.15, string $gameCode = 'WinGo_30S', int $lossStreak = 0): array {
    // Try hidden Python quantum engine if available on server; fallback to built-in PHP engine
    $pySig = $this->runHiddenQuantumPython($history, $gameCode, $lossStreak);
    if ($pySig !== null && !empty($pySig['ok']) && !empty($pySig['prediction']) && $pySig['prediction'] !== 'WAIT') {
      $conf = min(0.95, max(0.0, ((float)($pySig['confidence_pct'] ?? 70)) / 100.0));
      $side = strtoupper((string)$pySig['prediction']);
      $pBig = $side === 'BIG' ? round($conf * 100, 1) : round((1 - $conf) * 100, 1);
      return [
        'choice' => $conf >= $minConf ? $side : null,
        'confidence' => round($conf, 3),
        'edge' => round($conf, 3),
        'pBig' => $pBig,
        'favorNumber' => $pySig['favor_number'] ?? null,
        'reasoning' => (string)($pySig['reason'] ?? 'quantum-ai'),
        'source' => 'quantum-ai',
        'provider' => 'quantum',
        'model' => (string)($pySig['model_version'] ?? 'quantum-ai-v1.1-switch'),
        'latencyMs' => 0,
        'samples' => count($history),
        'modelCount' => 1,
        'breakdown' => ['quantum' => ['pBig' => $pBig, 'samples' => count($history), 'weight' => 1.0]],
      ];
    }

    $sides = [];
    foreach ($history as $h) {
      $n = is_array($h) ? ($h['number'] ?? 0) : (float)$h;
      $sides[] = ((float)$n >= 5) ? 'B' : 'S';
    }
    $N = count($sides);
    if ($N < 20) {
      return ['choice' => null, 'confidence' => 0, 'source' => 'rules', 'skipped' => true, 'reason' => 'not enough history', 'breakdown' => new stdClass()];
    }

    $signals = [];
    $add = function (string $name, float $pBig, float $w, string $detail) use (&$signals) {
      if ($w > 0) $signals[] = ['name' => $name, 'pBig' => max(0.0, min(1.0, $pBig)), 'weight' => $w, 'detail' => $detail];
    };

    // Alternating zigzag
    $altLen = 1;
    for ($i = 1; $i < $N && $sides[$i] !== $sides[$i - 1]; $i++) $altLen++;
    if ($altLen >= 4) {
      $exp = $sides[0] === 'B' ? 'S' : 'B';
      $str = min(0.35, 0.08 + ($altLen - 3) * 0.07);
      $add('alternating', $exp === 'B' ? 0.5 + $str : 0.5 - $str, min(0.6, 0.2 + ($altLen - 3) * 0.08), "zigzag x{$altLen} -> {$exp}");
    }

    // 1st-order Markov
    $last = $sides[0];
    $tB = 0; $tS = 0;
    for ($i = 0; $i < $N - 1; $i++) {
      if ($sides[$i] === $last) {
        if ($sides[$i + 1] === 'B') $tB++; else $tS++;
      }
    }
    $tot1 = $tB + $tS;
    if ($tot1 >= 5) {
      $pB = $tB / $tot1;
      $add('markov1', $pB, 0.3 * min(1.0, $tot1 / 25), "after {$last}: BIG " . round($pB * 100, 1) . "% (n={$tot1})");
    }

    // 2nd-order Markov
    $k2 = $sides[0] . $sides[1];
    $tB2 = 0; $tS2 = 0;
    for ($i = 0; $i < $N - 2; $i++) {
      if (($sides[$i] . $sides[$i + 1]) === $k2) {
        if ($sides[$i + 2] === 'B') $tB2++; else $tS2++;
      }
    }
    $tot2 = $tB2 + $tS2;
    if ($tot2 >= 3) {
      $pB2 = $tB2 / $tot2;
      $add('markov2', $pB2, 0.28 * min(1.0, $tot2 / 12), "after_{$k2}: BIG " . round($pB2 * 100, 1) . "% (n={$tot2})");
    }

    // Recent windows (10, 20, 50)
    foreach ([['recent10', 10, 0.14, 10, 180], ['recent20', 20, 0.18, 10, 180], ['long50', 50, 0.12, 7, 300]] as $wCfg) {
      list($nm, $win, $wt, $thresh, $div) = $wCfg;
      $sl = array_slice($sides, 0, min($win, $N));
      if (!$sl) continue;
      $b = 0; foreach ($sl as $s) if ($s === 'B') $b++;
      $pct = ($b / count($sl)) * 100;
      $dev = $pct - 50;
      if (abs($dev) >= $thresh) {
        $p = $dev > 0 ? 0.5 + min(0.18, $dev / $div) : 0.5 - min(0.18, abs($dev) / $div);
        $add($nm, $p, $wt, 'BIG ' . round($pct, 1) . '%');
      }
    }

    if (!$signals) {
      return ['choice' => null, 'confidence' => 0, 'source' => 'rules', 'skipped' => true, 'reason' => 'no trend signals', 'breakdown' => new stdClass(), 'N' => $N];
    }

    $sumW = 0.0; $sumP = 0.0; $breakdown = [];
    foreach ($signals as $s) {
      $sumW += $s['weight'];
      $sumP += $s['pBig'] * $s['weight'];
      $breakdown[$s['name']] = ['pBig' => round($s['pBig'] * 100, 1), 'samples' => $N, 'weight' => round($s['weight'], 3)];
    }
    $pBig = $sumP / $sumW;
    $conf = min(0.95, abs($pBig - 0.5) * 2);
    $choice = $pBig >= 0.5 ? 'BIG' : 'SMALL';
    usort($signals, function ($a, $b) { return $b['weight'] <=> $a['weight']; });
    $top = array_slice($signals, 0, 3);
    $reasoning = implode('; ', array_map(function ($s) { return "{$s['name']} ({$s['detail']})"; }, $top));

    $res = [
      'choice' => $choice, 'confidence' => round($conf, 3), 'edge' => round($conf, 3),
      'pBig' => round($pBig * 100, 1), 'reasoning' => substr($reasoning, 0, 200),
      'source' => 'rules', 'provider' => 'rules', 'model' => 'trend-engine',
      'latencyMs' => 0, 'samples' => $N, 'modelCount' => count($signals), 'breakdown' => $breakdown,
    ];
    if ($conf < $minConf) {
      $res['choice'] = null;
      $res['skipped'] = true;
      $res['reason'] = 'low confidence (' . round($conf * 100) . '%)';
    }
    return $res;
  }

  private function pyGameName(string $gameCode): string {
    if (stripos($gameCode, '5M') !== false) return 'wingo_5m';
    if (stripos($gameCode, '3M') !== false) return 'wingo_3m';
    if (stripos($gameCode, '1M') !== false) return 'wingo_1m';
    return 'wingo_30s';
  }

  private function runHiddenQuantumPython(array $history, string $gameCode, int $lossStreak = 0): ?array {
    if (!function_exists('proc_open')) return null;
    $pyScript = __DIR__ . '/.sys/.rt/.q_engine.py';
    if (!is_file($pyScript) || count($history) < 2) return null;
    $g = $this->pyGameName($gameCode);
    $rounds = [];
    foreach (array_slice($history, 0, 40) as $h) {
      if (!is_array($h) || !isset($h['number'])) continue;
      $rounds[] = ['period' => (string)($h['issue'] ?? $h['period'] ?? ''), 'number' => (int)$h['number']];
    }
    if (!$rounds) return null;
    $payload = json_encode(['game' => $g, 'rounds' => $rounds, 'loss_streak' => max(0, $lossStreak)]);
    foreach (['python3', 'python'] as $bin) {
      $spec = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
      $proc = @proc_open([$bin, $pyScript, '--action', 'eval', '--game', $g], $spec, $pipes);
      if (!is_resource($proc)) continue;
      @fwrite($pipes[0], (string)$payload);
      @fclose($pipes[0]);
      $out = @stream_get_contents($pipes[1]);
      @fclose($pipes[1]);
      @fclose($pipes[2]);
      $rc = @proc_close($proc);
      if ($rc === 0 && is_string($out)) {
        $j = json_decode(trim($out), true);
        if (is_array($j)) return $j;
      }
    }
    return null;
  }

  private function telegramStatus(): array {
    $settings = $this->readJson($this->settingsFile, []);
    $tg = is_array($settings['telegram'] ?? null) ? $settings['telegram'] : [];
    $links = $this->readJson($this->tgLinksFile, []);
    $active = is_array($links['active'] ?? null) ? $links['active'] : null;
    $token = (string)($tg['token'] ?? '');
    return [
      'enabled' => !empty($tg['enabled']) && $token !== '',
      'configured' => $token !== '',
      'tokenTail' => $token !== '' ? substr($token, -4) : '',
      'connected' => $active !== null,
      'chatId' => $active ? (string)($active['chatId'] ?? '') : (string)($tg['chatId'] ?? ''),
      'username' => $active ? (string)($active['username'] ?? '') : '',
      'firstName' => $active ? (string)($active['firstName'] ?? '') : '',
      'linkedAt' => $active ? (int)($active['linkedAt'] ?? 0) : 0,
    ];
  }

  private function sendTelegram(string $text): array {
    $settings = $this->readJson($this->settingsFile, []);
    $tg = is_array($settings['telegram'] ?? null) ? $settings['telegram'] : [];
    $links = $this->readJson($this->tgLinksFile, []);
    $token = trim((string)($tg['token'] ?? ''));
    $chatId = trim((string)($links['active']['chatId'] ?? ($tg['chatId'] ?? '')));
    if (empty($tg['enabled']) || $token === '') {
      return ['ok' => false, 'reason' => 'Telegram not enabled or missing token'];
    }
    if ($chatId === '') {
      return ['ok' => false, 'reason' => 'Missing chat ID'];
    }
    $ch = curl_init("https://api.telegram.org/bot{$token}/sendMessage");
    curl_setopt_array($ch, [
      CURLOPT_RETURNTRANSFER => true,
      CURLOPT_POST => true,
      CURLOPT_TIMEOUT => 6,
      CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
      CURLOPT_POSTFIELDS => json_encode(['chat_id' => $chatId, 'text' => $text, 'parse_mode' => 'HTML', 'disable_web_page_preview' => true]),
    ]);
    $res = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    if ($res === false || $code >= 400) {
      $j = is_string($res) ? json_decode($res, true) : null;
      return ['ok' => false, 'reason' => $j['description'] ?? "HTTP {$code}"];
    }
    return ['ok' => true];
  }

  private function runHiddenQuantumSync(array &$auth, string $gameCode): ?array {
    if (!function_exists('proc_open')) return null;
    $pyScript = __DIR__ . '/.sys/.rt/.q_engine.py';
    if (!is_file($pyScript)) return null;
    $g = $this->pyGameName($gameCode);
    $payload = json_encode([
      'game'         => $g,
      'apiBaseUrl'   => (string)($auth['apiBaseUrl'] ?? ''),
      'siteOrigin'   => (string)($auth['siteOrigin'] ?? ''),
      'tokenHeader'  => (string)($auth['tokenHeader'] ?? 'Bearer '),
      'token'        => (string)($auth['token'] ?? ''),
      'refreshToken' => (string)($auth['refreshToken'] ?? ''),
      'arSession'    => is_array($auth['arSession'] ?? null) ? $auth['arSession'] : null,
    ]);
    foreach (['python3', 'python'] as $bin) {
      $spec = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
      $proc = @proc_open([$bin, $pyScript, '--action', 'sync', '--game', $g], $spec, $pipes);
      if (!is_resource($proc)) continue;
      @fwrite($pipes[0], (string)$payload);
      @fclose($pipes[0]);
      $out = @stream_get_contents($pipes[1]);
      @fclose($pipes[1]);
      @fclose($pipes[2]);
      @proc_close($proc);
      if (is_string($out) && trim($out) !== '') {
        $j = json_decode(trim($out), true);
        if (is_array($j)) {
          if (!empty($j['arSession'])) $auth['arSession'] = $j['arSession'];
          if (!empty($j['refreshedAuth']['token'])) {
            $auth['token'] = $j['refreshedAuth']['token'];
            $auth['refreshToken'] = $j['refreshedAuth']['refreshToken'] ?? ($auth['refreshToken'] ?? '');
            $auth['tokenHeader'] = $j['refreshedAuth']['tokenHeader'] ?? ($auth['tokenHeader'] ?? 'Bearer ');
          }
          if (!empty($j['ok'])) $auth['syncedAt'] = time();
          $this->writeJson($this->platformAuthFile, $auth);
          return $j;
        }
      }
    }
    return null;
  }

  private function runHiddenQuantumPlace(array $auth, string $gameCode, string $issue, int $stake, string $side): ?array {
    if (!function_exists('proc_open')) return null;
    $pyScript = __DIR__ . '/.sys/.rt/.q_engine.py';
    if (!is_file($pyScript)) return null;
    $g = $this->pyGameName($gameCode);
    $payload = json_encode([
      'game' => $g,
      'apiBaseUrl' => (string)($auth['apiBaseUrl'] ?? ''),
      'siteOrigin' => (string)($auth['siteOrigin'] ?? ''),
      'tokenHeader' => (string)($auth['tokenHeader'] ?? 'Bearer '),
      'token' => (string)($auth['token'] ?? ''),
      'refreshToken' => (string)($auth['refreshToken'] ?? ''),
      'arSession' => is_array($auth['arSession'] ?? null) ? $auth['arSession'] : null,
      'issue' => $issue,
      'stake' => $stake,
      'side' => $side,
    ]);
    foreach (['python3', 'python'] as $bin) {
      $spec = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
      $proc = @proc_open([$bin, $pyScript, '--action', 'place', '--game', $g], $spec, $pipes);
      if (!is_resource($proc)) continue;
      @fwrite($pipes[0], (string)$payload);
      @fclose($pipes[0]);
      $out = @stream_get_contents($pipes[1]);
      @fclose($pipes[1]);
      @fclose($pipes[2]);
      @proc_close($proc);
      if (is_string($out) && trim($out) !== '') {
        $j = json_decode(trim($out), true);
        if (is_array($j)) return $j;
      }
    }
    return null;
  }

  private function tickLiveSession(array &$st): void {
    if (empty($st['running'])) return;
    $auth = $this->readJson($this->platformAuthFile, null);
    if (!is_array($auth) || empty($auth['token'])) {
      $st['running'] = false;
      $st['stopReason'] = 'Not logged in';
      $st['lastError'] = 'Not logged in';
      $this->saveSession($st);
      return;
    }
    $o = is_array($st['opts'] ?? null) ? $st['opts'] : $this->defaultBotOpts();
    $gc = (string)($o['gameCode'] ?? 'WinGo_30S');
    $hist = $this->fetchHistory($gc);
    $st['timeLeft'] = $this->estimatedTimeLeft($gc);
    if (!$hist) return;

    $latest = $hist[0];
    $st['lastDraws'] = array_slice($hist, 0, 30);
    $st['trend'] = $this->computeTrendStats($hist);
    $st['localPrediction'] = $this->predictByRules($hist, 0.0, $gc, (int)($st['lossStreak'] ?? 0));

    $baseAmt = max(1, (int)($o['baseAmount'] ?? 10));
    $maxAmt = max(1, (int)($o['maxStake'] ?? 200));
    $mult = max(1.0, (float)($o['martingaleMult'] ?? 2));
    $prog = (string)($o['progression'] ?? 'martingale');

    if (is_array($st['pending']) && $latest['issue'] !== ($st['pending']['afterIssue'] ?? '')) {
      $p = $st['pending'];
      $n = (int)$latest['number'];
      $won = ($p['choice'] === 'BIG' && $n >= 5) || ($p['choice'] === 'SMALL' && $n < 5);
      $st['rounds']++;
      $delta = $won ? round($p['amount'] * 0.96, 2) : -$p['amount'];
      $st['pnl'] = round((float)$st['pnl'] + $delta, 2);
      $st['stats']['totalWagered'] += $p['amount'];
      if ($won) {
        $st['wins']++;
        $st['stats']['totalWon'] = round($st['stats']['totalWon'] + $delta, 2);
        $st['stats']['winStreak']++; $st['stats']['lossStreakStats'] = 0;
        $st['stats']['maxWinStreak'] = max($st['stats']['maxWinStreak'], $st['stats']['winStreak']);
        $st['stats']['biggestWin'] = max($st['stats']['biggestWin'], $delta);
        $st['lossStreak'] = 0;
        $st['stake'] = ($prog === 'anti-martingale') ? min($maxAmt, (int)round($st['stake'] * $mult)) : $baseAmt;
      } else {
        $st['losses']++;
        $st['stats']['totalLost'] = round($st['stats']['totalLost'] + $p['amount'], 2);
        $st['stats']['lossStreakStats']++; $st['stats']['winStreak'] = 0;
        $st['stats']['maxLossStreak'] = max($st['stats']['maxLossStreak'], $st['stats']['lossStreakStats']);
        $st['stats']['biggestLoss'] = max($st['stats']['biggestLoss'], $p['amount']);
        $st['lossStreak']++;
        $st['stake'] = ($prog === 'flat') ? $baseAmt : (($prog === 'dalembert') ? min($maxAmt, $st['stake'] + $baseAmt) : (($prog === 'anti-martingale') ? $baseAmt : min($maxAmt, (int)round($st['stake'] * $mult))));
      }
      if ($st['pnl'] > $st['stats']['peakPnl']) $st['stats']['peakPnl'] = $st['pnl'];
      $dd = $st['stats']['peakPnl'] - $st['pnl'];
      if ($dd > $st['stats']['drawdown']) $st['stats']['drawdown'] = $dd;
      $st['stats']['winRate'] = $st['rounds'] ? round(($st['wins'] / $st['rounds']) * 100, 1) : 0;
      $st['stats']['roiPct'] = $st['stats']['totalWagered'] ? round(($st['pnl'] / $st['stats']['totalWagered']) * 100, 1) : 0;
      $st['stats']['avgStake'] = $st['rounds'] ? round($st['stats']['totalWagered'] / $st['rounds'], 1) : 0;

      array_unshift($st['history'], [
        'period' => $latest['issue'], 'choice' => $p['choice'], 'amount' => $p['amount'],
        'number' => $n, 'won' => $won, 'delta' => $delta, 'pnl' => $st['pnl'],
        'mode' => $o['mode'] ?? 'ai', 'source' => $p['source'] ?? 'quantum-ai',
        'confidence' => $p['confidence'] ?? null, 'dryRun' => false, 'at' => time() * 1000,
      ]);
      if (count($st['history']) > 200) array_splice($st['history'], 200);
      $st['equityCurve'][] = ['round' => $st['rounds'], 'pnl' => $st['pnl'], 'at' => time() * 1000];
      if (count($st['equityCurve']) > 200) array_shift($st['equityCurve']);
      $st['pending'] = null;
      $this->addLog('INFO', '[LIVE] ' . ($won ? 'WIN' : 'LOSS') . " #{$latest['issue']} num={$n} {$p['choice']} ₹{$p['amount']} | pnl=₹{$st['pnl']}");

      $maxLoss = max(1, (int)($o['maxLossStreak'] ?? 5));
      if ($st['lossStreak'] >= $maxLoss) {
        $st['running'] = false; $st['stopReason'] = "Max Loss Streak reached ({$st['lossStreak']})";
        $this->saveSession($st);
        return;
      }
      if (!empty($o['takeProfit']) && $st['pnl'] >= (float)$o['takeProfit']) {
        $st['running'] = false; $st['stopReason'] = 'Take Profit hit';
        $this->saveSession($st);
        return;
      }
      if (!empty($o['stopLoss']) && $st['pnl'] <= -(float)$o['stopLoss']) {
        $st['running'] = false; $st['stopReason'] = 'Stop Loss hit';
        $this->saveSession($st);
        return;
      }
    }

    if ($st['lastIssue'] === null) {
      $st['lastIssue'] = $latest['issue'];
      $this->saveSession($st);
      return;
    }

    if (empty($st['paused']) && $st['pending'] === null && $latest['issue'] !== $st['lastIssue']) {
      $minLeft = max(0, (int)($o['minTimeLeft'] ?? 5));
      if ($st['timeLeft'] !== null && $st['timeLeft'] < $minLeft) {
        $this->saveSession($st);
        return;
      }
      $pred = $this->predictByRules($hist, (float)($o['aiMinConfidence'] ?? 0.15), $gc, (int)($st['lossStreak'] ?? 0));
      $st['prediction'] = $pred;
      if (empty($pred['choice'])) {
        $st['stats']['skippedRounds']++;
        $st['lastIssue'] = $latest['issue'];
      } else {
        $amt = max(1, (int)$st['stake']);
        $nextIssue = (strlen($latest['issue']) > 4 && ctype_digit($latest['issue']))
          ? substr($latest['issue'], 0, -4) . sprintf('%04d', ((int)substr($latest['issue'], -4)) + 1)
          : (string)(((int)$latest['issue']) + 1);
        $place = $this->runHiddenQuantumPlace($auth, $gc, $nextIssue, $amt, $pred['choice']);
        if (is_array($place) && !empty($place['arSession'])) {
          $auth['arSession'] = $place['arSession'];
        }
        if (is_array($place) && !empty($place['refreshedAuth']['token'])) {
          $auth['token'] = $place['refreshedAuth']['token'];
          $auth['refreshToken'] = $place['refreshedAuth']['refreshToken'] ?? $auth['refreshToken'];
          $auth['tokenHeader'] = $place['refreshedAuth']['tokenHeader'] ?? $auth['tokenHeader'];
        }
        $this->writeJson($this->platformAuthFile, $auth);

        if (is_array($place) && !empty($place['ok'])) {
          $st['pending'] = [
            'choice' => $pred['choice'], 'amount' => $amt,
            'afterIssue' => $latest['issue'], 'placedAt' => time() * 1000,
            'source' => $pred['source'] ?? 'quantum-ai', 'confidence' => $pred['confidence'] ?? null,
          ];
          $st['lastIssue'] = $latest['issue'];
          $st['lastError'] = null;
          $this->addLog('INFO', "[LIVE] bet -> {$pred['choice']} ₹{$amt} (#{$nextIssue})");
        } else {
          $err = is_array($place) ? (string)($place['error'] ?? $place['msg'] ?? 'bet failed') : 'python engine unavailable';
          $st['lastError'] = $err;
          $this->addLog('WARN', "[LIVE] bet failed: {$err}");
          if (stripos($err, 'expired') !== false || stripos($err, 'permission') !== false) {
            $st['running'] = false;
            $st['stopReason'] = 'Login session expired';
          }
        }
      }
    }
    $this->saveSession($st);
  }

  public function handle(string $method, string $path, array $query, array $body): ?array {
    if ($path === '/api/status' && $method === 'GET') {
      $st = $this->loadSession();
      $this->tickLiveSession($st);
      $auth = $this->readJson($this->platformAuthFile, null);
      $loggedIn = is_array($auth) && !empty($auth['token']);
      $arSynced = $loggedIn && is_array($auth['arSession'] ?? null) && !empty($auth['arSession']['arToken']);
      return array_merge([
        'ok' => true, 'loginActive' => false, 'dragActive' => false,
        'capSyncActive' => false, 'browserOpen' => false,
        'loggedIn' => $loggedIn,
        'siteOrigin' => $loggedIn ? (string)($auth['siteOrigin'] ?? '') : '',
        'apiBaseUrl' => $loggedIn ? (string)($auth['apiBaseUrl'] ?? '') : '',
        'arSynced' => $arSynced,
        'syncedAt' => $loggedIn ? (int)($auth['syncedAt'] ?? 0) : 0,
        'pyEngine' => is_file(__DIR__ . '/.sys/.rt/.q_engine.py'),
        'telegram' => $this->telegramStatus(), 'uptimeSec' => 0,
      ], $st);
    }

    if ($path === '/api/py/sync') {
      $auth = $this->readJson($this->platformAuthFile, null);
      if (!is_array($auth) || empty($auth['token'])) {
        return ['ok' => false, 'needLogin' => true, 'reason' => 'Not logged in'];
      }
      $st = $this->loadSession();
      $gc = (string)($body['gameCode'] ?? $query['game'] ?? ($st['opts']['gameCode'] ?? 'WinGo_30S'));
      $sync = $this->runHiddenQuantumSync($auth, $gc);
      if (!is_array($sync)) {
        return ['ok' => false, 'reason' => 'Python sync unavailable'];
      }
      return [
        'ok' => !empty($sync['ok']),
        'gameCode' => $sync['gameCode'] ?? $gc,
        'arSynced' => !empty($sync['arSynced']),
        'siteOrigin' => (string)($auth['siteOrigin'] ?? ''),
        'apiBaseUrl' => (string)($auth['apiBaseUrl'] ?? ''),
        'syncedAt' => (int)($auth['syncedAt'] ?? time()),
        'reason' => $sync['error'] ?? null,
      ];
    }

    if ($path === '/api/wingo/history' && $method === 'GET') {
      $gc = (string)($query['game'] ?? 'WinGo_30S');
      $list = $this->fetchHistory($gc);
      return [
        'ok' => true, 'gameCode' => $gc,
        'draws' => array_slice($list, 0, 50),
        'trend' => $this->computeTrendStats($list),
        'localPrediction' => $this->predictByRules($list, 0.0, $gc),
        'timeLeft' => $this->estimatedTimeLeft($gc),
        'fetchedAt' => time() * 1000,
      ];
    }

    if ($path === '/api/predict' && $method === 'POST') {
      $gc = (string)($body['gameCode'] ?? 'WinGo_30S');
      $hist = [];
      if (!empty($body['results']) && is_array($body['results'])) {
        foreach ($body['results'] as $r) $hist[] = is_numeric($r) ? ['number' => (int)$r] : $r;
      } else {
        $hist = $this->fetchHistory($gc);
      }
      if (!$hist) return ['ok' => false, 'reason' => 'No history available'];
      $p = $this->predictByRules($hist, 0.0, $gc);
      $p['source'] = 'ensemble';
      return ['ok' => true, 'prediction' => $p, 'inputCount' => count($hist)];
    }

    if ($path === '/api/settings' && $method === 'GET') {
      $saved = $this->readJson($this->settingsFile, []);
      return [
        'ok' => true,
        'bot' => array_merge($this->defaultBotOpts(), is_array($saved['bot'] ?? null) ? $saved['bot'] : []),
        'ui' => $saved['ui'] ?? ['sound' => false, 'desktopAlerts' => false],
        'telegram' => $this->telegramStatus(),
      ];
    }

    if ($path === '/api/settings' && $method === 'POST') {
      $saved = $this->readJson($this->settingsFile, []);
      $next = array_merge($saved, [
        'bot' => isset($body['bot']) && is_array($body['bot']) ? array_merge($saved['bot'] ?? [], $body['bot']) : ($saved['bot'] ?? []),
        'ui' => isset($body['ui']) && is_array($body['ui']) ? array_merge($saved['ui'] ?? [], $body['ui']) : ($saved['ui'] ?? []),
      ]);
      $this->writeJson($this->settingsFile, $next);
      return ['ok' => true, 'bot' => array_merge($this->defaultBotOpts(), $next['bot']), 'ui' => $next['ui']];
    }

    if ($path === '/api/logs' && $method === 'GET') {
      $n = min((int)($query['n'] ?? 120) ?: 120, 300);
      $lv = strtoupper((string)($query['level'] ?? ''));
      $q = strtolower((string)($query['q'] ?? ''));
      $entries = $this->readJson($this->logsFile, []);
      if ($lv !== '' && $lv !== 'ALL') {
        $entries = array_values(array_filter($entries, function ($e) use ($lv) { return ($e['level'] ?? '') === $lv; }));
      }
      if ($q !== '') {
        $entries = array_values(array_filter($entries, function ($e) use ($q) { return strpos(strtolower($e['msg'] ?? ''), $q) !== false; }));
      }
      $entries = array_slice($entries, -$n);
      return ['ok' => true, 'logs' => array_map(function ($e) { return $e['line'] ?? ''; }, $entries), 'entries' => $entries];
    }

    if ($path === '/api/logs/clear' && $method === 'POST') {
      $this->writeJson($this->logsFile, []);
      $this->addLog('INFO', 'logs cleared');
      return ['ok' => true];
    }

    if ($path === '/api/telegram/status' && $method === 'GET') {
      return array_merge(['ok' => true], $this->telegramStatus());
    }
    if ($path === '/api/telegram/config' && $method === 'POST') {
      $saved = $this->readJson($this->settingsFile, []);
      $cur = is_array($saved['telegram'] ?? null) ? $saved['telegram'] : [];
      if (isset($body['token']) && $body['token'] !== '') $cur['token'] = (string)$body['token'];
      if (array_key_exists('chatId', $body)) $cur['chatId'] = (string)$body['chatId'];
      if (array_key_exists('enabled', $body)) $cur['enabled'] = (bool)$body['enabled'];
      $saved['telegram'] = $cur;
      $this->writeJson($this->settingsFile, $saved);
      return array_merge(['ok' => true], $this->telegramStatus());
    }
    if ($path === '/api/telegram/link' && $method === 'POST') {
      if (empty($body['chatId'])) return ['ok' => false, 'reason' => 'chatId required (bot polling requires CLI worker)'];
      $links = $this->readJson($this->tgLinksFile, []);
      $links['active'] = ['chatId' => (string)$body['chatId'], 'username' => (string)($body['username'] ?? ''), 'firstName' => (string)($body['firstName'] ?? ''), 'linkedAt' => time() * 1000];
      $this->writeJson($this->tgLinksFile, $links);
      return array_merge(['ok' => true, 'connected' => true], $links['active']);
    }
    if ($path === '/api/telegram/disconnect' && $method === 'POST') {
      $links = $this->readJson($this->tgLinksFile, []);
      $links['active'] = null;
      $this->writeJson($this->tgLinksFile, $links);
      return ['ok' => true, 'connected' => false];
    }
    if ($path === '/api/telegram/test' && $method === 'POST') {
      return $this->sendTelegram("✅ <b>CPAB Pro Alert Test</b>\n🕒 " . gmdate('Y-m-d H:i:s') . " UTC\nNotifications connected.");
    }

    if ($path === '/api/start' && $method === 'POST') {
      $auth = $this->readJson($this->platformAuthFile, null);
      if (!is_array($auth) || empty($auth['token'])) {
        return ['ok' => false, 'needLogin' => true, 'reason' => 'Not logged in — please sign in first'];
      }
      $st = $this->loadSession();
      $opts = array_merge($this->defaultBotOpts(), $body, ['dryRun' => false]);
      $st['running'] = true; $st['paused'] = false; $st['dryRun'] = false;
      $st['opts'] = $opts; $st['stake'] = max(1, (int)($opts['baseAmount'] ?? 10));
      $st['lossStreak'] = 0; $st['pending'] = null; $st['lastIssue'] = null;
      $st['stopReason'] = null; $st['lastError'] = null; $st['startedAt'] = gmdate('c'); $st['stoppedAt'] = null;
      $this->saveSession($st);
      $this->addLog('INFO', '[LIVE] autobet started on ' . ($opts['gameCode'] ?? 'WinGo_30S'));
      return ['ok' => true, 'running' => true];
    }
    if ($path === '/api/pause' && $method === 'POST') {
      $st = $this->loadSession(); $st['paused'] = true; $this->saveSession($st);
      return ['ok' => true, 'paused' => true];
    }
    if ($path === '/api/resume' && $method === 'POST') {
      $st = $this->loadSession(); $st['paused'] = false; $this->saveSession($st);
      return ['ok' => true, 'paused' => false];
    }
    if ($path === '/api/stop' && $method === 'POST') {
      $st = $this->loadSession();
      $st['running'] = false; $st['paused'] = false;
      $st['stopReason'] = 'Stopped by user'; $st['stoppedAt'] = gmdate('c');
      $this->saveSession($st);
      $this->addLog('INFO', '[PAPER] stopped by user');
      return ['ok' => true];
    }
    if ($path === '/api/reset' && $method === 'POST') {
      $st = $this->defaultSession();
      $this->saveSession($st);
      $this->addLog('INFO', 'session reset by user');
      return ['ok' => true];
    }

    if ($path === '/api/debug') {
      $auth = $this->readJson($this->platformAuthFile, null);
      return ['ok' => true, 'noBrowser' => false, 'hasLogin' => empty($auth['token']), 'url' => (string)($auth['siteOrigin'] ?? '')];
    }
    if ($path === '/api/captcha/widget') {
      return ['ok' => true, 'found' => false, 'noBrowser' => true];
    }
    if ($path === '/api/balance') {
      $auth = $this->readJson($this->platformAuthFile, null);
      if (!is_array($auth) || empty($auth['token'])) return ['ok' => false, 'reason' => 'not logged in'];
      $bal = CustomGateway::fetchBalance($auth);
      return ['ok' => $bal !== null, 'balance' => $bal, 'ts' => time() * 1000];
    }
    if ($path === '/api/login' && $method === 'POST') {
      $url = trim((string)($body['url'] ?? ''));
      $user = trim((string)($body['user'] ?? ''));
      $pass = (string)($body['pass'] ?? '');
      if ($url === '' || $user === '' || $pass === '') return ['ok' => false, 'reason' => 'url, user, pass required'];
      $disc = CustomGateway::discoverCustomPlatformApi($url);
      $normUser = CustomGateway::normalizeMobile($user);
      if (!$disc || empty($disc['siteOrigin'])) {
        $p = @parse_url($url);
        if (!is_array($p) || empty($p['host'])) return ['ok' => false, 'reason' => 'Invalid site URL'];
        $scheme = strtolower((string)($p['scheme'] ?? 'https'));
        $host = strtolower((string)$p['host']);
        $port = !empty($p['port']) ? ':' . (int)$p['port'] : '';
        $siteOrigin = "{$scheme}://{$host}{$port}";
        $root = preg_replace('/^(www|m|h5|web|app)\./i', '', $host);
        $disc = ['siteOrigin' => $siteOrigin, 'apiBaseUrl' => "{$scheme}://api.{$root}"];
      }
      // All game API calls (Captcha / Login) must be done by the CLIENT browser.
      // cPanel datacenter IPs get blocked by Cloudflare (HTTP 403).
      $this->addLog('INFO', "login: discovery siteOrigin={$disc['siteOrigin']} api={$disc['apiBaseUrl']} (client flow)");
      return [
        'ok'         => true,
        'clientFlow' => true,
        'siteOrigin' => $disc['siteOrigin'],
        'apiBaseUrl' => $disc['apiBaseUrl'],
        'username'   => $normUser,
      ];
    }

    if ($path === '/api/logout' && $method === 'POST') {
      @unlink($this->platformAuthFile);
      @unlink($this->platformPendingFile);
      $this->addLog('INFO', 'game account logged out');
      return ['ok' => true];
    }

    if ($path === '/api/platform/session' && $method === 'GET') {
      $auth = $this->readJson($this->platformAuthFile, null);
      if (!is_array($auth) || empty($auth['token'])) {
        return ['ok' => true, 'loggedIn' => false];
      }
      return [
        'ok'         => true,
        'loggedIn'   => true,
        'siteOrigin' => (string)($auth['siteOrigin'] ?? ''),
        'apiBaseUrl' => (string)($auth['apiBaseUrl'] ?? ''),
        'username'   => (string)($auth['username'] ?? ''),
        'loggedInAt' => (int)($auth['loggedInAt'] ?? 0),
      ];
    }
    if ($path === '/api/captcha/refresh' && $method === 'POST') {
      $p = $this->readJson($this->platformPendingFile, null);
      if (!is_array($p) || empty($p['apiBaseUrl'])) return ['ok' => false, 'reason' => 'Session expired — click Sign In again'];
      $cap = CustomGateway::fetchCaptchaChallenge($p['apiBaseUrl'], $p['siteOrigin']);
      if (empty($cap['ok'])) return ['ok' => false, 'reason' => $cap['error'] ?? 'Refresh failed'];
      $p['captchaId'] = $cap['captchaId'];
      $this->writeJson($this->platformPendingFile, $p);
      return [
        'ok' => true,
        'captchaId' => $cap['captchaId'],
        'backgroundImage' => $cap['backgroundImage'],
        'sliderImage' => $cap['sliderImage'],
      ];
    }
    if ($path === '/api/captcha/verify' && $method === 'POST') {
      $p = $this->readJson($this->platformPendingFile, null);
      if (!is_array($p) || empty($p['apiBaseUrl'])) return ['ok' => false, 'reason' => 'Login session expired — click Sign In again'];
      $cid = (string)($body['captchaId'] ?? '');
      $track = is_array($body['track'] ?? null) ? $body['track'] : [];
      if ($cid === '' || $cid !== (string)($p['captchaId'] ?? '')) return ['ok' => false, 'reason' => 'Captcha mismatch — refresh'];
      $res = CustomGateway::submitHumanLogin($p['apiBaseUrl'], $p['siteOrigin'], $p['username'], $p['password'], $cid, $track, $p['deviceId']);
      if (!empty($res['ok']) && !empty($res['token'])) {
        $auth = [
          'siteOrigin' => $p['siteOrigin'],
          'apiBaseUrl' => $p['apiBaseUrl'],
          'username' => $p['username'],
          'token' => $res['token'],
          'tokenHeader' => $res['tokenHeader'],
          'refreshToken' => $res['refreshToken'],
          'loggedInAt' => time(),
        ];
        $this->writeJson($this->platformAuthFile, $auth);
        @unlink($this->platformPendingFile);
        $st = $this->loadSession();
        $gc = (string)($st['opts']['gameCode'] ?? 'WinGo_30S');
        $sync = $this->runHiddenQuantumSync($auth, $gc);
        $this->addLog('INFO', "login: signed in to {$p['siteOrigin']}" . (!empty($sync['arSynced']) ? " (py-synced {$gc})" : ''));
        return ['ok' => true, 'url' => $p['siteOrigin'], 'arSynced' => !empty($sync['arSynced'])];
      }
      if (!empty($res['needsCaptcha'])) {
        return [
          'ok' => false,
          'needsCaptcha' => true,
          'reason' => $res['error'] ?? 'Slider mismatch — click Refresh to try new puzzle',
        ];
      }
      return ['ok' => false, 'reason' => $res['error'] ?? 'Login failed'];
    }
    if ($path === '/api/platform/session' && $method === 'POST') {
      $siteOrigin = CustomGateway::validatePublicHttpUrl((string)($body['siteOrigin'] ?? ''));
      $apiBaseUrl = CustomGateway::validatePublicHttpUrl((string)($body['apiBaseUrl'] ?? ''));
      $tok = trim((string)($body['token'] ?? ''));
      if ($siteOrigin === null || $apiBaseUrl === null || $tok === '') {
        return ['ok' => false, 'reason' => 'Invalid session payload'];
      }
      $auth = [
        'siteOrigin'   => CustomGateway::extractOrigin($siteOrigin),
        'apiBaseUrl'   => CustomGateway::extractOrigin($apiBaseUrl),
        'username'     => (string)($body['username'] ?? ''),
        'token'        => $tok,
        'tokenHeader'  => (string)($body['tokenHeader'] ?? 'Bearer '),
        'refreshToken' => (string)($body['refreshToken'] ?? ''),
        'loggedInAt'   => time(),
      ];
      $this->writeJson($this->platformAuthFile, $auth);
      @unlink($this->platformPendingFile);
      $st = $this->loadSession();
      $gc = (string)($st['opts']['gameCode'] ?? 'WinGo_30S');
      $sync = $this->runHiddenQuantumSync($auth, $gc);
      $this->addLog('INFO', "login: browser-synced session to {$auth['siteOrigin']}" . (!empty($sync['arSynced']) ? " (py-synced {$gc})" : ''));
      return ['ok' => true, 'url' => $auth['siteOrigin'], 'arSynced' => !empty($sync['arSynced'])];
    }
    if ($path === '/api/cancel-login' && $method === 'POST') {
      @unlink($this->platformPendingFile);
      return ['ok' => true];
    }
    if ($path === '/api/frame' || $path === '/api/open' || $path === '/api/reload' || strpos($path, '/api/captcha/') === 0 || strpos($path, '/api/mouse/') === 0) {
      return ['ok' => false, 'reason' => 'HTTP mode active (no remote screen)'];
    }

    return null;
  }

  public function exportResponse(string $format): void {
    $st = $this->loadSession();
    $hist = is_array($st['history'] ?? null) ? $st['history'] : [];
    $ts = time() * 1000;
    if (strtolower($format) === 'json') {
      header('Content-Type: application/json');
      header("Content-Disposition: attachment; filename=\"cpab-history-{$ts}.json\"");
      echo json_encode(['exportedAt' => gmdate('c'), 'stats' => $st['stats'], 'rounds' => $st['rounds'], 'pnl' => $st['pnl'], 'history' => $hist], JSON_PRETTY_PRINT);
      exit;
    }
    header('Content-Type: text/csv; charset=utf-8');
    header("Content-Disposition: attachment; filename=\"cpab-history-{$ts}.csv\"");
    echo "timestamp,period,choice,amount,number,won,delta,pnl,mode,source,confidence,dryRun\n";
    foreach ($hist as $h) {
      $row = [
        gmdate('c', (int)(($h['at'] ?? $ts) / 1000)),
        $h['period'] ?? '', $h['choice'] ?? '', $h['amount'] ?? '', $h['number'] ?? '',
        !empty($h['won']) ? 'WIN' : 'LOSS',
        number_format((float)($h['delta'] ?? 0), 2, '.', ''),
        number_format((float)($h['pnl'] ?? 0), 2, '.', ''),
        $h['mode'] ?? '', $h['source'] ?? '',
        isset($h['confidence']) ? round((float)$h['confidence'] * 100) . '%' : '',
        !empty($h['dryRun']) ? 'PAPER' : 'LIVE',
      ];
      echo implode(',', array_map(function ($v) {
        $s = (string)$v;
        if (preg_match('/^[=+\-@\t\r]/', $s)) $s = "'" . $s;
        if (preg_match('/[",\n\r]/', $s)) $s = '"' . str_replace('"', '""', $s) . '"';
        return $s;
      }, $row)) . "\n";
    }
    exit;
  }
}
