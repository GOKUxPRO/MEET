<?php
/**
 * Pure-HTTP Custom Platform Gateway (PHP 7.4+ compatible, zero Chromium required).
 * Supports custom URL API discovery, human-completed slider verification,
 * live wallet lookup, and WinGo betting.
 */
class CustomGateway {
  public static function isPublicIp(string $ip): bool {
    if ($ip === '' || !filter_var($ip, FILTER_VALIDATE_IP)) return false;
    return filter_var($ip, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
  }

  public static function validatePublicHttpUrl(string $raw): ?string {
    $trimmed = trim($raw);
    if ($trimmed === '') return null;
    if (!preg_match('#^https?://#i', $trimmed)) {
      $trimmed = 'https://' . $trimmed;
    }
    $parts = @parse_url($trimmed);
    if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) return null;
    $scheme = strtolower((string)$parts['scheme']);
    if ($scheme !== 'http' && $scheme !== 'https') return null;
    $host = strtolower((string)$parts['host']);
    if ($host === '' || $host === 'localhost' || substr($host, -6) === '.local' || substr($host, -9) === '.internal') {
      return null;
    }
    if (filter_var($host, FILTER_VALIDATE_IP)) {
      if (!self::isPublicIp($host)) return null;
    }
    $port = !empty($parts['port']) ? (':' . (int)$parts['port']) : '';
    $path = (string)($parts['path'] ?? '/');
    $query = !empty($parts['query']) ? ('?' . (string)$parts['query']) : '';
    return "{$scheme}://{$host}{$port}{$path}{$query}";
  }

  public static function extractOrigin(string $url): string {
    $p = @parse_url($url);
    if (!is_array($p) || empty($p['scheme']) || empty($p['host'])) return '';
    $port = !empty($p['port']) ? (':' . (int)$p['port']) : '';
    return strtolower((string)$p['scheme']) . '://' . strtolower((string)$p['host']) . $port;
  }

  public static function httpRequest(string $method, string $url, array $headers = [], ?string $body = null, int $timeout = 8): array {
    $hdrLines = [];
    foreach ($headers as $k => $v) $hdrLines[] = "{$k}: {$v}";
    $ch = curl_init($url);
    curl_setopt_array($ch, [
      CURLOPT_RETURNTRANSFER => true,
      CURLOPT_FOLLOWLOCATION => true,
      CURLOPT_MAXREDIRS      => 3,
      CURLOPT_TIMEOUT        => $timeout,
      CURLOPT_CONNECTTIMEOUT => min(4, $timeout),
      CURLOPT_CUSTOMREQUEST  => strtoupper($method),
      CURLOPT_HTTPHEADER     => $hdrLines,
      CURLOPT_SSL_VERIFYPEER => true,
    ]);
    if ($body !== null && strtoupper($method) !== 'GET') {
      curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    }
    $raw = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    return [
      'ok'     => ($raw !== false && $status >= 200 && $status < 300),
      'status' => $status,
      'body'   => is_string($raw) ? $raw : '',
      'error'  => $err,
    ];
  }

  public static function randomHex32(): string {
    $tpl = 'xxxxxxxxxxxx4xxxyxxxxxxxxxxxxxxx';
    $out = '';
    for ($i = 0, $n = strlen($tpl); $i < $n; $i++) {
      $t = random_int(0, 15);
      $v = ($tpl[$i] === 'x') ? $t : (($t & 3) | 8);
      $out .= dechex($v);
    }
    return $out;
  }

  public static function signPayload(array $data): array {
    $payload = $data;
    unset($payload['signature'], $payload['timestamp']);
    $payload['language'] = 0;
    $payload['random'] = self::randomHex32();
    $ignored = ['signature' => true, 'track' => true, 'xosoBettingData' => true];
    $canonical = [];
    $keys = array_keys($payload);
    sort($keys, SORT_STRING);
    foreach ($keys as $k) {
      if (isset($ignored[$k])) continue;
      $v = $payload[$k];
      if ($v !== null && $v !== '') $canonical[$k] = ($v === 0) ? 0 : $v;
    }
    $rawJson = empty($canonical) ? '{}' : json_encode($canonical, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    $payload['signature'] = strtoupper(substr(md5((string)$rawJson), 0, 32));
    $payload['timestamp'] = time();
    return $payload;
  }

  public static function formatAuthHeader(?string $tokenHeader, string $token): string {
    $prefix = ($tokenHeader !== null && $tokenHeader !== '') ? $tokenHeader : 'Bearer ';
    if (substr($prefix, -1) !== ' ' && preg_match('/^(bearer|token|jwt)$/i', $prefix)) {
      $prefix .= ' ';
    }
    return $prefix . $token;
  }

  public static function callWebapi(string $apiBaseUrl, string $siteOrigin, string $endpoint, array $body = [], string $tokenHeader = 'Bearer ', string $token = ''): array {
    $signed = self::signPayload($body);
    $url = rtrim($apiBaseUrl, '/') . '/api/webapi' . $endpoint;
    $headers = [
      'Content-Type' => 'application/json;charset=UTF-8',
      'Accept'       => 'application/json, text/plain, */*',
      'Origin'       => $siteOrigin,
      'Referer'      => $siteOrigin . '/',
      'Ar-Origin'    => $siteOrigin,
      'X-App-Type'   => 'H5',
      'User-Agent'   => 'Mozilla/5.0 (Linux; Android 13) AppleWebKit/537.36 Chrome/124.0.0.0 Mobile Safari/537.36',
    ];
    if ($token !== '') {
      $headers['Authorization'] = self::formatAuthHeader($tokenHeader, $token);
    }
    $bodyJson = json_encode($signed, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    $resp = self::httpRequest('POST', $url, $headers, is_string($bodyJson) ? $bodyJson : '{}', 9);
    $parsed = ($resp['body'] !== '') ? json_decode($resp['body'], true) : null;
    if (is_array($parsed)) {
      $code = isset($parsed['code']) ? (int)$parsed['code'] : ($resp['status'] ?: -1);
      return [
        'ok'     => ($code === 0),
        'isJson' => true,
        'code'   => $code,
        'msg'    => (string)($parsed['msg'] ?? ($code === 0 ? 'Succeed' : 'Failed')),
        'data'   => $parsed['data'] ?? null,
      ];
    }
    return ['ok' => false, 'isJson' => false, 'code' => $resp['status'] ?: -1, 'msg' => $resp['error'] ?: ('HTTP ' . $resp['status']), 'data' => null];
  }

  private static function extractApiUrlFromText(string $text): ?string {
    $patterns = [
      '/"VITE_API_URL"\s*:\s*"(https?:\/\/[^"]+)"/i',
      '/\bVITE_API_URL\s*[:=]\s*["\'](https?:\/\/[^"\']+)["\']/i',
      '/\bVITE_BASE_API\s*[:=]\s*["\'](https?:\/\/[^"\']+)["\']/i',
      '/\bVITE_APP_API\s*[:=]\s*["\'](https?:\/\/[^"\']+)["\']/i',
      '/\b(?:apiBaseUrl|apiUrl|API_URL|baseURL|baseUrl)\s*[:=]\s*["\'](https?:\/\/[^"\']+)["\']/i',
      '/(https?:\/\/api\.[a-z0-9.-]+\.[a-z]{2,})/i',
    ];
    foreach ($patterns as $pat) {
      if (preg_match_all($pat, $text, $ms)) {
        foreach (($ms[1] ?? []) as $cand) {
          if (stripos($cand, 'cloudflare') !== false || stripos($cand, 'google') !== false) continue;
          $safe = self::validatePublicHttpUrl($cand);
          if ($safe !== null) return self::extractOrigin($safe);
        }
      }
    }
    return null;
  }

  private static function probeWebapiOrigin(string $candidateOrigin, string $siteOrigin): bool {
    foreach (['/GetHomeSettings', '/Captcha'] as $ep) {
      $res = self::callWebapi($candidateOrigin, $siteOrigin, $ep, []);
      if (!empty($res['ok']) || (!empty($res['isJson']) && isset($res['code']) && (int)$res['code'] >= 0)) {
        return true;
      }
    }
    return false;
  }

  public static function discoverCustomPlatformApi(string $siteUrl): ?array {
    $validated = self::validatePublicHttpUrl($siteUrl);
    if ($validated === null) return null;
    $siteOrigin = self::extractOrigin($validated);
    $browserHeaders = [
      'User-Agent'      => 'Mozilla/5.0 (Linux; Android 13) AppleWebKit/537.36 Chrome/124.0.0.0 Mobile Safari/537.36',
      'Accept'          => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
      'Accept-Language' => 'en-US,en;q=0.9',
    ];
    $res = self::httpRequest('GET', $validated, $browserHeaders, null, 12);
    $html = (string)($res['body'] ?? '');

    if ($html !== '') {
      $found = self::extractApiUrlFromText($html);
      if ($found !== null && self::probeWebapiOrigin($found, $siteOrigin)) {
        return ['siteOrigin' => $siteOrigin, 'apiBaseUrl' => $found];
      }
      if (preg_match_all('/<script[^>]+src=["\']([^"\']+\.js(?:\?[^"\']*)?)["\']/i', $html, $sm)) {
        $scripts = array_values(array_filter($sm[1] ?? [], function ($s) {
          return stripos($s, 'cloudflareinsights') === false && stripos($s, 'gtag') === false;
        }));
        usort($scripts, function ($a, $b) {
          $pa = preg_match('/config|env|app|index|main/i', $a) ? 0 : 1;
          $pb = preg_match('/config|env|app|index|main/i', $b) ? 0 : 1;
          return $pa <=> $pb;
        });
        foreach (array_slice($scripts, 0, 5) as $src) {
          if (stripos($src, 'http') === 0) $jsUrl = $src;
          elseif (strpos($src, '//') === 0) $jsUrl = 'https:' . $src;
          else $jsUrl = rtrim($siteOrigin, '/') . '/' . ltrim($src, '/');
          $safeJs = self::validatePublicHttpUrl($jsUrl);
          if ($safeJs === null) continue;
          $jsRes = self::httpRequest('GET', $safeJs, $browserHeaders, null, 8);
          if (!empty($jsRes['body'])) {
            $foundInJs = self::extractApiUrlFromText((string)$jsRes['body']);
            if ($foundInJs !== null && self::probeWebapiOrigin($foundInJs, $siteOrigin)) {
              return ['siteOrigin' => $siteOrigin, 'apiBaseUrl' => $foundInJs];
            }
          }
        }
      }
      if ($found !== null) return ['siteOrigin' => $siteOrigin, 'apiBaseUrl' => $found];
    }

    $host = strtolower((string)(@parse_url($siteOrigin, PHP_URL_HOST) ?: ''));
    $scheme = strtolower((string)(@parse_url($siteOrigin, PHP_URL_SCHEME) ?: 'https'));
    $rootHost = preg_replace('/^(www|m|h5|web|app)\./i', '', $host);
    $cands = [];
    if ($rootHost !== '') {
      $cands[] = "{$scheme}://api.{$rootHost}";
      $cands[] = "{$scheme}://apiv2.{$rootHost}";
      $cands[] = "{$scheme}://webapi.{$rootHost}";
    }
    $cands[] = $siteOrigin;
    foreach (array_values(array_unique($cands)) as $cand) {
      if (self::probeWebapiOrigin($cand, $siteOrigin)) {
        return ['siteOrigin' => $siteOrigin, 'apiBaseUrl' => $cand];
      }
    }
    return ['siteOrigin' => $siteOrigin, 'apiBaseUrl' => $siteOrigin];
  }

  public static function fetchCaptchaChallenge(string $apiBaseUrl, string $siteOrigin): array {
    $res = self::callWebapi($apiBaseUrl, $siteOrigin, '/Captcha', []);
    $d = is_array($res['data'] ?? null) ? $res['data'] : [];
    if (!empty($res['ok']) && !empty($d['captchaId']) && !empty($d['backgroundImage']) && !empty($d['sliderImage'])) {
      return [
        'ok'              => true,
        'captchaId'       => (string)$d['captchaId'],
        'backgroundImage' => (string)$d['backgroundImage'],
        'sliderImage'     => (string)$d['sliderImage'],
      ];
    }
    return ['ok' => false, 'error' => 'Captcha unavailable (' . (string)($res['msg'] ?? 'Error') . ')'];
  }

  public static function submitHumanLogin(string $apiBaseUrl, string $siteOrigin, string $username, string $password, string $captchaId, $humanTrack, string $deviceId): array {
    $loginType = (strpos($username, '@') !== false) ? 'email' : 'mobile';
    $loginRes = self::callWebapi($apiBaseUrl, $siteOrigin, '/Login', [
      'username'  => $username,
      'captchaId' => $captchaId,
      'track'     => $humanTrack,
      'pwd'       => $password,
      'phonetype' => -1,
      'logintype' => $loginType,
      'packId'    => '',
      'deviceId'  => $deviceId,
    ]);
    $d = is_array($loginRes['data'] ?? null) ? $loginRes['data'] : [];
    if (!empty($loginRes['ok']) && !empty($d['token'])) {
      return [
        'ok'           => true,
        'token'        => (string)$d['token'],
        'tokenHeader'  => (string)($d['tokenHeader'] ?? 'Bearer '),
        'refreshToken' => (string)($d['refreshToken'] ?? ''),
      ];
    }
    $msg = (string)($loginRes['msg'] ?? 'Login failed');
    $msgL = strtolower($msg);
    $isCap = ((int)($loginRes['code'] ?? 0) === 30) || strpos($msgL, 'captcha') !== false || strpos($msgL, 'verif') !== false || strpos($msgL, 'slide') !== false;
    return ['ok' => false, 'needsCaptcha' => $isCap, 'code' => (int)($loginRes['code'] ?? -1), 'error' => $msg];
  }

  public static function normalizeMobile(string $raw): string {
    $trimmed = trim($raw);
    if (strpos($trimmed, '@') !== false) return $trimmed;
    $s = preg_replace('/[^\d]/', '', $trimmed);
    if (strlen($s) === 10) return '91' . $s;
    if (strlen($s) === 11 && strpos($s, '0') === 0) return '91' . substr($s, 1);
    return $s !== '' ? $s : $trimmed;
  }

  public static function fetchBalance(array $auth): ?float {
    $api = (string)($auth['apiBaseUrl'] ?? '');
    $origin = (string)($auth['siteOrigin'] ?? '');
    $tok = (string)($auth['token'] ?? '');
    $hdr = (string)($auth['tokenHeader'] ?? 'Bearer ');
    if ($api === '' || $tok === '') return null;
    $res = self::callWebapi($api, $origin, '/GetBalance', [], $hdr, $tok);
    $d = is_array($res['data'] ?? null) ? $res['data'] : [];
    foreach (['amount', 'balance', 'totalMoney', 'money', 'mainWallet', 'availableBalance'] as $k) {
      if (isset($d[$k]) && is_numeric($d[$k])) return round((float)$d[$k], 2);
    }
    return null;
  }
}
