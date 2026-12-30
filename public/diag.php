<?php
header('Content-Type: application/json; charset=utf-8');
require __DIR__ . '/../app/CustomGateway.php';

$url = trim((string)($_GET['url'] ?? 'https://www.khelv7.com'));
$out = ['url' => $url, 'cpanel_ip' => $_SERVER['SERVER_ADDR'] ?? '?'];

$disc = CustomGateway::discoverCustomPlatformApi($url);
$out['discovery'] = $disc;

if ($disc && !empty($disc['siteOrigin'])) {
    $api  = (string)$disc['apiBaseUrl'];
    $site = (string)$disc['siteOrigin'];

    // Test 1: GET siteOrigin HTML
    $g = CustomGateway::httpRequest('GET', $site, [
        'User-Agent' => 'Mozilla/5.0 (Linux; Android 13; Pixel 7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0.0.0 Mobile Safari/537.36',
        'Accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
    ], null, 10);
    $out['test1_get_siteOrigin'] = [
        'status' => $g['status'] ?? 0,
        'ok'     => $g['ok'] ?? false,
        'error'  => $g['error'] ?? '',
        'body_snippet' => substr((string)($g['body'] ?? ''), 0, 200),
    ];

    // Test 2: POST /Captcha on API
    $out['test2_captcha_api'] = CustomGateway::callWebapi($api, $site, '/Captcha', []);

    // Test 3: Direct /Login on API with dummy creds
    $out['test3_direct_login_api'] = CustomGateway::submitDirectLogin(
        $api, $site, '9999999999', 'dummy', CustomGateway::randomHex32()
    );

    // Test 4: Raw HTTP call to /api/webapi/Captcha to see status
    $raw = CustomGateway::httpRequest('POST', rtrim($api, '/') . '/api/webapi/Captcha', [
        'Content-Type' => 'application/json',
        'Accept'       => 'application/json',
        'Origin'       => $site,
        'Referer'      => $site . '/',
        'User-Agent'   => 'Mozilla/5.0 (Linux; Android 13; Pixel 7) AppleWebKit/537.36 Chrome/124.0.0.0 Mobile Safari/537.36',
    ], '{}', 10);
    $out['test4_raw_captcha'] = [
        'status' => $raw['status'] ?? 0,
        'error'  => $raw['error'] ?? '',
        'body_snippet' => substr((string)($raw['body'] ?? ''), 0, 300),
    ];
}
echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
