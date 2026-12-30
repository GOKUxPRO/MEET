<?php

namespace App\Worker;

class Storage
{
    private string $dataDir;
    private string $sessionFile;
    private string $settingsFile;

    public function __construct(string $dataDir)
    {
        $this->dataDir = rtrim($dataDir, '/\\');
        $this->sessionFile = $this->dataDir . '/session.json';
        $this->settingsFile = $this->dataDir . '/settings.json';
    }

    public function getDataDir(): string
    {
        return $this->dataDir;
    }

    private function ensureDir(): void
    {
        if (!is_dir($this->dataDir)) {
            @mkdir($this->dataDir, 0755, true);
        }
    }

    private function readJson(string $file, mixed $fallback): mixed
    {
        if (!is_file($file)) {
            return $fallback;
        }
        $raw = @file_get_contents($file);
        if ($raw === false || trim($raw) === '') {
            return $fallback;
        }
        $decoded = json_decode($raw, true);
        return json_last_error() === JSON_ERROR_NONE ? $decoded : $fallback;
    }

    private function writeJson(string $file, mixed $data): bool
    {
        $this->ensureDir();
        $tmp = $file . '.tmp';
        $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json === false) {
            return false;
        }
        if (@file_put_contents($tmp, $json, LOCK_EX) === false) {
            return false;
        }
        return @rename($tmp, $file);
    }

    public function loadSession(): ?array
    {
        $data = $this->readJson($this->sessionFile, null);
        return is_array($data) ? $data : null;
    }

    public function saveSession(array $session): bool
    {
        return $this->writeJson($this->sessionFile, $session);
    }

    public function clearSession(): void
    {
        if (is_file($this->sessionFile)) {
            @unlink($this->sessionFile);
        }
    }

    public function loadSettings(): array
    {
        $data = $this->readJson($this->settingsFile, []);
        return is_array($data) ? $data : [];
    }

    public function saveSettings(array $settings): bool
    {
        return $this->writeJson($this->settingsFile, $settings);
    }
}
