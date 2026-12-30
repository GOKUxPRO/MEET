<?php

namespace App\Worker;

use App\Worker\Cdp\CdpPage;

class Browser
{
    /** @var resource|null */
    private $proc = null;
    private array $pipes = [];
    private ?CdpPage $page = null;
    private int $debugPort = 0;

    public function __construct(
        private array $cfg,
        private Logger $log
    ) {}

    public function findChromium(): ?string
    {
        $configured = (string)($this->cfg['chromePath'] ?? '');
        if ($configured !== '' && is_file($configured)) {
            return $configured;
        }
        $candidates = [
            '/data/data/com.termux/files/usr/bin/chromium-browser',
            '/data/data/com.termux/files/usr/bin/chromium',
            '/usr/bin/chromium-browser',
            '/usr/bin/chromium',
            '/usr/bin/google-chrome',
            'C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe',
            'C:\\Program Files (x86)\\Google\\Chrome\\Application\\chrome.exe',
            'C:\\Program Files\\Chromium\\Application\\chrome.exe',
        ];
        $localApp = getenv('LOCALAPPDATA');
        if (is_string($localApp) && $localApp !== '') {
            $candidates[] = $localApp . '\\Google\\Chrome\\Application\\chrome.exe';
        }
        foreach ($candidates as $p) {
            if (is_file($p)) {
                return $p;
            }
        }
        return null;
    }

    private function pickFreePort(): int
    {
        $sock = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if (!is_resource($sock)) {
            return 9222;
        }
        $name = stream_socket_get_name($sock, false);
        fclose($sock);
        if (is_string($name) && preg_match('/:(\d+)$/', $name, $m)) {
            return (int)$m[1];
        }
        return 9222;
    }

    private function fetchPageWsUrl(int $port, float $timeoutSec = 20.0): ?string
    {
        $deadline = microtime(true) + $timeoutSec;
        while (microtime(true) < $deadline) {
            $ctx = stream_context_create(['http' => ['timeout' => 2.0]]);
            $json = @file_get_contents("http://127.0.0.1:{$port}/json/list", false, $ctx);
            if (is_string($json) && $json !== '') {
                $targets = json_decode($json, true);
                if (is_array($targets)) {
                    foreach ($targets as $t) {
                        if (($t['type'] ?? '') === 'page' && !empty($t['webSocketDebuggerUrl'])) {
                            return (string)$t['webSocketDebuggerUrl'];
                        }
                    }
                }
            }
            usleep(250_000);
        }
        return null;
    }

    public function launch(): CdpPage
    {
        if ($this->page !== null && !$this->page->isClosed()) {
            return $this->page;
        }
        $this->close();

        $exe = $this->findChromium();
        if ($exe === null) {
            throw new \RuntimeException('Chromium/Chrome not found. On Termux run: pkg install -y chromium');
        }
        $this->log->info('chromium path (launching once):', $exe);

        $userDataDir = (string)($this->cfg['userDataDir'] ?? sys_get_temp_dir() . '/cpab-chrome-profile');
        if (!is_dir($userDataDir)) {
            @mkdir($userDataDir, 0755, true);
        }

        $port = $this->pickFreePort();
        $this->debugPort = $port;

        $isWin = DIRECTORY_SEPARATOR === '\\';
        $hasDisplay = $isWin || (bool)getenv('DISPLAY');
        $runHeadless = $hasDisplay ? (bool)($this->cfg['headless'] ?? true) : true;

        $args = [
            $exe,
            "--remote-debugging-port={$port}",
            "--user-data-dir={$userDataDir}",
            '--no-sandbox',
            '--disable-setuid-sandbox',
            '--disable-dev-shm-usage',
            '--disable-gpu',
            '--disable-background-networking',
            '--disable-component-update',
            '--disable-default-apps',
            '--disable-sync',
            '--metrics-recording-only',
            '--no-first-run',
            '--safebrowsing-disable-auto-update',
            '--disable-translate',
            '--disable-domain-reliability',
            '--disable-client-side-phishing-detection',
            '--disable-renderer-backgrounding',
            '--disable-backgrounding-occluded-windows',
            '--disable-blink-features=AutomationControlled',
            '--disable-features=Translate,BackForwardCache',
            '--ignore-certificate-errors',
            '--lang=en-US,en',
            '--window-size=412,915',
        ];
        if (!$isWin) {
            $args[] = '--no-zygote';
        }
        if ($runHeadless) {
            $args[] = '--headless=new';
        }
        $args[] = 'about:blank';

        $spec = [
            0 => ['pipe', 'r'],
            1 => ['file', $isWin ? 'NUL' : '/dev/null', 'w'],
            2 => ['file', $isWin ? 'NUL' : '/dev/null', 'w'],
        ];
        $proc = @proc_open($args, $spec, $pipes);
        if (!is_resource($proc)) {
            throw new \RuntimeException("Failed to launch Chromium: {$exe}");
        }
        $this->proc = $proc;
        $this->pipes = $pipes;

        $wsUrl = $this->fetchPageWsUrl($port, 20.0);
        if ($wsUrl === null) {
            $this->close();
            throw new \RuntimeException("Chromium DevTools endpoint did not come up on port {$port}");
        }

        $page = new CdpPage($wsUrl);
        $page->setUserAgent((string)($this->cfg['userAgent'] ?? ''));
        $page->setViewport([
            'width' => 412,
            'height' => 915,
            'isMobile' => true,
            'hasTouch' => true,
            'deviceScaleFactor' => 1,
        ]);
        $page->setDefaultTimeout(25000);

        $this->page = $page;
        $this->log->info('browser launched ✅ (CDP raw WebSocket, no stealth plugin)');
        return $page;
    }

    public function getPage(): CdpPage
    {
        return $this->launch();
    }

    public function getExistingPage(): ?CdpPage
    {
        if ($this->page !== null && !$this->page->isClosed()) {
            return $this->page;
        }
        return null;
    }

    public function close(): void
    {
        if ($this->page !== null) {
            try {
                $this->page->close();
            } catch (\Throwable) {}
            $this->page = null;
        }
        foreach ($this->pipes as $pipe) {
            if (is_resource($pipe)) {
                @fclose($pipe);
            }
        }
        $this->pipes = [];
        if (is_resource($this->proc)) {
            @proc_terminate($this->proc);
            usleep(150_000);
            @proc_close($this->proc);
            $this->proc = null;
            $this->log->info('browser closed');
        }
        $this->debugPort = 0;
    }

    public function __destruct()
    {
        $this->close();
    }
}
