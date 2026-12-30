<?php

namespace App\Worker\Cdp;

class CdpPage
{
    private WebSocketClient $ws;
    private int $nextId = 1;
    private array $viewport = ['width' => 412, 'height' => 915, 'isMobile' => true, 'hasTouch' => true, 'deviceScaleFactor' => 1];
    private float $defaultTimeoutSec = 25.0;
    private string $lastUrl = 'about:blank';
    private array $frameContexts = [];
    private array $events = [];

    public function __construct(string $wsUrl)
    {
        $this->ws = new WebSocketClient($wsUrl, 15.0);
        $this->send('Page.enable');
        $this->send('Runtime.enable');
        $this->send('Network.enable');
        $this->send('DOM.enable');
    }

    public function isClosed(): bool
    {
        return $this->ws->isClosed();
    }

    public function setDefaultTimeout(int $ms): void
    {
        $this->defaultTimeoutSec = max(1.0, $ms / 1000.0);
    }

    public function getViewport(): array
    {
        return $this->viewport;
    }

    public function hasTouch(): bool
    {
        return !empty($this->viewport['hasTouch']);
    }

    private function handleEvent(array $msg): void
    {
        $method = $msg['method'] ?? '';
        $params = $msg['params'] ?? [];
        if ($method === 'Page.frameNavigated' && isset($params['frame']) && empty($params['frame']['parentId'])) {
            $this->lastUrl = (string)($params['frame']['url'] ?? $this->lastUrl);
        } elseif ($method === 'Runtime.executionContextCreated' && isset($params['context'])) {
            $ctx = $params['context'];
            $aux = $ctx['auxData'] ?? [];
            if (!empty($aux['isDefault']) && !empty($aux['frameId'])) {
                $this->frameContexts[(string)$aux['frameId']] = (int)$ctx['id'];
            }
        } elseif ($method === 'Runtime.executionContextDestroyed' && isset($params['executionContextId'])) {
            $deadId = (int)$params['executionContextId'];
            foreach ($this->frameContexts as $fid => $cid) {
                if ($cid === $deadId) {
                    unset($this->frameContexts[$fid]);
                }
            }
        } elseif ($method === 'Runtime.executionContextsCleared') {
            $this->frameContexts = [];
        }

        if (count($this->events) > 200) {
            array_shift($this->events);
        }
        $this->events[] = $msg;
    }

    public function send(string $method, array $params = [], ?float $timeoutSec = null): array
    {
        $id = $this->nextId++;
        $payload = ['id' => $id, 'method' => $method];
        if ($params) {
            $payload['params'] = $params;
        }
        $this->ws->sendText(json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        $deadline = microtime(true) + ($timeoutSec ?? $this->defaultTimeoutSec);
        while (true) {
            $rem = $deadline - microtime(true);
            if ($rem <= 0) {
                throw new \RuntimeException("CDP timeout calling {$method}");
            }
            $raw = $this->ws->receive($rem);
            if ($raw === null) {
                if ($this->ws->isClosed()) {
                    throw new \RuntimeException("CDP socket closed during {$method}");
                }
                continue;
            }
            $msg = json_decode($raw, true);
            if (!is_array($msg)) {
                continue;
            }
            if (isset($msg['id']) && (int)$msg['id'] === $id) {
                if (isset($msg['error'])) {
                    $errMsg = $msg['error']['message'] ?? json_encode($msg['error']);
                    throw new \RuntimeException("CDP error ({$method}): {$errMsg}");
                }
                return is_array($msg['result'] ?? null) ? $msg['result'] : [];
            }
            if (isset($msg['method'])) {
                $this->handleEvent($msg);
            }
        }
    }

    public function setViewport(array $vp): void
    {
        $this->viewport = array_merge($this->viewport, $vp);
        $this->send('Emulation.setDeviceMetricsOverride', [
            'width' => (int)$this->viewport['width'],
            'height' => (int)$this->viewport['height'],
            'deviceScaleFactor' => (float)($this->viewport['deviceScaleFactor'] ?? 1),
            'mobile' => !empty($this->viewport['isMobile']),
        ]);
        $this->send('Emulation.setTouchEmulationEnabled', [
            'enabled' => !empty($this->viewport['hasTouch']),
            'maxTouchPoints' => 5,
        ]);
    }

    public function setUserAgent(string $ua): void
    {
        $this->send('Network.setUserAgentOverride', ['userAgent' => $ua]);
        $this->send('Emulation.setUserAgentOverride', ['userAgent' => $ua]);
    }

    public function goto(string $url, float $timeoutSec = 45.0): void
    {
        $this->lastUrl = $url;
        $this->send('Page.navigate', ['url' => $url], $timeoutSec);
        $deadline = microtime(true) + min($timeoutSec, 15.0);
        while (microtime(true) < $deadline) {
            try {
                $state = $this->evaluate('document.readyState', [], 3.0);
                if ($state === 'interactive' || $state === 'complete') {
                    break;
                }
            } catch (\Throwable) {}
            usleep(150_000);
        }
        try {
            $cur = $this->evaluate('location.href', [], 3.0);
            if (is_string($cur) && $cur !== '') {
                $this->lastUrl = $cur;
            }
        } catch (\Throwable) {}
    }

    public function reload(float $timeoutSec = 45.0): void
    {
        $this->send('Page.reload', ['ignoreCache' => false], $timeoutSec);
        usleep(300_000);
        $deadline = microtime(true) + min($timeoutSec, 15.0);
        while (microtime(true) < $deadline) {
            try {
                $state = $this->evaluate('document.readyState', [], 3.0);
                if ($state === 'interactive' || $state === 'complete') {
                    break;
                }
            } catch (\Throwable) {}
            usleep(150_000);
        }
    }

    public function url(): string
    {
        try {
            $u = $this->evaluate('location.href', [], 2.5);
            if (is_string($u) && $u !== '') {
                $this->lastUrl = $u;
            }
        } catch (\Throwable) {}
        return $this->lastUrl;
    }

    public function evaluate(string $expression, array $args = [], ?float $timeoutSec = null, ?int $contextId = null): mixed
    {
        $trimmed = ltrim($expression);
        $isFn = (bool)preg_match('/^(?:async\s+)?(?:function\b|\([^)]*\)\s*=>|[a-zA-Z_$][\w$]*\s*=>)/', $trimmed);
        if ($args || $isFn) {
            $encoded = array_map(fn($a) => json_encode($a, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $args);
            $expr = '(' . $expression . ')(' . implode(',', $encoded) . ')';
        } else {
            $expr = $expression;
        }

        $params = [
            'expression' => $expr,
            'returnByValue' => true,
            'awaitPromise' => true,
            'userGesture' => true,
        ];
        if ($contextId !== null) {
            $params['contextId'] = $contextId;
        }
        $res = $this->send('Runtime.evaluate', $params, $timeoutSec);
        if (isset($res['exceptionDetails'])) {
            $desc = $res['exceptionDetails']['exception']['description']
                ?? $res['exceptionDetails']['text']
                ?? 'JS evaluation exception';
            throw new \RuntimeException($desc);
        }
        return $res['result']['value'] ?? null;
    }

    public function getFrameEntries(): array
    {
        $entries = [['frameId' => 'main', 'contextId' => null, 'isMain' => true, 'offset' => ['x' => 0.0, 'y' => 0.0]]];
        try {
            $tree = $this->send('Page.getFrameTree', [], 5.0);
            $mainId = (string)($tree['frameTree']['frame']['id'] ?? '');
            $children = $tree['frameTree']['childFrames'] ?? [];
            $collect = function (array $nodes) use (&$collect, &$entries, $mainId): void {
                foreach ($nodes as $n) {
                    $fid = (string)($n['frame']['id'] ?? '');
                    if ($fid !== '' && $fid !== $mainId && isset($this->frameContexts[$fid])) {
                        $off = $this->getFrameOffset($fid);
                        $entries[] = [
                            'frameId' => $fid,
                            'contextId' => $this->frameContexts[$fid],
                            'isMain' => false,
                            'offset' => $off,
                        ];
                    }
                    if (!empty($n['childFrames'])) {
                        $collect($n['childFrames']);
                    }
                }
            };
            $collect($children);
        } catch (\Throwable) {}
        return $entries;
    }

    private function getFrameOffset(string $frameId): array
    {
        try {
            $owner = $this->send('DOM.getFrameOwner', ['frameId' => $frameId], 3.0);
            $backendNodeId = $owner['backendNodeId'] ?? null;
            if (!$backendNodeId) {
                return ['x' => 0.0, 'y' => 0.0];
            }
            $box = $this->send('DOM.getBoxModel', ['backendNodeId' => $backendNodeId], 3.0);
            $content = $box['model']['content'] ?? null;
            if (is_array($content) && count($content) >= 2) {
                return ['x' => (float)$content[0], 'y' => (float)$content[1]];
            }
        } catch (\Throwable) {}
        return ['x' => 0.0, 'y' => 0.0];
    }

    public function getCookies(?string $origin = null): array
    {
        $params = $origin ? ['urls' => [$origin]] : [];
        $res = $this->send('Network.getCookies', $params, 5.0);
        return is_array($res['cookies'] ?? null) ? $res['cookies'] : [];
    }

    public function deleteCookies(array $cookies): void
    {
        foreach ($cookies as $c) {
            if (empty($c['name'])) {
                continue;
            }
            $p = ['name' => (string)$c['name']];
            if (!empty($c['domain'])) {
                $p['domain'] = (string)$c['domain'];
            }
            if (!empty($c['path'])) {
                $p['path'] = (string)$c['path'];
            }
            try {
                $this->send('Network.deleteCookies', $p, 3.0);
            } catch (\Throwable) {}
        }
    }

    public function clearDataForOrigin(string $origin, string $storageTypes = 'cookies,local_storage,indexeddb,cache_storage,service_workers'): void
    {
        $this->send('Storage.clearDataForOrigin', [
            'origin' => $origin,
            'storageTypes' => $storageTypes,
        ], 5.0);
    }

    public function captureJpeg(int $quality = 65): string
    {
        $res = $this->send('Page.captureScreenshot', [
            'format' => 'jpeg',
            'quality' => $quality,
            'fromSurface' => true,
        ], 15.0);
        $b64 = (string)($res['data'] ?? '');
        if ($b64 === '') {
            throw new \RuntimeException('Empty screenshot from CDP');
        }
        return (string)base64_decode($b64, true);
    }

    public function screenshotPng(): string
    {
        $res = $this->send('Page.captureScreenshot', [
            'format' => 'png',
            'fromSurface' => true,
        ], 15.0);
        return (string)base64_decode((string)($res['data'] ?? ''), true);
    }

    public function screenshotClipJpeg(float $x, float $y, float $w, float $h, int $quality = 78): string
    {
        $res = $this->send('Page.captureScreenshot', [
            'format' => 'jpeg',
            'quality' => $quality,
            'fromSurface' => true,
            'clip' => [
                'x' => max(0.0, $x),
                'y' => max(0.0, $y),
                'width' => max(1.0, $w),
                'height' => max(1.0, $h),
                'scale' => 1,
            ],
        ], 15.0);
        $data = (string)($res['data'] ?? '');
        return $data !== '' ? (string)base64_decode($data, true) : '';
    }

    public function touchStart(float $x, float $y): void
    {
        $this->send('Input.dispatchTouchEvent', [
            'type' => 'touchStart',
            'touchPoints' => [['x' => $x, 'y' => $y, 'radiusX' => 6, 'radiusY' => 6, 'force' => 1, 'id' => 1]],
        ], 3.0);
    }

    public function touchMove(float $x, float $y): void
    {
        $this->send('Input.dispatchTouchEvent', [
            'type' => 'touchMove',
            'touchPoints' => [['x' => $x, 'y' => $y, 'radiusX' => 6, 'radiusY' => 6, 'force' => 1, 'id' => 1]],
        ], 3.0);
    }

    public function touchEnd(): void
    {
        $this->send('Input.dispatchTouchEvent', [
            'type' => 'touchEnd',
            'touchPoints' => [],
        ], 3.0);
    }

    public function tap(float $x, float $y): void
    {
        $this->touchStart($x, $y);
        usleep(45_000);
        $this->touchEnd();
    }

    public function mouseMove(float $x, float $y): void
    {
        $this->send('Input.dispatchMouseEvent', ['type' => 'mouseMoved', 'x' => $x, 'y' => $y], 3.0);
    }

    public function mouseDown(float $x, float $y): void
    {
        $this->send('Input.dispatchMouseEvent', ['type' => 'mousePressed', 'x' => $x, 'y' => $y, 'button' => 'left', 'clickCount' => 1], 3.0);
    }

    public function mouseUp(float $x, float $y): void
    {
        $this->send('Input.dispatchMouseEvent', ['type' => 'mouseReleased', 'x' => $x, 'y' => $y, 'button' => 'left', 'clickCount' => 1], 3.0);
    }

    public function mouseClick(float $x, float $y): void
    {
        $this->mouseMove($x, $y);
        $this->mouseDown($x, $y);
        usleep(45_000);
        $this->mouseUp($x, $y);
    }

    public function pressKey(string $key, int $modifiers = 0): void
    {
        $codeMap = [
            'Enter' => ['code' => 'Enter', 'vk' => 13, 'text' => "\r"],
            'Backspace' => ['code' => 'Backspace', 'vk' => 8, 'text' => ''],
            'Escape' => ['code' => 'Escape', 'vk' => 27, 'text' => ''],
            'a' => ['code' => 'KeyA', 'vk' => 65, 'text' => 'a'],
            'A' => ['code' => 'KeyA', 'vk' => 65, 'text' => 'a'],
        ];
        $meta = $codeMap[$key] ?? ['code' => $key, 'vk' => ord($key[0] ?? "\0"), 'text' => strlen($key) === 1 ? $key : ''];
        $base = [
            'key' => $key,
            'code' => $meta['code'],
            'windowsVirtualKeyCode' => $meta['vk'],
            'modifiers' => $modifiers,
        ];
        if ($meta['text'] !== '' && $modifiers === 0) {
            $base['text'] = $meta['text'];
        }
        $this->send('Input.dispatchKeyEvent', array_merge(['type' => 'keyDown'], $base), 3.0);
        $this->send('Input.dispatchKeyEvent', array_merge(['type' => 'keyUp'], $base), 3.0);
    }

    public function insertText(string $text): void
    {
        $this->send('Input.insertText', ['text' => $text], 5.0);
    }

    public function close(): void
    {
        $this->ws->close();
    }
}
