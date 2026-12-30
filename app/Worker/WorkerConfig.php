<?php

namespace App\Worker;

class WorkerConfig
{
    private static array $env = [];
    private static bool $loaded = false;

    public static function loadEnv(string $file): void
    {
        if (!is_file($file)) {
            return;
        }
        $lines = file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if (!$lines) {
            return;
        }
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }
            $parts = explode('=', $line, 2);
            if (count($parts) < 2) {
                continue;
            }
            $k = trim($parts[0]);
            $v = trim($parts[1], " \t\n\r\0\x0B\"'");
            if (!array_key_exists($k, self::$env)) {
                self::$env[$k] = $v;
            }
        }
    }

    public static function env(string $key, mixed $default = null): mixed
    {
        $val = getenv($key);
        if ($val !== false && $val !== '') {
            return $val;
        }
        if (isset(self::$env[$key]) && self::$env[$key] !== '') {
            return self::$env[$key];
        }
        return $default;
    }

    private static function num(string $key, int|float $default): int|float
    {
        $v = self::env($key, null);
        if ($v === null || $v === '') {
            return $default;
        }
        return str_contains((string)$v, '.') ? (float)$v : (int)$v;
    }

    public static function get(?string $baseDir = null): array
    {
        if (!self::$loaded) {
            $root = $baseDir ?? dirname(__DIR__, 2);
            self::loadEnv($root . '/.env');
            self::$loaded = true;
        }
        $root = $baseDir ?? dirname(__DIR__, 2);

        return [
            'port' => (int)self::num('WORKER_PORT', (int)self::num('PORT', 8090)),
            'accessKey' => (string)self::env('ACCESS_KEY', 'GOKU'),
            'headless' => strtolower((string)self::env('HEADLESS', 'true')) !== 'false',
            'userDataDir' => (string)self::env('USER_DATA_DIR', $root . '/data/chrome-profile'),
            'chromePath' => (string)self::env('CHROME_PATH', ''),
            'userAgent' => (string)self::env(
                'UA',
                'Mozilla/5.0 (Linux; Android 13; Pixel 7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0.0.0 Mobile Safari/537.36'
            ),
            'loginTimeoutMs' => (int)self::num('LOGIN_TIMEOUT_MS', 180000),
            'captchaRetries' => (int)self::num('CAPTCHA_RETRIES', 3),
            'dataDir' => (string)self::env('WORKER_DATA_DIR', $root . '/data'),
            'rootDir' => $root,
            'bot' => [
                'mode' => (string)self::env('MODE', 'ai'),
                'streakLen' => (int)self::num('STREAK_LEN', 1),
                'baseAmount' => (int)self::num('BASE_AMOUNT', 10),
                'progression' => (string)self::env('PROGRESSION', 'martingale'),
                'martingaleMult' => (float)self::num('MARTINGALE_MULT', 2),
                'maxStake' => (int)self::num('MAX_STAKE', 200),
                'maxLossStreak' => (int)self::num('MAX_LOSS_STREAK', 5),
                'takeProfit' => (float)self::num('TAKE_PROFIT', 0),
                'stopLoss' => (float)self::num('STOP_LOSS', 0),
                'maxRounds' => (int)self::num('MAX_ROUNDS', 0),
                'gameCode' => (string)self::env('GAME_CODE', 'WinGo_30S'),
                'betDelayMs' => (int)self::num('BET_DELAY_MS', 600),
                'minTimeLeft' => (int)self::num('MIN_TIME_LEFT', 5),
                'dryRun' => strtolower((string)self::env('DRY_RUN', 'false')) === 'true',
                'sequence' => (string)self::env('BET_SEQUENCE', ''),
            ],
            'ai' => [
                'provider' => (string)self::env('AI_PROVIDER', ''),
                'apiKey' => (string)self::env('AI_API_KEY', ''),
                'model' => (string)self::env('AI_MODEL', ''),
                'timeoutMs' => (int)self::num('AI_TIMEOUT_MS', 8000),
                'minConfidence' => (float)self::num('AI_MIN_CONFIDENCE', 0.15),
                'allowFallback' => strtolower((string)self::env('AI_ALLOW_FALLBACK', 'true')) !== 'false',
            ],
            'telegram' => [
                'token' => (string)self::env('TG_TOKEN', ''),
                'chatId' => (string)self::env('TG_CHAT_ID', ''),
                'enabled' => strtolower((string)self::env('TG_ENABLED', 'true')) !== 'false',
            ],
        ];
    }
}
