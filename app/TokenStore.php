<?php
class TokenStore {
  private string $file;
  public function __construct(string $file) {
    $this->file = $file;
    if (!file_exists($file)) {
      @mkdir(dirname($file), 0755, true);
      file_put_contents($file, '{}');
    }
  }
  private function read(): array {
    $raw = @file_get_contents($this->file);
    $j = json_decode($raw ?: '{}', true);
    return is_array($j) ? $j : [];
  }
  private function write(array $data): void {
    file_put_contents($this->file, json_encode($data, JSON_PRETTY_PRINT), LOCK_EX);
  }
  public function set(string $token, array $info): void {
    $d = $this->read();
    $d[$token] = array_merge($info, ['createdAt' => time()]);
    if (count($d) > 50) $d = array_slice($d, -50, null, true);
    $this->write($d);
  }
  public function get(string $token): ?array {
    return $this->read()[$token] ?? null;
  }
  public function valid(string $token): bool {
    if ($token === '') return false;
    return isset($this->read()[$token]);
  }
  public function remove(string $token): void {
    $d = $this->read();
    unset($d[$token]);
    $this->write($d);
  }
}
