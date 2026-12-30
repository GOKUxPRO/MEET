<?php

namespace App\Worker;

class TelegramBot
{
    private int $lastUpdateId = 0;
    private float $nextPollAt = 0.0;

    public function __construct(
        private array $cfg,
        private Logger $log,
        private Telegram $tg,
        private TelegramLinks $links,
        private Bot $bot,
        private Browser $browser,
        private Storage $storage
    ) {}

    private function token(): string
    {
        return $this->tg->getToken() !== '' ? $this->tg->getToken() : (string)($this->cfg['telegram']['token'] ?? '');
    }

    private function api(string $method, array $data, int $timeoutSec = 4): array
    {
        $t = $this->token();
        if ($t === '') {
            throw new \RuntimeException('TG_TOKEN missing');
        }
        $ch = curl_init("https://api.telegram.org/bot{$t}/{$method}");
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_TIMEOUT => $timeoutSec,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_POSTFIELDS => json_encode($data),
        ]);
        $res = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        if ($res === false || $code >= 400) {
            throw new \RuntimeException($err !== '' ? $err : "HTTP {$code}");
        }
        $j = json_decode($res, true);
        return is_array($j) ? $j : [];
    }

    public function reply(string $chatId, string $text): void
    {
        try {
            $this->api('sendMessage', [
                'chat_id' => $chatId,
                'text' => $text,
                'parse_mode' => 'HTML',
                'disable_web_page_preview' => true,
            ], 6);
        } catch (\Throwable $e) {
            $this->log->warn('tgBot reply:', $e->getMessage());
        }
    }

    /** Cooperative non-blocking poll (uses timeout=0 so HTTP server never stalls). */
    public function tick(): void
    {
        if ($this->token() === '') {
            return;
        }
        $now = microtime(true);
        if ($now < $this->nextPollAt) {
            return;
        }
        $this->nextPollAt = $now + 3.0;

        try {
            $r = $this->api('getUpdates', [
                'offset' => $this->lastUpdateId + 1,
                'timeout' => 0,
                'allowed_updates' => ['message'],
            ], 3);
            if (!empty($r['ok']) && is_array($r['result'] ?? null)) {
                foreach ($r['result'] as $u) {
                    $this->lastUpdateId = max($this->lastUpdateId, (int)($u['update_id'] ?? 0));
                    if (isset($u['message']) && is_array($u['message'])) {
                        $this->handleMessage($u['message']);
                    }
                }
            }
        } catch (\Throwable $e) {
            $msg = $e->getMessage();
            if (str_contains($msg, '409')) {
                $this->nextPollAt = $now + 8.0;
                $this->log->warn('tgBot poll 409 — another poller/webhook active, waiting 8s');
            } elseif (!preg_match('/ECONN|timed out|resolve/i', $msg)) {
                $this->log->warn('tgBot poll:', $msg);
            }
        }
    }

    private function handleMessage(array $msg): void
    {
        $chatId = (string)($msg['chat']['id'] ?? '');
        $text = trim((string)($msg['text'] ?? ''));
        if ($chatId === '' || !str_starts_with($text, '/')) {
            return;
        }
        if (!preg_match('/^\/([a-zA-Z0-9_]+)(?:@\S+)?(?:\s+(.*))?$/', $text, $m)) {
            return;
        }
        $cmd = strtolower($m[1]);
        $args = trim($m[2] ?? '');
        $meta = [
            'username' => (string)($msg['chat']['username'] ?? ''),
            'firstName' => (string)($msg['chat']['first_name'] ?? ''),
            'lastName' => (string)($msg['chat']['last_name'] ?? ''),
        ];

        if (in_array($cmd, ['start', 'connect', 'code', 'id'], true)) {
            $link = $this->links->ensureCodeForChat($chatId, $meta);
            $statusLine = $this->links->isActiveChat($chatId) ? '✅ <b>Connected</b>' : '⏳ <b>Not connected yet</b>';
            $this->reply($chatId, "🔑 <b>Your Link Code</b>\n<code>{$link['code']}</code>\n\n{$statusLine}\n\n<b>To connect:</b>\n1. Open GOKU 24/7 dashboard\n2. Go to Settings → Telegram Control\n3. Enter this code → tap Connect");
            return;
        }
        if ($cmd === 'help') {
            $this->reply($chatId, "<b>GOKU 24/7 Commands</b>\n/status — session stats\n/stop — stop bot\n/pause · /resume\n/history [n] — last N rounds\n/wingo30s · /wingo1m · /wingo3m · /wingo5m\n/code — show your link code\n/disconnect — disconnect this chat\n/help — this menu");
            return;
        }
        if (!$this->links->isActiveChat($chatId)) {
            $this->reply($chatId, "⚠️ <b>Not connected</b>\n\nSend /start to get your link code, then enter it in GOKU 24/7 dashboard → Settings → Telegram Control.");
            return;
        }

        $state = $this->bot->getState();
        if ($cmd === 'detach' || $cmd === 'disconnect') {
            $this->links->clearActive();
            $this->reply($chatId, '✅ Disconnected.');
            return;
        }
        if ($cmd === 'status') {
            $this->reply($chatId, $this->formatStatus($state));
            return;
        }
        if ($cmd === 'stop') {
            $this->bot->stop();
            $this->reply($chatId, "🛑 <b>Stopping…</b>\n" . $this->formatSummary($state));
            return;
        }
        if ($cmd === 'pause') {
            $r = $this->bot->pause();
            $this->reply($chatId, !empty($r['ok']) ? '⏸ Paused' : '❌ ' . Telegram::escHtml($r['reason'] ?? 'failed'));
            return;
        }
        if ($cmd === 'resume') {
            $r = $this->bot->resume();
            $this->reply($chatId, !empty($r['ok']) ? '▶️ Resumed' : '❌ ' . Telegram::escHtml($r['reason'] ?? 'failed'));
            return;
        }
        if ($cmd === 'history') {
            $n = max(1, min(20, (int)($args !== '' ? $args : 10)));
            $this->reply($chatId, $this->formatHistory($state, $n));
            return;
        }
        if (str_starts_with($cmd, 'wingo')) {
            $map = ['wingo30s' => 'WinGo_30S', 'wingo1m' => 'WinGo_1M', 'wingo3m' => 'WinGo_3M', 'wingo5m' => 'WinGo_5M'];
            if (!isset($map[$cmd])) {
                $this->reply($chatId, '❓ Unknown game. Use /wingo30s /wingo1m /wingo3m /wingo5m');
                return;
            }
            $this->reply($chatId, $this->handleWingoStart($map[$cmd], $state));
            return;
        }
        $this->reply($chatId, '❓ Unknown command. Try /help');
    }

    private function handleWingoStart(string $game, array $state): string
    {
        if (!empty($state['waitingForWinGo'])) {
            return "⏳ Bot is waiting for WinGo page.\nOpen web → Live Screen → tap WinGo card.";
        }
        $page = $this->browser->getExistingPage();
        if ($page === null || $page->isClosed()) {
            return "❌ Not logged in.\nOpen web → Sign In → then retry.";
        }
        if (preg_match('/\/login/i', $page->url())) {
            return "❌ Login expired. Open web → Sign In → retry.";
        }
        if (!empty($state['running'])) {
            $this->bot->stop();
        }
        $saved = $this->storage->loadSettings();
        $opts = array_merge(is_array($saved['bot'] ?? null) ? $saved['bot'] : [], ['gameCode' => $game]);
        $r = $this->bot->start($opts);
        if (!empty($r['ok'])) {
            if (!empty($r['waitingForWinGo'])) {
                return "⏳ Waiting for WinGo page. Open web → Live Screen.";
            }
            return "🚀 <b>Started on " . Telegram::escHtml($game) . "</b>\n" . $this->formatSummary($this->bot->getState());
        }
        return '❌ ' . Telegram::escHtml($r['reason'] ?? 'Start failed');
    }

    private function formatStatus(array $st): string
    {
        $pnl = (float)($st['pnl'] ?? 0);
        $s = $st['stats'] ?? [];
        $sign = $pnl >= 0 ? '+' : '';
        $icon = !empty($st['running']) ? (!empty($st['paused']) ? '⏸' : '▶️') : '⏹';
        $txt = !empty($st['running']) ? (!empty($st['paused']) ? 'Paused' : 'Running') : 'Stopped';
        return "📊 <b>Bot Status</b>\n{$icon} {$txt} · Game <b>" . Telegram::escHtml($st['opts']['gameCode'] ?? '—') . "</b>\n"
            . "Rounds: <b>" . ($st['rounds'] ?? 0) . "</b> (" . ($st['wins'] ?? 0) . "W / " . ($st['losses'] ?? 0) . "L)\n"
            . "Win rate: <b>" . number_format((float)($s['winRate'] ?? 0), 1) . "%</b>\n"
            . "PnL: <b>{$sign}₹" . number_format($pnl, 2, '.', '') . "</b>\n"
            . "Next stake: ₹" . round((float)($st['stake'] ?? 0));
    }

    private function formatSummary(array $st): string
    {
        $pnl = (float)($st['pnl'] ?? 0);
        $s = $st['stats'] ?? [];
        $sign = $pnl >= 0 ? '+' : '';
        return "Rounds " . ($st['rounds'] ?? 0) . " (" . ($st['wins'] ?? 0) . "W/" . ($st['losses'] ?? 0) . "L) · PnL {$sign}₹" . number_format($pnl, 2, '.', '') . " · WR " . number_format((float)($s['winRate'] ?? 0), 1) . "%";
    }

    private function formatHistory(array $st, int $n): string
    {
        $list = array_slice(is_array($st['history'] ?? null) ? $st['history'] : [], 0, $n);
        if (!$list) {
            return '📜 No bets yet.';
        }
        $lines = [];
        $sum = 0.0;
        foreach ($list as $h) {
            $win = !empty($h['won']) ? '✅' : '❌';
            $d = (float)($h['delta'] ?? 0);
            $sum += $d;
            $lines[] = "{$win} #" . substr((string)($h['period'] ?? ''), -4) . " {$h['choice']} ₹{$h['amount']} → " . ($d >= 0 ? '+' : '') . number_format($d, 2, '.', '');
        }
        $sign = $sum >= 0 ? '+' : '';
        return "📜 <b>Last " . count($list) . "</b>\n" . implode("\n", $lines) . "\n─────\nSum: <b>{$sign}₹" . number_format($sum, 2, '.', '') . "</b>";
    }
}
