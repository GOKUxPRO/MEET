<?php

namespace App\Worker;

use App\Worker\Cdp\CdpPage;

class Login
{
    public bool $abort = false;

    public function __construct(
        private Logger $log
    ) {}

    public static function normalizeUrl(string $raw): ?string
    {
        $u = trim($raw);
        if ($u === '') {
            return null;
        }
        if (!preg_match('/^https?:\/\//i', $u)) {
            $u = 'https://' . ltrim($u, '/');
        }
        $p = @parse_url($u);
        if (!is_array($p) || empty($p['host']) || !str_contains($p['host'], '.')) {
            return null;
        }
        $hasHash = isset($p['fragment']) && $p['fragment'] !== '';
        $path = $p['path'] ?? '';
        if (!$hasHash && !preg_match('/\/login/i', $path)) {
            return rtrim($u, '/') . '/#/login';
        }
        return $u;
    }

    public static function normalizePhone(string $raw): string
    {
        $s = (string)preg_replace('/[^\d@a-zA-Z.+_-]/', '', trim($raw));
        if (!str_contains($s, '@')) {
            $s = ltrim($s, '+');
            if (strlen($s) === 12 && str_starts_with($s, '91')) {
                $s = substr($s, 2);
            }
            if (strlen($s) === 13 && str_starts_with($s, '091')) {
                $s = substr($s, 3);
            }
        }
        return $s;
    }

    private const PAGE_INFO_JS = <<<'JS'
() => {
  const vis = (el) => {
    if (!el) return false;
    const r = el.getBoundingClientRect();
    if (r.width < 8 || r.height < 8) return false;
    const st = getComputedStyle(el);
    return st.visibility !== 'hidden' && st.display !== 'none' && Number(st.opacity) !== 0;
  };
  const inputs = Array.from(document.querySelectorAll('input')).map((i) => ({
    type: i.type, ph: i.placeholder || '', name: i.name || '', vis: vis(i), valLen: (i.value || '').length
  }));
  const body = document.body ? (document.body.innerText || '') : '';
  const bodyLower = body.toLowerCase();
  const loginBtn = Array.from(document.querySelectorAll('button,div,span,p,a,label'))
    .filter(vis).some((e) => /^(log\s*in|login|sign\s*in)$/i.test((e.innerText || '').trim()));

  const isUsableToken = (raw) => {
    if (!raw) return false;
    let val = String(raw).trim().replace(/^["']|["']$/g, '').replace(/^Bearer\s+/i, '').trim();
    if (!val || val.length <= 10 || /^(null|undefined|false|true|\{\}|\[\])$/i.test(val)) return false;
    if (val.startsWith('{')) {
      try {
        const obj = JSON.parse(val);
        const nested = obj && (obj.token || obj.accessToken || obj.access_token || obj.jwt || obj.value);
        if (typeof nested === 'string') return isUsableToken(nested);
        return false;
      } catch (_) {}
    }
    const parts = val.split('.');
    if (parts.length === 3) {
      try {
        const b64 = parts[1].replace(/-/g, '+').replace(/_/g, '/');
        const padded = b64 + '='.repeat((4 - (b64.length % 4)) % 4);
        const payload = JSON.parse(atob(padded));
        if (payload && typeof payload.exp === 'number') {
          const expMs = payload.exp > 1e12 ? payload.exp : payload.exp * 1000;
          if (expMs <= Date.now()) return false;
        }
      } catch (_) {}
    }
    return true;
  };

  let hasToken = false;
  try {
    for (let i = 0; i < localStorage.length; i++) {
      const k = localStorage.key(i) || '';
      if (/tokenheader|tokentype|tokenexpire|authtype|authmode|authurl|expired/i.test(k)) continue;
      const v = localStorage.getItem(k) || '';
      if (/token|auth|jwt/i.test(k) && isUsableToken(v)) { hasToken = true; break; }
    }
  } catch (_) {}

  const expiredRe = /account login has expired|login has expired|session (?:has )?expired|token (?:has )?expired|please log\s*in again/i;
  const isElementVisible = (el) => {
    if (!el) return false;
    const r = el.getBoundingClientRect();
    if (r.width <= 0 || r.height <= 0) return false;
    let cur = el;
    for (let i = 0; i < 4 && cur && cur.nodeType === 1; i++) {
      const st = getComputedStyle(cur);
      if (st.display === 'none' || st.visibility === 'hidden' || parseFloat(st.opacity) <= 0.05) return false;
      cur = cur.parentElement;
    }
    return true;
  };
  const hasExpiredToast = Array.from(document.querySelectorAll('div,span,p,section,article,li,h1,h2,h3,h4'))
    .some((el) => {
      if (!isElementVisible(el)) return false;
      const t = (el.innerText || '').trim();
      return t.length > 0 && t.length <= 240 && expiredRe.test(t);
    });

  let hasCaptcha = false;
  try {
    if (/hold\s*and\s*slide|slide\s*to\s*verify|captcha|verify\s*slider|向右滑动|拖动滑块|请按住滑块/i.test(bodyLower)) hasCaptcha = true;
  } catch (_) {}

  return {
    url: location.href,
    title: document.title,
    bodyLen: body.trim().length,
    inputs,
    hasPass: inputs.some((i) => i.type === 'password' && i.vis),
    hasLogin: loginBtn,
    hasExpiredToast,
    hasLoggedInSignal: /wallet|balance|deposit|withdraw|logout|WinGo|Lottery|Popular|Casino|Baccarat/i.test(body),
    hasError: /invalid\s*(password|credentials)|wrong\s*password|incorrect\s*password|password\s*error|密码错误|账号或密码|登录失败/i.test(body),
    hasToken,
    hasCaptcha,
  };
}
JS;

    public static function getPageInfo(CdpPage $page): array
    {
        try {
            $res = $page->evaluate(self::PAGE_INFO_JS, [], 5.0);
            return is_array($res) ? $res : [];
        } catch (\Throwable) {
            return [];
        }
    }

    public static function hasExpiredToast(CdpPage $page): bool
    {
        $js = <<<'JS'
() => {
  const expiredRe = /account login has expired|login has expired|session (?:has )?expired|token (?:has )?expired|please log\s*in again/i;
  const isElementVisible = (el) => {
    if (!el) return false;
    const r = el.getBoundingClientRect();
    if (r.width <= 0 || r.height <= 0) return false;
    let cur = el;
    for (let i = 0; i < 4 && cur && cur.nodeType === 1; i++) {
      const st = getComputedStyle(cur);
      if (st.display === 'none' || st.visibility === 'hidden' || parseFloat(st.opacity) <= 0.05) return false;
      cur = cur.parentElement;
    }
    return true;
  };
  return Array.from(document.querySelectorAll('div,span,p,section,article,li,h1,h2,h3,h4'))
    .some((el) => {
      if (!isElementVisible(el)) return false;
      const t = (el.innerText || '').trim();
      return t.length > 0 && t.length <= 240 && expiredRe.test(t);
    });
}
JS;
        try {
            return (bool)$page->evaluate($js, [], 4.0);
        } catch (\Throwable) {
            return false;
        }
    }

    public static function isLoggedInInfo(?array $info): bool
    {
        if (!$info) {
            return false;
        }
        if ((int)($info['bodyLen'] ?? 0) < 30) {
            return false;
        }
        if (!empty($info['hasCaptcha'])) {
            return false;
        }
        if (!empty($info['hasExpiredToast'])) {
            return false;
        }
        if (!empty($info['hasPass'])) {
            return false;
        }
        if (preg_match('/\/login/i', (string)($info['url'] ?? ''))) {
            return false;
        }
        if (!empty($info['hasLogin'])) {
            return false;
        }
        if (!empty($info['hasToken'])) {
            return true;
        }
        return ($info['hasLoggedInSignal'] ?? false) === true;
    }

    private static function originOf(string $url): string
    {
        $p = @parse_url($url);
        if (!is_array($p) || empty($p['scheme']) || empty($p['host'])) {
            return '';
        }
        $port = isset($p['port']) ? ':' . $p['port'] : '';
        return $p['scheme'] . '://' . $p['host'] . $port;
    }

    private static function docKey(string $url): string
    {
        $p = @parse_url($url);
        if (!is_array($p) || empty($p['scheme']) || empty($p['host'])) {
            return '';
        }
        $port = isset($p['port']) ? ':' . $p['port'] : '';
        $path = $p['path'] ?? '';
        $query = isset($p['query']) ? '?' . $p['query'] : '';
        return $p['scheme'] . '://' . $p['host'] . $port . $path . $query;
    }

    public function clearSessionForOrigin(CdpPage $page, string $targetUrl): void
    {
        $origin = self::originOf($targetUrl);
        $curOrigin = self::originOf($page->url());
        if ($origin !== '') {
            try {
                $page->clearDataForOrigin($origin);
            } catch (\Throwable) {}
            try {
                $cookies = $page->getCookies($origin);
                if ($cookies) {
                    $page->deleteCookies($cookies);
                }
            } catch (\Throwable) {}
        }
        if ($origin !== '' && $curOrigin === $origin) {
            try {
                $page->evaluate('() => { try { localStorage.clear(); sessionStorage.clear(); } catch (_) {} }', [], 3.0);
            } catch (\Throwable) {}
        }
    }

    private function findVisibleInputExists(CdpPage $page, string $kind): bool
    {
        $js = <<<'JS'
(k) => {
  const inputs = Array.from(document.querySelectorAll('input'));
  for (const el of inputs) {
    const r = el.getBoundingClientRect();
    const st = getComputedStyle(el);
    const vis = r.width > 8 && r.height > 8 && st.display !== 'none' && st.visibility !== 'hidden' && Number(st.opacity) !== 0 && !el.disabled && !el.readOnly;
    if (!vis) continue;
    const meta = [el.type, el.placeholder, el.name, el.id, el.autocomplete, el.getAttribute('aria-label')].join(' ').toLowerCase();
    const parentText = (el.closest('div, label, form, section')?.innerText || '').toLowerCase();
    if (k === 'password' && el.type === 'password') return true;
    if (k === 'phone') {
      if (['password','checkbox','radio','hidden'].includes(el.type)) continue;
      if (/\+91|country|code/.test(meta) && r.width < 100) continue;
      const isRel = /phone|mobile|tel|number|email|account|user/.test(meta + ' ' + parentText);
      if (isRel || ['tel','number','text'].includes(el.type)) return true;
    }
  }
  return false;
}
JS;
        foreach ($page->getFrameEntries() as $entry) {
            try {
                if ($page->evaluate($js, [$kind], 3.0, $entry['contextId'])) {
                    return true;
                }
            } catch (\Throwable) {}
        }
        return false;
    }

    private function fillVisibleInput(CdpPage $page, string $kind, string $value): bool
    {
        $js = <<<'JS'
(k, val) => {
  const inputs = Array.from(document.querySelectorAll('input'));
  for (const el of inputs) {
    const r = el.getBoundingClientRect();
    const st = getComputedStyle(el);
    const vis = r.width > 8 && r.height > 8 && st.display !== 'none' && st.visibility !== 'hidden' && Number(st.opacity) !== 0 && !el.disabled && !el.readOnly;
    if (!vis) continue;
    const meta = [el.type, el.placeholder, el.name, el.id, el.autocomplete, el.getAttribute('aria-label')].join(' ').toLowerCase();
    const parentText = (el.closest('div, label, form, section')?.innerText || '').toLowerCase();
    let match = false;
    if (k === 'password') match = el.type === 'password';
    if (k === 'phone') {
      if (['password','checkbox','radio','hidden'].includes(el.type)) continue;
      if (/\+91|country|code/.test(meta) && r.width < 100) continue;
      const isRel = /phone|mobile|tel|number|email|account|user/.test(meta + ' ' + parentText);
      match = isRel || ['tel','number','text'].includes(el.type);
    }
    if (!match) continue;
    try { el.scrollIntoView({ block: 'center', inline: 'center' }); } catch (_) {}
    try { el.focus(); } catch (_) {}
    const desc = Object.getOwnPropertyDescriptor(window.HTMLInputElement.prototype, 'value');
    if (desc && desc.set) desc.set.call(el, val);
    else el.value = val;
    el.dispatchEvent(new Event('input', { bubbles: true }));
    el.dispatchEvent(new Event('change', { bubbles: true }));
    el.dispatchEvent(new Event('blur', { bubbles: true }));
    return String(el.value || '') === val;
  }
  return false;
}
JS;
        foreach ($page->getFrameEntries() as $entry) {
            try {
                $ok = (bool)$page->evaluate($js, [$kind, $value], 5.0, $entry['contextId']);
                if ($ok) {
                    $this->log->info("fillVisibleInput({$kind}): ok=true len=" . strlen($value));
                    return true;
                }
            } catch (\Throwable) {}
        }
        $this->log->warn("fillVisibleInput({$kind}): failed or not found");
        return false;
    }

    private function clickLoginButton(CdpPage $page): bool
    {
        $js = <<<'JS'
() => {
  const handles = Array.from(document.querySelectorAll('button, div, span, a, p, input[type="submit"]'));
  for (const el of handles) {
    const r = el.getBoundingClientRect();
    const st = getComputedStyle(el);
    const txt = String(el.innerText || el.value || '').trim();
    const vis = r.width > 20 && r.height > 15 && st.display !== 'none' && st.visibility !== 'hidden' && Number(st.opacity) !== 0;
    if (!vis) continue;
    if (!/^(log\s*in|login|sign\s*in|submit|continue)$/i.test(txt)) continue;
    try { el.scrollIntoView({ block: 'center' }); } catch (_) {}
    try { el.click(); return el.tagName; } catch (_) {}
  }
  return null;
}
JS;
        foreach ($page->getFrameEntries() as $entry) {
            try {
                $tag = $page->evaluate($js, [], 4.0, $entry['contextId']);
                if ($tag) {
                    $this->log->info("login: clicked submit ({$tag})");
                    return true;
                }
            } catch (\Throwable) {}
        }
        return false;
    }

    /**
     * Begins a non-blocking cooperative login session so the single-threaded PHP
     * server can continue serving /api/captcha/*, /api/frame, and /api/cancel-login.
     */
    public function beginLogin(CdpPage $page, string $url, string $user, string $pass): array
    {
        $normalized = self::normalizeUrl($url);
        if ($normalized === null) {
            return ['done' => true, 'result' => ['ok' => false, 'reason' => 'invalid url']];
        }
        $this->abort = false;

        $this->clearSessionForOrigin($page, $normalized);
        $this->log->info('login: clean session started');

        $sameDoc = self::docKey($page->url()) !== '' && self::docKey($page->url()) === self::docKey($normalized);
        $this->log->info('login: goto', $normalized);
        try {
            $page->goto($normalized, 45.0);
            if ($sameDoc) {
                $page->reload(45.0);
            }
        } catch (\Throwable $e) {
            $this->log->warn('login goto warning:', $e->getMessage());
        }

        $now = microtime(true);
        return [
            'done' => false,
            'phase' => 'render',
            'page' => $page,
            'url' => $normalized,
            'user' => $user,
            'pass' => $pass,
            'phaseStart' => $now,
            'nextPollAt' => $now + 0.4,
            'okStreak' => 0,
            'expiredSince' => 0.0,
            'lastLog' => 0.0,
        ];
    }

    /** Advances a cooperative login session by one non-blocking tick. */
    public function stepLogin(array &$ctx): ?array
    {
        if ($this->abort) {
            return ['ok' => false, 'reason' => 'cancelled'];
        }
        $now = microtime(true);
        if ($now < $ctx['nextPollAt']) {
            return null;
        }
        /** @var CdpPage $page */
        $page = $ctx['page'];
        if ($page->isClosed()) {
            return ['ok' => false, 'reason' => 'browser closed'];
        }

        if ($ctx['phase'] === 'render') {
            $info = self::getPageInfo($page);
            $hasVisInput = false;
            foreach (($info['inputs'] ?? []) as $inp) {
                if (!empty($inp['vis'])) {
                    $hasVisInput = true;
                    break;
                }
            }
            if ((int)($info['bodyLen'] ?? 0) > 20 || !empty($info['hasPass']) || $hasVisInput) {
                $this->log->info('page rendered: bodyLen=' . ($info['bodyLen'] ?? 0) . ' url=' . ($info['url'] ?? ''));
                $ctx['phase'] = 'form';
                $ctx['phaseStart'] = $now;
                $ctx['nextPollAt'] = $now + 0.25;
                return null;
            }
            if (($now - $ctx['phaseStart']) > 60.0) {
                try {
                    $page->reload(30.0);
                } catch (\Throwable) {}
                $ctx['phase'] = 'form';
                $ctx['phaseStart'] = $now;
                $ctx['nextPollAt'] = $now + 0.7;
                return null;
            }
            $ctx['nextPollAt'] = $now + 0.3;
            return null;
        }

        if ($ctx['phase'] === 'form') {
            $info = self::getPageInfo($page);
            if (self::isLoggedInInfo($info)) {
                return ['ok' => true, 'url' => $page->url(), 'alreadyLoggedIn' => true];
            }
            $hasUser = $this->findVisibleInputExists($page, 'phone');
            $hasPass = $this->findVisibleInputExists($page, 'password');
            if ($hasUser && $hasPass) {
                $cleanUser = self::normalizePhone($ctx['user']);
                $this->fillVisibleInput($page, 'phone', $cleanUser);
                usleep(200_000);
                $pOk = $this->fillVisibleInput($page, 'password', $ctx['pass']);
                if (!$pOk) {
                    return ['ok' => false, 'reason' => 'password field empty after typing'];
                }
                usleep(200_000);
                if (!$this->clickLoginButton($page)) {
                    try {
                        $page->pressKey('Enter');
                        $this->log->info('login: pressed Enter fallback');
                    } catch (\Throwable) {}
                }
                $this->log->info('login: waiting for verification / dashboard…');
                $ctx['phase'] = 'wait';
                $ctx['phaseStart'] = $now;
                $ctx['nextPollAt'] = $now + 0.5;
                $ctx['okStreak'] = 0;
                $ctx['expiredSince'] = 0.0;
                $ctx['lastLog'] = 0.0;
                return null;
            }
            if (($now - $ctx['phaseStart']) > 20.0) {
                $this->log->warn('login: password input never became visible');
                return ['ok' => false, 'reason' => 'password field not visible on page'];
            }
            $ctx['nextPollAt'] = $now + 0.25;
            return null;
        }

        if ($ctx['phase'] === 'wait') {
            if (($now - $ctx['phaseStart']) > 180.0) {
                return ['ok' => false, 'reason' => 'login timeout'];
            }
            $dbg = self::getPageInfo($page);
            if (self::isLoggedInInfo($dbg)) {
                $ctx['okStreak']++;
                if ($ctx['okStreak'] >= 2) {
                    $u = $page->url();
                    $this->log->info('login: confirmed success | url=', $u);
                    return ['ok' => true, 'url' => $u];
                }
                $ctx['nextPollAt'] = $now + 0.7;
                return null;
            }
            $ctx['okStreak'] = 0;

            if (!empty($dbg['hasError'])) {
                $this->log->warn('login page error detected:', $dbg['url'] ?? '');
                return ['ok' => false, 'reason' => 'Login error — wrong password or account blocked'];
            }
            if (!empty($dbg['hasExpiredToast']) && empty($dbg['hasToken']) && empty($dbg['hasCaptcha'])) {
                if ($ctx['expiredSince'] <= 0.0) {
                    $ctx['expiredSince'] = $now;
                    $this->log->warn('login: expired toast detected — checking if transient');
                } elseif (($now - $ctx['expiredSince']) > 8.0) {
                    return ['ok' => false, 'reason' => 'The account login has expired'];
                }
            } else {
                $ctx['expiredSince'] = 0.0;
            }

            if (($now - $ctx['lastLog']) > 12.0) {
                $ctx['lastLog'] = $now;
                $this->log->info(
                    'login: waiting… url=' . ($dbg['url'] ?? '')
                    . ' hasPass=' . (!empty($dbg['hasPass']) ? 'true' : 'false')
                    . ' hasCaptcha=' . (!empty($dbg['hasCaptcha']) ? 'true' : 'false')
                    . ' bodyLen=' . ($dbg['bodyLen'] ?? 0)
                );
            }
            $ctx['nextPollAt'] = $now + 0.5;
            return null;
        }

        return ['ok' => false, 'reason' => 'unknown login state'];
    }
}
