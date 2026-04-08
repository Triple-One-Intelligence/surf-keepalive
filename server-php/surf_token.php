<?php
require_once __DIR__ . '/auth.php';
requireLogin();

$message  = '';
$newToken = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['generate'])) {
    $label = trim($_POST['label'] ?? 'script');
    if ($label === '') { $label = 'script'; }

    // One active token per user keeps things simple — drop the previous one.
    $del = $conn->prepare('DELETE FROM api_tokens WHERE user_id = ?');
    $del->bind_param('i', $_SESSION['user_id']);
    $del->execute();
    $del->close();

    $rawToken  = bin2hex(random_bytes(32));
    $tokenHash = hash('sha256', $rawToken);

    $stmt = $conn->prepare('INSERT INTO api_tokens (user_id, token_hash, label) VALUES (?, ?, ?)');
    $stmt->bind_param('iss', $_SESSION['user_id'], $tokenHash, $label);
    $stmt->execute();
    $stmt->close();

    $newToken = $rawToken;
    $message  = 'Token generated. Copy it now — it will not be shown again.';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['revoke'])) {
    $del = $conn->prepare('DELETE FROM api_tokens WHERE user_id = ?');
    $del->bind_param('i', $_SESSION['user_id']);
    $del->execute();
    $del->close();
    $message = 'Token revoked.';
}

$stmt = $conn->prepare('SELECT label, created_at, last_used_at FROM api_tokens WHERE user_id = ?');
$stmt->bind_param('i', $_SESSION['user_id']);
$stmt->execute();
$existing = $stmt->get_result()->fetch_assoc();
$stmt->close();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>API Token — SURF Dashboard</title>
    <link rel="stylesheet" href="style.css">
    <style>
        .token-display { background:#1a1a2e; color:#0f0; padding:15px; border-radius:8px; font-family:monospace; font-size:14px; word-break:break-all; margin:15px 0; position:relative; }
        .token-display button { position:absolute; top:10px; right:10px; background:#333; color:#fff; border:none; padding:5px 12px; border-radius:4px; cursor:pointer; }
        .token-info { background:#f0f0f0; padding:12px; border-radius:8px; margin:10px 0; }
        .token-info span { display:block; margin:4px 0; }
        .env-example { background:#f8f8f8; border-left:3px solid #4CAF50; padding:12px; font-family:monospace; font-size:13px; margin:10px 0; }
    </style>
</head>
<body>
    <nav>
        <div>
            <a href="surf_dashboard.php">SURF Dashboard</a>
            <a href="surf_token.php" class="active">API Token</a>
        </div>
        <div class="nav-user">
            <?= htmlspecialchars($_SESSION['full_name']) ?>
            | <a href="logout.php" style="color:#e74c3c;">Sign out</a>
        </div>
    </nav>

    <div class="container">
        <h1>SURF API token</h1>
        <p>Generate a personal API token to drive the workspace from a script (CLI / cron / CI).</p>

        <?php if ($message): ?><div class="message success"><?= htmlspecialchars($message) ?></div><?php endif; ?>

        <?php if ($newToken): ?>
            <div class="token-display">
                <?= htmlspecialchars($newToken) ?>
                <button onclick="navigator.clipboard.writeText('<?= htmlspecialchars($newToken) ?>').then(function(){this.textContent='Copied!'}.bind(this))">Copy</button>
            </div>
            <p>Add this to your script's <code>.env</code>:</p>
            <div class="env-example">
                SURF_DASHBOARD_API_TOKEN=<?= htmlspecialchars($newToken) ?>
            </div>
        <?php endif; ?>

        <?php if ($existing && !$newToken): ?>
            <div class="token-info">
                <span><strong>Label:</strong> <?= htmlspecialchars($existing['label']) ?></span>
                <span><strong>Created:</strong> <?= htmlspecialchars($existing['created_at']) ?></span>
                <span><strong>Last used:</strong> <?= htmlspecialchars($existing['last_used_at'] ?? 'never') ?></span>
            </div>
            <form method="POST" style="display:inline;">
                <button type="submit" name="revoke" class="btn" style="background:#e74c3c;color:#fff;"
                    onclick="return confirm('Revoke the active token? Any script using it will stop working.')">Revoke token</button>
            </form>
            <form method="POST" style="display:inline;">
                <input type="hidden" name="label" value="script">
                <button type="submit" name="generate" class="btn"
                    onclick="return confirm('This replaces your current token. Update your script afterwards.')">Generate new token</button>
            </form>
        <?php elseif (!$newToken): ?>
            <form method="POST">
                <div class="form-group">
                    <label>Label</label>
                    <input type="text" name="label" value="script" required>
                </div>
                <button type="submit" name="generate" class="btn btn-full">Generate token</button>
            </form>
        <?php endif; ?>

        <h2 style="margin-top:30px;">Usage</h2>
        <p>Send the token in either of these headers:</p>
        <div class="env-example">Authorization: Bearer &lt;token&gt;</div>
        <div class="env-example">X-Api-Token: &lt;token&gt;</div>
        <p>Example — reserve the workspace for an hour:</p>
        <div class="env-example">curl -X POST -H "Authorization: Bearer $SURF_DASHBOARD_API_TOKEN" \<br>
            &nbsp;&nbsp;&nbsp;&nbsp;-H "Content-Type: application/json" \<br>
            &nbsp;&nbsp;&nbsp;&nbsp;-d '{"hours": 1}' \<br>
            &nbsp;&nbsp;&nbsp;&nbsp;https://your-host.example.com/api_surf.php?action=reserve</div>
    </div>
</body>
</html>
