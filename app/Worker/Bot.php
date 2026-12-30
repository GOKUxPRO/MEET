<?php

namespace App\Worker;

use App\Worker\Cdp\CdpPage;

class Bot
{
    private const MAX_HISTORY = 500;
    private const MAX_EQUITY = 300;
    private const GAME_SECONDS = [
        'WinGo_30S' => 30,
        'WinGo_1M'  => 60,
        'WinGo_3M'  => 180,
        'WinGo_5M'  => 300,
    ];

    private bool $running = false;
    private bool $paused = false;
    private bool $abort = false;
    private bool $waitingForWinGo = false;

    private string $phase = 'idle'; // idle | nav_wait | waiting_wingo | running
    private float $nextTickAt = 0.0;
    private int $navWaitAttempts = 0;
    private int $expiredStreak = 0;
    private float $sessionStartPnl = 0.0;
    private int $sessionStartRounds = 0;
    private ?string $calcIssue = null;
    private array $activeOpts = [];
    private array $state;

    public function __construct(
        private array $cfg,
        private Logger $log,
        private Storage $storage,
        private Browser $browser,
        private Telegram $tg,
        private SessionRegistry $sessions
    ) {
        $this->state = $this->defaultState();
        $this->restoreSession();
    }

    private function defaultStats(): array
    {
        return [
            'totalWagered' => 0,
            'totalWon' => 0,
            'totalLost' => 0,
            'biggestWin' => 0,
            'biggestLoss' => 0,
            'winStreak' => 0,
            'lossStreakStats' => 0,
            'maxWinStreak' => 0,
            'maxLossStreak' => 0,
            'skippedRounds' => 0,
            'winRate' => 0,
            'roiPct' => 0,
            'avgStake' => 0,
            'drawdown' => 0,
            'peakPnl' => 0,
        ];
    }

    private function defaultState(): array
    {
        return [
            'sessionId' => null,
            'starting' => false,
            'rounds' => 0,
            'wins' => 0,
            'losses' => 0,
            'pnl' => 0.0,
            'stake' => 0,
            'lossStreak' => 0,
            'lastIssue' => null,
            'pending' => null,
            'startedAt' => null,
            'stoppedAt' => null,
            'stopReason' => null,
            'lastError' => null,
            'opts' => null,
            'pageUrl' => null,
            'waitingSince' => 0,
            'waitingIssue' => null,
            'timeLeft' => null,
            'dryRun' => false,
            'history' => [],
            'equityCurve' => [],
            'stakeIndex' => 0,
            'sequence' => null,
            'prediction' => null,
            'localPrediction' => null,
            'trend' => null,
            'lastDraws' => [],
            'stats' => $this->defaultStats(),
        ];
    }

    private function restoreSession(): void
    {
        $saved = $this->storage->loadSession();
        if (!$saved) {
            return;
        }
        $this->state['rounds'] = (int)($saved['rounds'] ?? 0);
        $this->state['wins'] = (int)($saved['wins'] ?? 0);
        $this->state['losses'] = (int)($saved['losses'] ?? 0);
        $this->state['pnl'] = (float)($saved['pnl'] ?? 0);
        $this->state['stake'] = (int)($saved['stake'] ?? 0);
        $this->state['lossStreak'] = (int)($saved['lossStreak'] ?? 0);
        $this->state['lastIssue'] = $saved['lastIssue'] ?? null;
        $this->state['stopReason'] = $saved['stopReason'] ?? null;
        $this->state['history'] = is_array($saved['history'] ?? null) ? array_slice($saved['history'], 0, self::MAX_HISTORY) : [];
        $this->state['equityCurve'] = is_array($saved['equityCurve'] ?? null) ? array_slice($saved['equityCurve'], -self::MAX_EQUITY) : [];
        $this->state['stats'] = array_merge($this->defaultStats(), is_array($saved['stats'] ?? null) ? $saved['stats'] : []);
        if (isset($saved['opts'])) {
            $this->state['opts'] = $saved['opts'];
        }
        $this->recomputeDerivedStats();
        $this->log->info(sprintf(
            'session restored | rounds=%d pnl=₹%.2f history=%d',
            $this->state['rounds'],
            $this->state['pnl'],
            count($this->state['history'])
        ));
    }

    private function persistSession(): void
    {
        $this->storage->saveSession([
            'rounds' => $this->state['rounds'],
            'wins' => $this->state['wins'],
            'losses' => $this->state['losses'],
            'pnl' => $this->state['pnl'],
            'stake' => $this->state['stake'],
            'lossStreak' => $this->state['lossStreak'],
            'lastIssue' => $this->state['lastIssue'],
            'stopReason' => $this->state['stopReason'],
            'history' => array_slice($this->state['history'], 0, self::MAX_HISTORY),
            'equityCurve' => array_slice($this->state['equityCurve'], -self::MAX_EQUITY),
            'stats' => $this->state['stats'],
            'opts' => $this->state['opts'],
            'updatedAt' => gmdate('c'),
        ]);
    }

    private function recomputeDerivedStats(): void
    {
        $s = &$this->state['stats'];
        $rounds = $this->state['rounds'];
        $s['winRate'] = $rounds > 0 ? round(($this->state['wins'] / $rounds) * 100, 1) : 0;
        $s['roiPct'] = $s['totalWagered'] > 0 ? round(($this->state['pnl'] / $s['totalWagered']) * 100, 1) : 0;
        $s['avgStake'] = $rounds > 0 ? round($s['totalWagered'] / $rounds, 1) : 0;
        if ($this->state['pnl'] > ($s['peakPnl'] ?? 0)) {
            $s['peakPnl'] = $this->state['pnl'];
        }
        $dd = ($s['peakPnl'] ?? 0) - $this->state['pnl'];
        if ($dd > ($s['drawdown'] ?? 0)) {
            $s['drawdown'] = $dd;
        }
    }

    public static function estimatedTimeLeft(string $gameCode): int
    {
        $dur = self::GAME_SECONDS[$gameCode] ?? 30;
        $left = $dur - (time() % $dur);
        return $left === 0 ? $dur : $left;
    }

    private static function intAmt(mixed $v, int $fallback = 1): int
    {
        if (!is_numeric($v)) {
            return $fallback;
        }
        return max(1, (int)round((float)$v));
    }

    private static function parseSequence(mixed $raw): ?array
    {
        if (!$raw) {
            return null;
        }
        if (is_array($raw)) {
            $arr = $raw;
        } elseif (is_string($raw)) {
            $arr = preg_split('/[,\s]+/', trim($raw)) ?: [];
        } else {
            return null;
        }
        $out = [];
        foreach ($arr as $x) {
            if (is_numeric($x) && (float)$x >= 1) {
                $out[] = (int)round((float)$x);
            }
        }
        return $out ?: null;
    }

    private function nextStakeOnOutcome(bool $won, int $curStake, int $baseAmt, float $mult, int $maxAmt, string $prog, ?array $seq, bool $useSeq): int
    {
        if ($useSeq && $seq) {
            if ($won) {
                $this->state['stakeIndex'] = 0;
                return self::intAmt($seq[0]);
            }
            $this->state['stakeIndex']++;
            $idx = min($this->state['stakeIndex'], count($seq) - 1);
            return self::intAmt($seq[$idx]);
        }
        return match ($prog) {
            'flat' => $baseAmt,
            'dalembert' => $won ? self::intAmt(max($baseAmt, $curStake - $baseAmt)) : self::intAmt(min($maxAmt, $curStake + $baseAmt)),
            'anti-martingale' => $won ? self::intAmt(min($maxAmt, $curStake * $mult)) : $baseAmt,
            default => $won ? $baseAmt : self::intAmt(min($maxAmt, $curStake * $mult)),
        };
    }

    public function getState(): array
    {
        return array_merge([
            'running' => $this->running,
            'paused' => $this->paused,
            'abort' => $this->abort,
            'waitingForWinGo' => $this->waitingForWinGo,
        ], $this->state);
    }

    public function resetSession(): array
    {
        if ($this->running) {
            return ['ok' => false, 'reason' => 'Stop the bot before resetting session'];
        }
        $this->state = $this->defaultState();
        $this->storage->clearSession();
        $this->log->info('session reset by user');
        return ['ok' => true];
    }

    public function hasBigSmall(CdpPage $page): bool
    {
        $js = <<<'JS'
() => {
  const url = location.href;
  const onWinGoUrl = /\/WinGo/i.test(url) || /saasLottery/i.test(url);
  const bsEls = Array.from(document.querySelectorAll('button, div, span')).filter((el) => {
    const r = el.getBoundingClientRect();
    if (r.width < 50 || r.height < 25) return false;
    const t = (el.innerText || '').replace(/\s+/g, ' ').trim().toUpperCase();
    return t === 'BIG' || t === 'SMALL';
  });
  const hasBig = bsEls.some((el) => (el.innerText || '').trim().toUpperCase() === 'BIG');
  const hasSmall = bsEls.some((el) => (el.innerText || '').trim().toUpperCase() === 'SMALL');
  if (!hasBig || !hasSmall) return false;
  if (onWinGoUrl) return true;
  return /time\s*remaining/i.test(document.body ? (document.body.innerText || '') : '');
}
JS;
        try {
            return (bool)$page->evaluate($js, [], 3.0);
        } catch (\Throwable) {
            return false;
        }
    }

    private function ensureGameTab(CdpPage $page, string $gameCode = 'WinGo_30S'): bool
    {
        $js = <<<'JS'
(gc) => {
  const norm = (s) => String(s || '').replace(/[^a-z0-9]/gi, '').toLowerCase();
  const vis = (el) => { const r = el.getBoundingClientRect(); return r.width > 8 && r.height > 8; };
  const matchTab = (t) => {
    if (gc === 'WinGo_1M') return t === '1min' || t === '1m' || (t.includes('wingo') && t.includes('1min'));
    if (gc === 'WinGo_3M') return t === '3min' || t === '3m' || (t.includes('wingo') && t.includes('3min'));
    if (gc === 'WinGo_5M') return t === '5min' || t === '5m' || (t.includes('wingo') && t.includes('5min'));
    return t.includes('wingo30') || t === '30sec' || t === '30s' || t.includes('30sec');
  };
  const els = Array.from(document.querySelectorAll('button, div, span, p, a')).filter((el) => {
    if (!vis(el)) return false;
    const t = norm(el.innerText || el.textContent);
    return t.length <= 24 && matchTab(t);
  });
  if (!els.length) return null;
  els.sort((a, b) => (a.innerText || '').length - (b.innerText || '').length);
  const el = els[0];
  try { el.scrollIntoView({ block: 'center', inline: 'center' }); } catch (_) {}
  const r = el.getBoundingClientRect();
  el.click();
  return { x: r.left + r.width / 2, y: r.top + r.height / 2 };
}
JS;
        try {
            $clicked = $page->evaluate($js, [$gameCode], 3.0);
            if (is_array($clicked)) {
                $page->mouseClick((float)$clicked['x'], (float)$clicked['y']);
            }
        } catch (\Throwable) {}
        return $this->hasBigSmall($page);
    }

    private function beginLoop(array $o): void
    {
        $isDry = !empty($o['dryRun']);
        $seq = self::parseSequence($o['sequence'] ?? null);
        $useSeq = $seq !== null && count($seq) > 0;
        $progression = $useSeq ? 'sequence' : (string)($o['progression'] ?? 'martingale');

        $baseAmt = self::intAmt($o['baseAmount'] ?? 10, 10);
        $maxAmt = self::intAmt($o['maxStake'] ?? 200, 200);
        $mult = max(1.0, (float)($o['martingaleMult'] ?? 2));
        $maxLoss = max(1, (int)($o['maxLossStreak'] ?? 5));
        $takeProfit = max(0.0, (float)($o['takeProfit'] ?? 0));
        $stopLoss = max(0.0, (float)($o['stopLoss'] ?? 0));
        $maxRounds = max(0, (int)round((float)($o['maxRounds'] ?? 0)));
        $minTimeLeft = isset($o['minTimeLeft']) && is_numeric($o['minTimeLeft']) ? max(0, (int)$o['minTimeLeft']) : 5;
        $betDelayMs = max(0, min(5000, (int)($o['betDelayMs'] ?? 0)));
        $minConf = max(0.0, min(0.95, (float)($o['aiMinConfidence'] ?? ($this->cfg['ai']['minConfidence'] ?? 0.15))));

        $this->running = true;
        $this->paused = false;
        $this->abort = false;
        $this->waitingForWinGo = false;
        $this->phase = 'running';
        $this->expiredStreak = 0;
        $this->nextTickAt = 0.0;
        $this->sessionStartPnl = $this->state['pnl'];
        $this->sessionStartRounds = $this->state['rounds'];

        $this->state['dryRun'] = $isDry;
        $this->state['stake'] = $useSeq ? self::intAmt($seq[0]) : $baseAmt;
        $this->state['stakeIndex'] = 0;
        $this->state['sequence'] = $seq;
        $this->state['lossStreak'] = 0;
        $this->state['pending'] = null;
        $this->state['lastIssue'] = null;
        $this->state['lastError'] = null;
        $this->state['stopReason'] = null;
        $this->state['startedAt'] = gmdate('c');
        $this->state['stoppedAt'] = null;
        $this->state['opts'] = array_merge($o, [
            'baseAmount' => $baseAmt,
            'maxStake' => $maxAmt,
            'martingaleMult' => $mult,
            'maxLossStreak' => $maxLoss,
            'takeProfit' => $takeProfit,
            'stopLoss' => $stopLoss,
            'maxRounds' => $maxRounds,
            'minTimeLeft' => $minTimeLeft,
            'betDelayMs' => $betDelayMs,
            'progression' => $progression,
            'dryRun' => $isDry,
            'aiMinConfidence' => $minConf,
        ]);
        $this->activeOpts = $this->state['opts'];

        $tag = $isDry ? '[PAPER]' : '[LIVE]';
        $this->log->info("{$tag} loop start | mode={$o['mode']} prog={$progression} base=₹{$baseAmt} max=₹{$maxAmt} game={$o['gameCode']}");
        $this->tg->send(
            "🚀 <b>Bot Started " . ($isDry ? '(Paper Mode)' : '(Live)') . "</b> [" . Telegram::escHtml($this->state['sessionId'] ?? '—') . "]\n"
            . "🎮 " . Telegram::escHtml($o['gameCode']) . "\n"
            . "⚙️ Mode: " . Telegram::escHtml($o['mode']) . " · " . Telegram::escHtml($progression) . "\n"
            . "💵 Base: ₹{$baseAmt} | Max: ₹{$maxAmt}"
        );
    }

    private function finishLoop(?string $reason = null): void
    {
        if ($reason !== null) {
            $this->state['stopReason'] = $reason;
        } elseif ($this->state['stopReason'] === null) {
            $this->state['stopReason'] = $this->abort ? 'Stopped by user' : 'Stopped';
        }
        $this->running = false;
        $this->paused = false;
        $this->waitingForWinGo = false;
        $this->phase = 'idle';
        $this->state['stoppedAt'] = gmdate('c');
        $this->persistSession();
        if (!empty($this->state['sessionId'])) {
            $this->sessions->markStopped((string)$this->state['sessionId']);
        }
        $tag = !empty($this->state['dryRun']) ? '[PAPER]' : '[LIVE]';
        $this->log->info(sprintf('%s loop stopped (%s) | rounds=%d pnl=₹%.2f', $tag, $this->state['stopReason'], $this->state['rounds'], $this->state['pnl']));
        $wr = $this->state['rounds'] > 0 ? round(($this->state['wins'] / $this->state['rounds']) * 100, 1) : 0.0;
        $this->tg->send(
            "⏹ <b>Bot Stopped</b> [" . Telegram::escHtml($this->state['sessionId'] ?? '—') . "]\n"
            . "ℹ️ " . Telegram::escHtml($this->state['stopReason']) . "\n"
            . "📊 Rounds: {$this->state['rounds']} ({$this->state['wins']}W/{$this->state['losses']}L)\n"
            . "🎯 Win rate: {$wr}%\n"
            . "💰 PnL: ₹" . number_format((float)$this->state['pnl'], 2, '.', '')
        );
    }

    public function start(array $opts = []): array
    {
        $saved = $this->storage->loadSettings();
        $o = array_merge($this->cfg['bot'] ?? [], is_array($saved['bot'] ?? null) ? $saved['bot'] : [], $opts);
        $o['baseAmount'] = self::intAmt($o['baseAmount'] ?? 10, 10);
        $o['martingaleMult'] = max(1.0, (float)($o['martingaleMult'] ?? 2));
        $o['maxStake'] = self::intAmt($o['maxStake'] ?? 200, 200);
        $o['maxLossStreak'] = max(1, (int)($o['maxLossStreak'] ?? 5));
        $o['streakLen'] = max(1, (int)($o['streakLen'] ?? 1));
        $o['takeProfit'] = max(0.0, (float)($o['takeProfit'] ?? 0));
        $o['stopLoss'] = max(0.0, (float)($o['stopLoss'] ?? 0));
        $o['maxRounds'] = max(0, (int)round((float)($o['maxRounds'] ?? 0)));
        $o['betDelayMs'] = max(0, min(5000, (int)($o['betDelayMs'] ?? 0)));
        $o['minTimeLeft'] = isset($o['minTimeLeft']) && is_numeric($o['minTimeLeft']) ? max(0, (int)$o['minTimeLeft']) : 5;
        $o['dryRun'] = !empty($o['dryRun']);
        $o['gameCode'] = (string)($o['gameCode'] ?? 'WinGo_30S');
        $o['mode'] = (string)($o['mode'] ?? 'ai');
        $o['progression'] = (string)($o['progression'] ?? 'martingale');
        $this->state['opts'] = $o;

        if ($this->running) {
            return ['ok' => false, 'reason' => 'already running', 'dryRun' => $this->state['dryRun']];
        }
        if ($this->waitingForWinGo) {
            return ['ok' => true, 'waitingForWinGo' => true];
        }

        $sess = $this->sessions->create();
        $this->sessions->markActive($sess['id']);
        $this->state['sessionId'] = $sess['id'];
        $this->log->info("session created: {$sess['id']}");

        $this->storage->saveSettings(array_merge($saved, ['bot' => $o]));
        $this->abort = false;
        $this->paused = false;

        if ($o['dryRun']) {
            $this->beginLoop($o);
            return ['ok' => true, 'running' => true, 'dryRun' => true];
        }

        $this->state['starting'] = true;
        $page = $this->browser->getPage();
        $currentUrl = $page->url();
        if (Urls::isLoginUrl($currentUrl) || preg_match('/\/login/i', $currentUrl)) {
            $this->state['starting'] = false;
            return ['ok' => false, 'needLogin' => true, 'reason' => 'Not logged in', 'url' => $currentUrl];
        }

        if (!Urls::isWinGoUrl($currentUrl, $o['gameCode'])) {
            $targetUrl = Urls::buildWinGoUrl($currentUrl, $o['gameCode']);
            $this->log->info("navigating to WinGo: {$targetUrl}");
            try {
                $page->evaluate(
                    '(u) => { const i = u.indexOf("#"); if (i >= 0) { location.hash = u.slice(i); } else { location.href = u; } }',
                    [$targetUrl],
                    5.0
                );
            } catch (\Throwable $e) {
                $this->log->warn('WinGo hash nav failed:', $e->getMessage());
            }
            $this->activeOpts = $o;
            $this->phase = 'nav_wait';
            $this->navWaitAttempts = 0;
            $this->waitingForWinGo = true;
            $this->nextTickAt = microtime(true) + 2.0;
            $this->state['starting'] = false;
            return ['ok' => true, 'waitingForWinGo' => true, 'url' => $targetUrl];
        }

        if ($this->hasBigSmall($page)) {
            $this->ensureGameTab($page, $o['gameCode']);
            $this->state['starting'] = false;
            $this->beginLoop($o);
            return ['ok' => true, 'running' => true, 'url' => $page->url()];
        }

        $this->activeOpts = $o;
        $this->waitingForWinGo = true;
        $this->state['starting'] = false;
        $this->state['lastError'] = null;
        $this->phase = 'waiting_wingo';
        $this->expiredStreak = 0;
        $this->nextTickAt = microtime(true) + 1.0;
        return ['ok' => true, 'waitingForWinGo' => true, 'url' => $page->url()];
    }

    public function pause(): array
    {
        if (!$this->running) {
            return ['ok' => false, 'reason' => 'Bot is not running'];
        }
        $this->paused = true;
        $this->log->info('bot paused by user');
        return ['ok' => true, 'paused' => true];
    }

    public function resume(): array
    {
        if (!$this->running) {
            return ['ok' => false, 'reason' => 'Bot is not running'];
        }
        $this->paused = false;
        $this->log->info('bot resumed by user');
        return ['ok' => true, 'paused' => false];
    }

    public function stop(): array
    {
        $wasRunning = $this->running;
        $this->abort = true;
        $this->running = false;
        $this->paused = false;
        $this->waitingForWinGo = false;
        $this->phase = 'idle';
        $this->state['starting'] = false;
        if ($wasRunning) {
            $this->state['stopReason'] = 'Stopped by user';
            $this->state['stoppedAt'] = gmdate('c');
            $this->persistSession();
        }
        if (!empty($this->state['sessionId'])) {
            $this->sessions->markStopped((string)$this->state['sessionId']);
        }
        return ['ok' => true];
    }

    /** Called cooperatively by php-worker/worker.php event loop. */
    public function tick(): void
    {
        if ($this->phase === 'idle') {
            return;
        }
        $now = microtime(true);
        if ($now < $this->nextTickAt) {
            return;
        }

        if ($this->abort) {
            $this->finishLoop('Stopped by user');
            return;
        }

        if ($this->phase === 'nav_wait' || $this->phase === 'waiting_wingo') {
            $this->tickWaitingForWinGo($now);
            return;
        }

        if ($this->phase === 'running' && $this->running) {
            $this->tickRunning($now);
        }
    }

    private function tickWaitingForWinGo(float $now): void
    {
        $page = $this->browser->getExistingPage();
        if ($page === null || $page->isClosed()) {
            $this->waitingForWinGo = false;
            $this->phase = 'idle';
            $this->state['stopReason'] = 'Browser closed';
            $this->state['lastError'] = 'Browser closed';
            return;
        }
        $u = $page->url();
        if (Urls::isLoginUrl($u) || preg_match('/\/login/i', $u)) {
            $this->waitingForWinGo = false;
            $this->phase = 'idle';
            $this->state['stopReason'] = 'Login expired during navigation';
            $this->state['lastError'] = $this->state['stopReason'];
            return;
        }
        if (Login::hasExpiredToast($page)) {
            $this->expiredStreak++;
            if ($this->expiredStreak >= 2) {
                $this->waitingForWinGo = false;
                $this->phase = 'idle';
                $this->state['stopReason'] = 'The account login has expired';
                $this->state['lastError'] = $this->state['stopReason'];
                return;
            }
            $this->nextTickAt = $now + 1.2;
            return;
        }
        $this->expiredStreak = 0;

        if ($this->hasBigSmall($page)) {
            $this->ensureGameTab($page, (string)($this->activeOpts['gameCode'] ?? 'WinGo_30S'));
            $this->beginLoop($this->activeOpts);
            return;
        }

        if (CaptchaBox::findBox($page) !== null) {
            $this->state['lastError'] = 'CAPTCHA on game page — solve from web';
        } else {
            $this->state['lastError'] = null;
        }

        $this->navWaitAttempts++;
        $this->phase = 'waiting_wingo';
        $this->nextTickAt = $now + 1.5;
    }

    private function tickRunning(float $now): void
    {
        $o = $this->activeOpts;
        $isDry = !empty($o['dryRun']);
        $page = $isDry ? $this->browser->getExistingPage() : $this->browser->getExistingPage();
        $tag = $isDry ? '[PAPER]' : '[LIVE]';

        try {
            if (!$isDry) {
                if ($page === null || $page->isClosed()) {
                    $this->state['lastError'] = 'Browser page closed';
                    $this->finishLoop('Browser page closed');
                    return;
                }
                $this->state['pageUrl'] = $page->url();
                if (preg_match('/\/login/i', (string)$this->state['pageUrl']) || Urls::isLoginUrl((string)$this->state['pageUrl'])) {
                    $this->state['lastError'] = 'Not logged in';
                    $this->tg->send('⛔ <b>Stopped</b> — not logged in');
                    $this->finishLoop('Not logged in');
                    return;
                }
                if (Login::hasExpiredToast($page)) {
                    $this->expiredStreak++;
                    if ($this->expiredStreak < 2) {
                        $this->log->warn('expired toast seen — rechecking before stopping');
                        $this->nextTickAt = $now + 1.2;
                        return;
                    }
                    $this->state['lastError'] = 'Login session expired';
                    $this->tg->send('⛔ <b>Stopped</b> — login expired');
                    $this->finishLoop('Login session expired');
                    return;
                }
                $this->expiredStreak = 0;

                if (!$this->hasBigSmall($page)) {
                    $this->state['lastError'] = 'WinGo UI not visible — waiting';
                    $this->nextTickAt = $now + 2.0;
                    return;
                }
            }

            $hist = WinGo::fetchHistory((string)$o['gameCode'], $isDry ? null : $page, $this->log);
            if (!$hist) {
                $this->state['timeLeft'] = $isDry ? self::estimatedTimeLeft((string)$o['gameCode']) : ($page ? WinGo::getTimeLeft($page) : null);
                $this->nextTickAt = $now + 0.8;
                return;
            }

            $this->state['timeLeft'] = $isDry ? self::estimatedTimeLeft((string)$o['gameCode']) : ($page ? WinGo::getTimeLeft($page) : null);
            $latest = $hist[0];
            if (!$this->state['lastDraws'] || $this->calcIssue !== $latest['issue']) {
                $this->calcIssue = $latest['issue'];
                $this->state['lastDraws'] = array_slice($hist, 0, 30);
                $this->state['trend'] = Strategy::computeTrendStats($hist);
                $this->state['localPrediction'] = Rules::predictByRules($hist, ['minConfidence' => 0]);
            }

            // Settle pending
            if (is_array($this->state['pending']) && $latest['issue'] !== $this->state['pending']['afterIssue']) {
                $p = $this->state['pending'];
                $won = Strategy::isWin((string)$p['choice'], $latest['number']);
                $this->state['rounds']++;
                $seq = $this->state['sequence'];
                $useSeq = is_array($seq) && count($seq) > 0;
                $baseAmt = (int)$o['baseAmount'];
                $maxAmt = (int)$o['maxStake'];
                $mult = (float)$o['martingaleMult'];
                $prog = (string)$o['progression'];

                if ($won) {
                    $winAmt = round($p['amount'] * 0.96, 2);
                    $delta = $winAmt;
                    $this->state['wins']++;
                    $this->state['pnl'] = round($this->state['pnl'] + $winAmt, 2);
                    $this->state['stats']['totalWagered'] += $p['amount'];
                    $this->state['stats']['totalWon'] = round($this->state['stats']['totalWon'] + $winAmt, 2);
                    $this->state['stats']['winStreak']++;
                    $this->state['stats']['lossStreakStats'] = 0;
                    $this->state['stats']['maxWinStreak'] = max($this->state['stats']['maxWinStreak'], $this->state['stats']['winStreak']);
                    if ($winAmt > $this->state['stats']['biggestWin']) {
                        $this->state['stats']['biggestWin'] = $winAmt;
                    }
                    $this->state['lossStreak'] = 0;
                    $this->state['stake'] = $this->nextStakeOnOutcome(true, (int)$this->state['stake'], $baseAmt, $mult, $maxAmt, $prog, $seq, $useSeq);
                    $this->log->info("{$tag} WIN #{$latest['issue']} num={$latest['number']} {$p['choice']} ₹{$p['amount']} | pnl=₹{$this->state['pnl']}");
                    $this->tg->send("🎉 <b>WIN" . ($isDry ? ' (Paper)' : '') . "</b> #{$latest['issue']}\n🎲 Num: <b>{$latest['number']}</b>\n📊 {$p['choice']} ₹{$p['amount']}\n💰 +₹{$winAmt}\n📈 PnL: ₹{$this->state['pnl']}");
                } else {
                    $delta = -$p['amount'];
                    $this->state['losses']++;
                    $this->state['pnl'] = round($this->state['pnl'] - $p['amount'], 2);
                    $this->state['stats']['totalWagered'] += $p['amount'];
                    $this->state['stats']['totalLost'] = round($this->state['stats']['totalLost'] + $p['amount'], 2);
                    $this->state['stats']['lossStreakStats']++;
                    $this->state['stats']['winStreak'] = 0;
                    $this->state['stats']['maxLossStreak'] = max($this->state['stats']['maxLossStreak'], $this->state['stats']['lossStreakStats']);
                    if ($p['amount'] > $this->state['stats']['biggestLoss']) {
                        $this->state['stats']['biggestLoss'] = $p['amount'];
                    }
                    $this->state['lossStreak']++;
                    $this->state['stake'] = $this->nextStakeOnOutcome(false, (int)$this->state['stake'], $baseAmt, $mult, $maxAmt, $prog, $seq, $useSeq);
                    $this->log->info("{$tag} LOSS #{$latest['issue']} num={$latest['number']} {$p['choice']} ₹{$p['amount']} | pnl=₹{$this->state['pnl']}");
                    $this->tg->send("❌ <b>LOSS" . ($isDry ? ' (Paper)' : '') . "</b> #{$latest['issue']}\n🎲 Num: <b>{$latest['number']}</b>\n📊 {$p['choice']} ₹{$p['amount']}\n💸 -₹{$p['amount']}\n📈 PnL: ₹{$this->state['pnl']}\n📌 Next: ₹{$this->state['stake']}");
                }

                $this->state['pending'] = null;
                $this->recomputeDerivedStats();

                array_unshift($this->state['history'], [
                    'period' => $latest['issue'],
                    'choice' => $p['choice'],
                    'amount' => $p['amount'],
                    'number' => $latest['number'],
                    'won' => $won,
                    'delta' => $delta,
                    'pnl' => $this->state['pnl'],
                    'mode' => $o['mode'],
                    'source' => $p['source'] ?? $o['mode'],
                    'confidence' => $p['confidence'] ?? null,
                    'dryRun' => $isDry,
                    'at' => (int)round(microtime(true) * 1000),
                ]);
                if (count($this->state['history']) > self::MAX_HISTORY) {
                    array_splice($this->state['history'], self::MAX_HISTORY);
                }
                $this->state['equityCurve'][] = [
                    'round' => $this->state['rounds'],
                    'pnl' => $this->state['pnl'],
                    'at' => (int)round(microtime(true) * 1000),
                ];
                if (count($this->state['equityCurve']) > self::MAX_EQUITY) {
                    array_shift($this->state['equityCurve']);
                }
                $this->persistSession();

                $sessionPnl = $this->state['pnl'] - $this->sessionStartPnl;
                $sessionRounds = $this->state['rounds'] - $this->sessionStartRounds;
                if ($o['takeProfit'] > 0 && $sessionPnl >= $o['takeProfit']) {
                    $this->finishLoop('Take Profit hit (+₹' . number_format($sessionPnl, 2, '.', '') . ')');
                    return;
                }
                if ($o['stopLoss'] > 0 && $sessionPnl <= -$o['stopLoss']) {
                    $this->finishLoop('Stop Loss hit (-₹' . number_format(abs($sessionPnl), 2, '.', '') . ')');
                    return;
                }
                if ($o['maxRounds'] > 0 && $sessionRounds >= $o['maxRounds']) {
                    $this->finishLoop("Max Rounds reached ({$sessionRounds})");
                    return;
                }
                if ($this->state['lossStreak'] >= (int)$o['maxLossStreak']) {
                    $this->finishLoop("Max Loss Streak reached ({$this->state['lossStreak']})");
                    return;
                }
                if ($useSeq && $this->state['stakeIndex'] >= count($seq)) {
                    $this->finishLoop("Sequence exhausted ({$this->state['lossStreak']} losses)");
                    return;
                }
            }

            if (is_array($this->state['pending']) && ((microtime(true) * 1000) - (float)$this->state['pending']['placedAt']) > 120000) {
                $this->log->warn('pending cleared (timeout)');
                $this->state['pending'] = null;
            }

            if ($this->state['lastIssue'] === null) {
                $this->state['lastIssue'] = $latest['issue'];
                $this->log->info("{$tag} initialized lastIssue =", $latest['issue']);
                $this->nextTickAt = $now + 0.5;
                return;
            }

            if (!$this->paused && $this->state['pending'] === null && $latest['issue'] !== $this->state['lastIssue']) {
                $pred = Rules::predictByRules($hist, ['minConfidence' => (float)$o['aiMinConfidence']]);
                if ($o['mode'] === 'ensemble') {
                    $pred['source'] = 'ensemble';
                }
                $this->state['prediction'] = $pred;
                $choice = $pred['choice'] ?? null;
                if (!$choice) {
                    $this->state['stats']['skippedRounds']++;
                    $this->log->info("{$tag} RULES skip #{$latest['issue']} (" . ($pred['reason'] ?? 'no signal') . ')');
                    $this->state['lastIssue'] = $latest['issue'];
                    $this->nextTickAt = $now + 0.4;
                    return;
                }

                if (!$isDry && $page !== null) {
                    $left = WinGo::getTimeLeft($page);
                    if ($left !== null && $left < (int)$o['minTimeLeft']) {
                        $this->state['timeLeft'] = $left;
                        $this->nextTickAt = $now + 0.6;
                        return;
                    }
                    $this->state['timeLeft'] = $left;
                }

                $amount = self::intAmt($this->state['stake']);
                $this->log->info("{$tag} bet → {$choice} ₹{$amount} (after #{$latest['issue']})");

                $meta = [
                    'source' => $pred['source'] ?? $o['mode'],
                    'confidence' => $pred['confidence'] ?? null,
                    'reasoning' => $pred['reasoning'] ?? null,
                ];
                if ($isDry) {
                    $this->state['pending'] = array_merge([
                        'choice' => $choice,
                        'amount' => $amount,
                        'afterIssue' => $latest['issue'],
                        'placedAt' => (int)round(microtime(true) * 1000),
                    ], $meta);
                    $this->state['lastIssue'] = $latest['issue'];
                    $this->state['lastError'] = null;
                } elseif ($page !== null) {
                    $r = WinGo::placeBet($page, $choice, $amount, $this->log);
                    if (!empty($r['ok']) && empty($r['stillOpen'])) {
                        $this->state['pending'] = array_merge([
                            'choice' => $choice,
                            'amount' => $amount,
                            'afterIssue' => $latest['issue'],
                            'placedAt' => (int)round(microtime(true) * 1000),
                        ], $meta);
                        $this->state['lastIssue'] = $latest['issue'];
                        $this->state['lastError'] = null;
                        $this->log->info('bet placed ok');
                    } elseif (!empty($r['stillOpen'])) {
                        $this->log->warn('bet modal still open after confirm:', $r);
                        $this->state['lastError'] = 'bet modal did not close';
                        $this->state['lastIssue'] = $latest['issue'];
                    } else {
                        $this->log->warn('bet failed:', $r);
                        $this->state['lastError'] = 'bet failed: ' . json_encode($r);
                    }
                }
            }
        } catch (\Throwable $e) {
            $this->state['lastError'] = $e->getMessage();
            $this->log->error('loop error:', $e->getMessage());
        }

        $this->nextTickAt = microtime(true) + ($isDry ? 1.0 : 0.9);
    }
}
