<?php

namespace App\Worker;

use App\Worker\Cdp\CdpPage;

/**
 * Locates the visible verification widget bounding box and image solely
 * so the web UI can display it for manual user interaction.
 */
class CaptchaBox
{
    public const TEXT_KEYS = [
        'holdandslide', 'slidetoverify', 'slide', '>>', '>>>', '»', '›', 'drag',
        'verify', 'verification', 'security', 'puzzle',
        '向右', '拖动', '验证', '请按住滑块', '完成验证', '滑块', '拼图', '安全验证', '点击完成', '请完成',
    ];

    public const BAR_SELECTORS = [
        '.slider-btn', '.slide-btn', '.slide-verify-slider-btn', '.verify-move-block', '.captcha-slider-btn',
        '.van-slider', '.drag-btn', '.slider-handle', '.captcha-slider',
        '[role="slider"]', 'input[type="range"]',
        '.geetest_slider_button', '.nc_iconfont', '.yidun_slider', '.verify-bar', '.slide-bar',
        '[class*="slider"]', '[class*="slide-verify"]', '[class*="captcha"]', '[class*="verify"]', '[class*="drag"]',
        '[id*="slider"]', '[id*="captcha"]', '[id*="verify"]',
    ];

    private const FIND_BOX_JS = <<<'JS'
(textKeys, barSelectors) => {
  try { document.querySelectorAll('[data-cpab-img]').forEach((el) => el.removeAttribute('data-cpab-img')); } catch (_) {}
  const vis = (el) => {
    if (!el) return false;
    const r = el.getBoundingClientRect();
    if (r.width < 8 || r.height < 8) return false;
    const st = getComputedStyle(el);
    return st.visibility !== 'hidden' && st.display !== 'none' && st.opacity !== '0';
  };
  const norm = (s) => String(s || '').replace(/\s+/g, '').toLowerCase();

  let sliderBar = null;
  let source = '';
  const all = Array.from(document.querySelectorAll('div, span, button, p, a, label, input'));

  for (const el of all) {
    if (!vis(el)) continue;
    const txt = (el.innerText || el.textContent || '').replace(/\s+/g, ' ').toLowerCase();
    if (!/hold\s*and\s*slide|slide\s*to\s*verify|向右滑动|拖动滑块|请按住滑块/i.test(txt)) continue;
    let p = el;
    for (let i = 0; i < 6 && p.parentElement; i++) {
      const r = p.getBoundingClientRect();
      if (r.width >= 120 && r.width <= 500 && r.height >= 28 && r.height <= 90) {
        sliderBar = p; source = 'text-direct'; break;
      }
      p = p.parentElement;
    }
    if (sliderBar) break;
  }

  if (!sliderBar) {
    for (const key of textKeys) {
      for (const el of all) {
        if (!vis(el)) continue;
        const t = norm(el.innerText || el.textContent || el.value || '');
        if (!t) continue;
        const match = ['>>', '>>>', '»', '›', 'drag'].includes(key) ? (t === key || t.includes(key)) : t.includes(key);
        if (!match) continue;
        let p = el, foundBar = null;
        for (let i = 0; i < 7 && p.parentElement; i++) {
          const pr = p.getBoundingClientRect();
          if (pr.width >= 120 && pr.height >= 24 && pr.height <= 110 && pr.width > pr.height * 1.8) { foundBar = p; break; }
          p = p.parentElement;
        }
        if (foundBar) { sliderBar = foundBar; source = 'text:' + key; break; }
      }
      if (sliderBar) break;
    }
  }

  if (!sliderBar) {
    for (const sel of barSelectors) {
      const cands = Array.from(document.querySelectorAll(sel)).filter((el) => {
        if (!vis(el)) return false;
        const r = el.getBoundingClientRect();
        return r.width >= 100 && r.height >= 20 && r.height <= 120;
      });
      if (cands.length) {
        cands.sort((a, b) => {
          const ra = a.getBoundingClientRect(), rb = b.getBoundingClientRect();
          const sa = ra.width * ra.height + (a.getAttribute('role') === 'slider' ? 5000 : 0);
          const sb = rb.width * rb.height + (b.getAttribute('role') === 'slider' ? 5000 : 0);
          return sb - sa;
        });
        sliderBar = cands[0]; source = 'sel:' + sel; break;
      }
    }
  }

  if (!sliderBar) {
    const cands = all.filter((el) => {
      if (!vis(el)) return false;
      const r = el.getBoundingClientRect();
      if (r.width < 120 || r.height < 24 || r.height > 90) return false;
      const st = getComputedStyle(el);
      const cls = String(el.className || '') + ' ' + String(el.id || '');
      return st.cursor === 'pointer' || /slide|slider|drag|verify|captcha|handle|btn|thumb/i.test(cls) || el.getAttribute('role') === 'slider';
    });
    if (cands.length) {
      cands.sort((a, b) => { const ra = a.getBoundingClientRect(), rb = b.getBoundingClientRect(); return rb.width * rb.height - ra.width * ra.height; });
      sliderBar = cands[0]; source = 'heuristic';
    }
  }

  let modalBox = null;
  if (!sliderBar) {
    const cands = all.filter((el) => {
      if (!vis(el)) return false;
      const r = el.getBoundingClientRect();
      if (r.width < 150 || r.width > 460 || r.height < 60 || r.height > 380) return false;
      const cls = String(el.className || '') + ' ' + String(el.id || '');
      const txt = (el.innerText || '').toLowerCase();
      const looksCaptcha = /captcha|verify|puzzle|slide|modal|dialog|popup/i.test(cls) || /captcha|verify|slide|puzzle|验证|滑块|拼图/i.test(txt);
      const hasCanvasOrImg = el.querySelector && (el.querySelector('canvas') || el.querySelector('img'));
      return looksCaptcha || (hasCanvasOrImg && /modal|dialog|popup|captcha|verify/i.test(cls));
    });
    if (cands.length) {
      cands.sort((a, b) => { const ra = a.getBoundingClientRect(), rb = b.getBoundingClientRect(); return rb.width * rb.height - ra.width * ra.height; });
      modalBox = cands[0]; source = 'modal-fallback';
    }
  }

  if (!sliderBar && !modalBox) return null;

  let barRect = sliderBar ? sliderBar.getBoundingClientRect() : modalBox.getBoundingClientRect();
  if (!sliderBar && modalBox) {
    const mr = modalBox.getBoundingClientRect();
    barRect = { left: mr.left + 8, top: mr.bottom - 46, width: Math.max(120, mr.width - 16), height: 38 };
  }

  let imgBox = modalBox || null;
  if (!imgBox) {
    const cands = Array.from(document.querySelectorAll('img, canvas, div, span')).filter((el) => {
      if (!vis(el)) return false;
      const r = el.getBoundingClientRect();
      if (r.width < 120 || r.height < 55 || r.height > 320) return false;
      if (r.bottom > barRect.top + 60 || r.bottom < barRect.top - 360) return false;
      if (r.right < barRect.left - 60 || r.left > barRect.right + 60) return false;
      return true;
    });
    if (cands.length) {
      const score = (el) => {
        const r = el.getBoundingClientRect(); let sc = 0;
        const st = getComputedStyle(el);
        if (el.tagName === 'IMG' || el.tagName === 'CANVAS') sc += 1000;
        if (/url\(/i.test(st.backgroundImage || '')) sc += 800;
        sc -= Math.abs(r.width - barRect.width) * 2;
        sc -= Math.abs(r.bottom - barRect.top) * 1.5;
        if (r.height > 250) sc -= (r.height - 250) * 4;
        sc += Math.min(200, (r.width * r.height) / 4000);
        return sc;
      };
      cands.sort((a, b) => score(b) - score(a));
      imgBox = cands[0];
    }
  }

  let tagTarget = imgBox || modalBox || null;
  try {
    if (tagTarget) {
      let p = tagTarget.parentElement;
      for (let i = 0; i < 4 && p; i++) {
        const pr = p.getBoundingClientRect();
        if (pr.width > 520 || pr.height > 380) break;
        if (pr.width < barRect.width * 0.8) { p = p.parentElement; continue; }
        const hasOverlayChild = Array.from(p.children || []).some((c) => {
          const cr = c.getBoundingClientRect();
          const cs = getComputedStyle(c);
          return (cs.position === 'absolute' || cs.position === 'fixed' || (cs.clipPath && cs.clipPath !== 'none')) && cr.width >= 16 && cr.height >= 16 && cr.bottom <= barRect.top + 20;
        });
        if (hasOverlayChild && pr.width >= 140) { tagTarget = p; break; }
        p = p.parentElement;
      }
    }
  } catch (_) {}
  if (tagTarget) { try { tagTarget.setAttribute('data-cpab-img', '1'); } catch (_) {} }

  let handleRect = null;
  if (sliderBar) {
    const inner = Array.from(sliderBar.querySelectorAll('div, span, button, i, svg, img, a, input')).filter(vis);
    let handle = inner.find((el) => /^(>>|>>>|»|›|➔|→)$/.test((el.innerText || '').trim()));
    if (!handle) handle = inner.find((el) => { const c = String(el.className || '') + ' ' + String(el.id || ''); return /btn|handle|move|block|thumb|icon|slider|drag/i.test(c) && el.getBoundingClientRect().width < barRect.width * 0.6; });
    if (!handle) {
      const smalls = inner.filter((el) => { const r = el.getBoundingClientRect(); return r.width >= 16 && r.width < barRect.width * 0.5 && r.height >= 16; });
      smalls.sort((a, b) => a.getBoundingClientRect().left - b.getBoundingClientRect().left);
      handle = smalls[0] || sliderBar.firstElementChild || sliderBar;
    }
    let hRect = handle ? handle.getBoundingClientRect() : null;
    if (!hRect || hRect.width > barRect.width * 0.7 || handle === sliderBar) {
      const w = Math.min(48, Math.max(24, barRect.width * 0.22));
      hRect = { left: barRect.left + 4, top: barRect.top + 4, width: w, height: barRect.height - 8 };
    }
    handleRect = { x: hRect.left, y: hRect.top, w: hRect.width, h: hRect.height };
  } else {
    const w = Math.min(46, Math.max(26, barRect.width * 0.22));
    handleRect = { x: barRect.left + 4, y: barRect.top + 4, w, h: barRect.height - 8 };
  }

  const iR = tagTarget ? tagTarget.getBoundingClientRect() : null;
  return {
    source,
    modal: !!modalBox,
    imgReal: !!tagTarget,
    img: iR ? { x: iR.left, y: iR.top, w: iR.width, h: iR.height } : { x: barRect.left, y: Math.max(0, barRect.top - 170), w: barRect.width, h: 166 },
    bar: { x: barRect.left, y: barRect.top, w: barRect.width, h: barRect.height },
    handle: handleRect,
  };
}
JS;

    public static function findBox(CdpPage $page): ?array
    {
        foreach ($page->getFrameEntries() as $entry) {
            try {
                $r = $page->evaluate(self::FIND_BOX_JS, [self::TEXT_KEYS, self::BAR_SELECTORS], 4.0, $entry['contextId']);
                if (!is_array($r)) {
                    continue;
                }
                if (!$entry['isMain']) {
                    $ox = (float)$entry['offset']['x'];
                    $oy = (float)$entry['offset']['y'];
                    foreach (['img', 'bar', 'handle'] as $k) {
                        if (isset($r[$k])) {
                            $r[$k]['x'] += $ox;
                            $r[$k]['y'] += $oy;
                        }
                    }
                }
                return $r;
            } catch (\Throwable) {}
        }
        return null;
    }

    public static function extractDirectImage(CdpPage $page): ?array
    {
        $js = <<<'JS'
() => {
  const el = document.querySelector('[data-cpab-img]');
  if (!el) return null;
  try {
    if (el.tagName === 'CANVAS') return { kind: 'canvas', src: el.toDataURL('image/jpeg', 0.9) };
    if (el.tagName === 'IMG') { const s = el.currentSrc || el.src || ''; return { kind: s.startsWith('data:') ? 'img-data' : 'img-url', src: s }; }
    const bg = getComputedStyle(el).backgroundImage || '';
    const m = bg.match(/url\(["']?(.*?)["']?\)/);
    if (m && m[1]) return { kind: m[1].startsWith('data:') ? 'bg-data' : 'bg-url', src: m[1] };
  } catch (_) {}
  return null;
}
JS;
        foreach ($page->getFrameEntries() as $entry) {
            try {
                $r = $page->evaluate($js, [], 3.0, $entry['contextId']);
                if (is_array($r) && !empty($r['src'])) {
                    return $r;
                }
            } catch (\Throwable) {}
        }
        return null;
    }

    public static function cropImage(CdpPage $page, array $box): array
    {
        $vp = $page->getViewport();
        $vw = (float)($vp['width'] ?? 412);
        $vh = (float)($vp['height'] ?? 915);
        $scroll = ['x' => 0.0, 'y' => 0.0];
        try {
            $s = $page->evaluate('({ x: window.scrollX || 0, y: window.scrollY || 0 })', [], 2.0);
            if (is_array($s)) {
                $scroll = ['x' => (float)($s['x'] ?? 0), 'y' => (float)($s['y'] ?? 0)];
            }
        } catch (\Throwable) {}

        if (!empty($box['imgReal']) && !empty($box['img'])) {
            $pad = 4.0;
            $left = max(0.0, floor((float)$box['img']['x'] - $pad)) + $scroll['x'];
            $top = max(0.0, floor((float)$box['img']['y'] - $pad)) + $scroll['y'];
            $w = min($vw, ceil((float)$box['img']['w'] + $pad * 2));
            $h = min($vh, ceil((float)$box['img']['h'] + $pad * 2));
        } else {
            $bw = max(160.0, min((float)$box['bar']['w'], $vw - 16.0));
            $left = max(0.0, floor((float)$box['bar']['x'])) + $scroll['x'];
            $w = min($vw, ceil($bw));
            $bottom = max(20.0, floor((float)$box['bar']['y'] - 4.0)) + $scroll['y'];
            $guessH = min(220.0, $bottom);
            $top = max(0.0, $bottom - $guessH);
            $h = max(60.0, $bottom - $top);
        }

        try {
            $buf = $page->screenshotClipJpeg($left, $top, $w, $h, 78);
            return ['image' => base64_encode($buf), 'w' => (int)$w, 'h' => (int)$h];
        } catch (\Throwable) {
            return ['image' => '', 'w' => 320, 'h' => 180];
        }
    }
}
