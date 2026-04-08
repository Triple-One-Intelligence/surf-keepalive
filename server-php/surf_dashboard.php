<?php
require_once __DIR__ . '/auth.php';
requireLogin();

$activeTab = $_GET['tab'] ?? 'reservations';

// Currently active reservation (if any) for the status card.
$activeReservation = null;
$arStmt = $conn->prepare(
    "SELECT r.end_time, u.full_name
       FROM server_reservations r
       JOIN users u ON r.user_id = u.id
      WHERE r.start_time <= NOW() AND r.end_time > NOW()
      ORDER BY r.end_time DESC LIMIT 1"
);
$arStmt->execute();
$activeReservation = $arStmt->get_result()->fetch_assoc();
$arStmt->close();

// Live SURF API status (best effort).
$serverStatus = null;
$sUrl = SURF_API_BASE . '/workspaces/' . SURF_WORKSPACE_ID . '/';
$ch = curl_init($sUrl);
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_HTTPHEADER     => ['Authorization: ' . SURF_API_TOKEN, 'Expect: '],
    CURLOPT_TIMEOUT        => 8,
]);
$sResp = curl_exec($ch);
$sCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
$sErr  = curl_error($ch);
curl_close($ch);
if ($sCode == 200) { $serverStatus = json_decode($sResp, true); }

// Diagnostic listing of all visible workspaces (for the Health tab).
$listUrl = SURF_API_BASE . '/workspaces/?by_owner=true&limit=10';
$ch2 = curl_init($listUrl);
curl_setopt_array($ch2, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_HTTPHEADER     => ['Authorization: ' . SURF_API_TOKEN, 'Expect: '],
    CURLOPT_TIMEOUT        => 8,
]);
$listResp = curl_exec($ch2);
$listCode = curl_getinfo($ch2, CURLINFO_HTTP_CODE);
$listErr  = curl_error($ch2);
$listData = json_decode($listResp, true);
curl_close($ch2);

$serverError = [
    'http_code'      => $sCode,
    'curl_error'     => $sErr,
    'url'            => $sUrl,
    'response'       => mb_substr($sResp ?: '', 0, 500),
    'list_http_code' => $listCode,
    'list_curl_error'=> $listErr,
    'list_url'       => $listUrl,
    'list_response'  => mb_substr($listResp ?: '', 0, 1000),
    'list_data'      => $listData,
    'token_preview'  => SURF_API_TOKEN ? substr(SURF_API_TOKEN, 0, 8) . '…' . substr(SURF_API_TOKEN, -4) : '(empty)',
    'workspace_id'   => SURF_WORKSPACE_ID,
];

function statusColor($status) {
    $map = [
        'running' => '#4CAF50', 'available' => '#4CAF50',
        'paused' => '#ff9800',  'pausing' => '#ff9800',
        'resuming' => '#2196F3','creating' => '#2196F3',
    ];
    return $map[$status] ?? '#999';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>SURF Dashboard</title>
    <link rel="stylesheet" href="style.css">
    <style>
        .dashboard { max-width: 1100px; margin: 0 auto; padding: 20px; }
        .tabs { display: flex; gap: 0; border-bottom: 2px solid #4CAF50; }
        .tab { padding: 10px 24px; cursor: pointer; background: #f5f5f5; border: 1px solid #ddd;
               border-bottom: none; border-radius: 6px 6px 0 0; color: #555; text-decoration: none; }
        .tab.active { background: #4CAF50; color: #fff; border-color: #4CAF50; }
        .panel { background: #fff; border: 1px solid #ddd; border-top: none; padding: 24px; border-radius: 0 0 8px 8px; }
        .status-cards { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 16px; margin-bottom: 24px; }
        .status-card { background: #f8f9fa; border-radius: 8px; padding: 16px; text-align: center; }
        .status-card .value { font-size: 28px; font-weight: bold; margin: 8px 0; }
        .status-card .label { color: #666; font-size: 13px; }
        .server-badge { display: inline-block; padding: 4px 12px; border-radius: 12px; color: #fff; font-weight: bold; font-size: 14px; }
        .action-btns { display: flex; gap: 12px; margin-bottom: 24px; flex-wrap: wrap; }
        .action-btn { padding: 12px 24px; border: none; border-radius: 6px; color: #fff; font-size: 14px;
                      font-weight: 600; cursor: pointer; display: flex; align-items: center; gap: 8px; }
        .action-btn:disabled { opacity: 0.5; cursor: not-allowed; }
        .action-btn.btn-resume { background: #4CAF50; }
        .action-btn.btn-pause  { background: #ff9800; }
        .action-result { margin: 8px 0 16px; padding: 10px 14px; border-radius: 6px; font-size: 13px; display: none; }
        .action-result.success { background:#e8f5e9; color:#2e7d32; border:1px solid #a5d6a7; display:block; }
        .action-result.error   { background:#fce4ec; color:#c62828; border:1px solid #ef9a9a; display:block; }
        .action-result.loading { background:#e3f2fd; color:#1565c0; border:1px solid #90caf9; display:block; }
        .spinner { display:inline-block; width:14px; height:14px; border:2px solid rgba(255,255,255,0.3); border-top-color:#fff; border-radius:50%; animation:spin 0.6s linear infinite; vertical-align:middle; }
        @keyframes spin { to { transform: rotate(360deg); } }
        table.log-table { width:100%; border-collapse:collapse; font-size:14px; }
        table.log-table th { background:#f5f5f5; padding:10px; text-align:left; border-bottom:2px solid #ddd; }
        table.log-table td { padding:8px 10px; border-bottom:1px solid #eee; }
        .health-section { background:#f8f9fa; padding:16px; border-radius:8px; }
        .health-row { display:flex; justify-content:space-between; padding:6px 0; border-bottom:1px solid #eee; font-size:14px; }
        .health-row:last-child { border-bottom:none; }
    </style>
</head>
<body>
    <nav>
        <div>
            <a href="surf_dashboard.php" class="active">SURF Dashboard</a>
            <a href="surf_token.php">API Token</a>
        </div>
        <div class="nav-user">
            <?= htmlspecialchars($_SESSION['full_name']) ?>
            | <a href="logout.php" style="color:#e74c3c;">Sign out</a>
        </div>
    </nav>

<div class="dashboard">
    <h1>SURF Dashboard</h1>

    <div class="status-cards">
        <div class="status-card">
            <div class="label">Workspace status</div>
            <div class="value">
                <?php if ($serverStatus): ?>
                    <span class="server-badge" style="background:<?= statusColor($serverStatus['status']) ?>"><?= strtoupper($serverStatus['status']) ?></span>
                <?php else: ?>
                    <span class="server-badge" style="background:#e74c3c">UNREACHABLE</span>
                <?php endif; ?>
            </div>
        </div>
        <div class="status-card">
            <div class="label">Keep-alive</div>
            <div class="value">
                <?php if ($activeReservation):
                    $remMin = max(0, (int)round((strtotime($activeReservation['end_time']) - time()) / 60)); ?>
                    <span class="server-badge" style="background:#4CAF50;font-size:14px;"><?= $remMin ?>m left</span>
                    <div style="font-size:11px;color:#666;margin-top:4px;"><?= htmlspecialchars($activeReservation['full_name']) ?></div>
                <?php else: ?>
                    <span class="server-badge" style="background:#e74c3c;font-size:14px;">NONE</span>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <div class="action-btns">
        <button class="action-btn btn-resume" onclick="executeAction('resume')">&#9654; Resume</button>
        <button class="action-btn btn-pause"  onclick="executeAction('pause')">&#9208; Pause</button>
    </div>
    <div id="actionResult" class="action-result"></div>

    <div class="tabs">
        <a class="tab <?= $activeTab === 'reservations' ? 'active' : '' ?>" href="?tab=reservations">Reservations</a>
        <a class="tab <?= $activeTab === 'health' ? 'active' : '' ?>" href="?tab=health">Health</a>
    </div>

    <div class="panel">
    <?php if ($activeTab === 'reservations'): ?>
        <h2>Workspace keep-alive reservations</h2>
        <p style="color:#666;">Reserve workspace time to keep it online. <code>keepalive-sh/check.sh</code> polls <code>status.php</code> and pauses the workspace once no reservations remain.</p>

        <div style="display:flex;gap:8px;flex-wrap:wrap;margin:16px 0;">
            <?php foreach ([0.5, 1, 2, 4, 6] as $h): ?>
                <button class="action-btn btn-resume" onclick="makeReservation(<?= $h ?>)"><?= $h < 1 ? '30 min' : ($h . ' h') ?></button>
            <?php endforeach; ?>
        </div>
        <div style="display:flex;gap:8px;align-items:center;margin-bottom:20px;">
            <label style="font-size:14px;color:#555;">Custom:</label>
            <input type="number" id="customHours" min="<?= RESERVATION_MIN_HOURS ?>" max="<?= RESERVATION_MAX_HOURS ?>" step="0.5" value="1" style="width:80px;padding:8px;border:1px solid #ddd;border-radius:4px;">
            <span style="color:#666;font-size:13px;">hours (<?= RESERVATION_MIN_HOURS ?>–<?= RESERVATION_MAX_HOURS ?>)</span>
            <button class="action-btn btn-resume" onclick="makeReservation(parseFloat(document.getElementById('customHours').value))">Reserve</button>
        </div>

        <div id="reserveResult" class="action-result"></div>

        <h3>Active &amp; upcoming reservations</h3>
        <div id="reservationsList" style="min-height:60px;"><p style="color:#999;">Loading…</p></div>

        <script>
        function makeReservation(hours) {
            if (isNaN(hours) || hours < <?= RESERVATION_MIN_HOURS ?> || hours > <?= RESERVATION_MAX_HOURS ?>) {
                showReserveResult('error', 'Hours must be between <?= RESERVATION_MIN_HOURS ?> and <?= RESERVATION_MAX_HOURS ?>');
                return;
            }
            var el = document.getElementById('reserveResult');
            el.className = 'action-result loading';
            el.innerHTML = '<span class="spinner"></span> Reserving ' + hours + ' hours…';
            fetch('api_surf.php?action=reserve', {
                method: 'POST', credentials: 'same-origin',
                headers: {'Content-Type': 'application/json'},
                body: JSON.stringify({hours: hours})
            }).then(function(r) { return r.json().then(function(d) { return {ok: r.ok, data: d}; }); })
              .then(function(res) {
                if (res.ok) {
                    var msg = 'Reserved until ' + res.data.end_time;
                    if (res.data.server_resumed) msg += ' (workspace resumed)';
                    showReserveResult('success', msg);
                    loadReservations();
                } else {
                    showReserveResult('error', res.data.error || 'Failed');
                }
              }).catch(function(e) { showReserveResult('error', 'Network error: ' + e.message); });
        }
        function showReserveResult(type, msg) {
            var el = document.getElementById('reserveResult');
            el.className = 'action-result ' + type;
            el.textContent = (type === 'success' ? '\u2713 ' : '\u2717 ') + msg;
            setTimeout(function() { el.className = 'action-result'; el.textContent = ''; }, 6000);
        }
        function loadReservations() {
            fetch('api_surf.php?action=reservations', {credentials: 'same-origin'})
                .then(function(r) { return r.json(); })
                .then(function(data) {
                    var list = document.getElementById('reservationsList');
                    if (!data.reservations || data.reservations.length === 0) {
                        list.innerHTML = '<p style="color:#999;font-style:italic;">No active reservations — workspace will be paused on the next check.</p>';
                        return;
                    }
                    var html = '<table class="log-table"><thead><tr><th>Who</th><th>Start</th><th>End</th><th>Remaining</th><th>Status</th><th></th></tr></thead><tbody>';
                    data.reservations.forEach(function(r) {
                        var badge = r.is_active
                            ? '<span class="server-badge" style="background:#4CAF50;font-size:12px;padding:2px 8px;">ACTIVE</span>'
                            : '<span class="server-badge" style="background:#2196F3;font-size:12px;padding:2px 8px;">UPCOMING</span>';
                        var actions = '';
                        if (r.is_own) {
                            actions += '<button class="btn btn-small" style="background:#ff9800;color:#fff;margin-right:4px;" onclick="extendReservation(' + r.id + ')">Extend</button>';
                            actions += '<button class="btn btn-small btn-danger" onclick="cancelReservation(' + r.id + ')">Cancel</button>';
                        }
                        html += '<tr><td><strong>' + escHtml(r.full_name) + '</strong></td><td>' + r.start_time + '</td><td>' + r.end_time + '</td><td>' + r.remaining_minutes + ' min</td><td>' + badge + '</td><td>' + actions + '</td></tr>';
                    });
                    html += '</tbody></table>';
                    list.innerHTML = html;
                }).catch(function() { document.getElementById('reservationsList').innerHTML = '<p style="color:#e74c3c;">Failed to load reservations</p>'; });
        }
        function cancelReservation(id) {
            if (!confirm('Cancel this reservation?')) return;
            fetch('api_surf.php?action=cancel_reservation', {
                method: 'POST', credentials: 'same-origin',
                headers: {'Content-Type': 'application/json'},
                body: JSON.stringify({id: id})
            }).then(function(r) { return r.json(); }).then(function() { loadReservations(); });
        }
        function extendReservation(id) {
            var hours = prompt('Extend by how many hours?', '1');
            if (!hours) return;
            hours = parseFloat(hours);
            if (isNaN(hours) || hours < <?= RESERVATION_MIN_HOURS ?> || hours > <?= RESERVATION_MAX_HOURS ?>) {
                alert('Must be between <?= RESERVATION_MIN_HOURS ?> and <?= RESERVATION_MAX_HOURS ?> hours');
                return;
            }
            fetch('api_surf.php?action=extend_reservation', {
                method: 'POST', credentials: 'same-origin',
                headers: {'Content-Type': 'application/json'},
                body: JSON.stringify({id: id, hours: hours})
            }).then(function(r) { return r.json().then(function(d) { return {ok: r.ok, data: d}; }); })
              .then(function(res) {
                if (res.ok) { showReserveResult('success', 'Extended to ' + res.data.new_end_time); loadReservations(); }
                else { showReserveResult('error', res.data.error || 'Failed to extend'); }
              });
        }
        function escHtml(s) { var d = document.createElement('div'); d.textContent = s; return d.innerHTML; }
        loadReservations();
        setInterval(loadReservations, 30000);
        </script>

    <?php elseif ($activeTab === 'health'): ?>
        <div class="health-section">
            <h3>SURF workspace</h3>
            <?php if ($serverStatus): ?>
                <div class="health-row"><span>Name</span><span><?= htmlspecialchars($serverStatus['name'] ?? '-') ?></span></div>
                <div class="health-row"><span>Status</span><span class="server-badge" style="background:<?= statusColor($serverStatus['status']) ?>;font-size:12px;"><?= htmlspecialchars($serverStatus['status']) ?></span></div>
                <div class="health-row"><span>Allowed actions</span><span><?= htmlspecialchars(implode(', ', $serverStatus['allowed_actions'] ?? [])) ?></span></div>
            <?php else: ?>
                <p style="color:#e74c3c;font-weight:bold;">Could not reach the SURF API.</p>
                <div class="health-row"><span>Single workspace URL</span><span style="font-family:monospace;font-size:11px;word-break:break-all;"><?= htmlspecialchars($serverError['url']) ?></span></div>
                <div class="health-row"><span>HTTP status</span><span style="font-family:monospace;"><?= $serverError['http_code'] ?: 'none (connection failed)' ?></span></div>
                <?php if ($serverError['curl_error']): ?>
                    <div class="health-row"><span>cURL error</span><span style="color:#e74c3c;"><?= htmlspecialchars($serverError['curl_error']) ?></span></div>
                <?php endif; ?>
                <?php if ($serverError['list_http_code'] == 200 && !empty($serverError['list_data']['results'])): ?>
                    <p style="margin-top:12px;color:#4CAF50;"><strong>Token works.</strong> Visible workspaces:</p>
                    <table style="width:100%;font-size:12px;border-collapse:collapse;">
                        <tr style="background:#f0f0f0;"><th style="padding:4px 8px;text-align:left;">Name</th><th style="padding:4px 8px;text-align:left;">ID</th><th style="padding:4px 8px;text-align:left;">Status</th></tr>
                        <?php foreach ($serverError['list_data']['results'] as $ws): ?>
                            <tr style="border-bottom:1px solid #eee;">
                                <td style="padding:4px 8px;"><?= htmlspecialchars($ws['name'] ?? '-') ?></td>
                                <td style="padding:4px 8px;font-family:monospace;font-size:11px;"><?= htmlspecialchars($ws['id'] ?? '-') ?></td>
                                <td style="padding:4px 8px;"><span class="server-badge" style="background:<?= statusColor($ws['status'] ?? '') ?>;font-size:11px;padding:2px 6px;"><?= htmlspecialchars($ws['status'] ?? '-') ?></span></td>
                            </tr>
                        <?php endforeach; ?>
                    </table>
                    <p style="margin-top:8px;color:#666;font-size:12px;">Copy the right ID into <code>config.php</code> as <code>SURF_WORKSPACE_ID</code>.</p>
                <?php endif; ?>
                <hr style="margin:12px 0;border:none;border-top:1px solid #ddd;">
                <div class="health-row"><span>Token</span><span style="font-family:monospace;"><?= htmlspecialchars($serverError['token_preview']) ?></span></div>
                <div class="health-row"><span>Workspace ID</span><span style="font-family:monospace;font-size:11px;"><?= htmlspecialchars($serverError['workspace_id']) ?></span></div>
            <?php endif; ?>
        </div>
    <?php endif; ?>
    </div>
</div>

<script>
async function executeAction(action) {
    var resultEl = document.getElementById('actionResult');
    resultEl.className = 'action-result loading';
    resultEl.innerHTML = '<span class="spinner"></span> Sending ' + action + '…';
    document.querySelectorAll('.action-btn').forEach(function(b) { b.disabled = true; });
    try {
        var resp = await fetch('api_surf.php?action=' + action, { method: 'POST', credentials: 'same-origin' });
        var data = await resp.json();
        if (resp.ok) {
            resultEl.className = 'action-result success';
            resultEl.textContent = '\u2713 ' + (data.message || 'OK');
            if (typeof loadReservations === 'function') loadReservations();
        } else {
            resultEl.className = 'action-result error';
            resultEl.textContent = '\u2717 ' + (data.message || data.error || 'HTTP ' + resp.status);
        }
    } catch (err) {
        resultEl.className = 'action-result error';
        resultEl.textContent = '\u2717 Network error: ' + err.message;
    }
    document.querySelectorAll('.action-btn').forEach(function(b) { b.disabled = false; });
    setTimeout(function() { resultEl.className = 'action-result'; resultEl.textContent = ''; }, 8000);
}
</script>
</body>
</html>
