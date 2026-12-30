<?php

namespace App\Worker;

class Logger
{
    private const MAX = 600;
    private array $buf = [];
    private array $entries = [];

    private function formatArg(mixed $a): string
    {
        if (is_string($a)) {
            return $a;
        }
        $json = json_encode($a, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        return $json !== false ? $json : print_r($a, true);
    }

    private function push(string $level, array $args): void
    {
        $dt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $iso = $dt->format('Y-m-d\TH:i:s.') . substr($dt->format('u'), 0, 3) . 'Z';
        $cleanLevel = trim($level);
        $parts = array_map(fn($a) => $this->formatArg($a), $args);
        $msg = implode(' ', $parts);
        $line = "[{$iso}] {$level} {$msg}";

        $this->buf[] = $line;
        $this->entries[] = [
            'ts' => $iso,
            'level' => $cleanLevel,
            'msg' => $msg,
            'line' => $line,
        ];
        if (count($this->buf) > self::MAX) {
            array_shift($this->buf);
        }
        if (count($this->entries) > self::MAX) {
            array_shift($this->entries);
        }

        $stream = ($cleanLevel === 'ERROR' || $cleanLevel === 'WARN') ? STDERR : STDOUT;
        @fwrite($stream, $line . "\n");
    }

    public function info(mixed ...$args): void
    {
        $this->push('INFO ', $args);
    }

    public function warn(mixed ...$args): void
    {
        $this->push('WARN ', $args);
    }

    public function error(mixed ...$args): void
    {
        $this->push('ERROR', $args);
    }

    public function getRecent(int $n = 100): array
    {
        return array_slice($this->buf, -$n);
    }

    public function getEntries(int $n = 150, string $level = '', string $q = ''): array
    {
        $list = $this->entries;
        if ($level !== '' && strtoupper($level) !== 'ALL') {
            $lv = strtoupper($level);
            $list = array_values(array_filter($list, fn($e) => $e['level'] === $lv));
        }
        if ($q !== '') {
            $needle = strtolower($q);
            $list = array_values(array_filter(
                $list,
                fn($e) => str_contains(strtolower($e['msg']), $needle) || str_contains(strtolower($e['level']), $needle)
            ));
        }
        return array_slice($list, -$n);
    }

    public function clear(): void
    {
        $this->buf = [];
        $this->entries = [];
    }
}
