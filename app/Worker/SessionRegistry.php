<?php

namespace App\Worker;

class SessionRegistry
{
    private array $sessions = [];
    private ?string $currentId = null;

    private function makeId(): string
    {
        $chars = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        $len = strlen($chars);
        $s = 'GK';
        for ($i = 0; $i < 4; $i++) {
            $s .= $chars[random_int(0, $len - 1)];
        }
        return $s;
    }

    public function create(): array
    {
        do {
            $id = $this->makeId();
        } while (isset($this->sessions[$id]));

        $migratedChatId = null;
        foreach ($this->sessions as &$s) {
            if (!empty($s['chatId'])) {
                $migratedChatId = $s['chatId'];
                $s['chatId'] = null;
            }
        }
        unset($s);

        $now = (int)round(microtime(true) * 1000);
        $session = [
            'id' => $id,
            'chatId' => $migratedChatId,
            'active' => false,
            'createdAt' => $now,
            'lastStartAt' => $now,
            'lastStopAt' => 0,
        ];
        $this->sessions[$id] = $session;
        $this->currentId = $id;
        return $session;
    }

    public function get(string $id): ?array
    {
        $key = strtoupper(trim($id));
        return $this->sessions[$key] ?? null;
    }

    public function getCurrent(): ?array
    {
        return $this->currentId !== null ? ($this->sessions[$this->currentId] ?? null) : null;
    }

    public function findByChat(?string $chatId): ?array
    {
        if (!$chatId) {
            return null;
        }
        $cid = (string)$chatId;
        foreach ($this->sessions as $s) {
            if ($s['chatId'] === $cid) {
                return $s;
            }
        }
        return null;
    }

    public function attach(string $id, string $chatId): array
    {
        $key = strtoupper(trim($id));
        if (!isset($this->sessions[$key])) {
            return ['ok' => false, 'reason' => 'Session not found or expired'];
        }
        $cid = (string)$chatId;
        if (!empty($this->sessions[$key]['chatId']) && $this->sessions[$key]['chatId'] !== $cid) {
            return ['ok' => false, 'reason' => 'Session already attached to another chat. Ask them to /detach first.'];
        }
        foreach ($this->sessions as $k => &$other) {
            if ($k !== $key && $other['chatId'] === $cid) {
                $other['chatId'] = null;
            }
        }
        unset($other);
        $this->sessions[$key]['chatId'] = $cid;
        return ['ok' => true, 'session' => $this->sessions[$key]];
    }

    public function detach(string $chatId): array
    {
        $cid = (string)$chatId;
        foreach ($this->sessions as $k => &$s) {
            if ($s['chatId'] === $cid) {
                $s['chatId'] = null;
                return ['ok' => true, 'session' => $s];
            }
        }
        unset($s);
        return ['ok' => false];
    }

    public function markActive(string $id): void
    {
        $key = strtoupper(trim($id));
        if (isset($this->sessions[$key])) {
            $this->sessions[$key]['active'] = true;
            $this->sessions[$key]['lastStartAt'] = (int)round(microtime(true) * 1000);
        }
    }

    public function markStopped(string $id): void
    {
        $key = strtoupper(trim($id));
        if (isset($this->sessions[$key])) {
            $this->sessions[$key]['active'] = false;
            $this->sessions[$key]['lastStopAt'] = (int)round(microtime(true) * 1000);
        }
    }
}
