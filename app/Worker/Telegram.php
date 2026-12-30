<?php

namespace App\Worker;

class Telegram
{
    private bool $enabled = false;
    private string $botToken = '';
    private string $chatId = '';
    private float $lastSent = 0.0;
    private array $queue = [];

    public function __construct(
        private array $cfg,
        private Logger $log,
        private TelegramLinks $links
    ) {
        $this->init();
    }

    public static function escHtml(mixed $s): string
    {
        return htmlspecialchars((string)($s ?? ''), ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    public function init(array $overrides = []): void
    {
        $tgCfg = $this->cfg['telegram'] ?? [];
        $this->botToken = trim((string)($overrides['token'] ?? ($tgCfg['token'] ?? '')));
        $this->chatId = trim((string)($overrides['chatId'] ?? ($tgCfg['chatId'] ?? '')));
        $flag = array_key_exists('enabled', $overrides)
            ? (bool)$overrides['enabled']
            : (($tgCfg['enabled'] ?? true) !== false);
        $this->enabled = $flag && $this->botToken !== '';

        if ($this->enabled) {
            $this->log->info('telegram: enabled');
        } else {
            $this->log->info('telegram: disabled (missing TG_TOKEN / TG_CHAT_ID or turned off)');
        }
    }

    public function updateConfig(array $params = []): array
    {
        $next = [
            'token' => array_key_exists('token', $params) && $params['token'] !== null ? $params['token'] : $this->botToken,
            'chatId' => array_key_exists('chatId', $params) && $params['chatId'] !== null ? $params['chatId'] : $this->chatId,
            'enabled' => array_key_exists('enabled', $params) && $params['enabled'] !== null
                ? (bool)$params['enabled']
                : ($this->enabled || ($this->botToken !== '' && $this->chatId !== '')),
        ];
        $this->init($next);
        return $this->status();
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    public function getToken(): string
    {
        return $this->botToken;
    }

    public function status(): array
    {
        $active = $this->links->getActive();
        return [
            'enabled' => $this->enabled,
            'configured' => $this->botToken !== '',
            'tokenTail' => $this->botToken !== '' ? substr($this->botToken, -4) : '',
            'connected' => $active !== null,
            'chatId' => $active ? (string)($active['chatId'] ?? '') : '',
            'username' => $active ? (string)($active['username'] ?? '') : '',
            'firstName' => $active ? (string)($active['firstName'] ?? '') : '',
            'linkedAt' => $active ? (int)($active['linkedAt'] ?? 0) : 0,
        ];
    }

    private function resolveChatId(): string
    {
        $active = $this->links->getActive();
        if ($active && !empty($active['chatId'])) {
            return (string)$active['chatId'];
        }
        return $this->chatId;
    }

    public function rawSend(string $text): array
    {
        if (!$this->enabled) {
            return ['ok' => false, 'reason' => 'telegram disabled'];
        }
        $target = $this->resolveChatId();
        if ($target === '') {
            return ['ok' => false, 'reason' => 'no chat — use /attach <sessionID> in Telegram'];
        }

        $this->lastSent = microtime(true);
        $ch = curl_init("https://api.telegram.org/bot{$this->botToken}/sendMessage");
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_TIMEOUT => 6,
            CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_POSTFIELDS => json_encode([
                'chat_id' => $target,
                'text' => $text,
                'parse_mode' => 'HTML',
                'disable_web_page_preview' => true,
            ]),
        ]);
        $res = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);

        if ($res === false || $code >= 400) {
            $j = is_string($res) ? json_decode($res, true) : null;
            $reason = $j['description'] ?? ($err !== '' ? $err : "HTTP {$code}");
            $this->log->warn('telegram send failed:', $reason);
            return ['ok' => false, 'reason' => $reason];
        }
        return ['ok' => true];
    }

    public function send(string $text): array
    {
        if (!$this->enabled) {
            return ['ok' => false, 'reason' => 'disabled'];
        }
        $this->queue[] = $text;
        return ['ok' => true, 'queued' => true];
    }

    public function tick(): void
    {
        if (!$this->enabled || !$this->queue) {
            return;
        }
        if ((microtime(true) - $this->lastSent) < 1.0) {
            return;
        }
        $msg = array_shift($this->queue);
        if ($msg !== null) {
            $this->rawSend($msg);
        }
    }

    public function testSend(): array
    {
        if (!$this->enabled) {
            return ['ok' => false, 'reason' => 'Telegram not enabled or missing token/chat ID'];
        }
        $nowStr = (new \DateTimeImmutable('now', new \DateTimeZone('Asia/Kolkata')))->format('d/m/Y, H:i:s');
        return $this->rawSend(
            "✅ <b>CPAB Pro Alert Test</b>\n🕒 " . self::escHtml($nowStr) . "\nNotifications are connected properly."
        );
    }
}
