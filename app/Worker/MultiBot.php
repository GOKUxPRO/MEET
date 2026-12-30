<?php

namespace App\Worker;

/**
 * Port of worker/src/multi-bot.js account state management.
 * Note: Browser.php currently runs a single CDP browser session, so isolated
 * multi-account parallel browser contexts require extending Browser.php.
 */
class MultiBot
{
    private array $accState = [];
    private bool $masterRunning = false;
    private bool $masterAbort = false;
    private int $concurrency = 5;
    private ?array $sharedEngine = null;

    public function __construct(
        private array $cfg,
        private Accounts $accounts,
        private Logger $log
    ) {}

    public function getMultiState(): array
    {
        $list = [];
        foreach ($this->accounts->loadAll() as $a) {
            $id = (string)($a['id'] ?? '');
            $st = $this->accState[$id] ?? [
                'running' => false,
                'rounds' => 0,
                'wins' => 0,
                'losses' => 0,
                'pnl' => 0,
                'lastError' => null,
                'pending' => null,
                'stake' => $a['baseAmount'] ?? 10,
            ];
            $list[] = array_merge([
                'id' => $id,
                'label' => $a['label'] ?? '',
                'url' => $a['url'] ?? '',
                'user' => $a['user'] ?? '',
                'gameCode' => $a['gameCode'] ?? ($this->cfg['bot']['gameCode'] ?? 'WinGo_30S'),
                'enabled' => ($a['enabled'] ?? true) !== false,
                'loggedIn' => !empty($a['loggedIn']),
                'baseAmount' => $a['baseAmount'] ?? 10,
                'maxStake' => $a['maxStake'] ?? 200,
                'proxySet' => !empty($a['proxy']),
                'proxy' => Proxy::maskProxy((string)($a['proxy'] ?? '')),
                'proxyIp' => $st['proxyIp'] ?? ($a['proxyLastIp'] ?? ''),
                'proxyCountry' => $a['proxyCountry'] ?? '',
                'fingerprint' => $a['fingerprint'] ?? '',
                'createdAt' => $a['createdAt'] ?? 0,
                'lastLoginAt' => $a['lastLoginAt'] ?? 0,
            ], $st);
        }
        return [
            'masterRunning' => $this->masterRunning,
            'masterAbort' => $this->masterAbort,
            'concurrency' => $this->concurrency,
            'shared' => $this->sharedEngine,
            'accounts' => $list,
        ];
    }

    public function stopAll(): array
    {
        $this->masterAbort = true;
        $this->masterRunning = false;
        foreach ($this->accState as &$st) {
            $st['running'] = false;
        }
        unset($st);
        return ['ok' => true];
    }

    public function stopAccount(string $accountId): array
    {
        if (isset($this->accState[$accountId])) {
            $this->accState[$accountId]['running'] = false;
        }
        return ['ok' => true];
    }

    public function clearAccountSession(string $accountId): array
    {
        $this->accounts->clearSession($accountId);
        $this->accounts->updateAccount($accountId, ['loggedIn' => false, 'fingerprint' => '']);
        return ['ok' => true];
    }

    public function loginAccount(string $accountId): array
    {
        $this->log->warn("multi-bot loginAccount({$accountId}): isolated per-account contexts not supported in single-browser CdpPage mode");
        return ['ok' => false, 'reason' => 'Multi-account isolated browser contexts are not supported yet in PHP CDP mode'];
    }

    public function startAll(array $opts = []): array
    {
        return ['ok' => false, 'reason' => 'Multi-account isolated browser contexts are not supported yet in PHP CDP mode'];
    }
}
