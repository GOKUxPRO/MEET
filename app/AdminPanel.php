<?php
class AdminPanel {
  public static function render(Database $db, string $adminSecret, string $routePath): void {
    header('Content-Type: text/html; charset=utf-8');
    header('X-Robots-Tag: noindex, nofollow');
    if (session_status() === PHP_SESSION_NONE) {
      @session_start();
    }

    $err = '';
    $msg = '';
    $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');

    if ($method === 'POST') {
      $act = (string)($_POST['action'] ?? '');
      if ($act === 'admin_login') {
        $pw = trim((string)($_POST['admin_key'] ?? ''));
        if ($adminSecret !== '' && $pw !== '' && hash_equals($adminSecret, $pw)) {
          $_SESSION['goku_admin_ok'] = true;
          header('Location: ' . $routePath);
          exit;
        }
        $err = 'Invalid admin key';
      } elseif (!empty($_SESSION['goku_admin_ok'])) {
        if ($act === 'admin_logout') {
          unset($_SESSION['goku_admin_ok']);
          header('Location: ' . $routePath);
          exit;
        }
        if ($act === 'create_key') {
          $rawKey = strtoupper(trim((string)($_POST['key'] ?? '')));
          if ($rawKey === '') {
            $rawKey = 'GK-' . strtoupper(bin2hex(random_bytes(4)));
          }
          $rawKey = preg_replace('/[^A-Z0-9_-]/', '', $rawKey);
          $days = (int)($_POST['days'] ?? 30);
          $expMs = $days > 0 ? ((time() * 1000) + ($days * 86400000)) : 0;
          if ($rawKey !== '') {
            $db->upsertLicense($rawKey, $expMs, true);
            $msg = "Key saved: {$rawKey}";
          } else {
            $err = 'Invalid key format (use A-Z, 0-9, -, _)';
          }
        } elseif ($act === 'toggle_key') {
          $k = (string)($_POST['key'] ?? '');
          $to = ((string)($_POST['to'] ?? '1')) === '1';
          if ($k !== '') {
            $db->setLicenseActive($k, $to);
            $msg = ($to ? 'Enabled: ' : 'Disabled: ') . $k;
          }
        } elseif ($act === 'delete_key') {
          $k = (string)($_POST['key'] ?? '');
          if ($k !== '') {
            $db->deleteLicense($k);
            $msg = 'Deleted: ' . $k;
          }
        }
      }
    }

    $authed = !empty($_SESSION['goku_admin_ok']);
    $licenses = $authed ? $db->listLicenses() : [];
    $activeKeysCount = 0;
    $expiredKeysCount = 0;
    $disabledKeysCount = 0;
    $nowMs = time() * 1000;
    foreach ($licenses as $l) {
      $exp = (int)($l['expired_time'] ?? 0);
      $isExp = $exp > 0 && $nowMs > $exp;
      $isAct = (int)($l['active'] ?? 0) === 1;
      if ($isExp) {
        $expiredKeysCount++;
      } elseif (!$isAct) {
        $disabledKeysCount++;
      } else {
        $activeKeysCount++;
      }
    }
    $e = function ($v) { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); };
    $fmtTs = function ($ms) {
      $n = (int)$ms;
      if ($n <= 0) return 'Never';
      return gmdate('d M Y, H:i', (int)($n / 1000)) . ' UTC';
    };
    ?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<title>GOKU · Admin Console</title>
<style>
  :root{
    --bg:#060911;--bg2:#0c1220;--card:rgba(17,24,39,.78);--card-solid:#111827;
    --border:rgba(148,163,184,.14);--text:#f1f5f9;--muted:#94a3b8;
    --accent:#3b82f6;--accent-2:#6366f1;--ok:#10b981;--warn:#f59e0b;--err:#ef4444;
  }
  *{box-sizing:border-box}
  body{
    margin:0;min-height:100vh;color:var(--text);padding:24px 16px 48px;
    font-family:Inter,system-ui,-apple-system,Segoe UI,Roboto,sans-serif;
    background:
      radial-gradient(900px 420px at 10% -10%, rgba(59,130,246,.16), transparent 60%),
      radial-gradient(700px 380px at 95% 0%, rgba(99,102,241,.14), transparent 60%),
      var(--bg);
  }
  .wrap{max-width:1060px;margin:0 auto}
  .topbar{
    display:flex;justify-content:space-between;align-items:center;gap:12px;
    margin-bottom:20px;padding:14px 18px;border-radius:16px;
    background:var(--card);border:1px solid var(--border);backdrop-filter:blur(14px);
  }
  .brand{display:flex;align-items:center;gap:12px}
  .logo{
    width:40px;height:40px;border-radius:12px;display:grid;place-items:center;font-weight:800;
    background:linear-gradient(135deg,var(--accent),var(--accent-2));color:#fff;
    box-shadow:0 8px 24px rgba(59,130,246,.32);font-size:17px;
  }
  .brand h1{margin:0;font-size:18px;letter-spacing:-.01em}
  .brand p{margin:2px 0 0;font-size:12px;color:var(--muted)}
  .card{
    background:var(--card);border:1px solid var(--border);border-radius:16px;
    padding:20px;margin-bottom:18px;backdrop-filter:blur(14px);
    box-shadow:0 12px 32px rgba(0,0,0,.28);
  }
  .card-head{display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;margin-bottom:14px}
  .card-title{margin:0;font-size:15px;font-weight:700;display:flex;align-items:center;gap:8px}
  .dot{width:8px;height:8px;border-radius:99px;background:var(--accent);box-shadow:0 0 10px var(--accent)}
  .stats{display:grid;grid-template-columns:repeat(auto-fit,minmax(190px,1fr));gap:14px;margin-bottom:18px}
  .stat{
    background:var(--card);border:1px solid var(--border);border-radius:16px;padding:16px 18px;
    position:relative;overflow:hidden;
  }
  .stat span{font-size:12px;color:var(--muted);font-weight:500}
  .stat b{display:block;font-size:26px;margin-top:6px;letter-spacing:-.02em}
  .stat small{display:block;margin-top:4px;font-size:11px;color:#64748b}
  .row{display:flex;gap:10px;flex-wrap:wrap;align-items:center}
  input,select{
    background:#090d16;border:1px solid var(--border);color:var(--text);
    padding:10px 13px;border-radius:10px;font-size:14px;outline:none;transition:.15s border-color;
  }
  input:focus,select:focus{border-color:var(--accent)}
  button{
    background:linear-gradient(135deg,var(--accent),var(--accent-2));color:#fff;border:0;
    padding:10px 16px;border-radius:10px;font-weight:600;font-size:13px;cursor:pointer;
    transition:transform .12s,opacity .15s;
  }
  button:hover{opacity:.92} button:active{transform:scale(.98)}
  button.sm{padding:6px 10px;font-size:12px;border-radius:8px}
  button.sec{background:#1e293b;border:1px solid var(--border)}
  button.warn{background:rgba(245,158,11,.16);color:#fbbf24;border:1px solid rgba(245,158,11,.35)}
  button.okbtn{background:rgba(16,185,129,.16);color:#34d399;border:1px solid rgba(16,185,129,.35)}
  button.del{background:rgba(239,68,68,.15);color:#f87171;border:1px solid rgba(239,68,68,.35)}
  .table-wrap{overflow-x:auto}
  table{width:100%;border-collapse:collapse;font-size:13px}
  th,td{padding:11px 10px;border-bottom:1px solid var(--border);text-align:left;white-space:nowrap}
  th{color:var(--muted);font-weight:600;font-size:11px;text-transform:uppercase;letter-spacing:.05em}
  tr:hover td{background:rgba(255,255,255,.02)}
  code.key{
    background:#090d16;border:1px solid var(--border);padding:4px 9px;border-radius:7px;
    font-family:ui-monospace,SFMono-Regular,Consolas,monospace;font-size:12.5px;color:#93c5fd;
  }
  .pill{display:inline-flex;align-items:center;gap:5px;padding:3px 9px;border-radius:999px;font-size:11px;font-weight:700}
  .pill.on{background:rgba(16,185,129,.14);color:#34d399;border:1px solid rgba(16,185,129,.3)}
  .pill.off{background:rgba(239,68,68,.14);color:#f87171;border:1px solid rgba(239,68,68,.3)}
  .alert{padding:10px 14px;border-radius:10px;margin-bottom:14px;font-size:13px;font-weight:500}
  .alert.ok{background:rgba(16,185,129,.14);color:#6ee7b7;border:1px solid rgba(16,185,129,.3)}
  .alert.err{background:rgba(239,68,68,.14);color:#fca5a5;border:1px solid rgba(239,68,68,.3)}
  .login-shell{max-width:410px;margin:70px auto}
  .muted{color:var(--muted);font-size:12px}
</style>
</head>
<body>
<div class="wrap">
<?php if (!$authed): ?>
  <div class="card login-shell">
    <div class="brand" style="margin-bottom:18px">
      <div class="logo">G</div>
      <div>
        <h1>Admin Console</h1>
        <p>Server-side MySQL License Control</p>
      </div>
    </div>
    <?php if ($err !== ''): ?><div class="alert err"><?= $e($err) ?></div><?php endif; ?>
    <form method="post">
      <input type="hidden" name="action" value="admin_login">
      <div class="row">
        <input type="password" name="admin_key" placeholder="Enter Admin Key" style="flex:1" required autofocus>
        <button type="submit">Unlock</button>
      </div>
    </form>
  </div>
<?php else: ?>
  <div class="topbar">
    <div class="brand">
      <div class="logo">G</div>
      <div>
        <h1>GOKU Admin Console</h1>
        <p>MySQL License Key Management</p>
      </div>
    </div>
    <form method="post" style="margin:0">
      <input type="hidden" name="action" value="admin_logout">
      <button class="sec sm" type="submit">Lock / Logout</button>
    </form>
  </div>

  <?php if ($msg !== ''): ?><div class="alert ok"><?= $e($msg) ?></div><?php endif; ?>
  <?php if ($err !== ''): ?><div class="alert err"><?= $e($err) ?></div><?php endif; ?>

  <div class="stats">
    <div class="stat"><span>Total Keys</span><b><?= count($licenses) ?></b><small>All license records</small></div>
    <div class="stat"><span>Active Keys</span><b><?= $activeKeysCount ?></b><small>Valid login keys</small></div>
    <div class="stat"><span>Expired Keys</span><b><?= $expiredKeysCount ?></b><small>Past expiry date</small></div>
    <div class="stat"><span>Disabled Keys</span><b><?= $disabledKeysCount ?></b><small>Manually turned off</small></div>
  </div>

  <div class="card">
    <div class="card-head">
      <h2 class="card-title"><span class="dot"></span> Create / Update Login Key</h2>
      <span class="muted">Leave key blank to auto-generate</span>
    </div>
    <form method="post" class="row">
      <input type="hidden" name="action" value="create_key">
      <input type="text" name="key" placeholder="e.g. VIP-USER-01 (optional)" style="flex:1;min-width:210px">
      <select name="days">
        <option value="1">1 Day</option>
        <option value="7">7 Days</option>
        <option value="30" selected>30 Days</option>
        <option value="90">90 Days</option>
        <option value="365">365 Days</option>
        <option value="0">Lifetime (No Expiry)</option>
      </select>
      <button type="submit">+ Generate Key</button>
    </form>
  </div>

  <div class="card">
    <div class="card-head">
      <h2 class="card-title"><span class="dot"></span> License Keys (<?= count($licenses) ?>)</h2>
      <input type="search" id="keyFilter" placeholder="Filter keys..." oninput="filterKeys(this.value)" style="padding:7px 11px;font-size:13px">
    </div>
    <div class="table-wrap">
      <table>
        <thead><tr><th>Key</th><th>Status</th><th>Expires</th><th>Last Seen</th><th>Actions</th></tr></thead>
        <tbody id="keyRows">
        <?php foreach ($licenses as $lic):
          $k = (string)$lic['license_key'];
          $exp = (int)$lic['expired_time'];
          $isExpired = $exp > 0 && (time() * 1000) > $exp;
          $isActive = (int)$lic['active'] === 1;
          $isOn = $isActive && !$isExpired;
        ?>
          <tr data-key="<?= $e(strtolower($k)) ?>">
            <td>
              <div class="row" style="gap:6px;flex-wrap:nowrap">
                <code class="key"><?= $e($k) ?></code>
                <button class="sec sm" type="button" onclick="copyKey('<?= $e($k) ?>', this)">Copy</button>
              </div>
            </td>
            <td><span class="pill <?= $isOn ? 'on' : 'off' ?>"><?= $isExpired ? 'EXPIRED' : ($isOn ? 'ACTIVE' : 'DISABLED') ?></span></td>
            <td><?= $e($fmtTs($exp)) ?></td>
            <td><?= $e($fmtTs($lic['last_seen'] ?? 0)) ?></td>
            <td>
              <div class="row" style="gap:6px;flex-wrap:nowrap">
                <form method="post" style="margin:0">
                  <input type="hidden" name="action" value="toggle_key">
                  <input type="hidden" name="key" value="<?= $e($k) ?>">
                  <input type="hidden" name="to" value="<?= $isActive ? '0' : '1' ?>">
                  <button class="sm <?= $isActive ? 'warn' : 'okbtn' ?>" type="submit"><?= $isActive ? 'Disable' : 'Enable' ?></button>
                </form>
                <form method="post" style="margin:0" onsubmit="return confirm('Delete key <?= $e($k) ?>?')">
                  <input type="hidden" name="action" value="delete_key">
                  <input type="hidden" name="key" value="<?= $e($k) ?>">
                  <button class="sm del" type="submit">Delete</button>
                </form>
              </div>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>

<script>
function copyKey(k, btn) {
  if (navigator.clipboard && navigator.clipboard.writeText) {
    navigator.clipboard.writeText(k).then(function(){
      btn.textContent = 'Copied!';
      setTimeout(function(){ btn.textContent = 'Copy'; }, 1200);
    });
  }
}
function filterKeys(q) {
  q = (q || '').toLowerCase().trim();
  document.querySelectorAll('#keyRows tr').forEach(function(tr){
    tr.style.display = !q || (tr.dataset.key || '').indexOf(q) !== -1 ? '' : 'none';
  });
}
</script>
<?php endif; ?>
</div>
</body>
</html>
<?php
    exit;
  }
}
