<?php
ini_set('display_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);

if (!function_exists('str_starts_with')) {
  function str_starts_with($haystack, $needle) {
    return strpos($haystack, $needle) === 0;
  }
}

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function jsonOut($data, int $code = 200): void {
  http_response_code($code);
  echo json_encode($data);
  exit;
}

set_exception_handler(function ($e) {
  jsonOut(['ok' => false, 'reason' => 'PHP Error: ' . $e->getMessage(), 'type' => 'exception'], 500);
});

register_shutdown_function(function () {
  $err = error_get_last();
  if ($err && in_array($err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
    if (!headers_sent()) header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['ok' => false, 'reason' => 'PHP Fatal: ' . $err['message'], 'file' => basename($err['file']), 'line' => $err['line']]);
  }
});

require __DIR__ . '/../app/Config.php';
require __DIR__ . '/../app/Database.php';
require __DIR__ . '/../app/TokenStore.php';
require __DIR__ . '/../app/WorkerClient.php';
require __DIR__ . '/../app/CustomGateway.php';
require __DIR__ . '/../app/CloudApi.php';

Config::load(__DIR__ . '/../.env');

$db = new Database(
  Config::get('DB_HOST', 'localhost'),
  Config::get('DB_NAME', 'famcloud_autobet'),
  Config::get('DB_USER', 'famcloud_autobet'),
  Config::get('DB_PASS', ''),
  Config::get('ACCESS_KEY', 'GOKU'),
  Config::get('LICENSE_KEY', 'AUTOXPRO11111')
);
$tokens = new TokenStore(__DIR__ . '/../data/tokens.json');
$workerUrl = Config::get('WORKER_URL', 'http://127.0.0.1:8090');
$worker = new WorkerClient($workerUrl);
$cloudApi = new CloudApi(__DIR__ . '/../data');

function bodyJson(): array {
  $raw = file_get_contents('php://input');
  $j = json_decode($raw ?: '{}', true);
  return is_array($j) ? $j : [];
}
function bearerToken(): string {
  if (!empty($_SERVER['HTTP_X_CPAB_TOKEN'])) return trim($_SERVER['HTTP_X_CPAB_TOKEN']);
  if (function_exists('getallheaders')) {
    foreach (getallheaders() as $k => $v) {
      if (strtolower($k) === 'x-cpab-token') return trim($v);
    }
  }
  return trim($_GET['token'] ?? '');
}

$method = strtoupper($_SERVER['REQUEST_METHOD']);
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);

/* ---------- HIDDEN SERVER-ONLY ADMIN ROUTE ---------- */
if ($path === '/goku_admin_2' || $path === '/goku_admin_2/') {
  require __DIR__ . '/../app/AdminPanel.php';
  AdminPanel::render($db, Config::get('ADMIN_KEY', Config::get('ACCESS_KEY', 'GOKU')), '/goku_admin_2');
}

/* ---------- AUTH ---------- */
if ($path === '/api/auth/verify' && $method === 'POST') {
  $b = bodyJson();
  $lic = $db->verifyKey($b['key'] ?? '');
  if (empty($lic['ok'])) jsonOut(['ok' => false, 'reason' => $lic['reason'] ?? 'Invalid key', 'license' => $lic], 401);
  $token = bin2hex(random_bytes(24));
  $tokens->set($token, ['key' => $lic['key'], 'expiredTime' => $lic['expiredTime'] ?? 0]);
  jsonOut(['ok' => true, 'token' => $token, 'license' => $lic]);
}
if ($path === '/api/auth/check' && $method === 'GET') {
  $tok = bearerToken();
  if (!$tokens->valid($tok)) jsonOut(['ok' => true, 'valid' => false, 'reason' => 'invalid token']);
  $tokInfo = $tokens->get($tok);
  $lic = $db->licenseStatus(false, $tokInfo['key'] ?? null);
  if (empty($lic['ok'])) {
    if (($lic['source'] ?? '') !== 'db-error') $tokens->remove($tok);
    jsonOut(['ok' => true, 'valid' => false, 'reason' => $lic['reason'] ?? 'License expired', 'license' => $lic]);
  }
  jsonOut(['ok' => true, 'valid' => true, 'license' => $lic]);
}
if ($path === '/api/license/status' && $method === 'GET') {
  $tok = bearerToken();
  $tokInfo = $tokens->valid($tok) ? $tokens->get($tok) : null;
  jsonOut(['ok' => true, 'license' => $db->licenseStatus(true, $tokInfo['key'] ?? null)]);
}
if ($path === '/api/license/sync' && $method === 'POST') {
  $tok = bearerToken();
  $tokInfo = $tokens->valid($tok) ? $tokens->get($tok) : null;
  $key = $tokInfo['key'] ?? null;
  $lic = $db->licenseStatus(true, $key);
  if (!empty($lic['ok']) && $key) {
    try { $db->touchLastSeen($key); } catch (Throwable $e) {}
  }
  jsonOut(['ok' => true, 'license' => $lic]);
}

/* ---------- TRACK ---------- */
if (str_starts_with($path, '/api/track/')) {
  $b = bodyJson();
  $ip = $_SERVER['HTTP_X_FORWARDED_FOR'] ?? $_SERVER['REMOTE_ADDR'] ?? '';
  $ip = trim(explode(',', $ip)[0]);
  try {
    if ($path === '/api/track/visit') {
      $vid = preg_replace('/[^a-zA-Z0-9_-]/', '', $b['visitId'] ?? '');
      if (!$vid) jsonOut(['ok' => false]);
      $b['ip'] = $ip;
      $b['startedAt'] = $b['startedAt'] ?? time() * 1000;
      $db->recordVisit($vid, $b);
      jsonOut(['ok' => true]);
    }
    if ($path === '/api/track/page') {
      $vid = preg_replace('/[^a-zA-Z0-9_-]/', '', $b['visitId'] ?? '');
      if (!$vid) jsonOut(['ok' => false]);
      $db->recordPage($vid, $b);
      jsonOut(['ok' => true]);
    }
    if ($path === '/api/track/clicks') {
      $vid = preg_replace('/[^a-zA-Z0-9_-]/', '', $b['visitId'] ?? '');
      if (!$vid) jsonOut(['ok' => false]);
      foreach (($b['clicks'] ?? []) as $c) {
        $db->recordClick($vid, is_array($c) ? $c : []);
      }
      jsonOut(['ok' => true]);
    }
    if ($path === '/api/track/heartbeat' || $path === '/api/track/end') {
      $vid = preg_replace('/[^a-zA-Z0-9_-]/', '', $b['visitId'] ?? '');
      if (!$vid) jsonOut(['ok' => false]);
      $db->updateVisitHeartbeat($vid, (int)($b['durationMs'] ?? 0), $path === '/api/track/end');
      jsonOut(['ok' => true]);
    }
  } catch (Throwable $e) {
    jsonOut(['ok' => false, 'reason' => $e->getMessage()]);
  }
  jsonOut(['ok' => false, 'reason' => 'unknown track endpoint']);
}

/* ---------- ALL OTHER /api/* -> PHP Worker ---------- */
if (str_starts_with($path, '/api/')) {
  $tok = bearerToken();
  $protected = [
    '/api/login',
    '/api/captcha/verify',
    '/api/captcha/refresh',
    '/api/platform/session',
    '/api/py/sync',
    '/api/start',
    '/api/balance',
    '/api/accounts/login',
    '/api/accounts/start',
    '/api/telegram/link',
    '/api/telegram/disconnect',
  ];
  if (in_array($path, $protected, true)) {
    if (!$tokens->valid($tok)) jsonOut(['ok' => false, 'needKey' => true, 'reason' => 'Access key required — please unlock again'], 401);
    $tokInfo = $tokens->get($tok);
    $lic = $db->licenseStatus(true, $tokInfo['key'] ?? null);
    if (empty($lic['ok'])) {
      if (($lic['source'] ?? '') !== 'db-error') $tokens->remove($tok);
      jsonOut(['ok' => false, 'needKey' => true, 'reason' => $lic['reason'] ?? 'License expired', 'license' => $lic], 403);
    }
  }
  $body = ($method === 'POST' || $method === 'PATCH' || $method === 'PUT') ? bodyJson() : null;
  $isLocalWorker = (bool)preg_match('/^https?:\/\/(127\.0\.0\.1|localhost)(:\d+)?(\/|$)/i', $workerUrl);
  if ($isLocalWorker) {
    if ($path === '/api/export' && $method === 'GET') {
      $cloudApi->exportResponse((string)($_GET['format'] ?? 'csv'));
    }
    $localResp = $cloudApi->handle($method, $path, $_GET, $body ?? []);
    if ($localResp !== null) {
      jsonOut($localResp);
    }
  }
  $resp = $worker->request($method, $path, $body, $tok);
  jsonOut($resp);
}

/* ---------- Static ---------- */
if ($path === '/' || $path === '/index.html') {
  header('Content-Type: text/html; charset=utf-8');
  readfile(__DIR__ . '/index.html');
  exit;
}
jsonOut(['ok' => false, 'reason' => 'Not found: ' . $path], 404);
