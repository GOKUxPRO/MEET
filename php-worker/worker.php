<?php
declare(ticks=1);

error_reporting(E_ALL);
ini_set('display_errors', '0');

$rootDir = dirname(__DIR__);
require_once $rootDir . '/app/Worker/autoload.php';

use App\Worker\Accounts;
use App\Worker\Bot;
use App\Worker\Browser;
use App\Worker\CaptchaBox;
use App\Worker\Logger;
use App\Worker\Login;
use App\Worker\MultiBot;
use App\Worker\Rules;
use App\Worker\SessionRegistry;
use App\Worker\Storage;
use App\Worker\Strategy;
use App\Worker\Telegram;
use App\Worker\TelegramBot;
use App\Worker\TelegramLinks;
use App\Worker\WinGo;
use App\Worker\WorkerConfig;

$cfg = WorkerConfig::get($rootDir);
$port = (int)($cfg['port'] ?? 8090);
$startedAt = time();

$log = new Logger();
$storage = new Storage((string)$cfg['dataDir']);
$links = new TelegramLinks($rootDir);
$tg = new Telegram($cfg, $log, $links);
$sessions = new SessionRegistry();
$browser = new Browser($cfg, $log);
$loginSvc = new Login($log);
$bot = new Bot($cfg, $log, $storage, $browser, $tg, $sessions);
$tgBot = new TelegramBot($cfg, $log, $tg, $links, $bot, $browser, $storage);
$accounts = new Accounts((string)$cfg['dataDir']);
$multiBot = new MultiBot($cfg, $accounts, $log);

$activeTokens = [];
$historyCache = [];
$capBoxCache = null;
$capBoxCacheAt = 0.0;
$capPos = null;
$widgetCache = null;
$dragActive = false;
$capSyncActive = false;
$loginActive = false;
$shouldShutdown = false;
$shutdownAt = 0.0;

/** @var array{sock:resource,ctx:array,page:\App\Worker\Cdp\CdpPage}|null $pendingLogin */
$pendingLogin = null;

function safeEqualKey(string $input, string $expected): bool
{
    $a = strtoupper(trim($input));
    $b = strtoupper(trim($expected));
    if ($a === '' || strlen($a) !== strlen($b)) {
        return false;
    }
    return hash_equals($b, $a);
}

function csvCell(mixed $v): string
{
    $s = (string)($v ?? '');
    if (preg_match('/^[=+\-@\t\r]/', $s)) {
        $s = "'" . $s;
    }
    if (preg_match('/[",\n\r]/', $s)) {
        $s = '"' . str_replace('"', '""', $s) . '"';
    }
    return $s;
}

function sendHttpResponse($sock, int $status, string $body, string $contentType = 'application/json; charset=utf-8', array $extraHeaders = []): void
{
    if (!is_resource($sock)) {
        return;
    }
    $phrases = [
        200 => 'OK',
        400 => 'Bad Request',
        401 => 'Unauthorized',
        404 => 'Not Found',
        500 => 'Internal Server Error',
    ];
    $phrase = $phrases[$status] ?? 'OK';
    $headers = [
        "HTTP/1.1 {$status} {$phrase}",
        "Content-Type: {$contentType}",
        'Content-Length: ' . strlen($body),
        'Cache-Control: no-store',
        'Connection: close',
    ];
    foreach ($extraHeaders as $h) {
        $headers[] = $h;
    }
    $raw = implode("\r\n", $headers) . "\r\n\r\n" . $body;
    $len = strlen($raw);
    $written = 0;
    while ($written < $len) {
        $n = @fwrite($sock, substr($raw, $written));
        if ($n === false || $n === 0) {
            break;
        }
        $written += $n;
    }
    @fclose($sock);
}

function sendJson($sock, mixed $data, int $status = 200): void
{
    $json = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    sendHttpResponse($sock, $status, $json !== false ? $json : '{"ok":false}');
}

function getCachedHistory(string $gameCode, Browser $browser, Logger $log, array &$historyCache): array
{
    $gc = isset(WinGo::HISTORY_URLS[$gameCode]) ? $gameCode : 'WinGo_30S';
    $now = microtime(true);
    if (isset($historyCache[$gc]) && ($now - $historyCache[$gc]['at']) < 2.5) {
        return $historyCache[$gc]['data'];
    }
    $page = $browser->getExistingPage();
    $list = WinGo::fetchHistory($gc, $page, $log);
    $data = [
        'gameCode' => $gc,
        'draws' => array_slice($list, 0, 50),
        'trend' => Strategy::computeTrendStats($list),
        'localPrediction' => Rules::predictByRules($list, ['minConfidence' => 0, 'maxHistory' => 200]),
        'timeLeft' => Bot::estimatedTimeLeft($gc),
        'fetchedAt' => (int)round($now * 1000),
    ];
    if ($list) {
        $historyCache[$gc] = ['at' => $now, 'data' => $data];
    }
    return $data;
}

function getFreshCapBox($page, bool $force, ?array &$capBoxCache, float &$capBoxCacheAt): ?array
{
    if ($page === null || $page->isClosed()) {
        return null;
    }
    $now = microtime(true);
    if (!$force && $capBoxCache !== null) {
        $ttl = !empty($capBoxCache['box']) ? 2.5 : 1.2;
        if (($now - $capBoxCacheAt) < $ttl) {
            return $capBoxCache['box'];
        }
    }
    $box = CaptchaBox::findBox($page);
    $capBoxCache = ['box' => $box];
    $capBoxCacheAt = microtime(true);
    return $box;
}

function dragDown($page, float $x, float $y): void
{
    if ($page->hasTouch()) {
        $page->touchStart($x, $y);
    } else {
        $page->mouseMove($x, $y);
        $page->mouseDown($x, $y);
    }
}

function dragMove($page, float $x, float $y): void
{
    if ($page->hasTouch()) {
        $page->touchMove($x, $y);
    } else {
        $page->mouseMove($x, $y);
    }
}

function dragUp($page, ?array $pos): void
{
    if ($page->hasTouch()) {
        $page->touchEnd();
    } else {
        $page->mouseUp((float)($pos['x'] ?? 0), (float)($pos['y'] ?? 0));
    }
}

function parseHttpRequest(string $raw): ?array
{
    $sep = strpos($raw, "\r\n\r\n");
    if ($sep === false) {
        return null;
    }
    $headerText = substr($raw, 0, $sep);
    $body = substr($raw, $sep + 4);
    $lines = explode("\r\n", $headerText);
    $reqLine = array_shift($lines) ?: '';
    if (!preg_match('/^([A-Z]+)\s+(\S+)\s+HTTP\/1\.[01]$/', $reqLine, $m)) {
        return null;
    }
    $headers = [];
    foreach ($lines as $line) {
        $colon = strpos($line, ':');
        if ($colon !== false) {
            $headers[strtolower(trim(substr($line, 0, $colon)))] = trim(substr($line, $colon + 1));
        }
    }
    $contentLength = (int)($headers['content-length'] ?? 0);
    if ($contentLength > 0 && strlen($body) < $contentLength) {
        return null; // Wait for more bytes
    }
    if ($contentLength > 0) {
        $body = substr($body, 0, $contentLength);
    }

    $target = $m[2];
    $path = parse_url($target, PHP_URL_PATH) ?: '/';
    $queryStr = parse_url($target, PHP_URL_QUERY) ?: '';
    $query = [];
    parse_str($queryStr, $query);

    $json = json_decode($body !== '' ? $body : '{}', true);
    return [
        'method' => $m[1],
        'path' => $path,
        'query' => $query,
        'headers' => $headers,
        'body' => is_array($json) ? $json : [],
    ];
}

function finishLoginResponse(mixed $sock, array $result, $page, Logger $log, bool &$loginActive): void
{
    $loginActive = false;
    if (empty($result['ok'])) {
        sendJson($sock, ['ok' => false, 'reason' => $result['reason'] ?? 'login failed']);
        return;
    }
    try {
        $currentUrl = $page->url();
        $dbg = Login::getPageInfo($page);
        if (!empty($dbg['hasExpiredToast'])) {
            $log->warn('login route post-check failed — expired toast visible:', $dbg['url'] ?? $currentUrl);
            sendJson($sock, ['ok' => false, 'reason' => 'The account login has expired — please try signing in again', 'url' => $currentUrl]);
            return;
        }
        if (!empty($dbg['hasPass']) || !empty($dbg['hasLogin']) || !empty($dbg['hasCaptcha']) || preg_match('/\/login/i', (string)($dbg['url'] ?? $currentUrl))) {
            $log->warn('login route post-check failed — still on login/captcha:', [
                'url' => $dbg['url'] ?? $currentUrl,
                'hasPass' => !empty($dbg['hasPass']),
                'hasLogin' => !empty($dbg['hasLogin']),
                'hasCaptcha' => !empty($dbg['hasCaptcha']),
            ]);
            sendJson($sock, ['ok' => false, 'reason' => 'Still on game login page — CAPTCHA not solved or credentials wrong', 'url' => $currentUrl]);
            return;
        }
        $log->info('login ok — confirmed dashboard | url=', $currentUrl);
        sendJson($sock, ['ok' => true, 'url' => $currentUrl]);
    } catch (\Throwable $e) {
        sendJson($sock, ['ok' => false, 'reason' => $e->getMessage()], 500);
    }
}

$server = @stream_socket_server("tcp://127.0.0.1:{$port}", $errno, $errstr);
if (!is_resource($server)) {
    $log->error("Failed to bind :{$port} ({$errno}): {$errstr}");
    exit(1);
}
stream_set_blocking($server, false);
$log->info("CPAB Pro PHP worker listening on :{$port}");

if (function_exists('pcntl_signal')) {
    $onSignal = function () use (&$shouldShutdown, &$shutdownAt): void {
        $shouldShutdown = true;
        $shutdownAt = microtime(true);
    };
    pcntl_signal(SIGINT, $onSignal);
    pcntl_signal(SIGTERM, $onSignal);
}

$clients = [];
$clientBufs = [];

while (true) {
    if (function_exists('pcntl_signal_dispatch')) {
        pcntl_signal_dispatch();
    }
    if ($shouldShutdown && microtime(true) >= $shutdownAt) {
        break;
    }

    // Cooperative background work
    $bot->tick();
    $tg->tick();
    $tgBot->tick();

    // Advance pending non-blocking /api/login
    if ($pendingLogin !== null) {
        $res = $loginSvc->stepLogin($pendingLogin['ctx']);
        if ($res !== null) {
            $pSock = $pendingLogin['sock'];
            $pPage = $pendingLogin['page'];
            $pendingLogin = null;
            finishLoginResponse($pSock, $res, $pPage, $log, $loginActive);
        }
    }

    $read = [$server];
    foreach ($clients as $c) {
        if (is_resource($c)) {
            $read[] = $c;
        }
    }
    $write = null;
    $except = null;
    $ready = @stream_select($read, $write, $except, 0, 100_000);
    if ($ready === false || $ready === 0) {
        continue;
    }

    foreach ($read as $sock) {
        if ($sock === $server) {
            $conn = @stream_socket_accept($server, 0);
            if (is_resource($conn)) {
                stream_set_blocking($conn, false);
                $id = (int)$conn;
                $clients[$id] = $conn;
                $clientBufs[$id] = '';
            }
            continue;
        }

        $id = (int)$sock;
        $chunk = @fread($sock, 65536);
        if ($chunk === false || ($chunk === '' && feof($sock))) {
            @fclose($sock);
            unset($clients[$id], $clientBufs[$id]);
            continue;
        }
        $clientBufs[$id] .= $chunk;
        if (strlen($clientBufs[$id]) > 262144) {
            sendJson($sock, ['ok' => false, 'reason' => 'Payload too large'], 400);
            unset($clients[$id], $clientBufs[$id]);
            continue;
        }

        $req = parseHttpRequest($clientBufs[$id]);
        if ($req === null) {
            continue;
        }
        // Detach client from read loop before responding or deferring
        unset($clients[$id], $clientBufs[$id]);

        $method = $req['method'];
        $path = $req['path'];
        $query = $req['query'];
        $body = $req['body'];
        $headers = $req['headers'];

        try {
            // ═══ AUTH ═══
            if ($path === '/api/auth/verify' && $method === 'POST') {
                if (safeEqualKey((string)($body['key'] ?? ''), (string)$cfg['accessKey'])) {
                    $tok = bin2hex(random_bytes(24));
                    $activeTokens[$tok] = true;
                    if (count($activeTokens) > 50) {
                        array_shift($activeTokens);
                    }
                    sendJson($sock, ['ok' => true, 'token' => $tok]);
                } else {
                    sendJson($sock, ['ok' => false, 'reason' => 'Invalid access key'], 401);
                }
                continue;
            }
            if ($path === '/api/auth/check' && $method === 'GET') {
                $tok = (string)($headers['x-cpab-token'] ?? ($query['token'] ?? ''));
                sendJson($sock, ['ok' => true, 'valid' => isset($activeTokens[$tok])]);
                continue;
            }

            // ═══ STATUS / LOGS ═══
            if ($path === '/api/status' && $method === 'GET') {
                $page = $browser->getExistingPage();
                $resp = array_merge([
                    'ok' => true,
                    'loginActive' => $loginActive,
                    'dragActive' => $dragActive,
                    'capSyncActive' => $capSyncActive,
                    'browserOpen' => $page !== null && !$page->isClosed(),
                    'telegram' => $tg->status(),
                ], $bot->getState(), [
                    'uptimeSec' => time() - $startedAt,
                ]);
                sendJson($sock, $resp);
                continue;
            }
            if ($path === '/api/logs' && $method === 'GET') {
                $n = min((int)($query['n'] ?? 120) ?: 120, 500);
                $lv = strtoupper((string)($query['level'] ?? ''));
                $q = (string)($query['q'] ?? '');
                $entries = $log->getEntries($n, $lv, $q);
                sendJson($sock, [
                    'ok' => true,
                    'logs' => array_map(fn($e) => $e['line'], $entries),
                    'entries' => $entries,
                ]);
                continue;
            }
            if ($path === '/api/logs/clear' && $method === 'POST') {
                $log->clear();
                $log->info('logs cleared');
                sendJson($sock, ['ok' => true]);
                continue;
            }

            // ═══ SETTINGS ═══
            if ($path === '/api/settings' && $method === 'GET') {
                $saved = $storage->loadSettings();
                sendJson($sock, [
                    'ok' => true,
                    'bot' => array_merge($cfg['bot'], is_array($saved['bot'] ?? null) ? $saved['bot'] : []),
                    'ui' => $saved['ui'] ?? ['sound' => false, 'desktopAlerts' => false],
                    'telegram' => $tg->status(),
                ]);
                continue;
            }
            if ($path === '/api/settings' && $method === 'POST') {
                $saved = $storage->loadSettings();
                $next = array_merge($saved, [
                    'bot' => isset($body['bot']) && is_array($body['bot']) ? array_merge($saved['bot'] ?? [], $body['bot']) : ($saved['bot'] ?? []),
                    'ui' => isset($body['ui']) && is_array($body['ui']) ? array_merge($saved['ui'] ?? [], $body['ui']) : ($saved['ui'] ?? []),
                ]);
                $storage->saveSettings($next);
                sendJson($sock, [
                    'ok' => true,
                    'bot' => array_merge($cfg['bot'], $next['bot']),
                    'ui' => $next['ui'],
                ]);
                continue;
            }

            // ═══ TELEGRAM ═══
            if ($path === '/api/telegram/status' && $method === 'GET') {
                sendJson($sock, array_merge(['ok' => true], $tg->status()));
                continue;
            }
            if ($path === '/api/telegram/config' && $method === 'POST') {
                $st = $tg->updateConfig([
                    'token' => (isset($body['token']) && $body['token'] !== '') ? (string)$body['token'] : null,
                    'chatId' => array_key_exists('chatId', $body) ? (string)$body['chatId'] : null,
                    'enabled' => array_key_exists('enabled', $body) ? (bool)$body['enabled'] : null,
                ]);
                sendJson($sock, array_merge(['ok' => true], $st));
                continue;
            }
            if ($path === '/api/telegram/link' && $method === 'POST') {
                if (empty($body['chatId']) && empty($body['code'])) {
                    sendJson($sock, ['ok' => false, 'reason' => 'chatId or code required'], 400);
                    continue;
                }
                $active = $links->link($body);
                if ($active['chatId'] === '') {
                    sendJson($sock, ['ok' => false, 'reason' => 'Invalid code'], 400);
                    continue;
                }
                sendJson($sock, array_merge(['ok' => true, 'connected' => true], $active));
                continue;
            }
            if ($path === '/api/telegram/disconnect' && $method === 'POST') {
                $links->disconnect();
                sendJson($sock, ['ok' => true, 'connected' => false]);
                continue;
            }
            if ($path === '/api/telegram/test' && $method === 'POST') {
                sendJson($sock, $tg->testSend());
                continue;
            }

            // ═══ WINGO HISTORY & EXPORT ═══
            if ($path === '/api/wingo/history' && $method === 'GET') {
                $gc = (string)($query['game'] ?? 'WinGo_30S');
                sendJson($sock, array_merge(['ok' => true], getCachedHistory($gc, $browser, $log, $historyCache)));
                continue;
            }
            if ($path === '/api/export' && $method === 'GET') {
                $format = strtolower((string)($query['format'] ?? 'csv'));
                $st = $bot->getState();
                $hist = is_array($st['history'] ?? null) ? $st['history'] : [];
                $ts = (int)round(microtime(true) * 1000);
                if ($format === 'json') {
                    $out = json_encode([
                        'exportedAt' => gmdate('c'),
                        'stats' => $st['stats'],
                        'rounds' => $st['rounds'],
                        'pnl' => $st['pnl'],
                        'history' => $hist,
                    ], JSON_PRETTY_PRINT);
                    sendHttpResponse($sock, 200, (string)$out, 'application/json', ["Content-Disposition: attachment; filename=\"cpab-history-{$ts}.json\""]);
                } else {
                    $lines = ['timestamp,period,choice,amount,number,won,delta,pnl,mode,source,confidence,dryRun'];
                    foreach ($hist as $h) {
                        $row = [
                            gmdate('c', (int)(($h['at'] ?? $ts) / 1000)),
                            $h['period'] ?? '',
                            $h['choice'] ?? '',
                            $h['amount'] ?? '',
                            $h['number'] ?? '',
                            !empty($h['won']) ? 'WIN' : 'LOSS',
                            number_format((float)($h['delta'] ?? 0), 2, '.', ''),
                            number_format((float)($h['pnl'] ?? 0), 2, '.', ''),
                            $h['mode'] ?? '',
                            $h['source'] ?? '',
                            isset($h['confidence']) ? round((float)$h['confidence'] * 100) . '%' : '',
                            !empty($h['dryRun']) ? 'PAPER' : 'LIVE',
                        ];
                        $lines[] = implode(',', array_map('csvCell', $row));
                    }
                    sendHttpResponse($sock, 200, implode("\n", $lines), 'text/csv; charset=utf-8', ["Content-Disposition: attachment; filename=\"cpab-history-{$ts}.csv\""]);
                }
                continue;
            }

            // ═══ BALANCE ═══
            if ($path === '/api/balance' && $method === 'GET') {
                $page = $browser->getExistingPage();
                if ($page === null || $page->isClosed()) {
                    sendJson($sock, ['ok' => false, 'reason' => 'no browser']);
                    continue;
                }
                $bal = WinGo::getBalance($page);
                sendJson($sock, ['ok' => true, 'balance' => $bal, 'ts' => (int)round(microtime(true) * 1000)]);
                continue;
            }
            if ($path === '/api/balance/raw' && $method === 'GET') {
                $page = $browser->getExistingPage();
                if ($page === null || $page->isClosed()) {
                    sendJson($sock, ['ok' => false, 'reason' => 'no browser']);
                    continue;
                }
                $raw = $page->evaluate('window.__cpabBalanceRaw || null', [], 3.0);
                sendJson($sock, ['ok' => true, 'raw' => $raw]);
                continue;
            }

            // ═══ FRAME / SCREENSHOT / DEBUG ═══
            if ($path === '/api/frame' && $method === 'GET') {
                $page = $browser->getExistingPage();
                if ($page === null || $page->isClosed()) {
                    sendJson($sock, ['ok' => false, 'reason' => 'no browser']);
                    continue;
                }
                if ($dragActive || $capSyncActive) {
                    sendJson($sock, ['ok' => true, 'skip' => true, 'w' => 412, 'h' => 915]);
                    continue;
                }
                $vp = $page->getViewport();
                $buf = $page->captureJpeg(65);
                sendJson($sock, ['ok' => true, 'img' => base64_encode($buf), 'w' => $vp['width'] ?? 412, 'h' => $vp['height'] ?? 915]);
                continue;
            }
            if ($path === '/api/screenshot' && $method === 'GET') {
                $page = $browser->getPage();
                sendHttpResponse($sock, 200, $page->screenshotPng(), 'image/png');
                continue;
            }
            if ($path === '/api/debug' && $method === 'GET') {
                $page = $browser->getExistingPage();
                if ($page === null || $page->isClosed()) {
                    sendJson($sock, ['ok' => true, 'noBrowser' => true]);
                    continue;
                }
                $js = <<<'JS'
() => {
  const vis = (el) => {
    const r = el.getBoundingClientRect();
    if (r.width <= 0 || r.height <= 0) return false;
    const st = getComputedStyle(el);
    return st.visibility !== 'hidden' && st.display !== 'none' && Number(st.opacity) !== 0;
  };
  const texts = Array.from(document.querySelectorAll('button,div,span,p,a,label')).filter(vis).map((e) => (e.innerText || '').replace(/\s+/g, ' ').trim()).filter(Boolean);
  const body = document.body ? (document.body.innerText || '') : '';
  return {
    url: location.href,
    title: document.title,
    hasLogin: texts.some((t) => /^log\s*in$/i.test(t)),
    hasBigSmall: texts.some((t) => /^(BIG|SMALL)$/i.test(t)),
    hasLoggedInSignal: /wallet\s*balance|withdraw|deposit/i.test(body),
  };
}
JS;
                $info = $page->evaluate($js, [], 4.0);
                sendJson($sock, array_merge(['ok' => true], is_array($info) ? $info : []));
                continue;
            }

            // ═══ MANUAL MIRROR WIDGET / BOX / DRAG ═══
            if ($path === '/api/captcha/widget' && $method === 'GET') {
                $page = $browser->getExistingPage();
                if ($page === null || $page->isClosed()) {
                    sendJson($sock, ['ok' => true, 'found' => false, 'noBrowser' => true]);
                    continue;
                }
                if ($capSyncActive || $dragActive) {
                    if ($widgetCache !== null && !empty($widgetCache['found'])) {
                        sendJson($sock, array_merge(['ok' => true], $widgetCache, ['busy' => true]));
                    } else {
                        sendJson($sock, ['ok' => true, 'found' => false, 'busy' => true]);
                    }
                    continue;
                }
                $now = microtime(true);
                $ttl = ($widgetCache !== null && empty($widgetCache['found'])) ? 0.6 : 0.38;
                if ($widgetCache !== null && ($now - ($widgetCache['at'] ?? 0)) < $ttl) {
                    sendJson($sock, array_merge(['ok' => true], $widgetCache, ['cached' => true]));
                    continue;
                }
                $box = getFreshCapBox($page, false, $capBoxCache, $capBoxCacheAt);
                if ($box === null) {
                    $widgetCache = ['at' => microtime(true), 'found' => false];
                    sendJson($sock, array_merge(['ok' => true], $widgetCache));
                    continue;
                }
                $crop = CaptchaBox::cropImage($page, $box);
                $widgetCache = [
                    'at' => microtime(true),
                    'found' => true,
                    'image' => $crop['image'],
                    'w' => $crop['w'],
                    'h' => $crop['h'],
                    'imgReal' => !empty($box['imgReal']),
                    'direct' => false,
                ];
                sendJson($sock, array_merge(['ok' => true], $widgetCache));
                continue;
            }
            if ($path === '/api/captcha/box' && $method === 'GET') {
                $page = $browser->getExistingPage();
                if ($page === null || $page->isClosed()) {
                    sendJson($sock, ['ok' => true, 'found' => false, 'reason' => 'no browser']);
                    continue;
                }
                $box = getFreshCapBox($page, false, $capBoxCache, $capBoxCacheAt);
                sendJson($sock, ['ok' => true, 'found' => $box !== null, 'box' => $box]);
                continue;
            }
            if ($path === '/api/captcha/refresh' && $method === 'POST') {
                $page = $browser->getExistingPage();
                if ($page === null || $page->isClosed()) {
                    sendJson($sock, ['ok' => false, 'reason' => 'no browser']);
                    continue;
                }
                $widgetCache = null;
                $capBoxCache = null;
                $capBoxCacheAt = 0.0;
                sendJson($sock, ['ok' => true, 'clicked' => false, 'changed' => false, 'reason' => 'Use Reload & Re-login if widget needs refresh']);
                continue;
            }
            if ($path === '/api/captcha/press' && $method === 'POST') {
                $page = $browser->getExistingPage();
                if ($page === null || $page->isClosed()) {
                    sendJson($sock, ['ok' => false, 'reason' => 'no browser']);
                    continue;
                }
                $box = getFreshCapBox($page, false, $capBoxCache, $capBoxCacheAt);
                if ($box === null) {
                    sendJson($sock, ['ok' => false, 'reason' => 'captcha bar/handle not found']);
                    continue;
                }
                $capBoxCache = ['box' => $box];
                $capBoxCacheAt = microtime(true);
                $capSyncActive = true;
                $dragActive = true;
                $maxDrag = max(1.0, (float)$box['bar']['w'] - (float)$box['handle']['w']);
                $sx = (float)$box['handle']['x'] + (float)$box['handle']['w'] / 2.0;
                $sy = (float)$box['handle']['y'] + (float)$box['handle']['h'] / 2.0;
                $curPct = max(0.0, min(1.0, ($sx - ((float)$box['bar']['x'] + (float)$box['handle']['w'] / 2.0)) / $maxDrag));
                $capPos = ['x' => $sx, 'y' => $sy];
                dragDown($page, $sx, $sy);
                sendJson($sock, ['ok' => true, 'curPct' => $curPct, 'box' => ['direct' => false]]);
                continue;
            }
            if ($path === '/api/captcha/move' && $method === 'POST') {
                $pct = $body['pct'] ?? null;
                if (!is_numeric($pct)) {
                    sendJson($sock, ['ok' => false, 'reason' => 'pct required']);
                    continue;
                }
                $page = $browser->getExistingPage();
                if ($page === null || $page->isClosed()) {
                    sendJson($sock, ['ok' => false, 'reason' => 'no browser']);
                    continue;
                }
                $box = $capBoxCache['box'] ?? null;
                if (!$box || !$capPos) {
                    sendJson($sock, ['ok' => false, 'reason' => 'not pressed']);
                    continue;
                }
                $maxDrag = max(1.0, (float)$box['bar']['w'] - (float)$box['handle']['w']);
                $baseX = (float)$box['bar']['x'] + (float)$box['handle']['w'] / 2.0;
                $sy = (float)$box['handle']['y'] + (float)$box['handle']['h'] / 2.0;
                $p = max(0.0, min(1.0, (float)$pct));
                $tx = max($baseX, min($baseX + $maxDrag, $baseX + $maxDrag * $p));
                $capPos = ['x' => $tx, 'y' => $sy];
                dragMove($page, $tx, $sy);
                sendJson($sock, ['ok' => true, 'x' => $tx, 'y' => $sy, 'pct' => $p]);
                continue;
            }
            if ($path === '/api/captcha/release' && $method === 'POST') {
                $page = $browser->getExistingPage();
                if ($page !== null && !$page->isClosed()) {
                    dragUp($page, $capPos);
                }
                $capSyncActive = false;
                $dragActive = false;
                $capBoxCache = null;
                $capBoxCacheAt = 0.0;
                $capPos = null;
                $widgetCache = null;
                sendJson($sock, ['ok' => true]);
                continue;
            }

            // ═══ LIVE MOUSE ═══
            if ($path === '/api/mouse/down' && $method === 'POST') {
                if (!isset($body['x'], $body['y']) || !is_numeric($body['x']) || !is_numeric($body['y'])) {
                    sendJson($sock, ['ok' => false, 'reason' => 'x,y required'], 400);
                    continue;
                }
                $page = $browser->getExistingPage();
                if ($page === null || $page->isClosed()) {
                    sendJson($sock, ['ok' => false, 'reason' => 'no browser']);
                    continue;
                }
                $vp = $page->getViewport();
                $x = max(0.0, min((float)$vp['width'] - 1, (float)$body['x']));
                $y = max(0.0, min((float)$vp['height'] - 1, (float)$body['y']));
                $dragActive = true;
                $capPos = ['x' => $x, 'y' => $y];
                dragDown($page, $x, $y);
                sendJson($sock, ['ok' => true]);
                continue;
            }
            if ($path === '/api/mouse/move' && $method === 'POST') {
                if (!isset($body['x'], $body['y']) || !is_numeric($body['x']) || !is_numeric($body['y'])) {
                    sendJson($sock, ['ok' => false, 'reason' => 'x,y required']);
                    continue;
                }
                $page = $browser->getExistingPage();
                if ($page === null || $page->isClosed() || (!$dragActive && !$capSyncActive)) {
                    sendJson($sock, ['ok' => false, 'reason' => 'not dragging']);
                    continue;
                }
                $vp = $page->getViewport();
                $x = max(0.0, min((float)$vp['width'] - 1, (float)$body['x']));
                $y = max(0.0, min((float)$vp['height'] - 1, (float)$body['y']));
                $capPos = ['x' => $x, 'y' => $y];
                dragMove($page, $x, $y);
                sendJson($sock, ['ok' => true]);
                continue;
            }
            if ($path === '/api/mouse/up' && $method === 'POST') {
                $page = $browser->getExistingPage();
                if ($page !== null && !$page->isClosed()) {
                    dragUp($page, $capPos);
                }
                $dragActive = false;
                $capPos = null;
                sendJson($sock, ['ok' => true]);
                continue;
            }
            if ($path === '/api/mouse/click' && $method === 'POST') {
                if (!isset($body['x'], $body['y']) || !is_numeric($body['x']) || !is_numeric($body['y'])) {
                    sendJson($sock, ['ok' => false, 'reason' => 'x,y required'], 400);
                    continue;
                }
                $page = $browser->getExistingPage();
                if ($page === null || $page->isClosed()) {
                    sendJson($sock, ['ok' => false, 'reason' => 'no browser']);
                    continue;
                }
                $vp = $page->getViewport();
                $x = max(0.0, min((float)$vp['width'] - 1, (float)$body['x']));
                $y = max(0.0, min((float)$vp['height'] - 1, (float)$body['y']));
                dragDown($page, $x, $y);
                usleep(45_000);
                dragUp($page, ['x' => $x, 'y' => $y]);
                sendJson($sock, ['ok' => true]);
                continue;
            }
            if ($path === '/api/mouse/drag' && $method === 'POST') {
                foreach (['fromX', 'fromY', 'toX', 'toY'] as $k) {
                    if (!isset($body[$k]) || !is_numeric($body[$k])) {
                        sendJson($sock, ['ok' => false, 'reason' => 'coords required'], 400);
                        continue 2;
                    }
                }
                $page = $browser->getExistingPage();
                if ($page === null || $page->isClosed()) {
                    sendJson($sock, ['ok' => false, 'reason' => 'no browser']);
                    continue;
                }
                $vp = $page->getViewport();
                $clamp = fn($v, $max) => max(0.0, min((float)$max - 1, (float)$v));
                $fx = $clamp($body['fromX'], $vp['width']);
                $fy = $clamp($body['fromY'], $vp['height']);
                $tx = $clamp($body['toX'], $vp['width']);
                $ty = $clamp($body['toY'], $vp['height']);
                dragDown($page, $fx, $fy);
                $steps = 12;
                for ($i = 1; $i <= $steps; $i++) {
                    $t = $i / $steps;
                    dragMove($page, $fx + ($tx - $fx) * $t, $fy + ($ty - $fy) * $t);
                    usleep(12_000);
                }
                dragUp($page, ['x' => $tx, 'y' => $ty]);
                sendJson($sock, ['ok' => true, 'steps' => $steps]);
                continue;
            }

            // ═══ OPEN / RELOAD / LOGIN ═══
            if ($path === '/api/open' && $method === 'POST') {
                $n = Login::normalizeUrl((string)($body['url'] ?? ''));
                if ($n === null) {
                    sendJson($sock, ['ok' => false, 'reason' => 'invalid url'], 400);
                    continue;
                }
                $page = $browser->getPage();
                $page->goto($n, 60.0);
                sendJson($sock, ['ok' => true, 'url' => $page->url()]);
                continue;
            }
            if ($path === '/api/reload' && $method === 'POST') {
                $page = $browser->getExistingPage();
                if ($page === null || $page->isClosed()) {
                    sendJson($sock, ['ok' => false, 'reason' => 'no browser']);
                    continue;
                }
                $page->reload(30.0);
                $widgetCache = null;
                $capBoxCache = null;
                $capBoxCacheAt = 0.0;
                $u = $page->url();
                $log->info('page reloaded:', $u);
                sendJson($sock, ['ok' => true, 'url' => $u]);
                continue;
            }
            if ($path === '/api/cancel-login' && $method === 'POST') {
                $loginSvc->abort = true;
                $loginActive = false;
                if ($pendingLogin !== null) {
                    sendJson($pendingLogin['sock'], ['ok' => false, 'reason' => 'cancelled']);
                    $pendingLogin = null;
                }
                sendJson($sock, ['ok' => true]);
                continue;
            }
            if ($path === '/api/login' && $method === 'POST') {
                $url = (string)($body['url'] ?? '');
                $user = (string)($body['user'] ?? '');
                $pass = (string)($body['pass'] ?? '');
                if ($url === '' || $user === '' || $pass === '') {
                    sendJson($sock, ['ok' => false, 'reason' => 'url, user, pass required'], 400);
                    continue;
                }
                if (Login::normalizeUrl($url) === null) {
                    sendJson($sock, ['ok' => false, 'reason' => 'invalid url'], 400);
                    continue;
                }
                if ($loginActive) {
                    sendJson($sock, ['ok' => false, 'reason' => 'Login already in progress']);
                    continue;
                }
                $loginActive = true;
                $page = $browser->getPage();
                $ctx = $loginSvc->beginLogin($page, $url, $user, $pass);
                if (!empty($ctx['done'])) {
                    $loginActive = false;
                    sendJson($sock, $ctx['result']);
                    continue;
                }
                // Keep socket open while event loop keeps serving /api/captcha/*, /api/frame, /api/cancel-login
                $pendingLogin = ['sock' => $sock, 'ctx' => $ctx, 'page' => $page];
                continue;
            }

            // ═══ PREDICT / AI ═══
            if ($path === '/api/predict' && $method === 'POST') {
                $hist = [];
                if (!empty($body['results']) && is_array($body['results'])) {
                    foreach ($body['results'] as $r) {
                        $hist[] = is_numeric($r) ? ['number' => (int)$r] : $r;
                    }
                } else {
                    $cached = getCachedHistory((string)($body['gameCode'] ?? 'WinGo_30S'), $browser, $log, $historyCache);
                    $hist = $cached['draws'] ?? [];
                }
                if (!$hist) {
                    sendJson($sock, ['ok' => false, 'reason' => 'No history available'], 400);
                    continue;
                }
                $p = Rules::predictByRules($hist, ['minConfidence' => 0, 'maxHistory' => 200]);
                $p['source'] = 'ensemble';
                sendJson($sock, ['ok' => true, 'prediction' => $p, 'inputCount' => count($hist)]);
                continue;
            }
            if ($path === '/api/ai/pool' && $method === 'GET') {
                sendJson($sock, ['ok' => false, 'reason' => 'External AI module not present in project']);
                continue;
            }
            if ($path === '/api/ai/test' && $method === 'POST') {
                sendJson($sock, ['ok' => false, 'reason' => 'External AI module not present in project']);
                continue;
            }

            // ═══ MULTI-ACCOUNT CRUD (mirrors multi-bot.js state) ═══
            if ($path === '/api/accounts' && $method === 'GET') {
                sendJson($sock, array_merge(['ok' => true], $multiBot->getMultiState()));
                continue;
            }

            // ═══ BOT CONTROLS ═══
            if ($path === '/api/start' && $method === 'POST') {
                if ($loginActive && empty($body['dryRun'])) {
                    sendJson($sock, ['ok' => false, 'reason' => 'Login in progress'], 400);
                    continue;
                }
                sendJson($sock, $bot->start($body));
                continue;
            }
            if ($path === '/api/pause' && $method === 'POST') {
                sendJson($sock, $bot->pause());
                continue;
            }
            if ($path === '/api/resume' && $method === 'POST') {
                sendJson($sock, $bot->resume());
                continue;
            }
            if ($path === '/api/reset' && $method === 'POST') {
                sendJson($sock, $bot->resetSession());
                continue;
            }
            if ($path === '/api/stop' && $method === 'POST') {
                sendJson($sock, $bot->stop());
                continue;
            }
            if ($path === '/api/shutdown' && $method === 'POST') {
                $bot->stop();
                $browser->close();
                sendJson($sock, ['ok' => true]);
                $shouldShutdown = true;
                $shutdownAt = microtime(true) + 0.3;
                continue;
            }

            sendJson($sock, ['ok' => false, 'reason' => "Not found: {$path}"], 404);
        } catch (\Throwable $e) {
            $log->error("route {$method} {$path}:", $e->getMessage());
            sendJson($sock, ['ok' => false, 'reason' => $e->getMessage()], 500);
        }
    }
}

$bot->stop();
$browser->close();
@fclose($server);
$log->info('PHP worker stopped cleanly');
