<?php

namespace App\Worker;

class TelegramLinks
{
    private string $file;

    public function __construct(string $rootDir)
    {
        $this->file = rtrim($rootDir, '/\\') . '/data/telegram_links.json';
    }

    private function load(): array
    {
        if (!is_file($this->file)) {
            return [];
        }
        $raw = @file_get_contents($this->file);
        $j = json_decode($raw ?: '{}', true);
        return is_array($j) ? $j : [];
    }

    private function save(array $data): void
    {
        $dir = dirname($this->file);
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        $tmp = $this->file . '.tmp';
        $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json !== false && @file_put_contents($tmp, $json, LOCK_EX) !== false) {
            @rename($tmp, $this->file);
        }
    }

    public function getActive(): ?array
    {
        $d = $this->load();
        return isset($d['active']) && is_array($d['active']) ? $d['active'] : null;
    }

    public function isActiveChat(string $chatId): bool
    {
        $active = $this->getActive();
        return $active !== null && (string)($active['chatId'] ?? '') === (string)$chatId;
    }

    public function ensureCodeForChat(string $chatId, array $meta = []): array
    {
        $d = $this->load();
        if (!isset($d['codes']) || !is_array($d['codes'])) {
            $d['codes'] = [];
        }
        $cid = (string)$chatId;
        foreach ($d['codes'] as $code => $info) {
            if ((string)($info['chatId'] ?? '') === $cid) {
                return array_merge($info, ['code' => $code]);
            }
        }
        $chars = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        $code = '';
        for ($i = 0; $i < 6; $i++) {
            $code .= $chars[random_int(0, strlen($chars) - 1)];
        }
        $entry = [
            'chatId' => $cid,
            'username' => (string)($meta['username'] ?? ''),
            'firstName' => (string)($meta['firstName'] ?? ''),
            'lastName' => (string)($meta['lastName'] ?? ''),
            'createdAt' => (int)round(microtime(true) * 1000),
        ];
        $d['codes'][$code] = $entry;
        $this->save($d);
        return array_merge($entry, ['code' => $code]);
    }

    public function link(array $info): array
    {
        $d = $this->load();
        $now = (int)round(microtime(true) * 1000);

        if (!empty($info['code']) && empty($info['chatId'])) {
            $code = strtoupper(trim((string)$info['code']));
            if (isset($d['codes'][$code])) {
                $info = array_merge($d['codes'][$code], $info);
            }
        }

        $active = [
            'chatId' => (string)($info['chatId'] ?? ''),
            'username' => (string)($info['username'] ?? ''),
            'firstName' => (string)($info['firstName'] ?? ''),
            'sessionId' => (string)($info['sessionId'] ?? ''),
            'linkedAt' => $now,
        ];
        $d['active'] = $active;
        if (!isset($d['history']) || !is_array($d['history'])) {
            $d['history'] = [];
        }
        $d['history'][] = array_merge($active, ['at' => $now]);
        if (count($d['history']) > 10) {
            $d['history'] = array_slice($d['history'], -10);
        }
        $this->save($d);
        return $active;
    }

    public function clearActive(): array
    {
        return $this->disconnect();
    }

    public function disconnect(): array
    {
        $d = $this->load();
        $d['active'] = null;
        $this->save($d);
        return ['ok' => true];
    }
}
