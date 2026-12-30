<?php

namespace App\Worker;

use App\Worker\Cdp\CdpPage;

class WinGo
{
    public const HISTORY_URLS = [
        'WinGo_30S' => 'https://draw.ar-lottery01.com/WinGo/WinGo_30S/GetHistoryIssuePage.json',
        'WinGo_1M'  => 'https://draw.ar-lottery01.com/WinGo/WinGo_1M/GetHistoryIssuePage.json',
        'WinGo_3M'  => 'https://draw.ar-lottery01.com/WinGo/WinGo_3M/GetHistoryIssuePage.json',
        'WinGo_5M'  => 'https://draw.ar-lottery01.com/WinGo/WinGo_5M/GetHistoryIssuePage.json',
    ];

    public static function fetchHistory(string $gameCode = 'WinGo_30S', ?CdpPage $page = null, ?Logger $log = null): array
    {
        $url = self::HISTORY_URLS[$gameCode] ?? self::HISTORY_URLS['WinGo_30S'];
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 3,
            CURLOPT_CONNECTTIMEOUT => 2,
            CURLOPT_HTTPHEADER => [
                'User-Agent: Mozilla/5.0 (Linux; Android 13; Pixel 7) AppleWebKit/537.36 Chrome/124.0.0.0 Mobile Safari/537.36',
                'Accept: application/json, text/plain, */*',
            ],
        ]);
        $res = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);

        if (is_string($res) && $code >= 200 && $code < 300) {
            $data = json_decode($res, true);
            $raw = $data['data']['list'] ?? ($data['list'] ?? ($data['data'] ?? []));
            if (is_array($raw)) {
                $list = [];
                foreach ($raw as $it) {
                    if (!is_array($it)) {
                        continue;
                    }
                    $issue = (string)($it['issueNumber'] ?? $it['issue'] ?? $it['period'] ?? $it['issueNo'] ?? $it['periodId'] ?? '');
                    $numRaw = $it['number'] ?? $it['result'] ?? $it['openNum'] ?? $it['openCode'] ?? null;
                    if ($issue !== '' && is_numeric($numRaw)) {
                        $list[] = ['issue' => $issue, 'number' => (int)$numRaw];
                    }
                }
                if ($list) {
                    usort($list, fn($a, $b) => strcmp($b['issue'], $a['issue']));
                    return $list;
                }
            }
        } elseif ($log !== null) {
            $log->warn('history json failed, using DOM:', $err !== '' ? $err : "HTTP {$code}");
        }

        if ($page === null || $page->isClosed()) {
            return [];
        }
        $domJs = <<<'JS'
() => {
  const out = [];
  const rows = Array.from(document.querySelectorAll('tr, li, div'));
  for (const r of rows) {
    if (r.children.length > 4) continue;
    const txt = (r.innerText || '').replace(/\s+/g, ' ').trim();
    const m = txt.match(/(\d{12,22})\s+([0-9])(?:\s+(Big|Small))?/i);
    if (m) out.push({ issue: m[1], number: Number(m[2]) });
  }
  const seen = new Set();
  const uniq = [];
  for (const x of out) {
    if (seen.has(x.issue)) continue;
    seen.add(x.issue);
    uniq.push(x);
  }
  uniq.sort((a, b) => (a.issue < b.issue ? 1 : a.issue > b.issue ? -1 : 0));
  return uniq.slice(0, 30);
}
JS;
        try {
            $res = $page->evaluate($domJs, [], 4.0);
            return is_array($res) ? $res : [];
        } catch (\Throwable) {
            return [];
        }
    }

    public static function getTimeLeft(CdpPage $page): ?int
    {
        $js = <<<'JS'
() => {
  const parse = (raw) => {
    const t = String(raw || '').replace(/\s+/g, '');
    const m = t.match(/(\d{1,2}):(\d{2})/);
    if (m) return Number(m[1]) * 60 + Number(m[2]);
    return null;
  };
  const all = Array.from(document.querySelectorAll('div, span, p'));
  for (const el of all) {
    const txt = el.innerText || '';
    if (!/time\s*remaining/i.test(txt) || txt.length > 200) continue;
    const idx = txt.search(/time\s*remaining/i);
    const v = parse(txt.slice(idx + 'time remaining'.length));
    if (v !== null && v >= 0 && v <= 300) return v;
  }
  for (const el of all) {
    if (el.children.length > 0) continue;
    const r = el.getBoundingClientRect();
    if (r.width === 0 || r.height === 0) continue;
    const t = (el.innerText || '').trim();
    const m = t.match(/^(\d{1,2}):(\d{2})$/);
    if (m && Number(m[1]) <= 5) return Number(m[1]) * 60 + Number(m[2]);
  }
  return null;
}
JS;
        try {
            $v = $page->evaluate($js, [], 3.0);
            return is_numeric($v) ? (int)$v : null;
        } catch (\Throwable) {
            return null;
        }
    }

    public static function getBalance(CdpPage $page): ?float
    {
        $js = <<<'JS'
async () => {
  try {
    const headers = { 'Accept': 'application/json, text/plain, */*' };
    try {
      for (let i = 0; i < localStorage.length; i++) {
        const k = localStorage.key(i);
        const v = localStorage.getItem(k);
        if (/token|auth|jwt/i.test(k) && v && v.length > 10) {
          headers['Authorization'] = 'Bearer ' + v.replace(/^["']|["']$/g, '');
          break;
        }
      }
    } catch (_) {}
    const r = await fetch('/api/Lottery/GetBalance', { method: 'GET', credentials: 'include', headers });
    const text = await r.text();
    let j = null;
    try { j = JSON.parse(text); } catch (_) {}
    window.__cpabBalanceRaw = { status: r.status, body: text.slice(0, 1000) };
    const tryNum = (v) => { if (v === null || v === undefined || v === '') return null; const n = Number(v); return Number.isNaN(n) ? null : n; };
    const BAL_KEYS = [
      'balance','money','amount','wallet','coins','coin','point','points',
      'user_balance','userBalance','money_balance','moneyBalance',
      'avail_money','availMoney','available_balance','availableBalance',
      'total_money','totalMoney','total_balance','totalBalance',
      'account_balance','accountBalance','current_balance','currentBalance',
      'remain_balance','remainBalance','user_money','userMoney',
      'user_amount','userAmount','funds','credit','credits',
      'user_coin','userCoin','coin_balance','coinBalance','avail','available'
    ];
    const findBalance = (obj, depth = 0) => {
      if (depth > 4 || !obj || typeof obj !== 'object') return null;
      for (const k of BAL_KEYS) {
        if (k in obj) {
          const n = tryNum(obj[k]);
          if (n !== null && n >= 0) return n;
        }
      }
      for (const k in obj) {
        const v = obj[k];
        if (v && typeof v === 'object' && !Array.isArray(v)) {
          const rb = findBalance(v, depth + 1);
          if (rb !== null) return rb;
        }
      }
      return null;
    };
    if (j) {
      const bal = findBalance(j);
      if (bal !== null) return bal;
    }
  } catch (e) {
    window.__cpabBalanceRaw = { error: String(e) };
  }
  const txt = document.body ? (document.body.innerText || '') : '';
  const m = txt.match(/₹\s*([\d,]+(?:\.\d+)?)/);
  if (m) {
    const n = Number(m[1].replace(/,/g, ''));
    if (!Number.isNaN(n)) return n;
  }
  return null;
}
JS;
        try {
            $v = $page->evaluate($js, [], 6.0);
            return is_numeric($v) ? (float)$v : null;
        } catch (\Throwable) {
            return null;
        }
    }

    public static function placeBet(CdpPage $page, string $choice, int|float $amount, ?Logger $log = null): array
    {
        $safeAmt = max(1, (int)round((float)$amount));
        if ($safeAmt !== (int)$amount && $log !== null) {
            $log->warn("placeBet: amount {$amount} → rounded to {$safeAmt}");
        }
        $js = <<<'JS'
async (targetVal, amt) => {
  const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
  const visible = (el) => {
    if (!el) return false;
    const r = el.getBoundingClientRect();
    if (r.width === 0 || r.height === 0) return false;
    const st = getComputedStyle(el);
    return st.visibility !== 'hidden' && st.display !== 'none' && st.opacity !== '0';
  };
  const dispatchForceClick = (node) => {
    if (!node || typeof node.dispatchEvent !== 'function') return;
    const opts = { bubbles: true, cancelable: true, view: window };
    for (const type of ['pointerdown','mousedown','touchstart','pointerup','mouseup','touchend','click']) {
      let ev;
      try {
        if (type.startsWith('pointer') && typeof window.PointerEvent === 'function') ev = new PointerEvent(type, opts);
        else if (type.startsWith('touch') && typeof window.TouchEvent === 'function') ev = new TouchEvent(type, opts);
        else if (typeof window.MouseEvent === 'function') ev = new MouseEvent(type, opts);
        else ev = new Event(type, opts);
      } catch (_) { ev = new Event(type, opts); }
      node.dispatchEvent(ev);
    }
  };
  const normalize = (s) => String(s || '').replace(/\s+/g, ' ').trim().toUpperCase();
  const want = normalize(targetVal);
  const targetAmt = Math.max(1, Math.round(Number(amt) || 1));

  const leftover = Array.from(document.querySelectorAll('div')).find(
    (d) => visible(d) && (d.innerText || '').toLowerCase().includes('total amount')
  );
  if (leftover) {
    const cancel = Array.from(document.querySelectorAll('button, div, span')).find(
      (el) => visible(el) && /^(cancel|close)$/i.test((el.innerText || '').trim())
    );
    if (cancel) { dispatchForceClick(cancel); await sleep(300); }
  }

  const all = Array.from(document.querySelectorAll('button, div, span, p, a, label, [role="button"]')).filter(visible);
  const targetBtn =
    all.find((el) => el.children.length === 0 && normalize(el.innerText || el.textContent) === want) ||
    all.find((el) => normalize(el.innerText || el.textContent) === want);
  if (!targetBtn) return { ok: false, reason: 'size button not found' };

  dispatchForceClick(targetBtn);
  await sleep(500);

  let modalEl = null;
  for (let i = 0; i < 25; i++) {
    const cands = Array.from(document.querySelectorAll('div')).filter((d) => {
      if (!visible(d)) return false;
      const t = (d.innerText || '').toLowerCase();
      return t.includes('total amount') && (t.includes('quantity') || t.includes('balance'));
    });
    if (cands.length) {
      cands.sort((a, b) => (a.getBoundingClientRect().width * a.getBoundingClientRect().height) - (b.getBoundingClientRect().width * b.getBoundingClientRect().height));
      modalEl = cands[0];
      break;
    }
    await sleep(150);
  }
  if (!modalEl) return { ok: false, reason: 'bet modal not found' };

  const getTotalShown = () => {
    const txts = Array.from(modalEl.querySelectorAll('div, span, button'))
      .filter(visible)
      .map((e) => (e.innerText || '').replace(/\s+/g, ' ').trim())
      .filter((t) => /total\s*amount/i.test(t));
    if (!txts.length) return NaN;
    const m = txts[txts.length - 1].match(/₹\s*([\d,.]+)/);
    return m ? Number(m[1].replace(/,/g, '')) : NaN;
  };
  const findStepper = () => {
    const plus = Array.from(modalEl.querySelectorAll('button, div, span')).find((el) => visible(el) && (el.innerText || '').trim() === '+');
    const minus = Array.from(modalEl.querySelectorAll('button, div, span')).find((el) => visible(el) && /^[-−]$/.test((el.innerText || '').trim()));
    let area = null;
    if (plus && minus) { let p = plus.parentElement; while (p && !p.contains(minus)) p = p.parentElement; area = p || modalEl; }
    return { plus, minus, area };
  };
  const getQty = () => {
    const { plus, minus, area } = findStepper();
    const scope = area || modalEl;
    const inp = Array.from(scope.querySelectorAll('input')).find((el) => visible(el));
    if (inp) { const v = Number(String(inp.value || '').trim()); if (!Number.isNaN(v) && v > 0) return v; }
    if (plus && minus) {
      const pR = plus.getBoundingClientRect(), mR = minus.getBoundingClientRect();
      const nums = Array.from(scope.querySelectorAll('div, span, p')).filter((el) => {
        if (!visible(el) || el === plus || el === minus || plus.contains(el) || minus.contains(el)) return false;
        if (!/^\d+$/.test((el.innerText || '').trim())) return false;
        const cx = el.getBoundingClientRect().left + el.getBoundingClientRect().width / 2;
        return cx > mR.right - 5 && cx < pR.left + 5;
      });
      if (nums.length) { const v = Number((nums[0].innerText || '').trim()); if (!Number.isNaN(v)) return v; }
    }
    return NaN;
  };
  const clickPreset = async (val) => {
    const lbl = Array.from(modalEl.querySelectorAll('div, span, p')).find((el) => visible(el) && /^balance$/i.test((el.innerText || '').trim()));
    const scope = lbl && lbl.parentElement ? lbl.parentElement : modalEl;
    const cands = Array.from(scope.querySelectorAll('button, div, span')).filter((el) => visible(el) && el.children.length === 0 && (el.innerText || '').trim() === String(val));
    for (const el of cands) {
      const row = el.parentElement;
      if (row && Array.from(row.children).some((c) => (c.innerText || '').trim() === '+')) continue;
      dispatchForceClick(el);
      await sleep(250);
      return true;
    }
    return false;
  };

  let ok = false;
  if (await clickPreset(targetAmt)) {
    if (Math.abs(getTotalShown() - targetAmt) < 0.5) ok = true;
  }
  if (!ok) {
    const inputs = Array.from(modalEl.querySelectorAll('input')).filter((el) => visible(el) && !el.disabled);
    const inp = inputs.find((el) => /^\d+$/.test(String(el.value || '').trim())) || inputs[0];
    if (inp) {
      inp.focus();
      Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value').set.call(inp, String(targetAmt));
      inp.dispatchEvent(new Event('input', { bubbles: true }));
      inp.dispatchEvent(new Event('change', { bubbles: true }));
      inp.dispatchEvent(new Event('blur', { bubbles: true }));
      await sleep(250);
      if (Math.abs(getTotalShown() - targetAmt) < 0.5) ok = true;
    }
  }
  if (!ok) {
    const { plus, minus } = findStepper();
    if (plus && minus) {
      for (let i = 0; i < 150; i++) {
        if (Math.abs(getTotalShown() - targetAmt) < 0.5) { ok = true; break; }
        const cur = getQty();
        if (Number.isNaN(cur)) break;
        if (cur < targetAmt) dispatchForceClick(plus);
        else if (cur > targetAmt) dispatchForceClick(minus);
        else break;
        await sleep(100);
      }
    }
  }
  await sleep(150);
  const finalTotal = getTotalShown();
  if (Number.isNaN(finalTotal) || Math.abs(finalTotal - targetAmt) > 0.5) {
    const cancel = Array.from(modalEl.querySelectorAll('button, div, span')).find((el) => visible(el) && /^(cancel|close)$/i.test((el.innerText || '').trim()));
    if (cancel) dispatchForceClick(cancel);
    await sleep(200);
    return { ok: false, reason: 'amount mismatch', want: targetAmt, shownTotal: finalTotal, qty: getQty() };
  }
  const confirms = Array.from(modalEl.querySelectorAll('button, div, span')).filter((el) => typeof el.innerText === 'string' && el.innerText.toLowerCase().includes('total amount') && visible(el));
  const confirmBtn = confirms[confirms.length - 1];
  if (!confirmBtn) return { ok: false, reason: 'confirm button not found', shownTotal: finalTotal };
  dispatchForceClick(confirmBtn);
  if (confirmBtn.parentElement) dispatchForceClick(confirmBtn.parentElement);
  await sleep(500);
  const stillOpen = Array.from(document.querySelectorAll('div, span, button')).some((el) => visible(el) && (el.innerText || '').toLowerCase().includes('total amount'));
  if (stillOpen) return { ok: false, amount: targetAmt, stillOpen: true, reason: 'bet modal still open after confirm' };
  return { ok: true, amount: targetAmt };
}
JS;
        try {
            $res = $page->evaluate($js, [$choice, $safeAmt], 25.0);
            return is_array($res) ? $res : ['ok' => false, 'reason' => 'invalid placeBet response'];
        } catch (\Throwable $e) {
            return ['ok' => false, 'reason' => $e->getMessage()];
        }
    }
}
