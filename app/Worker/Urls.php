<?php

namespace App\Worker;

class Urls
{
    public static function getRouteInfo(string $url): string
    {
        if (preg_match('/#\/login(\b|\/|\?|$)/i', $url)) {
            return 'login';
        }
        if (preg_match('/#\/saasLottery\/WinGo/i', $url)) {
            return 'wingo';
        }
        if (preg_match('/#\/saasLottery\//i', $url)) {
            return 'other-game';
        }
        if (preg_match('/#\/(home|index|main)?(\?.*)?$/i', $url)) {
            return 'dashboard';
        }
        if (preg_match('/#\/?$/i', $url)) {
            return 'dashboard';
        }
        if (!str_contains($url, '#') && preg_match('/^https?:\/\/[^\/]+\/?$/i', $url)) {
            return 'dashboard';
        }
        return 'other';
    }

    public static function isLoginUrl(string $url): bool
    {
        return self::getRouteInfo($url) === 'login';
    }

    public static function isWinGoUrl(string $url, string $gameCode = ''): bool
    {
        if (!preg_match('/#\/saasLottery\/WinGo/i', $url)) {
            return false;
        }
        if ($gameCode === '') {
            return true;
        }
        return (bool)preg_match('/gameCode=' . preg_quote($gameCode, '/') . '/i', $url);
    }

    public static function isDashboardUrl(string $url): bool
    {
        return self::getRouteInfo($url) === 'dashboard';
    }

    public static function buildWinGoUrl(string $baseUrl, string $gameCode = 'WinGo_30S'): string
    {
        if (!preg_match('/^(https?:\/\/[^#?#]+)/i', $baseUrl, $m)) {
            return $baseUrl;
        }
        $code = $gameCode !== '' ? $gameCode : 'WinGo_30S';
        return rtrim($m[1], '/') . "/#/saasLottery/WinGo?gameCode={$code}&lottery=WinGo";
    }
}
