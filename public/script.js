const $ = (id) => document.getElementById(id);
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

const TAB_TITLES = {
  overview: 'Overview',
  strategy: 'Strategy & Risk',
  signals: 'Signals',
  history: 'History & Logs',
  settings: 'Settings & Live',
};

let authToken = localStorage.getItem('cpab_token') || '';
let currentPage = 'key';
let currentTab = 'overview';
let dryRunMode = false;
let loginRunning = false;
let loginStartTime = 0;
let lastBotState = null;
let lastKnownRounds = -1;
let histFilter = 'all';
let logLevel = 'ALL';
let lastLogLines = [];
let soundEnabled = false;
let balanceTimer = null;
let balanceBusy = false;

async function parseResp(res) {
  const ct = (res.headers.get('content-type') || '').toLowerCase();
  if (ct.includes('application/json')) return res.json();
  const txt = await res.text().catch(() => '');
  return { ok: res.ok, status: res.status, reason: txt.slice(0, 140) || `HTTP ${res.status}` };
}

async function apiGet(u) {
  const res = await fetch(u, {
    cache: 'no-store',
    headers: authToken ? { 'x-cpab-token': authToken } : {},
  });
  return parseResp(res);
}

async function apiPost(u, body) {
  const res = await fetch(u, {
    method: 'POST',
    headers: {
      'Content-Type': 'application/json',
      ...(authToken ? { 'x-cpab-token': authToken } : {}),
    },
    body: JSON.stringify(body || {}),
  });
  return parseResp(res);
}


const NUM_IMG = {
  0: 'https://i.ibb.co/TxwxYKfJ/Picsart-26-06-03-08-43-45-886.png',
  1: 'https://i.ibb.co/FbkMJ6Pr/Picsart-26-06-03-08-43-59-778.png',
  2: 'https://i.ibb.co/0VCnnNpf/Picsart-26-06-03-08-44-09-022.png',
  3: 'https://i.ibb.co/0yTs5ktC/Picsart-26-06-03-08-44-18-798.png',
  4: 'https://i.ibb.co/DPkDXNdv/Picsart-26-06-03-08-44-27-406.png',
  5: 'https://i.ibb.co/Psvp30gR/Picsart-26-06-03-08-44-36-823.png',
  6: 'https://i.ibb.co/gM8cwQdr/Picsart-26-06-03-08-44-46-733.png',
  7: 'https://i.ibb.co/8n1tDGsv/Picsart-26-06-03-08-44-55-679.png',
  8: 'https://i.ibb.co/jPVpJFWP/Picsart-26-06-03-08-45-04-250.png',
  9: 'https://i.ibb.co/ynn8BLQ5/Picsart-26-06-03-08-45-12-589.png',
};
function numImg(n) {
  const k = Number(n);
  return (k >= 0 && k <= 9 && NUM_IMG[k]) ? NUM_IMG[k] : '';
}

function esc(s) {
  return String(s ?? '')
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;');
}

function fmtMoney(v, signed = false) {
  const n = Number(v || 0);
  const abs = Math.abs(n).toFixed(2);
  if (signed) return (n > 0 ? '+₹' : n < 0 ? '-₹' : '₹') + abs;
  return (n < 0 ? '-₹' : '₹') + abs;
}

function fmtUptime(sec) {
  const s = Math.max(0, Math.floor(sec || 0));
  const h = Math.floor(s / 3600);
  const m = Math.floor((s % 3600) / 60);
  if (h > 0) return `${h}h ${m}m`;
  return `${m}m ${s % 60}s`;
}

function toast(text, kind = 'ok') {
  const stack = $('toastStack');
  if (!stack) return;
  const el = document.createElement('div');
  el.className = 'toast ' + kind;
  el.textContent = text;
  stack.appendChild(el);
  setTimeout(() => {
    el.style.opacity = '0';
    el.style.transform = 'translateX(14px)';
    el.style.transition = 'all .2s ease';
    setTimeout(() => el.remove(), 220);
  }, 3200);
}

function showMsg(id, text, kind) {
  const el = $(id);
  if (!el) return;
  el.textContent = text;
  el.className = 'msg ' + (kind === 'err' ? 'err' : 'ok');
}

function updateLicenseUI(lic) {
  window.__license = lic || null;
}

function playChime(won) {
  if (!soundEnabled) return;
  try {
    const AudioCtx = window.AudioContext || window.webkitAudioContext;
    if (!AudioCtx) return;
    const ctx = new AudioCtx();
    const osc = ctx.createOscillator();
    const gain = ctx.createGain();
    osc.type = 'sine';
    osc.frequency.setValueAtTime(won ? 660 : 290, ctx.currentTime);
    osc.frequency.exponentialRampToValueAtTime(won ? 880 : 210, ctx.currentTime + 0.14);
    gain.gain.setValueAtTime(0.08, ctx.currentTime);
    gain.gain.exponentialRampToValueAtTime(0.001, ctx.currentTime + 0.22);
    osc.connect(gain);
    gain.connect(ctx.destination);
    osc.start();
    osc.stop(ctx.currentTime + 0.24);
  } catch (_) {}
}

/* ═══ NAVIGATION ═══ */
function showPage(name) {
  try { if (window.__cpabTrackPage) window.__cpabTrackPage(name); } catch(_) {}
  currentPage = name;
  document.querySelectorAll('.page').forEach((p) => p.classList.remove('active'));
  const target = $('page-' + name);
  if (target) target.classList.add('active');

  if (name === 'login') {
    mirrorFound = false;
    const mc = $('mirrorCard');
    if (mc) /* via overlay */;
    syncMirrorOverlay();
    const lc = $('loginLiveCard');
    if (lc) lc.style.display = 'none';
    setTimeout(() => { try { mirrorFetchOnce(); } catch(_) {} }, 300);
  }

  if (name === 'main') {
    mirrorFound = false;
    mirrorPressing = false;
    syncMirrorOverlay();
    if ($('mirrorOverlay')) $('mirrorOverlay').classList.remove('on');
    setTimeout(() => {
      try { loadSettings(); } catch (_) {}
      try { startBalancePoll(); } catch (_) {}
      try { refreshDraws(); } catch (_) {}
      try { poll(); } catch (_) {}
      switchTab('overview');
    }, 30);
  }
}

function switchTab(tab) {
  try { if (window.__cpabTrackPage) window.__cpabTrackPage('tab:' + (tab || 'overview')); } catch(_) {}
  currentTab = tab || 'overview';
  document.querySelectorAll('.tab-panel').forEach((p) => p.classList.remove('active'));
  const panel = document.getElementById('tab-' + currentTab) || document.getElementById('tab-overview');
  if (panel) panel.classList.add('active');
  document.querySelectorAll('[data-tab]').forEach((btn) => {
    btn.classList.toggle('active', btn.dataset.tab === currentTab);
  });
  const tt = document.getElementById('topbarTitle');
  if (tt) tt.textContent = (typeof TAB_TITLES !== 'undefined' && TAB_TITLES[currentTab]) || 'Overview';
  if (currentTab === 'history' && typeof pollLogs === 'function') pollLogs();
}

/* ═══ AUTH ═══ */
async function checkKey() {
  const input = $('keyInput').value.trim();
  if (!input) return showMsg('keyMsg', 'Please enter your access key', 'err');
  $('btnUnlock').disabled = true;
  try {
    const r = await apiPost('/api/auth/verify', { key: input });
    if (r && r.ok && r.token) {
      authToken = r.token;
      localStorage.setItem('cpab_token', authToken);
      window.__license = r.license || null;
      updateLicenseUI(r.license);
      const ki = document.getElementById('keyInfo');
      if (ki && r.license) {
        const exp = r.license.expiredTime ? new Date(r.license.expiredTime).toLocaleString() : 'not set';
        ki.textContent = 'Key active · Expires: ' + exp + (r.license.remainingDays != null ? ' (' + r.license.remainingDays + 'd left)' : '');
      }
      $('keyMsg').className = 'msg';
      showPage('login');
      toast('Key verified — enter game details', 'ok');
    } else {
      const msg = (r && r.reason) || 'Invalid access key';
      showMsg('keyMsg', msg, 'err');
      if (r && r.license) updateLicenseUI(r.license);
      if (/expired/i.test(msg)) toast('License expired', 'err');
    }
  } catch (e) {
    showMsg('keyMsg', 'Server unreachable: ' + e.message, 'err');
  } finally {
    $('btnUnlock').disabled = false;
  }
}

function logoutToKey() {
  stopLive(true);
  apiPost('/api/stop', {}).catch(() => {});
  localStorage.removeItem('cpab_token');
  authToken = '';
  $('keyInput').value = '';
  showPage('key');
}


/* ═══ DRY RUN / LIVE SWITCH ═══ */
function setDryRun() {
  dryRunMode = false;
  if ($('swLive')) $('swLive').className = 'active-live';
  const eb = $('envBadge');
  if (eb) {
    eb.textContent = 'LIVE';
    eb.className = 'status-pill running';
  }
  if ($('heroBalLabel')) {
    $('heroBalLabel').textContent = 'Wallet Balance';
  }
  if (lastBotState) renderStatus(lastBotState);
}

/* ═══ CAPTCHA MIRROR (human manual drag only) ═══ */
let mirrorState = null, mirrorBody = null, mirrorImg = null;
let mirrorTrack = null, mirrorThumb = null, mirrorFill = null, livePill = null;
let mirrorCard = null;
let mirrorLoopStarted = false;

function initMirrorRefs() {
  mirrorState = $('mirrorState');
  mirrorBody = $('mirrorBody');
  mirrorImg = $('mirrorImg');
  mirrorTrack = $('mirrorTrack');
  mirrorThumb = $('mirrorThumb');
  mirrorFill = $('mirrorFill');
  livePill = $('livePill');
  mirrorCard = $('mirrorCard');
  if (mirrorTrack && !mirrorTrack.__cpabBound) {
    mirrorTrack.__cpabBound = true;
    mirrorTrack.addEventListener('pointerdown', mirrorDown);
    mirrorTrack.addEventListener('pointermove', mirrorMove);
    mirrorTrack.addEventListener('pointerup', mirrorUp);
    mirrorTrack.addEventListener('pointercancel', () => { mirrorPressing = false; mirrorReady = false; setMirrorUI(0); });
    mirrorTrack.addEventListener('touchstart', (e) => { if (!window.PointerEvent) mirrorDown(e); }, { passive: false });
    mirrorTrack.addEventListener('touchmove', (e) => { if (!window.PointerEvent) mirrorMove(e); }, { passive: false });
    mirrorTrack.addEventListener('touchend', (e) => { if (!window.PointerEvent) mirrorUp(e); }, { passive: false });
  }
  if (mirrorCard && !mirrorLoopStarted) {
    mirrorLoopStarted = true;
    mirrorLoop();
  }
}
let mirrorFound = false, mirrorDirect = false, mirrorPressing = false, mirrorReady = false;
let mirrorHttpMode = false, mirrorCaptchaId = '', mirrorTrackPts = [], mirrorDragT0 = 0;
let mirrorDirectCtx = null;

function md5Hex(s) {
  function cmn(q, a, b, x, s, t) { a = (((a + q) | 0) + ((x + t) | 0)) | 0; return (((a << s) | (a >>> (32 - s))) + b) | 0; }
  function ff(a, b, c, d, x, s, t) { return cmn((b & c) | ((~b) & d), a, b, x, s, t); }
  function gg(a, b, c, d, x, s, t) { return cmn((b & d) | (c & (~d)), a, b, x, s, t); }
  function hh(a, b, c, d, x, s, t) { return cmn(b ^ c ^ d, a, b, x, s, t); }
  function ii(a, b, c, d, x, s, t) { return cmn(c ^ (b | (~d)), a, b, x, s, t); }
  const b = new TextEncoder().encode(s);
  const n = b.length, words = new Array((((n + 8) >>> 6) + 1) << 4).fill(0);
  for (let i = 0; i < n; i++) words[i >> 2] |= b[i] << ((i % 4) * 8);
  words[n >> 2] |= 0x80 << ((n % 4) * 8);
  words[words.length - 2] = n * 8;
  let a = 1732584193, bb = -271733879, c = -1732584194, d = 271733878;
  for (let i = 0; i < words.length; i += 16) {
    const [oa, ob, oc, od] = [a, bb, c, d];
    a = ff(a, bb, c, d, words[i], 7, -680876936); d = ff(d, a, bb, c, words[i + 1], 12, -389564586); c = ff(c, d, a, bb, words[i + 2], 17, 606105819); bb = ff(bb, c, d, a, words[i + 3], 22, -1044525330);
    a = ff(a, bb, c, d, words[i + 4], 7, -176418897); d = ff(d, a, bb, c, words[i + 5], 12, 1200080426); c = ff(c, d, a, bb, words[i + 6], 17, -1473231341); bb = ff(bb, c, d, a, words[i + 7], 22, -45705983);
    a = ff(a, bb, c, d, words[i + 8], 7, 1770035416); d = ff(d, a, bb, c, words[i + 9], 12, -1958414417); c = ff(c, d, a, bb, words[i + 10], 17, -42063); bb = ff(bb, c, d, a, words[i + 11], 22, -1990404162);
    a = ff(a, bb, c, d, words[i + 12], 7, 1804603682); d = ff(d, a, bb, c, words[i + 13], 12, -40341101); c = ff(c, d, a, bb, words[i + 14], 17, -1502002290); bb = ff(bb, c, d, a, words[i + 15], 22, 1236535329);
    a = gg(a, bb, c, d, words[i + 1], 5, -165796510); d = gg(d, a, bb, c, words[i + 6], 9, -1069501632); c = gg(c, d, a, bb, words[i + 11], 14, 643717713); bb = gg(bb, c, d, a, words[i], 20, -373897302);
    a = gg(a, bb, c, d, words[i + 5], 5, -701558691); d = gg(d, a, bb, c, words[i + 10], 9, 38016083); c = gg(c, d, a, bb, words[i + 15], 14, -660478335); bb = gg(bb, c, d, a, words[i + 4], 20, -405537848);
    a = gg(a, bb, c, d, words[i + 9], 5, 568446438); d = gg(d, a, bb, c, words[i + 14], 9, -1019803690); c = gg(c, d, a, bb, words[i + 3], 14, -187363961); bb = gg(bb, c, d, a, words[i + 8], 20, 1163531501);
    a = gg(a, bb, c, d, words[i + 13], 5, -1444681467); d = gg(d, a, bb, c, words[i + 2], 9, -51403784); c = gg(c, d, a, bb, words[i + 7], 14, 1735328473); bb = gg(bb, c, d, a, words[i + 12], 20, -1926607734);
    a = hh(a, bb, c, d, words[i + 5], 4, -378558); d = hh(d, a, bb, c, words[i + 8], 11, -2022574463); c = hh(c, d, a, bb, words[i + 11], 16, 1839030562); bb = hh(bb, c, d, a, words[i + 14], 23, -35309556);
    a = hh(a, bb, c, d, words[i + 1], 4, -1530992060); d = hh(d, a, bb, c, words[i + 4], 11, 1272893353); c = hh(c, d, a, bb, words[i + 7], 16, -155497632); bb = hh(bb, c, d, a, words[i + 10], 23, -1094730640);
    a = hh(a, bb, c, d, words[i + 13], 4, 681279174); d = hh(d, a, bb, c, words[i], 11, -358537222); c = hh(c, d, a, bb, words[i + 3], 16, -722521979); bb = hh(bb, c, d, a, words[i + 6], 23, 76029189);
    a = hh(a, bb, c, d, words[i + 9], 4, -640364487); d = hh(d, a, bb, c, words[i + 12], 11, -421815835); c = hh(c, d, a, bb, words[i + 15], 16, 530742520); bb = hh(bb, c, d, a, words[i + 2], 23, -995338651);
    a = ii(a, bb, c, d, words[i], 6, -198630844); d = ii(d, a, bb, c, words[i + 7], 10, 1126891415); c = ii(c, d, a, bb, words[i + 14], 15, -1416354905); bb = ii(bb, c, d, a, words[i + 5], 21, -57434055);
    a = ii(a, bb, c, d, words[i + 12], 6, 1700485571); d = ii(d, a, bb, c, words[i + 3], 10, -1894986606); c = ii(c, d, a, bb, words[i + 10], 15, -1051523); bb = ii(bb, c, d, a, words[i + 1], 21, -2054922799);
    a = ii(a, bb, c, d, words[i + 8], 6, 1873313359); d = ii(d, a, bb, c, words[i + 15], 10, -30611744); c = ii(c, d, a, bb, words[i + 6], 15, -1560198380); bb = ii(bb, c, d, a, words[i + 13], 21, 1309151649);
    a = ii(a, bb, c, d, words[i + 4], 6, -145523070); d = ii(d, a, bb, c, words[i + 11], 10, -1120210379); c = ii(c, d, a, bb, words[i + 2], 15, 718787259); bb = ii(bb, c, d, a, words[i + 9], 21, -343485551);
    a = (a + oa) | 0; bb = (bb + ob) | 0; c = (c + oc) | 0; d = (d + od) | 0;
  }
  return [a, bb, c, d].map((w) => [0, 8, 16, 24].map((sh) => ((w >>> sh) & 255).toString(16).padStart(2, '0')).join('')).join('').toUpperCase();
}
function randomHex32() {
  return 'xxxxxxxxxxxx4xxxyxxxxxxxxxxxxxxx'.replace(/[xy]/g, (c) => {
    const t = Math.floor(Math.random() * 16);
    return (c === 'x' ? t : ((t & 3) | 8)).toString(16);
  });
}
async function directWebapiPost(apiBase, ep, data) {
  const payload = Object.assign({}, data || {});
  delete payload.signature; delete payload.timestamp;
  payload.language = 0; payload.random = randomHex32();
  const canonical = {};
  for (const k of Object.keys(payload).sort()) {
    if (k === 'signature' || k === 'track' || k === 'xosoBettingData') continue;
    const v = payload[k];
    if (v !== null && v !== undefined && v !== '') canonical[k] = v === 0 ? 0 : v;
  }
  payload.signature = md5Hex(JSON.stringify(canonical)).slice(0, 32);
  payload.timestamp = Math.floor(Date.now() / 1000);
  const res = await fetch(apiBase.replace(/\/+$/, '') + '/api/webapi' + ep, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json;charset=UTF-8', 'Accept': 'application/json, text/plain, */*' },
    body: JSON.stringify(payload),
  });
  return res.json();
}
let mirrorPressToken = 0, mirrorPendingPct = null, mirrorMoveInFlight = false, mirrorFetchLock = false;
let lastMirrorB64 = '', lastMoveSent = 0, mirrorReleaseToken = 0;
let dragStartX = 0, dragStartY = 0, dragStartPct = 0, dragLastX = 0, dragLastY = 0;

function trackUsable() {
  const w = mirrorTrack.clientWidth || 1;
  const tw = mirrorThumb.offsetWidth || 56;
  return Math.max(1, w - tw - 4);
}
function syncMirrorOverlay() {
  const ov = $('mirrorOverlay');
  if (!ov) return;
  const should = mirrorFound || mirrorPressing || (currentPage === 'login' && loginRunning);
  ov.classList.toggle('on', !!should);
}
function setMirrorUI(pct) {
  if (!mirrorThumb || !mirrorFill) return;
  const p = Math.max(0, Math.min(1, pct));
  mirrorThumb.style.left = (2 + trackUsable() * p) + 'px';
  mirrorFill.style.width = (p * 100) + '%';
}
async function flushMirrorMove() {
  if (mirrorMoveInFlight || mirrorPendingPct === null) return;
  const pct = mirrorPendingPct; mirrorPendingPct = null; mirrorMoveInFlight = true;
  try { await apiPost('/api/captcha/move', { pct }); } catch (_) {}
  mirrorMoveInFlight = false;
  if (mirrorPendingPct !== null) flushMirrorMove();
}
function queueMirrorMove(pct) {
  mirrorPendingPct = pct; const now = Date.now();
  if (!mirrorMoveInFlight && now - lastMoveSent >= 30) { lastMoveSent = now; flushMirrorMove(); }
}
function showHttpCaptcha(cap, statusMsg) {
  if (!cap || !cap.captchaId || !cap.backgroundImage) return;
  mirrorHttpMode = true;
  mirrorCaptchaId = String(cap.captchaId);
  mirrorFound = true;
  mirrorDirect = false;
  const bg = String(cap.backgroundImage).startsWith('data:') ? cap.backgroundImage : 'data:image/png;base64,' + cap.backgroundImage;
  mirrorImg.src = bg;
  const mp = $('mirrorPiece');
  if (mp && cap.sliderImage) {
    mp.src = String(cap.sliderImage).startsWith('data:') ? cap.sliderImage : 'data:image/png;base64,' + cap.sliderImage;
    mp.style.display = 'block';
    mp.style.left = '0px';
  }
  if (mirrorBody) mirrorBody.style.display = 'block';
  const span = mirrorState && mirrorState.querySelector('span');
  const msgTxt = statusMsg || cap.reason || 'Slide puzzle piece to verify';
  if (span) span.textContent = msgTxt;
  if (mirrorState) mirrorState.className = (statusMsg || cap.reason) ? 'mirror-state' : 'mirror-state connected';
  setMirrorUI(0);
  syncMirrorOverlay();
}

function hideHttpCaptcha() {
  mirrorHttpMode = false;
  mirrorCaptchaId = '';
  mirrorDirectCtx = null;
  mirrorFound = false;
  mirrorPressing = false;
  const mp = $('mirrorPiece');
  if (mp) { mp.style.display = 'none'; mp.removeAttribute('src'); }
  syncMirrorOverlay();
}

async function mirrorFetchOnce() {
  if (!mirrorCard || mirrorHttpMode) return;
  if (mirrorFetchLock) return;
  if (mirrorPressing && !mirrorDirect) return;
  mirrorFetchLock = true;
  try {
    const ctrl = new AbortController();
    const tid = setTimeout(() => ctrl.abort(), 4500);
    let d = null;
    try {
      const res = await fetch('/api/captcha/widget' + (mirrorPressing ? '?live=1' : ''), {
        cache: 'no-store',
        headers: authToken ? { 'x-cpab-token': authToken } : {},
        signal: ctrl.signal
      });
      const ct = (res.headers.get('content-type') || '').toLowerCase();
      if (ct.includes('application/json')) d = await res.json();
    } catch (_) {}
    clearTimeout(tid);
    if (!d || !d.found) { if (Date.now() - (window.__lastWdLog||0) > 4000) { window.__lastWdLog=Date.now(); console.log('[widget]', d ? {ok:d.ok, found:d.found, busy:d.busy, reason:d.reason} : 'null/timeout'); } }
    if (mirrorPressing && !mirrorDirect) return;

    // On main page, only show overlay if bot is waiting for captcha
    if (currentPage === 'main') {
      const waiting = lastBotState && (lastBotState.waitingForWinGo || lastBotState.starting || lastBotState.running);
      if (!waiting) {
        mirrorFound = false;
        syncMirrorOverlay();
        return;
      }
    }

    if (d && d.ok && d.found) {
      mirrorFound = true; mirrorDirect = !!d.direct;
      if (d.image && d.image !== lastMirrorB64) {
        lastMirrorB64 = d.image;
        mirrorImg.src = 'data:image/jpeg;base64,' + d.image;
        try { setMirrorUI(0); } catch (_) {}
      }
      if (mirrorBody) mirrorBody.style.display = 'block';
      const span = mirrorState && mirrorState.querySelector('span');
      if (span) span.textContent = mirrorDirect ? 'Live sync active — drag thumb' : 'Connected — drag thumb';
      if (mirrorState) mirrorState.className = 'mirror-state connected';
      if (livePill) livePill.classList.toggle('on', mirrorDirect);
    } else {
      if (currentPage === 'login' && !mirrorPressing) {
        if (mirrorBody) mirrorBody.style.display = 'none';
        mirrorImg.removeAttribute('src');
        lastMirrorB64 = '';
        setMirrorUI(0);
        const span = mirrorState && mirrorState.querySelector('span');
        if (span) {
          const secs = loginStartTime ? Math.round((Date.now() - loginStartTime) / 1000) : 0;
          let msg = 'Waiting for CAPTCHA…';
          if (d && d.busy) msg = 'CAPTCHA busy…';
          if (d && d.ok === false) msg = `Server: ${d.reason || 'error'}`;
          if (d && d.errorDialog) {
            msg = '❌ Verification failed (Error 31) — refreshing CAPTCHA...';
          } else if (d && d.ok && !d.found && d.insideCaptcha === false) {
            msg = `No CAPTCHA on page (${secs}s)`;
          } else if (secs >= 3 && (!d || !d.found)) {
            msg = `Loading site… (${secs}s) · waiting for CAPTCHA`;
          }
          if (d && d.debug) msg += ' · ' + d.debug;
          span.textContent = msg;
        }
        if (mirrorState) mirrorState.className = 'mirror-state';
        if (livePill) livePill.classList.remove('on');
      }
      if (!d || !d.busy) mirrorFound = false;
      if (!d || !d.direct) mirrorDirect = false;
    }
  } catch (_) {} finally {
    syncMirrorOverlay();
    mirrorFetchLock = false;
  }
}
async function mirrorLoop() {
  while (true) {
    let shouldPoll = false;
    if (currentPage === 'login') {
      if (loginRunning || mirrorFound || mirrorPressing) shouldPoll = true;
    } else if (currentPage === 'main' && lastBotState) {
      // Only poll during bot waiting for WinGo (game-page captcha), NOT while normal running/idle
      if (lastBotState.waitingForWinGo || lastBotState.starting || lastBotState.running) {
        shouldPoll = true;
      }
    }
    if (shouldPoll && (!mirrorPressing || mirrorDirect)) {
      const loadingGrace = (typeof loginRunning !== 'undefined' && loginRunning && !mirrorFound && typeof loginStartTime !== 'undefined' && loginStartTime && (Date.now() - loginStartTime) < 2500);
      if (!loadingGrace) await mirrorFetchOnce();
    }
    const ms = mirrorPressing ? (mirrorDirect ? 140 : 700) : (mirrorFound ? 1200 : (loginRunning ? 2000 : 2500));
    await sleep(ms);
  }
}

function clientXFromEvent(e) {
  if (e.touches && e.touches.length) return e.touches[0].clientX;
  if (e.changedTouches && e.changedTouches.length) return e.changedTouches[0].clientX;
  return e.clientX;
}
function clientYFromEvent(e) {
  if (e.touches && e.touches.length) return e.touches[0].clientY;
  if (e.changedTouches && e.changedTouches.length) return e.changedTouches[0].clientY;
  return typeof e.clientY === 'number' ? e.clientY : 0;
}
function computePct(clientX) {
  return Math.max(0, Math.min(1, dragStartPct + (clientX - dragStartX) / trackUsable()));
}
async function mirrorDown(e) {
  if (e.preventDefault) e.preventDefault();
  if (mirrorPressing) return;
  if (!mirrorFound) return showMsg('loginMsg', 'CAPTCHA not visible yet', 'err');
  const cx = clientXFromEvent(e);
  const cy = clientYFromEvent(e);
  dragStartX = cx; dragLastX = cx; dragStartY = cy; dragLastY = cy; dragStartPct = 0;
  mirrorPressing = true; mirrorReady = false; mirrorPendingPct = null;
  setMirrorUI(0);
  try { if (mirrorTrack && mirrorTrack.setPointerCapture && e.pointerId !== undefined) mirrorTrack.setPointerCapture(e.pointerId); } catch (_) {}
  if (mirrorHttpMode) {
    mirrorPressing = true;
    mirrorReady = true;
    mirrorDragT0 = Date.now();
    mirrorTrackPts = [{ x: 0, y: 0, t: 0 }];
    setMirrorUI(0);
    return;
  }
  const token = ++mirrorPressToken;
  try {
    const r = await apiPost('/api/captcha/press', {});
    if (token !== mirrorPressToken || !mirrorPressing) { await apiPost('/api/captcha/release', {}).catch(() => {}); return; }
    if (!r || !r.ok) {
      mirrorPressing = false; mirrorReady = false; setMirrorUI(0);
      showMsg('loginMsg', 'Connect failed: ' + ((r && r.reason) || 'not found'), 'err');
      return;
    }
    dragStartPct = (typeof r.curPct === 'number') ? Math.max(0, Math.min(1, r.curPct)) : 0;
    mirrorReady = true;
    const pctNow = computePct(dragLastX);
    setMirrorUI(pctNow);
    if (pctNow > 0.002) queueMirrorMove(pctNow);
    if (mirrorDirect) mirrorFetchOnce();
  } catch (_) {
    mirrorPressing = false; mirrorReady = false; setMirrorUI(0);
  }
}
function mirrorMove(e) {
  if (!mirrorPressing) return;
  if (e.preventDefault) e.preventDefault();
  const cx = clientXFromEvent(e);
  const cy = clientYFromEvent(e);
  dragLastX = cx; dragLastY = cy;
  if (!mirrorReady) return;
  const pct = computePct(cx);
  setMirrorUI(pct);
  if (mirrorHttpMode) {
    const imgW = (mirrorImg && mirrorImg.clientWidth) ? mirrorImg.clientWidth : 310;
    const mp = $('mirrorPiece');
    const pw = (mp && mp.clientWidth > 0) ? mp.clientWidth : Math.round(imgW * 0.2);
    const xPx = Math.round(pct * Math.max(1, imgW - pw));
    if (mp) mp.style.left = xPx + 'px';
    mirrorTrackPts.push({ x: xPx, y: Math.round(cy - dragStartY), t: Date.now() - mirrorDragT0 });
    return;
  }
  queueMirrorMove(pct);
}
async function mirrorUp(e) {
  if (!mirrorPressing) return;
  if (e.preventDefault) e.preventDefault();
  const cx = (e.changedTouches && e.changedTouches.length) ? e.changedTouches[0].clientX : (typeof e.clientX === 'number' ? e.clientX : dragLastX);
  dragLastX = cx;

  if (mirrorHttpMode) {
    const finalPct = computePct(cx);
    const cy = clientYFromEvent(e) || dragLastY;
    mirrorPressing = false; mirrorReady = false;
    const imgW = (mirrorImg && mirrorImg.clientWidth > 0) ? mirrorImg.clientWidth : 310;
    const imgH = (mirrorImg && mirrorImg.clientHeight > 0) ? mirrorImg.clientHeight : 155;
    const mp = $('mirrorPiece');
    const pw = (mp && mp.clientWidth > 0) ? mp.clientWidth : Math.round(imgW * 0.2);
    const ph = (mp && mp.clientHeight > 0) ? mp.clientHeight : imgH;
    mirrorTrackPts.push({ x: Math.round(finalPct * Math.max(1, imgW - pw)), y: Math.round(cy - dragStartY), t: Date.now() - mirrorDragT0 });
    const trackPayload = {
      backgroundImageWidth: imgW,
      backgroundImageHeight: imgH,
      sliderImageWidth: pw,
      sliderImageHeight: ph,
      startTime: new Date(mirrorDragT0 || Date.now()).toISOString(),
      endTime: new Date().toISOString(),
      tracks: mirrorTrackPts,
    };
    const span = mirrorState && mirrorState.querySelector('span');
    if (span) span.textContent = 'Verifying slider…';
    try {
      let vr;
      if (mirrorDirectCtx) {
        const res = await directWebapiPost(mirrorDirectCtx.apiBaseUrl, '/Login', {
          username: mirrorDirectCtx.username,
          captchaId: mirrorCaptchaId,
          track: trackPayload,
          pwd: mirrorDirectCtx.password,
          phonetype: -1,
          logintype: /@/.test(mirrorDirectCtx.username) ? 'email' : 'mobile',
          packId: '',
          deviceId: mirrorDirectCtx.deviceId,
        });
        const d = (res && res.data) || {};
        if (res && res.code === 0 && d.token) {
          vr = await apiPost('/api/platform/session', {
            siteOrigin: mirrorDirectCtx.siteOrigin,
            apiBaseUrl: mirrorDirectCtx.apiBaseUrl,
            username: mirrorDirectCtx.username,
            token: d.token,
            tokenHeader: d.tokenHeader || 'Bearer ',
            refreshToken: d.refreshToken || '',
          });
        } else {
          const msg = String((res && res.msg) || 'Login failed');
          const mc = res && res.msgCode !== undefined ? ` [code:${res.code}/${res.msgCode}]` : '';
          const isCredErr = /password|account|user|not exist|blocked|frozen/i.test(msg);
          const isCap = !isCredErr && ((res && (res.code === 30 || res.msgCode === 31 || (res.code === 1 && /^failed$/i.test(msg)))) || /captcha|verif|slide|expired/i.test(msg));
          if (isCap) {
            const nc = await directWebapiPost(mirrorDirectCtx.apiBaseUrl, '/Captcha', {}).catch(() => null);
            if (nc && nc.code === 0 && nc.data && nc.data.captchaId) {
              vr = Object.assign({ ok: false, needsCaptcha: true, reason: msg + mc + ' — try new puzzle' }, nc.data);
            } else {
              vr = { ok: false, reason: msg + mc };
            }
          } else {
            vr = { ok: false, reason: msg + mc };
          }
        }
      } else {
        vr = await apiPost('/api/captcha/verify', { captchaId: mirrorCaptchaId, track: trackPayload });
      }
      if (vr && vr.ok) {
        hideHttpCaptcha();
        showMsg('loginMsg', 'Signed in — opening dashboard…', 'ok');
        await sleep(300);
        showPage('main');
        switchTab('overview');
        toast('Logged in successfully', 'ok');
        return;
      }
      if (vr && vr.needsCaptcha) {
        showMsg('loginMsg', (vr.reason || 'Slider mismatch — try again'), 'err');
        showHttpCaptcha(vr);
        return;
      }
      hideHttpCaptcha();
      showMsg('loginMsg', 'Login failed: ' + ((vr && vr.reason) || 'rejected'), 'err');
      if (vr && vr.needKey) {
        toast(vr.reason || 'License expired', 'err');
        logoutToKey();
      }
    } catch (err) {
      showMsg('loginMsg', 'Verify error: ' + err.message, 'err');
    }
    return;
  }

  // press response ની રાહ જો (max 800ms) જેથી mirrorReady true થાય
  const tWait = Date.now();
  while (!mirrorReady && mirrorPressing && Date.now() - tWait < 800) {
    await sleep(40);
  }

  const wasReady = mirrorReady;
  const finalPct = wasReady ? computePct(cx) : 0;
  mirrorPressing = false; mirrorReady = false; mirrorPressToken++;
  mirrorPendingPct = null;
  setMirrorUI(finalPct);

  const relToken = ++mirrorReleaseToken;
  try {
    const t0 = Date.now();
    while (mirrorMoveInFlight && Date.now() - t0 < 500) await sleep(12);
    if (wasReady) await apiPost('/api/captcha/move', { pct: finalPct }).catch(() => {});
    await apiPost('/api/captcha/release', {}).catch(() => {});
  } catch (_) {}
  setTimeout(() => setMirrorUI(0), 120);
  setTimeout(async () => {
    if (relToken !== mirrorReleaseToken) return;
    if (!loginRunning || mirrorPressing) return;
    if (mirrorFound) {
      showMsg('loginMsg', 'CAPTCHA failed — auto refreshing…', 'err');
      await mirrorRefresh(true);
    }
  }, 2400);
}
// listeners bound in initMirrorRefs()

async function mirrorRefresh(silent = false) {
  if (mirrorDirectCtx) {
    const nc = await directWebapiPost(mirrorDirectCtx.apiBaseUrl, '/Captcha', {}).catch(() => null);
    if (nc && nc.code === 0 && nc.data && nc.data.captchaId) {
      showHttpCaptcha(nc.data);
      if (!silent) showMsg('loginMsg', 'CAPTCHA refreshed', 'ok');
      return;
    }
  }
  const r = await apiPost('/api/captcha/refresh', {}).catch((err) => ({ ok: false, reason: err.message }));
  if (r && r.ok && r.captchaId && r.backgroundImage) {
    showHttpCaptcha(r);
    if (!silent) showMsg('loginMsg', 'CAPTCHA refreshed', 'ok');
    return;
  }
  if (!silent) {
    if (r && r.ok && r.changed) showMsg('loginMsg', 'CAPTCHA refreshed', 'ok');
    else if (r && r.ok && r.clicked) showMsg('loginMsg', 'Clicked but unchanged — try Reload', 'err');
    else showMsg('loginMsg', 'Refresh icon not found — try Reload', 'err');
  }
  lastMirrorB64 = '';
  await sleep(200);
  mirrorFetchOnce();
}

async function doReloadPage() {
  showMsg('loginMsg', 'Reloading page and re-login…', 'ok');
  await apiPost('/api/cancel-login', {}).catch(() => {});
  await sleep(150);
  await apiPost('/api/reload', {}).catch(() => {});
  lastMirrorB64 = '';
  await sleep(500);
  await doLoginOnly();
}

async function doLoginOnly() {
  if (loginRunning) return;
  const body = {
    url: $('url').value.trim(),
    user: $('user').value.trim(),
    pass: $('pass').value,
  };
  if (!body.url || !body.user || !body.pass) return showMsg('loginMsg', 'Fill URL, user, and password', 'err');

  // Clear any stuck worker login lock before starting (idempotent)
  try { await apiPost('/api/cancel-login', {}); } catch (_) {}
  await sleep(120);

  loginRunning = true;
  loginStartTime = Date.now();
  mirrorFetchLock = false;
  mirrorPressing = false;
  mirrorReady = false;
  $('btnLogin').disabled = true;
  $('btnCancel').style.display = 'inline-flex';
  showMsg('loginMsg', 'Signing in… slide CAPTCHA if shown', 'ok');

  const mc = $('mirrorCard');
  if (mc) /* via overlay */;
  syncMirrorOverlay();
  const mBody = $('mirrorBody');
  if (mBody) mBody.style.display = 'none';
  const mState = $('mirrorState');
  if (mState) {
    const sp = mState.querySelector('span');
    if (sp) sp.textContent = 'Connecting to site…';
    mState.className = 'mirror-state';
  }
  mirrorFound = false;
  lastMirrorB64 = '';
  try {
    const r = await apiPost('/api/login', body);
    if (r && r.ok && r.needsCaptcha && r.captchaId) {
      mirrorDirectCtx = null;
      showMsg('loginMsg', 'Slide the puzzle piece to complete login', 'ok');
      showHttpCaptcha(r);
      return;
    }
    if (r && r.apiBaseUrl && (r.clientFlow || (!r.ok && r.browserFallback))) {
      const cands = [r.apiBaseUrl];
      try {
        const u = new URL(r.siteOrigin || r.apiBaseUrl);
        const root = u.hostname.replace(/^(www|m|h5|web|app)\./i, '');
        for (const p of ['api', 'apiv2', 'webapi']) {
          const cu = `${u.protocol}//${p}.${root}`;
          if (!cands.includes(cu)) cands.push(cu);
        }
      } catch (_) {}
      let lastCapErr = '';
      for (const base of cands) {
        try {
          const cap = await directWebapiPost(base, '/Captcha', {});
          if (cap && cap.code === 0 && cap.data && cap.data.captchaId && cap.data.backgroundImage) {
            mirrorDirectCtx = {
              siteOrigin: r.siteOrigin,
              apiBaseUrl: base,
              username: r.username || body.user,
              password: body.pass,
              deviceId: randomHex32(),
            };
            showMsg('loginMsg', 'Slide the puzzle piece to complete login', 'ok');
            showHttpCaptcha(cap.data);
            return;
          }
          if (cap && cap.msg) lastCapErr = `${base}: ${cap.msg}`;
        } catch (err) {
          lastCapErr = `${base}: ${err.message || 'blocked/CORS'}`;
        }
      }
      showMsg('loginMsg', 'Captcha load failed (' + (lastCapErr || r.reason || 'CORS/network error') + ')', 'err');
      return;
    }
    if (r && r.ok) {
      // ✅ Double-check: browser truly logged in? (not on login page / captcha)
      try {
        const dbg = await apiGet('/api/debug');
        if (dbg && dbg.ok && !dbg.noBrowser) {
          if (/\/login/i.test(dbg.url || '') || dbg.hasLogin) {
            showMsg('loginMsg', 'Still on login page — complete CAPTCHA or check credentials', 'err');
            return;
          }
        }
      } catch (_) {}

      mirrorFound = false;
      mirrorPressing = false;
      mirrorDirect = false;
      lastMirrorB64 = '';
      syncMirrorOverlay();
      if ($('mirrorOverlay')) $('mirrorOverlay').classList.remove('on');
      showMsg('loginMsg', 'Signed in — opening dashboard…', 'ok');
      await sleep(400);
      showPage('main');
      switchTab('overview');
      toast('Logged in successfully', 'ok');
    } else {
      showMsg('loginMsg', 'Login failed: ' + ((r && r.reason) || 'unknown'), 'err');
      if (r && r.needKey) {
        toast(r.reason || 'License expired', 'err');
        logoutToKey();
      }
    }
  } catch (e) {
    showMsg('loginMsg', 'Error: ' + e.message, 'err');
  } finally {
    loginRunning = false;
    loginStartTime = 0;
    $('btnLogin').disabled = false;
    $('btnCancel').style.display = 'none';
    syncMirrorOverlay();
  }
}

async function doCancel() {
  await apiPost('/api/cancel-login', {});
  loginRunning = false;
  $('btnLogin').disabled = false;
  $('btnCancel').style.display = 'none';
  syncMirrorOverlay();
  showMsg('loginMsg', 'Login cancelled', 'ok');
}

/* ═══ SETTINGS ═══ */
function readBotForm() {
  const seqRaw = ($('sequenceInput').value || '').trim();
  return {
    gameCode: $('gameCode').value,
    mode: 'ai',
    streakLen: Math.max(1, Number($('streakLen').value) || 1),
    progression: $('progression').value,
    baseAmount: Math.max(1, Math.round(Number($('baseAmount').value) || 10)),
    martingaleMult: Math.max(1, Number($('martingaleMult').value) || 2),
    maxStake: Math.max(1, Math.round(Number($('maxStake').value) || 200)),
    maxLossStreak: Math.max(1, Number($('maxLossStreak').value) || 5),
    takeProfit: Math.max(0, Number($('takeProfit').value) || 0),
    stopLoss: Math.max(0, Number($('stopLoss').value) || 0),
    maxRounds: Math.max(0, Math.round(Number($('maxRounds').value) || 0)),
    minTimeLeft: Math.max(0, Number($('minTimeLeft').value) || 0),
    betDelayMs: Math.max(0, Math.min(5000, Number($('betDelayMs').value) || 0)),
    aiMinConfidence: Math.max(0, Math.min(0.95, (Number($('aiMinConfidence').value) || 0) / 100)),
    sequence: seqRaw || '',
    dryRun: dryRunMode,
  };
}

function applyBotForm(b) {
  if (!b) return;
  if (b.gameCode) $('gameCode').value = b.gameCode;
  if (b.mode && $('mode')) $('mode').value = b.mode;
  if (b.streakLen != null) $('streakLen').value = b.streakLen;
  if (b.progression) $('progression').value = b.progression;
  if (b.baseAmount != null) $('baseAmount').value = b.baseAmount;
  if (b.martingaleMult != null) $('martingaleMult').value = b.martingaleMult;
  if (b.maxStake != null) $('maxStake').value = b.maxStake;
  if (b.maxLossStreak != null) $('maxLossStreak').value = b.maxLossStreak;
  if (b.takeProfit != null) $('takeProfit').value = b.takeProfit;
  if (b.stopLoss != null) $('stopLoss').value = b.stopLoss;
  if (b.maxRounds != null) $('maxRounds').value = b.maxRounds;
  if (b.minTimeLeft != null) $('minTimeLeft').value = b.minTimeLeft;
  if (b.betDelayMs != null) $('betDelayMs').value = b.betDelayMs;
  if (b.aiMinConfidence != null) $('aiMinConfidence').value = Math.round(Number(b.aiMinConfidence) * 100);
  if (typeof b.sequence === 'string') $('sequenceInput').value = b.sequence;
  if (typeof b.dryRun === 'boolean') setDryRun(b.dryRun);
  updateSeqPreview();
}

async function loadSettings() {
  try {
    const s = await apiGet('/api/settings');
    if (s && s.ok) {
      applyBotForm(s.bot);
      if (s.ui) {
        soundEnabled = !!s.ui.sound;
        $('prefSound').checked = soundEnabled;
      }
      if (s.telegram) applyTelegramUI(s.telegram);
    }
  } catch (_) {}
}

async function saveBotSettings() {
  const bot = readBotForm();
  try {
    const r = await apiPost('/api/settings', { bot });
    if (r && r.ok) toast('Strategy defaults saved', 'ok');
    else toast('Save failed', 'err');
  } catch (e) {
    toast('Save error: ' + e.message, 'err');
  }
}

async function saveUiPrefs() {
  soundEnabled = $('prefSound').checked;
  await apiPost('/api/settings', { ui: { sound: soundEnabled } }).catch(() => {});
  toast(soundEnabled ? 'Sound chimes enabled' : 'Sound chimes muted', 'ok');
}

/* ═══ SEQUENCE / RISK CALCULATOR ═══ */
function updateSeqPreview() {
  const raw = ($('sequenceInput').value || '').trim();
  const base = Math.max(1, Math.round(Number($('baseAmount').value) || 10));
  const mult = Math.max(1, Number($('martingaleMult').value) || 2);
  const maxS = Math.max(1, Math.round(Number($('maxStake').value) || 200));
  const maxL = Math.max(1, Math.min(15, Number($('maxLossStreak').value) || 5));
  const prog = $('progression').value;

  let steps = [];
  let label = prog;
  if (raw) {
    steps = raw.split(/[,\s]+/).map((x) => Math.round(Number(x))).filter((x) => !Number.isNaN(x) && x >= 1);
    label = 'custom sequence';
  } else {
    let cur = base;
    for (let i = 0; i < maxL; i++) {
      steps.push(Math.round(cur));
      if (prog === 'flat') cur = base;
      else if (prog === 'dalembert') cur = Math.min(maxS, cur + base);
      else cur = Math.min(maxS, cur * mult);
    }
  }

  if (!steps.length) {
    $('seqSummary').innerHTML = '<span>No valid steps found</span>';
    $('seqChips').innerHTML = '';
    return;
  }
  const totalRisk = steps.reduce((a, b) => a + b, 0);
  const activeIdx = (lastBotState && lastBotState.running && lastBotState.sequence) ? (lastBotState.stakeIndex || 0) : -1;
  $('seqSummary').innerHTML =
    `<span>Plan: <strong>${esc(label)}</strong> (${steps.length} steps)</span>` +
    `<span>Total Exposure: <strong class="mono" style="color:var(--amber-2)">₹${totalRisk}</strong></span>`;
  let cum = 0;
  $('seqChips').innerHTML = steps.map((amt, i) => {
    cum += amt;
    const netWin = (amt * 0.96 - (cum - amt)).toFixed(1);
    const sign = Number(netWin) >= 0 ? '+' : '';
    return `<div class="seq-chip ${i === activeIdx ? 'active' : ''}">S${i + 1}: <strong>₹${amt}</strong> <span style="color:var(--dim)">(${sign}₹${netWin})</span></div>`;
  }).join('');
}

/* ═══ BOT CONTROLS ═══ */
async function doStart() {
  const body = readBotForm();
  try {
    const r = await apiPost('/api/start', body);
    if (r && r.ok) {
      if (r.dryRun) toast('Bot started in Paper Trading Mode', 'ok');
      else if (r.waitingForWinGo) {
        toast('Waiting for WinGo table… open Live Screen if needed', 'warn');
        switchTab('settings');
        startLive();
      } else toast('Bot started in LIVE mode', 'ok');
      poll();
    } else {
      toast((r && r.reason) || 'Failed to start bot', 'err');
      if (r && r.needKey) {
        toast(r.reason || 'License expired', 'err');
        logoutToKey();
        return;
      }
      if (r && r.needLogin) {
        showMsg('loginMsg', 'Session expired — please sign in again', 'err');
        try { showPage('login'); } catch (_) {}
      }
    }
  } catch (e) {
    toast('Start error: ' + e.message, 'err');
  }
}

async function doStop() {
  try {
    await apiPost('/api/stop', {});
    toast('Bot stopped', 'warn');
    poll();
  } catch (e) {
    toast('Stop error: ' + e.message, 'err');
  }
}

async function doTogglePause() {
  const isPaused = lastBotState && lastBotState.paused;
  const r = await apiPost(isPaused ? '/api/resume' : '/api/pause', {});
  if (r && r.ok) {
    toast(isPaused ? 'Bot resumed' : 'Bot paused (settling open bet)', 'warn');
    poll();
  }
}

async function doOpen() {
  const r = await apiPost('/api/open', { url: $('url').value.trim() });
  if (r && r.ok) { toast('Opened site in server browser', 'ok'); startLive(true); }
  else toast((r && r.reason) || 'Open failed', 'err');
}

async function doReloadBrowser() {
  const r = await apiPost('/api/reload', {});
  if (r && r.ok) toast('Browser reloaded', 'ok');
  else toast((r && r.reason) || 'No browser open', 'err');
}

/* ═══ BALANCE ═══ */
async function refreshBalance(manual = false) {
  if (balanceBusy || currentPage !== 'main') return;
  balanceBusy = true;
  try {
    const b = await apiGet('/api/balance');
    if (b && b.ok && b.balance !== null && b.balance !== undefined && !Number.isNaN(Number(b.balance))) {
      window.__walletBalance = Number(b.balance);
      if (!dryRunMode) {
        $('walletBal').textContent = fmtMoney(b.balance);
        $('balUpdated').textContent = 'Synced ' + new Date().toLocaleTimeString('en-IN', { hour: '2-digit', minute: '2-digit', second: '2-digit' });
      }
      if (manual) toast('Balance synced: ' + fmtMoney(b.balance), 'ok');
    } else if (!dryRunMode) {
      $('walletBal').textContent = '—';
      $('balUpdated').textContent = 'Login required for live wallet';
    }
  } catch (_) {}
  balanceBusy = false;
}

function startBalancePoll() {
  if (balanceTimer) return;
  refreshBalance();
  balanceTimer = setInterval(() => { if (!dryRunMode) refreshBalance(); }, 6000);
}

/* ═══ LIVE BROWSER MIRROR ═══ */
const liveWrap = $('liveWrap'), liveImg = $('liveImg'), dragBadge = $('dragBadge');
let latestFrameW = 412, latestFrameH = 915, liveActive = false, frameLoopRunning = false;
function startLive() {
  if (liveActive) return;
  liveActive = true;
  if (liveWrap) {
    liveWrap.classList.add('on');
    if (!$('livePlaceholder')) {
      const ph = document.createElement('div');
      ph.id = 'livePlaceholder';
      ph.className = 'live-placeholder';
      ph.textContent = 'No active browser — click Open Site URL or Sign In';
      liveWrap.appendChild(ph);
    }
  }
  if ($('btnToggleLive')) $('btnToggleLive').textContent = 'Hide Screen';
  if (!frameLoopRunning) { frameLoopRunning = true; frameLoop(); }
}
function stopLive() {
  liveActive = false;
  if (liveWrap) liveWrap.classList.remove('on');
  if ($('livePlaceholder')) $('livePlaceholder').style.display = 'none';
  if (dragBadge) dragBadge.classList.remove('on');
  if ($('btnToggleLive')) $('btnToggleLive').textContent = 'Show Screen';
}
function toggleLive() {
  if (liveActive) stopLive(); else startLive();
}
let dragging = false, activePointerId = null;
async function frameLoop() {
  while (liveActive) {
    if (dragging || currentTab !== 'settings') { await sleep(350); continue; }
    const t0 = Date.now();
    try {
      const d = await apiGet('/api/frame');
      if (d && d.ok && d.img) {
        latestFrameW = d.w || 412;
        latestFrameH = d.h || 915;
        liveImg.src = 'data:image/jpeg;base64,' + d.img;
        liveImg.style.display = 'block';
        if ($('livePlaceholder')) $('livePlaceholder').style.display = 'none';
      } else {
        // No active browser/page — show placeholder, not broken image
        liveImg.removeAttribute('src');
        liveImg.style.display = 'none';
        if ($('livePlaceholder')) $('livePlaceholder').style.display = 'flex';
      }
    } catch (_) {}
    await sleep(Math.max(100, 280 - (Date.now() - t0)));
  }
  frameLoopRunning = false;
}
function mapXY(e) {
  const r = liveImg.getBoundingClientRect();
  let cx, cy;
  if (e.touches && e.touches.length) { cx = e.touches[0].clientX; cy = e.touches[0].clientY; }
  else if (e.changedTouches && e.changedTouches.length) { cx = e.changedTouches[0].clientX; cy = e.changedTouches[0].clientY; }
  else { cx = e.clientX; cy = e.clientY; }
  return {
    x: Math.max(0, Math.min(latestFrameW - 1, ((cx - r.left) / (r.width || 1)) * latestFrameW)),
    y: Math.max(0, Math.min(latestFrameH - 1, ((cy - r.top) / (r.height || 1)) * latestFrameH)),
  };
}
async function onLiveDown(e) {
  if (e.preventDefault) e.preventDefault();
  if (!liveActive || activePointerId !== null) return;
  dragging = true;
  if (e.pointerId !== undefined) { activePointerId = e.pointerId; try { liveImg.setPointerCapture(e.pointerId); } catch (_) {} }
  dragBadge.classList.add('on');
  try { await apiPost('/api/mouse/down', mapXY(e)); } catch (_) {}
}
function onLiveMove(e) {
  if (e.preventDefault) e.preventDefault();
  if (!dragging) return;
  apiPost('/api/mouse/move', mapXY(e)).catch(() => {});
}
async function onLiveUp(e) {
  if (e.preventDefault) e.preventDefault();
  if (!dragging) return;
  dragging = false;
  if (activePointerId !== null && e.pointerId !== undefined) { try { liveImg.releasePointerCapture(e.pointerId); } catch (_) {} }
  activePointerId = null; dragBadge.classList.remove('on');
  try { await apiPost('/api/mouse/up', mapXY(e)); } catch (_) {}
}
if (liveImg) {
  liveImg.addEventListener('pointerdown', onLiveDown);
  liveImg.addEventListener('pointermove', onLiveMove);
  liveImg.addEventListener('pointerup', onLiveUp);
  liveImg.addEventListener('pointercancel', onLiveUp);
}

/* ═══ EQUITY CURVE SVG ═══ */
function renderEquityCurve(curve) {
  const wrap = $('equityWrap');
  if (!wrap) return;
  if (!curve || curve.length < 2) {
    wrap.innerHTML = '<div class="chart-empty"><svg width="24" height="24"><use href="#ic-trend"/></svg><span>Need at least 2 settled rounds to plot equity curve</span></div>';
    if ($('chartPeak')) $('chartPeak').textContent = 'Peak ' + fmtMoney(curve && curve[0] ? Math.max(0, curve[0].pnl) : 0);
    return;
  }
  const W = 560, H = 180, padL = 46, padR = 12, padT = 14, padB = 22;
  const pts = [{ round: 0, pnl: 0 }, ...curve];
  const ys = pts.map((p) => Number(p.pnl || 0));
  const minY = Math.min(0, ...ys);
  const maxY = Math.max(10, ...ys);
  const rangeY = Math.max(1, maxY - minY);
  const innerW = W - padL - padR;
  const innerH = H - padT - padB;
  const xOf = (i) => padL + (i / (pts.length - 1)) * innerW;
  const yOf = (v) => padT + (1 - (v - minY) / rangeY) * innerH;

  const lastPnl = ys[ys.length - 1];
  const stroke = lastPnl >= 0 ? '#10b981' : '#ef4444';
  const fillTop = lastPnl >= 0 ? 'rgba(16,185,129,0.28)' : 'rgba(239,68,68,0.26)';
  const zeroY = yOf(0);
  const lineD = pts.map((p, i) => `${i === 0 ? 'M' : 'L'}${xOf(i).toFixed(1)},${yOf(p.pnl).toFixed(1)}`).join(' ');
  const areaD = `${lineD} L${xOf(pts.length - 1).toFixed(1)},${zeroY.toFixed(1)} L${xOf(0).toFixed(1)},${zeroY.toFixed(1)} Z`;

  if ($('chartPeak')) $('chartPeak').textContent = 'Peak ' + fmtMoney(Math.max(0, ...ys));

  wrap.innerHTML = `
    <svg viewBox="0 0 ${W} ${H}" preserveAspectRatio="none" role="img" aria-label="Session equity curve">
      <defs>
        <linearGradient id="eqGrad" x1="0" y1="0" x2="0" y2="1">
          <stop offset="0%" stop-color="${fillTop}"/>
          <stop offset="100%" stop-color="rgba(16,185,129,0)"/>
        </linearGradient>
      </defs>
      <line x1="${padL}" y1="${padT}" x2="${W - padR}" y2="${padT}" stroke="rgba(148,163,184,0.12)" stroke-dasharray="3 4"/>
      <line x1="${padL}" y1="${zeroY.toFixed(1)}" x2="${W - padR}" y2="${zeroY.toFixed(1)}" stroke="rgba(148,163,184,0.34)" stroke-dasharray="4 4"/>
      <line x1="${padL}" y1="${H - padB}" x2="${W - padR}" y2="${H - padB}" stroke="rgba(148,163,184,0.12)"/>
      <text x="${padL - 6}" y="${padT + 4}" fill="#7f8fa4" font-size="10" font-family="JetBrains Mono,monospace" text-anchor="end">${maxY.toFixed(0)}</text>
      <text x="${padL - 6}" y="${zeroY + 3}" fill="#7f8fa4" font-size="10" font-family="JetBrains Mono,monospace" text-anchor="end">0</text>
      <text x="${padL - 6}" y="${H - padB}" fill="#7f8fa4" font-size="10" font-family="JetBrains Mono,monospace" text-anchor="end">${minY.toFixed(0)}</text>
      <path d="${areaD}" fill="url(#eqGrad)"/>
      <path d="${lineD}" fill="none" stroke="${stroke}" stroke-width="2.4" stroke-linejoin="round" stroke-linecap="round"/>
      <circle cx="${xOf(pts.length - 1).toFixed(1)}" cy="${yOf(lastPnl).toFixed(1)}" r="4" fill="${stroke}" stroke="#090d12" stroke-width="1.5"/>
      <text x="${padL}" y="${H - 6}" fill="#556478" font-size="10" font-family="JetBrains Mono,monospace">R0</text>
      <text x="${W - padR}" y="${H - 6}" fill="#556478" font-size="10" font-family="JetBrains Mono,monospace" text-anchor="end">R${pts[pts.length - 1].round}</text>
    </svg>`;
}

/* ═══ TREND & FREQUENCY ═══ */
function renderTrend(draws, trend) {
  if (draws && draws.length) {
    $('trendStrip').innerHTML = draws.slice(0, 24).map((d, i) => {
      const side = Number(d.number) >= 5 ? 'big' : 'small';
      const lbl = side === 'big' ? 'B' : 'S';
      return `<div class="ball ${side} ${i === 0 ? 'latest' : ''}" title="#${esc(d.issue)} → ${d.number} (${side.toUpperCase()})">${numImg(d.number) ? `<img class="ball-img" src="${numImg(d.number)}" alt="${d.number}" draggable="false">` : `<span>${d.number}</span>`}<small>${lbl}</small></div>`;
    }).join('');
  }
  if (!trend) return;
  $('ratioBig').style.width = trend.bigPct + '%';
  $('ratioSmall').style.width = trend.smallPct + '%';
  $('legendBig').textContent = `BIG ${trend.bigPct}% (${trend.big})`;
  $('legendSmall').textContent = `SMALL ${trend.smallPct}% (${trend.small})`;
  if (trend.currentStreak && trend.currentStreak.side) {
    const s = trend.currentStreak;
    $('streakPill').textContent = `${s.side} ×${s.count}`;
    $('streakPill').className = 'badge ' + (s.side === 'BIG' ? 'big' : 'small');
  }
  if ($('hotColdBadge')) {
    $('hotColdBadge').textContent = `Hot ${trend.hotNumber ?? '—'} · Cold ${trend.coldNumber ?? '—'}`;
  }
  if ($('freqGrid') && Array.isArray(trend.numberFreq)) {
    const maxF = Math.max(1, ...trend.numberFreq);
    $('freqGrid').innerHTML = trend.numberFreq.map((c, n) => {
      const pct = Math.round((c / maxF) * 100);
      return `<div class="freq-col">
        <span class="freq-count">${c}</span>
        <div class="freq-bar-wrap"><div class="freq-bar ${n >= 5 ? 'big' : ''}" style="height:${Math.max(4, pct)}%"></div></div>
        <span class="freq-num">${n}</span>
      </div>`;
    }).join('');
  }
}

async function refreshDraws() {
  const gc = $('gameCode').value || 'WinGo_30S';
  const dur = gc === 'WinGo_1M' ? 60 : gc === 'WinGo_3M' ? 180 : gc === 'WinGo_5M' ? 300 : 30;
  if ($('cdGameLabel')) $('cdGameLabel').textContent = gc.replace('_', ' ');
  try {
    const d = await apiGet('/api/wingo/history?game=' + encodeURIComponent(gc));
    if (d && d.ok) {
      renderTrend(d.draws, d.trend);
      if (typeof d.timeLeft === 'number') updateCountdown(d.timeLeft, dur);
      if (d.localPrediction && (!lastBotState || !lastBotState.prediction)) {
        renderPrediction(d.localPrediction);
      }
    }
  } catch (_) {}
}

function updateCountdown(left, dur) {
  const sec = Math.max(0, Math.round(left));
  const pct = Math.max(0, Math.min(100, (sec / Math.max(1, dur)) * 100));
  const el = $('cdSec');
  const fill = $('cdFill');
  if (el) {
    el.textContent = sec + 's';
    el.className = 'countdown-sec' + (sec <= 6 ? ' urgent' : '');
  }
  if (fill) {
    fill.style.width = pct + '%';
    fill.className = 'progress-fill' + (sec <= 6 ? ' urgent' : '');
  }
}

/* ═══ PREDICTION / AI ═══ */
function renderPrediction(p) {
  if (!p) return;
  const ch = $('aiChoice'), cf = $('aiConf'), bar = $('aiConfBar'), mods = $('aiModels');
  const badge = $('aiSourceBadge'), reason = $('aiReason');
  if (badge) {
    badge.textContent = (p.source || 'SIGNAL').toUpperCase();
    badge.className = 'badge ' + (p.source === 'ai' ? 'live' : 'info');
  }
  if (p.choice) {
    ch.textContent = p.choice;
    ch.className = 'signal-choice ' + (p.choice === 'BIG' ? 'big' : 'small');
    const confPct = Math.round((p.confidence || 0) * 100);
    cf.textContent = confPct + '%';
    bar.style.width = Math.min(100, confPct) + '%';
    reason.textContent = p.reasoning || (p.latencyMs ? `Source: ${p.source} · ${p.latencyMs}ms · pBig ${p.pBig}%` : `pBig ${p.pBig}% · ${p.modelCount || 0} statistical models`);
  } else {
    ch.textContent = 'SKIP';
    ch.className = 'signal-choice';
    cf.textContent = Math.round((p.confidence || 0) * 100) + '%';
    bar.style.width = Math.round((p.confidence || 0) * 100) + '%';
    reason.textContent = p.reason || p.fallbackReason || 'Waiting for clearer signal';
  }
  const mb = p.breakdown || {};
  const entries = Object.entries(mb);
  if (entries.length) {
    mods.innerHTML = entries.map(([name, v]) => {
      const pBig = Number(v.pBig || 50);
      const isBig = pBig >= 50;
      const sidePct = isBig ? pBig : (100 - pBig);
      return `<div class="model-bar">
        <span class="model-name" title="${esc(name)}">${esc(name)}</span>
        <div class="model-track"><div class="model-fill ${isBig ? 'big' : ''}" style="width:${Math.min(100, sidePct)}%"></div></div>
        <span class="model-val">${isBig ? 'B' : 'S'} ${sidePct.toFixed(0)}%</span>
      </div>`;
    }).join('');
  } else {
    mods.innerHTML = '<div class="field-hint">No model breakdown available yet.</div>';
  }
}

async function runLocalPredict() {
  $('btnRunLocal').disabled = true;
  try {
    const r = await apiPost('/api/predict', { gameCode: $('gameCode').value });
    if (r && r.ok && r.prediction) {
      renderPrediction(r.prediction);
      toast(`Local Ensemble → ${r.prediction.choice || 'SKIP'}`, 'ok');
    } else toast((r && r.reason) || 'Prediction failed', 'err');
  } catch (e) { toast(e.message, 'err'); }
  finally { $('btnRunLocal').disabled = false; }
}



function renderHistory(hist) {
  const box = $('historyBox');
  if (!box) return;
  let list = Array.isArray(hist) ? hist : [];
  if (histFilter === 'win') list = list.filter((h) => h.won);
  else if (histFilter === 'loss') list = list.filter((h) => !h.won);
  else if (histFilter === 'paper') list = list.filter((h) => h.dryRun);
  else if (histFilter === 'live') list = list.filter((h) => !h.dryRun);

  if (!list.length) {
    box.innerHTML = '<div class="empty-state"><svg width="26" height="26"><use href="#ic-history"/></svg><strong>No matching bets</strong><span>Adjust filter or start the bot</span></div>';
    return;
  }

  box.innerHTML = list.map((h) => {
    const win = !!h.won;
    const n = Number(h.number);
    const numColor = n === 0 || n === 5 ? '#fbbf24' : [1, 3, 7, 9].includes(n) ? '#f87171' : '#34d399';
    const src = h.source ? ` · ${esc(h.source)}` : '';
    const conf = h.confidence != null ? ` ${Math.round(h.confidence * 100)}%` : '';
    return `<div class="hist-row ${win ? 'win' : 'loss'}">
      <div class="hist-ic"><svg width="15" height="15"><use href="#${win ? 'ic-check' : 'ic-x'}"/></svg></div>
      <div class="hist-meta">
        <div class="hist-top">
          <span class="badge ${h.choice === 'BIG' ? 'big' : 'small'}">${esc(h.choice)}</span>
          <span class="mono">₹${h.amount}</span>
          <span class="badge ${h.dryRun ? 'paper' : 'live'}">${h.dryRun ? 'PAPER' : 'LIVE'}</span>
        </div>
        <div class="hist-sub">#${esc(String(h.period || '').slice(-8))}${src}${conf}</div>
      </div>
      <div class="hist-right">
        ${numImg(n) ? `<img class="hist-num-img" src="${numImg(n)}" alt="${n}" draggable="false">` : `<div class="hist-num" style="color:${numColor}">${n}</div>`}
        <div class="hist-delta ${win ? 'pos' : 'neg'}">${fmtMoney(h.delta, true)}</div>
      </div>
    </div>`;
  }).join('');
}


function renderBetFeed(hist) {
  const box = $('betFeed');
  if (!box) return;
  const list = Array.isArray(hist) ? hist.slice(0, 15) : [];

  if ($('betFeedBadge')) {
    if (list.length) {
      const wins = list.filter((h) => h.won).length;
      const losses = list.length - wins;
      $('betFeedBadge').textContent = wins + 'W / ' + losses + 'L';
      $('betFeedBadge').className = 'badge ' + (wins >= losses ? 'win' : 'loss');
    } else {
      $('betFeedBadge').textContent = '—';
      $('betFeedBadge').className = 'badge info';
    }
  }

  if (!list.length) {
    box.innerHTML = '<div class="empty-state"><svg width="24" height="24"><use href="#ic-history"/></svg><strong>No bets yet</strong><span>Start the bot to see results here</span></div>';
    return;
  }

  box.innerHTML = list.map((h) => {
    const win = !!h.won;
    const n = Number(h.number);
    const img = numImg(n);
    const d = Number(h.delta || 0);
    const deltaStr = (d >= 0 ? '+' : '-') + '₹' + Math.abs(d).toFixed(2);
    const period = String(h.period || '').slice(-6);
    const amt = Math.round(Number(h.amount) || 0);

    const numHtml = img
      ? `<img class="bet-num-img" src="${img}" alt="${n}" draggable="false" onerror="this.style.display='none';this.nextElementSibling&&(this.nextElementSibling.style.display='inline')"><span class="bet-num-fallback" style="display:none">${n}</span>`
      : `<span class="bet-num-txt">${n}</span>`;

    return `<div class="bet-row ${win ? 'win' : 'loss'}">
      <span class="bet-period mono">#${esc(period)}</span>
      <span class="bet-num">${numHtml}</span>
      <span class="bet-amount mono">₹${amt}</span>
      <span class="bet-delta ${win ? 'pos' : 'neg'} mono">${deltaStr}</span>
    </div>`;
  }).join('');
}

function showResetConfirm(show) {
  $('resetConfirmBar').classList.toggle('show', !!show);
}

function setHistFilter(f) {
  histFilter = f || 'all';
  document.querySelectorAll('[data-hf]').forEach((c) => c.classList.toggle('active', c.dataset.hf === histFilter));
  if (lastBotState) renderHistory(lastBotState.history || []);
}

function copySession(btnId) {
  const btn = document.getElementById('sessionIdBtn');
  if (!btn) return;
  const sid = (btn.textContent || '').trim();
  if (!sid || sid === '—') return;
  const cmd = '/attach ' + sid;
  if (navigator.clipboard && navigator.clipboard.writeText) {
    navigator.clipboard.writeText(cmd).then(
      () => toast('Copied: ' + cmd, 'ok'),
      () => toast('Copy failed — session: ' + sid, 'warn')
    );
  } else {
    toast('Session ID: ' + sid, 'ok');
  }
}

async function confirmReset() {
  const r = await apiPost('/api/reset', {});
  showResetConfirm(false);
  if (r && r.ok) {
    lastKnownRounds = 0;
    toast('Session reset cleanly', 'ok');
    poll();
  } else toast((r && r.reason) || 'Reset failed', 'err');
}

function setLogLevel(lv) {
  logLevel = lv;
  document.querySelectorAll('[data-lf]').forEach((c) => c.classList.toggle('active', c.dataset.lf === lv));
  pollLogs();
}

async function pollLogs() {
  if (currentPage !== 'main') return;
  try {
    const q = encodeURIComponent(($('logSearch') && $('logSearch').value) || '');
    const r = await apiGet(`/api/logs?n=150&level=${encodeURIComponent(logLevel)}&q=${q}`);
    const entries = r.entries || [];
    lastLogLines = r.logs || [];
    const box = $('logs');
    if (!box) return;
    if (!entries.length) {
      box.innerHTML = '<div style="color:var(--dim);padding:8px 0">No matching log lines.</div>';
      return;
    }
    const atBottom = box.scrollHeight - box.scrollTop - box.clientHeight < 40;
    box.innerHTML = entries.map((e) => {
      const t = String(e.ts || '').slice(11, 19);
      return `<div class="log-line"><span class="log-ts">${esc(t)}</span><span class="log-lv ${esc(e.level)}">${esc(e.level)}</span><span class="log-msg">${esc(e.msg)}</span></div>`;
    }).join('');
    if (atBottom) box.scrollTop = box.scrollHeight;
  } catch (_) {}
}

async function copyLogs() {
  try {
    await navigator.clipboard.writeText(lastLogLines.join('\n'));
    toast('Logs copied to clipboard', 'ok');
  } catch (_) {
    toast('Copy not available in this browser', 'warn');
  }
}

async function clearServerLogs() {
  await apiPost('/api/logs/clear', {});
  pollLogs();
  toast('Logs cleared', 'ok');
}

/* ═══ TELEGRAM ═══ */
function applyTelegramUI(tg) {
  if (!tg) return;
  const connected = !!tg.connected;
  if ($('tgStatusBadge')) {
    $('tgStatusBadge').textContent = connected ? 'CONNECTED' : 'NOT CONNECTED';
    $('tgStatusBadge').className = 'badge ' + (connected ? 'win' : 'loss');
  }
  if ($('sideTgState')) {
    $('sideTgState').textContent = connected ? 'ON' : 'OFF';
    $('sideTgState').className = 'badge ' + (connected ? 'win' : 'loss');
  }
  if ($('tgDisconnectedView')) $('tgDisconnectedView').style.display = connected ? 'none' : 'block';
  if ($('tgConnectedView')) $('tgConnectedView').style.display = connected ? 'block' : 'none';
  if (connected) {
    const uname = tg.username ? '@' + tg.username : (tg.firstName || 'User');
    if ($('tgConnectedUsername')) $('tgConnectedUsername').textContent = uname;
    if ($('tgConnectedChatId')) $('tgConnectedChatId').textContent = tg.chatId || '—';
    if ($('tgConnectedAt')) {
      try { $('tgConnectedAt').textContent = tg.linkedAt ? new Date(tg.linkedAt).toLocaleString() : '—'; }
      catch (_) { $('tgConnectedAt').textContent = '—'; }
    }
  }
  if ($('ovTgStatus')) {
    if (connected) {
      $('ovTgStatus').textContent = tg.username ? '@' + tg.username : 'Connected';
      $('ovTgStatus').classList.add('live');
    } else {
      $('ovTgStatus').textContent = 'Not connected';
      $('ovTgStatus').classList.remove('live');
    }
  }
}

async function saveTelegram() {
  const r = await apiPost('/api/telegram/config', {
    token: $('tgToken').value.trim(),
    chatId: $('tgChatId').value.trim(),
    enabled: $('tgEnabled').checked,
  });
  if (r && r.ok) {
    $('tgToken').value = '';
    applyTelegramUI(r);
    showMsg('tgMsg', r.enabled ? 'Telegram enabled and saved' : 'Telegram updated (disabled)', 'ok');
    toast('Telegram settings updated', 'ok');
  } else {
    showMsg('tgMsg', 'Update failed', 'err');
  }
}

async function testTelegram() {
  const r = await apiPost('/api/telegram/test', {});
  if (r && r.ok) {
    showMsg('tgMsg', 'Test message delivered to Telegram!', 'ok');
    toast('Telegram test sent', 'ok');
  } else {
    showMsg('tgMsg', (r && r.reason) || 'Send failed', 'err');
  }
}

/* ═══ MAIN STATUS POLL ═══ */

async function connectTelegram() {
  const code = ($('tgLinkCode') && $('tgLinkCode').value || '').trim().toUpperCase();
  if (!code) return showMsg('tgMsg', 'Enter link code first', 'err');
  const r = await apiPost('/api/telegram/link', { code });
  if (r && r.ok) {
    showMsg('tgMsg', '✅ Connected as ' + (r.username ? '@' + r.username : 'chat ' + r.chatId), 'ok');
    if ($('tgLinkCode')) $('tgLinkCode').value = '';
    applyTelegramUI({ connected: true, chatId: r.chatId, username: r.username, firstName: r.firstName, linkedAt: r.linkedAt });
    toast('Telegram connected', 'ok');
  } else {
    showMsg('tgMsg', (r && r.reason) || 'Invalid code', 'err');
  }
}

async function disconnectTelegram() {
  const r = await apiPost('/api/telegram/disconnect', {});
  if (r && r.ok) {
    applyTelegramUI({ connected: false });
    toast('Telegram disconnected', 'warn');
  } else {
    toast('Disconnect failed', 'err');
  }
}


function openQuickStats() {
  const modal = $('quickStatsModal');
  if (!modal) return;
  modal.classList.add('open');
  renderQuickStats();
}
function closeQuickStats() {
  const modal = $('quickStatsModal');
  if (!modal) return;
  modal.classList.remove('open');
}
function renderQuickStats() {
  const box = $('qsBetList');
  if (!box) return;
  const st = lastBotState || {};
  const list = Array.isArray(st.history) ? st.history.slice(0, 30) : [];

  if (!list.length) {
    box.innerHTML = '<div class="empty-state"><svg width="24" height="24"><use href="#ic-history"/></svg><strong>No bets yet</strong><span>Start the bot to see results here</span></div>';
    return;
  }

  box.innerHTML = list.map((h) => {
    const win = !!h.won;
    const n = Number(h.number);
    const img = numImg(n);
    const d = Number(h.delta || 0);
    const deltaStr = (d >= 0 ? '+' : '-') + '₹' + Math.abs(d).toFixed(2);
    const period = String(h.period || '').slice(-6);
    const amt = Math.round(Number(h.amount) || 0);
    const numHtml = img
      ? `<img class="bet-num-img" src="${img}" alt="${n}" draggable="false"><span class="bet-num-fallback" style="display:none">${n}</span>`
      : `<span class="bet-num-txt">${n}</span>`;

    return `<div class="bet-row ${win ? 'win' : 'loss'}">
      <span class="bet-period mono">#${esc(period)}</span>
      <span class="bet-num">${numHtml}</span>
      <span class="bet-amount mono">₹${amt}</span>
      <span class="bet-delta ${win ? 'pos' : 'neg'} mono">${deltaStr}</span>
    </div>`;
  }).join('');
}

function renderStatus(st) {
  lastBotState = st;

  // Trigger sound chime & toast on new settled round
  const curRounds = Number(st.rounds || 0);
  if (lastKnownRounds >= 0 && curRounds > lastKnownRounds && st.history && st.history[0]) {
    const latestBet = st.history[0];
    playChime(latestBet.won);
    toast(`${latestBet.won ? 'WIN' : 'LOSS'} #${String(latestBet.period).slice(-4)} · ${fmtMoney(latestBet.delta, true)}`, latestBet.won ? 'ok' : 'err');
  }
  lastKnownRounds = curRounds;

  const pnl = Number(st.pnl || 0);
  if (dryRunMode) {
    $('walletBal').textContent = fmtMoney(pnl, true);
    $('balUpdated').textContent = st.running ? 'Paper trading active' : 'Paper mode ready (no real funds)';
  }

  $('pnlVal').textContent = fmtMoney(pnl, true);
  $('pnlVal').className = 'kpi-val ' + (pnl > 0 ? 'pos' : pnl < 0 ? 'neg' : '');

  const s = st.stats || {};
  $('roiSub').textContent = `ROI ${Number(s.roiPct || 0).toFixed(1)}% · Wagered ₹${Math.round(s.totalWagered || 0)}`;
  $('winRateVal').textContent = Number(s.winRate || 0).toFixed(1) + '%';
  $('wlVal').textContent = `${st.wins || 0}W / ${st.losses || 0}L · Max W ${s.maxWinStreak || 0}`;
  $('nextStake').textContent = '₹' + Math.round(st.stake || Number($('baseAmount').value) || 10);
  $('stakeSub').textContent = `Rounds ${st.rounds || 0} · ${(st.opts && st.opts.progression) || $('progression').value}`;
  const maxL = (st.opts && st.opts.maxLossStreak) || Number($('maxLossStreak').value) || 5;
  $('lossGuardVal').textContent = `${st.lossStreak || 0} / ${maxL}`;
  $('ddSub').textContent = `Max DD ${fmtMoney(s.drawdown || 0)}`;

  // Topbar status pill
  const pill = $('botPill'), pTxt = $('botPillText');
  if (st.waitingForWinGo) { pill.className = 'status-pill waiting'; pTxt.textContent = 'WAITING'; }
  else if (st.running && st.paused) { pill.className = 'status-pill paused'; pTxt.textContent = 'PAUSED'; }
  else if (st.running) { pill.className = 'status-pill running'; pTxt.textContent = st.dryRun ? 'PAPER RUN' : 'LIVE RUN'; }
  else { pill.className = 'status-pill'; pTxt.textContent = 'IDLE'; }

  $('btnPause').disabled = !st.running;
  $('btnPauseText').textContent = st.paused ? 'Resume' : 'Pause';

  // Alert banner
  const ban = $('stopBanner'), banTxt = $('stopBannerText');
  if (st.lastError && st.running) {
    ban.className = 'alert-banner show warn';
    banTxt.textContent = st.lastError;
  } else if (!st.running && st.stopReason && st.stopReason !== 'Stopped by user') {
    ban.className = 'alert-banner show ' + (/profit/i.test(st.stopReason) ? 'ok' : 'err');
    banTxt.textContent = 'Last stop: ' + st.stopReason;
  } else {
    ban.className = 'alert-banner';
  }

  $('lastIssue').textContent = st.lastIssue ? '#' + String(st.lastIssue).slice(-8) : '—';
    $('ovMode').textContent = (st.opts && st.opts.mode) || $('mode').value;
  $('sideUptime').textContent = fmtUptime(st.uptimeSec);

  const pb = $('pendingBet'), pBadge = $('pendingBadge');
  if (st.pending) {
    pb.innerHTML = `<span class="badge ${st.pending.choice === 'BIG' ? 'big' : 'small'}">${esc(st.pending.choice)}</span> ₹${st.pending.amount}`;
    pBadge.textContent = 'OPEN';
    pBadge.className = 'badge paper';
  } else if (st.running && st.paused) {
    pb.textContent = 'Paused';
    pBadge.textContent = 'PAUSED';
    pBadge.className = 'badge paper';
  } else if (st.running) {
    pb.textContent = 'Scanning…';
    pBadge.textContent = 'ACTIVE';
    pBadge.className = 'badge live';
  } else {
    pb.textContent = '—';
    pBadge.textContent = 'IDLE';
    pBadge.className = 'badge info';
  }

  // Stats detail
  $('statWagered').textContent = fmtMoney(s.totalWagered || 0);
  $('statWon').textContent = fmtMoney(s.totalWon || 0);
  $('statLost').textContent = fmtMoney(s.totalLost || 0);
  $('statBigWin').textContent = fmtMoney(s.biggestWin || 0);
  $('statBigLoss').textContent = fmtMoney(s.biggestLoss || 0);
  $('statMaxWin').textContent = s.maxWinStreak || 0;
  $('statMaxLoss').textContent = s.maxLossStreak || 0;
  $('statDD').textContent = fmtMoney(s.drawdown || 0);
  $('statAvgStake').textContent = fmtMoney(s.avgStake || 0);
  $('statSkipped').textContent = s.skippedRounds || 0;

  if (st.telegram) applyTelegramUI(st.telegram);
  if (st.lastDraws && st.lastDraws.length && st.trend) renderTrend(st.lastDraws, st.trend);
  if (st.prediction || st.localPrediction) renderPrediction(st.prediction || st.localPrediction);

  renderEquityCurve(st.equityCurve || []);
  renderHistory(st.history || []);
  renderBetFeed(st.history || []);
  try { const qm = $('quickStatsModal'); if (qm && qm.classList.contains('open')) renderQuickStats(); } catch(_) {}
  updateSeqPreview();
}

async function poll() {
  if (currentPage !== 'main') return;
  try {
    const st = await apiGet('/api/status');
    if (st && st.ok) renderStatus(st);
  } catch (_) {}
  if (currentTab === 'history') pollLogs();
}

// Local countdown ticker between polls
setInterval(() => {
  if (currentPage !== 'main') return;
  const gc = $('gameCode').value || 'WinGo_30S';
  const dur = gc === 'WinGo_1M' ? 60 : gc === 'WinGo_3M' ? 180 : gc === 'WinGo_5M' ? 300 : 30;
  const nowSec = Math.floor(Date.now() / 1000);
  const left = dur - (nowSec % dur);
  updateCountdown(left === 0 ? dur : left, dur);
}, 1000);

setInterval(poll, 2000);
setInterval(() => { if (currentPage === 'main') refreshDraws(); }, 5000);

/* ═══ BOOT ═══ */


function toggleTheme(checked) {
  // checked = true -> dark/black theme, false -> white primary
  document.body.classList.toggle('dark', !!checked);
  document.body.classList.remove('light');
  try { localStorage.setItem('cpab_theme', checked ? 'dark' : 'white'); } catch (_) {}
}
function initTheme() {
  let saved = 'white';
  try { saved = localStorage.getItem('cpab_theme') || 'white'; } catch (_) {}
  const isDark = saved === 'dark';
  document.body.classList.toggle('dark', isDark);
  document.body.classList.remove('light');
  const el = document.getElementById('prefTheme');
  if (el) el.checked = isDark;
}

async function init() {
  initTheme();
  initMirrorRefs();
  if (localStorage.getItem('cpab_token')) {
    authToken = localStorage.getItem('cpab_token');
    const ok = await apiGet('/api/auth/check').catch(() => null);
    if (ok && ok.valid) { showPage('login'); return; }
    localStorage.removeItem('cpab_token');
    authToken = '';
    if (ok && ok.reason && ok.reason !== 'invalid token') {
      showMsg('keyMsg', ok.reason, 'err');
    }
  }
  showPage('key');
}
init();







