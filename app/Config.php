<?php
class Config {
  private static array $env = [];
  public static function load(string $file): void {
    if (!file_exists($file)) return;
    foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
      $line = trim($line);
      if ($line === '' || $line[0] === '#') continue;
      $parts = explode('=', $line, 2);
      if (count($parts) < 2) continue;
      self::$env[trim($parts[0])] = trim($parts[1], " \t\n\r\0\x0B\"'");
    }
  }
  public static function get(string $k, $default = null) {
    if (isset(self::$env[$k])) return self::$env[$k];
    $v = getenv($k);
    return $v !== false && $v !== '' ? $v : $default;
  }
}
