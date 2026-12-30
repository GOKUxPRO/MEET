<?php

namespace App\Worker;

class Proxy
{
    public static function normalizeProxy(string $raw): string
    {
        $s = trim($raw);
        if ($s === '') {
            return '';
        }
        if (!preg_match('/^[a-z0-9+.-]+:\/\//i', $s)) {
            $s = 'http://' . $s;
        }
        $u = @parse_url($s);
        if (is_array($u) && !empty($u['host']) && !empty($u['port']) && !empty($u['scheme'])) {
            $proto = strtolower($u['scheme']);
            if ($proto === 'socks') {
                $proto = 'socks5';
            }
            if (in_array($proto, ['http', 'https', 'socks4', 'socks5'], true)) {
                $auth = '';
                if (isset($u['user'])) {
                    $auth = $u['user'];
                    if (isset($u['pass'])) {
                        $auth .= ':' . $u['pass'];
                    }
                    $auth .= '@';
                }
                return "{$proto}://{$auth}{$u['host']}:{$u['port']}";
            }
        }
        if (preg_match('/^(?:(https?|socks[45]?):\/\/)?(?:([^:@\/\s]+):([^@\/\s]+)@)?([^:\/\s]+):(\d+)\/?$/i', trim($raw), $m)) {
            $proto = strtolower($m[1] !== '' ? $m[1] : 'http');
            if ($proto === 'socks') {
                $proto = 'socks5';
            }
            $auth = $m[2] !== '' ? rawurlencode($m[2]) . ':' . rawurlencode($m[3]) . '@' : '';
            return "{$proto}://{$auth}{$m[4]}:{$m[5]}";
        }
        return '';
    }

    public static function maskProxy(string $raw): string
    {
        $s = trim($raw);
        if ($s === '') {
            return '';
        }
        return (string)preg_replace('/(:\/\/[^:@\/]+):[^@\/]+@/', '$1:***@', $s);
    }

    public static function testProxy(string $rawProxy, int $timeoutSec = 12): array
    {
        $proxyUrl = self::normalizeProxy($rawProxy);
        if ($proxyUrl === '') {
            throw new \InvalidArgumentException('invalid proxy format (example: http://user:pass@ip:port)');
        }
        $t0 = microtime(true);
        $u = parse_url($proxyUrl);
        $proto = strtolower($u['scheme'] ?? 'http');
        $proxyType = match ($proto) {
            'socks4' => CURLPROXY_SOCKS4,
            'socks5' => CURLPROXY_SOCKS5,
            default => CURLPROXY_HTTP,
        };
        $hostPort = $u['host'] . ':' . $u['port'];
        $userPwd = isset($u['user']) ? (urldecode($u['user']) . ':' . urldecode($u['pass'] ?? '')) : null;

        $fetch = function (string $url) use ($proxyType, $hostPort, $userPwd, $timeoutSec): ?array {
            $ch = curl_init($url);
            $opts = [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => $timeoutSec,
                CURLOPT_PROXY => $hostPort,
                CURLOPT_PROXYTYPE => $proxyType,
            ];
            if ($userPwd !== null) {
                $opts[CURLOPT_PROXYUSERPWD] = $userPwd;
            }
            curl_setopt_array($ch, $opts);
            $res = curl_exec($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            if ($res === false || $code >= 400) {
                return null;
            }
            $j = json_decode($res, true);
            return is_array($j) ? $j : null;
        };

        $info = null;
        $data = $fetch('http://ip-api.com/json/?fields=status,country,countryCode,regionName,city,isp,query');
        if ($data && ($data['status'] ?? '') === 'success' && !empty($data['query'])) {
            $info = [
                'ip' => $data['query'],
                'country' => $data['country'] ?? '',
                'countryCode' => $data['countryCode'] ?? '',
                'city' => $data['city'] ?? '',
                'isp' => $data['isp'] ?? '',
            ];
        }
        if ($info === null) {
            $ipify = $fetch('https://api.ipify.org?format=json');
            if ($ipify && !empty($ipify['ip'])) {
                $info = ['ip' => $ipify['ip'], 'country' => '', 'countryCode' => '', 'city' => '', 'isp' => ''];
            }
        }
        if ($info === null) {
            throw new \RuntimeException('proxy test failed (no response)');
        }
        return array_merge(
            ['ok' => true],
            $info,
            [
                'latencyMs' => (int)round((microtime(true) - $t0) * 1000),
                'proxy' => self::maskProxy($proxyUrl),
            ]
        );
    }
}
