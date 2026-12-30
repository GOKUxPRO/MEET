<?php
class Database {
  private PDO $pdo;
  private string $licenseKey;
  private string $accessKey;

  public function __construct(
    string $host,
    string $dbName,
    string $user,
    string $pass,
    string $accessKey = 'GOKU',
    string $licenseKey = 'AUTOXPRO11111'
  ) {
    $this->accessKey = strtoupper(trim($accessKey));
    $this->licenseKey = strtoupper(trim($licenseKey));
    $dsn = "mysql:host={$host};dbname={$dbName};charset=utf8mb4";
    $this->pdo = new PDO($dsn, $user, $pass, [
      PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
      PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
      PDO::ATTR_TIMEOUT => 5,
    ]);
    $this->ensureSchema();
  }

  private function ensureSchema(): void {
    $this->pdo->exec("
      CREATE TABLE IF NOT EXISTS licenses (
        license_key VARCHAR(64) PRIMARY KEY,
        active TINYINT(1) NOT NULL DEFAULT 1,
        enabled TINYINT(1) NOT NULL DEFAULT 1,
        active_time BIGINT NOT NULL DEFAULT 0,
        expired_time BIGINT NOT NULL DEFAULT 0,
        last_seen BIGINT NOT NULL DEFAULT 0,
        updated_at BIGINT NOT NULL DEFAULT 0
      ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
    $this->pdo->exec("
      CREATE TABLE IF NOT EXISTS analytics_visits (
        visit_id VARCHAR(64) PRIMARY KEY,
        ip VARCHAR(64) NOT NULL DEFAULT '',
        started_at BIGINT NOT NULL DEFAULT 0,
        last_seen_at BIGINT NOT NULL DEFAULT 0,
        ended_at BIGINT NOT NULL DEFAULT 0,
        duration_ms INT NOT NULL DEFAULT 0,
        payload_json LONGTEXT
      ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
    $this->pdo->exec("
      CREATE TABLE IF NOT EXISTS analytics_events (
        id BIGINT AUTO_INCREMENT PRIMARY KEY,
        visit_id VARCHAR(64) NOT NULL,
        event_type VARCHAR(16) NOT NULL,
        page VARCHAR(128) NOT NULL DEFAULT '',
        url TEXT,
        text_val VARCHAR(128) NOT NULL DEFAULT '',
        elem_id VARCHAR(64) NOT NULL DEFAULT '',
        elem_cls VARCHAR(128) NOT NULL DEFAULT '',
        tag VARCHAR(32) DEFAULT '',
        at BIGINT NOT NULL DEFAULT 0,
        INDEX idx_visit (visit_id)
      ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
  }

  public function licenseStatus(bool $force = false, ?string $specificKey = null): array {
    $targetKey = $specificKey !== null && $specificKey !== '' ? strtoupper(trim($specificKey)) : $this->licenseKey;
    try {
      $stmt = $this->pdo->prepare('SELECT * FROM licenses WHERE license_key = ? LIMIT 1');
      $stmt->execute([$targetKey]);
      $row = $stmt->fetch();
    } catch (Throwable $e) {
      return ['ok' => false, 'exists' => false, 'expired' => false, 'reason' => $e->getMessage(), 'source' => 'db-error'];
    }
    if (!$row) {
      return ['ok' => false, 'exists' => false, 'expired' => false, 'reason' => 'Access key does not exist', 'source' => 'mysql'];
    }
    $now = time() * 1000;
    $activeTime = (int)($row['active_time'] ?? 0);
    $expiredTime = (int)($row['expired_time'] ?? 0);
    $active = ((int)($row['active'] ?? 1) === 1) && ((int)($row['enabled'] ?? 1) === 1);
    $expired = $expiredTime > 0 && $now > $expiredTime;
    $notStarted = $activeTime > 0 && $now < $activeTime;
    $remaining = $expiredTime > 0 ? max(0, $expiredTime - $now) : 0;

    $reason = '';
    if (!$active) {
      $reason = 'License key is disabled';
    } elseif ($notStarted) {
      $reason = 'License key is not active yet';
    } elseif ($expired) {
      $reason = 'License key has expired';
    }

    return [
      'ok' => $active && !$expired && !$notStarted,
      'exists' => true,
      'key' => $targetKey,
      'active' => $active,
      'expired' => (bool)$expired,
      'notStarted' => (bool)$notStarted,
      'activeTime' => $activeTime,
      'expiredTime' => $expiredTime,
      'remainingMs' => $remaining,
      'remainingDays' => $expiredTime > 0 ? round($remaining / 86400000, 2) : null,
      'source' => 'mysql',
      'reason' => $reason,
    ];
  }

  public function verifyKey(string $key): array {
    $k = strtoupper(trim($key));
    if ($k === '') {
      return ['ok' => false, 'exists' => false, 'reason' => 'Please enter an access key', 'source' => 'mysql'];
    }
    $st = $this->licenseStatus(true, $k);
    if (empty($st['ok'])) {
      $st['ok'] = false;
      return $st;
    }
    $this->touchLastSeen($k);
    $st['ok'] = true;
    return $st;
  }

  public function touchLastSeen(?string $specificKey = null): void {
    $now = time() * 1000;
    $targetKey = $specificKey !== null && $specificKey !== '' ? strtoupper(trim($specificKey)) : $this->licenseKey;
    $stmt = $this->pdo->prepare('UPDATE licenses SET last_seen = ?, updated_at = ? WHERE license_key = ?');
    $stmt->execute([$now, $now, $targetKey]);
  }

  public function listLicenses(): array {
    $stmt = $this->pdo->query('SELECT * FROM licenses ORDER BY updated_at DESC');
    return $stmt ? $stmt->fetchAll() : [];
  }

  public function upsertLicense(string $key, int $expiredTimeMs, bool $active = true): void {
    $k = strtoupper(trim($key));
    $now = time() * 1000;
    $act = $active ? 1 : 0;
    $stmt = $this->pdo->prepare("
      INSERT INTO licenses (license_key, active, enabled, active_time, expired_time, last_seen, updated_at)
      VALUES (?, ?, ?, ?, ?, 0, ?)
      ON DUPLICATE KEY UPDATE active = VALUES(active), enabled = VALUES(enabled), expired_time = VALUES(expired_time), updated_at = VALUES(updated_at)
    ");
    $stmt->execute([$k, $act, $act, $now, $expiredTimeMs, $now]);
  }

  public function setLicenseActive(string $key, bool $active): void {
    $k = strtoupper(trim($key));
    $act = $active ? 1 : 0;
    $stmt = $this->pdo->prepare('UPDATE licenses SET active = ?, enabled = ?, updated_at = ? WHERE license_key = ?');
    $stmt->execute([$act, $act, time() * 1000, $k]);
  }

  public function deleteLicense(string $key): void {
    $stmt = $this->pdo->prepare('DELETE FROM licenses WHERE license_key = ?');
    $stmt->execute([strtoupper(trim($key))]);
  }

  public function listVisits(int $limit = 40): array {
    $lim = max(1, min(200, $limit));
    $stmt = $this->pdo->query("SELECT visit_id, ip, started_at, last_seen_at, ended_at, duration_ms FROM analytics_visits ORDER BY last_seen_at DESC LIMIT {$lim}");
    return $stmt ? $stmt->fetchAll() : [];
  }

  public function analyticsSummary(): array {
    $totalVisits = (int)$this->pdo->query('SELECT COUNT(*) FROM analytics_visits')->fetchColumn();
    $cutoff = (time() * 1000) - 300000;
    $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM analytics_visits WHERE last_seen_at >= ?');
    $stmt->execute([$cutoff]);
    $activeVisits = (int)$stmt->fetchColumn();
    $totalEvents = (int)$this->pdo->query('SELECT COUNT(*) FROM analytics_events')->fetchColumn();
    return ['totalVisits' => $totalVisits, 'activeVisits' => $activeVisits, 'totalEvents' => $totalEvents];
  }

  public function recordVisit(string $visitId, array $data): void {
    $now = time() * 1000;
    $startedAt = (int)($data['startedAt'] ?? $now);
    $ip = (string)($data['ip'] ?? '');
    $json = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}';
    $stmt = $this->pdo->prepare("
      INSERT INTO analytics_visits (visit_id, ip, started_at, last_seen_at, duration_ms, payload_json)
      VALUES (?, ?, ?, ?, 0, ?)
      ON DUPLICATE KEY UPDATE ip = VALUES(ip), last_seen_at = VALUES(last_seen_at), payload_json = VALUES(payload_json)
    ");
    $stmt->execute([$visitId, $ip, $startedAt, $now, $json]);
  }

  public function recordPage(string $visitId, array $data): void {
    $now = time() * 1000;
    $stmt = $this->pdo->prepare('INSERT INTO analytics_events (visit_id, event_type, page, url, at) VALUES (?, ?, ?, ?, ?)');
    $stmt->execute([
      $visitId,
      'page',
      substr((string)($data['page'] ?? ''), 0, 128),
      (string)($data['url'] ?? ''),
      (int)($data['at'] ?? $now),
    ]);
  }

  public function recordClick(string $visitId, array $c): void {
    $now = time() * 1000;
    $stmt = $this->pdo->prepare(
      'INSERT INTO analytics_events (visit_id, event_type, page, text_val, elem_id, elem_cls, tag, at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $stmt->execute([
      $visitId,
      'click',
      substr((string)($c['page'] ?? ''), 0, 128),
      substr((string)($c['text'] ?? ''), 0, 80),
      substr((string)($c['id'] ?? ''), 0, 60),
      substr((string)($c['cls'] ?? ''), 0, 100),
      substr((string)($c['tag'] ?? ''), 0, 32),
      (int)($c['at'] ?? $now),
    ]);
  }

  public function updateVisitHeartbeat(string $visitId, int $durationMs, bool $ended = false): void {
    $now = time() * 1000;
    if ($ended) {
      $stmt = $this->pdo->prepare('UPDATE analytics_visits SET last_seen_at = ?, ended_at = ?, duration_ms = ? WHERE visit_id = ?');
      $stmt->execute([$now, $now, $durationMs, $visitId]);
    } else {
      $stmt = $this->pdo->prepare('UPDATE analytics_visits SET last_seen_at = ?, duration_ms = ? WHERE visit_id = ?');
      $stmt->execute([$now, $durationMs, $visitId]);
    }
  }
}
