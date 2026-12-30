(function () {
  'use strict';

  const VISIT_KEY = 'cpab_visit_id';
  const START_KEY = 'cpab_visit_start';
  const FLUSH_INTERVAL = 12000;
  const HEARTBEAT_INTERVAL = 25000;

  let visitId = null;
  try { visitId = sessionStorage.getItem(VISIT_KEY); } catch (_) {}
  if (!visitId) {
    visitId = 'v_' + Date.now().toString(36) + '_' + Math.random().toString(36).slice(2, 8);
    try { sessionStorage.setItem(VISIT_KEY, visitId); } catch (_) {}
  }
  let startAt = Date.now();
  try {
    const s = Number(sessionStorage.getItem(START_KEY));
    if (s && Date.now() - s < 6 * 3600 * 1000) startAt = s;
    else sessionStorage.setItem(START_KEY, String(startAt));
  } catch (_) {}

  function parseUA(ua) {
    ua = ua || navigator.userAgent || '';
    const r = { device: 'PC', os: 'Unknown', osVersion: '', browser: 'Unknown', browserVersion: '' };
    if (/iPad/i.test(ua) || (/Android/i.test(ua) && !/Mobile/i.test(ua)) || /Tablet|PlayBook|Silk/i.test(ua)) r.device = 'Tablet';
    else if (/Mobile|Android|iPhone|iPod|Windows Phone/i.test(ua)) r.device = 'Mobile';
    if (/iPhone|iPad|iPod/i.test(ua)) {
      r.os = 'iOS';
      const m = ua.match(/OS\s+([\d_]+)/);
      if (m) r.osVersion = m[1].replace(/_/g, '.');
    } else if (/Android/i.test(ua)) {
      r.os = 'Android';
      const m = ua.match(/Android\s+([\d.]+)/);
      if (m) r.osVersion = m[1];
    } else if (/Windows NT/i.test(ua)) {
      r.os = 'Windows';
      const m = ua.match(/Windows NT\s+([\d.]+)/);
      const vmap = { '10.0': '10/11', '6.3': '8.1', '6.2': '8', '6.1': '7' };
      if (m) r.osVersion = vmap[m[1]] || m[1];
    } else if (/Mac OS X/i.test(ua)) {
      r.os = 'macOS';
      const m = ua.match(/Mac OS X\s+([\d_]+)/);
      if (m) r.osVersion = m[1].replace(/_/g, '.');
    } else if (/CrOS/i.test(ua)) r.os = 'ChromeOS';
    else if (/Linux/i.test(ua)) r.os = 'Linux';

    const browsers = [
      ['Edge', /Edg(?:e|A|iOS)?\/([\d.]+)/],
      ['Opera', /OPR\/([\d.]+)/],
      ['Firefox', /Firefox\/([\d.]+)/],
      ['Samsung', /SamsungBrowser\/([\d.]+)/],
      ['Chrome', /Chrome\/([\d.]+)/],
      ['Safari', /Version\/([\d.]+).*Safari/],
    ];
    for (const [name, re] of browsers) {
      const m = ua.match(re);
      if (m) { r.browser = name; r.browserVersion = String(m[1]).split('.')[0]; break; }
    }
    return r;
  }

  function collectClient() {
    const ua = parseUA(navigator.userAgent);
    const scr = window.screen || {};
    const orient = (scr.orientation && scr.orientation.type) ||
      (scr.width > scr.height ? 'landscape' : 'portrait');
    let tz = '';
    try { tz = Intl.DateTimeFormat().resolvedOptions().timeZone || ''; } catch (_) {}
    return {
      device: ua.device,
      os: ua.os,
      osVersion: ua.osVersion,
      browser: ua.browser,
      browserVersion: ua.browserVersion,
      screen: { w: scr.width || 0, h: scr.height || 0, availW: scr.availWidth || 0, availH: scr.availHeight || 0, colorDepth: scr.colorDepth || 0, orientation: orient },
      viewport: { w: window.innerWidth || 0, h: window.innerHeight || 0 },
      dpr: window.devicePixelRatio || 1,
      language: navigator.language || 'en',
      languages: navigator.languages || [navigator.language],
      timezone: tz,
      platform: navigator.platform || '',
      touch: ('ontouchstart' in window) || (navigator.maxTouchPoints > 0),
      referrer: document.referrer || '',
      userAgent: navigator.userAgent || '',
      pageUrl: location.href,
      title: document.title || '',
    };
  }

  async function send(url, body, useBeacon) {
    try {
      if (useBeacon && navigator.sendBeacon) {
        navigator.sendBeacon(url, JSON.stringify(body));
        return;
      }
      await fetch(url, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body), keepalive: true });
    } catch (_) {}
  }

  let visitSent = false;
  async function sendVisit() {
    if (visitSent) return;
    visitSent = true;
    await send('/api/track/visit', { visitId, startedAt: startAt, ...collectClient() });
  }

  window.__cpabTrackPage = function (name) {
    if (!name) return;
    send('/api/track/page', { visitId, page: String(name), at: Date.now(), url: location.href });
  };

  const clickQueue = [];
  function flushClicks() {
    if (!clickQueue.length) return;
    const batch = clickQueue.splice(0, clickQueue.length);
    send('/api/track/clicks', { visitId, clicks: batch });
  }

  document.addEventListener('click', function (e) {
    try {
      const el = e.target && e.target.closest && e.target.closest('button, a, [role="button"], [data-tab], input[type="submit"]');
      if (!el) return;
      const text = String(el.textContent || el.value || el.id || '').trim().slice(0, 60);
      const page = (typeof window.currentPage !== 'undefined' && window.currentPage) || 'unknown';
      clickQueue.push({ at: Date.now(), text, id: el.id || '', cls: String(el.className || '').slice(0, 80), tag: el.tagName, page });
      if (clickQueue.length >= 8) flushClicks();
    } catch (_) {}
  }, true);

  setInterval(flushClicks, FLUSH_INTERVAL);
  setInterval(function () {
    send('/api/track/heartbeat', { visitId, durationMs: Date.now() - startAt });
  }, HEARTBEAT_INTERVAL);

  window.addEventListener('pagehide', function () {
    send('/api/track/end', { visitId, durationMs: Date.now() - startAt }, true);
    flushClicks();
  });

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', sendVisit);
  } else {
    sendVisit();
  }
})();
