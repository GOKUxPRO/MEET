<?php

namespace App\Worker;

class Accounts
{
    private string $dir;
    private string $file;
    private string $sessDir;

    public function __construct(string $dataDir)
    {
        $this->dir = rtrim($dataDir, '/\\');
        $this->file = $this->dir . '/accounts.json';
        $this->sessDir = $this->dir . '/sessions';
    }

    private function ensureDirs(): void
    {
        if (!is_dir($this->dir)) {
            @mkdir($this->dir, 0755, true);
        }
        if (!is_dir($this->sessDir)) {
            @mkdir($this->sessDir, 0755, true);
        }
    }

    public function loadAll(): array
    {
        $this->ensureDirs();
        if (!is_file($this->file)) {
            return [];
        }
        $raw = @file_get_contents($this->file);
        if ($raw === false || trim($raw) === '') {
            return [];
        }
        $j = json_decode($raw, true);
        return is_array($j) ? $j : [];
    }

    public function saveAll(array $list): void
    {
        $this->ensureDirs();
        $tmp = $this->file . '.tmp';
        $json = json_encode(array_values($list), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json !== false && @file_put_contents($tmp, $json, LOCK_EX) !== false) {
            @rename($tmp, $this->file);
            @chmod($this->file, 0600);
        }
    }

    public function addAccount(array $data): array
    {
        $list = $this->loadAll();
        $id = 'acc_' . base_convert((string)time(), 10, 36) . '_' . substr(bin2hex(random_bytes(3)), 0, 4);
        $user = trim((string)($data['user'] ?? ''));
        $acc = [
            'id' => $id,
            'label' => !empty($data['label']) ? (string)$data['label'] : ($user !== '' ? $user : $id),
            'url' => trim((string)($data['url'] ?? '')),
            'user' => $user,
            'pass' => (string)($data['pass'] ?? ''),
            'proxy' => trim((string)($data['proxy'] ?? '')),
            'proxyLastIp' => '',
            'proxyCountry' => '',
            'proxyLastTestAt' => 0,
            'gameCode' => (string)($data['gameCode'] ?? 'WinGo_30S'),
            'baseAmount' => (int)($data['baseAmount'] ?? 10) ?: 10,
            'maxStake' => (int)($data['maxStake'] ?? 200) ?: 200,
            'enabled' => true,
            'createdAt' => (int)round(microtime(true) * 1000),
            'lastLoginAt' => 0,
            'loggedIn' => false,
        ];
        $list[] = $acc;
        $this->saveAll($list);
        return $acc;
    }

    public function updateAccount(string $id, array $patch): ?array
    {
        $list = $this->loadAll();
        foreach ($list as $i => $a) {
            if (($a['id'] ?? '') === $id) {
                $list[$i] = array_merge($a, $patch);
                $this->saveAll($list);
                return $list[$i];
            }
        }
        return null;
    }

    public function removeAccount(string $id): bool
    {
        $list = array_values(array_filter($this->loadAll(), fn($a) => ($a['id'] ?? '') !== $id));
        $this->saveAll($list);
        $sf = $this->sessDir . '/' . basename($id) . '.json';
        if (is_file($sf)) {
            @unlink($sf);
        }
        return true;
    }

    public function getAccount(string $id): ?array
    {
        foreach ($this->loadAll() as $a) {
            if (($a['id'] ?? '') === $id) {
                return $a;
            }
        }
        return null;
    }

    public function saveSession(string $id, array $data): bool
    {
        $this->ensureDirs();
        $json = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        return $json !== false && @file_put_contents($this->sessDir . '/' . basename($id) . '.json', $json, LOCK_EX) !== false;
    }

    public function loadSession(string $id): ?array
    {
        $p = $this->sessDir . '/' . basename($id) . '.json';
        if (!is_file($p)) {
            return null;
        }
        $j = json_decode((string)@file_get_contents($p), true);
        return is_array($j) ? $j : null;
    }

    public function clearSession(string $id): bool
    {
        $p = $this->sessDir . '/' . basename($id) . '.json';
        if (is_file($p)) {
            @unlink($p);
        }
        return true;
    }
}
