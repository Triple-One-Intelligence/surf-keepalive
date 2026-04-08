<?php
// JSON API for the SURF Research Cloud workspace dashboard.
//
// Authentication:
//   - Browser sessions: requireLogin via auth.php.
//   - Scripts/CLI:      send `Authorization: Bearer <token>` or `X-Api-Token: <token>`
//                       (token created via surf_token.php).
//
// Routes (?action=...):
//   resume               POST   resume the workspace
//   pause                POST   pause  the workspace
//   status               GET    return the SURF API status payload
//   reserve              POST   {hours: float}            create a reservation + auto-resume
//   reservations         GET                              list active/upcoming reservations
//   cancel_reservation   POST   {id: int}                 cancel a reservation
//   extend_reservation   POST   {id: int, hours: float}   extend an existing reservation

require_once __DIR__ . '/auth.php';

ini_set('display_errors', 0);
error_reporting(0);
header('Content-Type: application/json');

// --- Authenticate -----------------------------------------------------------
$authenticated_user_id = null;

if (isLoggedIn()) {
    $authenticated_user_id = currentUserId();
} else {
    $authHeader = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['HTTP_X_API_TOKEN'] ?? '';
    $tokenRaw   = '';
    if (preg_match('/^Bearer\s+(.+)$/i', $authHeader, $m)) {
        $tokenRaw = $m[1];
    } elseif (!empty($_SERVER['HTTP_X_API_TOKEN'])) {
        $tokenRaw = $_SERVER['HTTP_X_API_TOKEN'];
    }
    if ($tokenRaw === '') {
        http_response_code(401);
        echo json_encode(['error' => 'Not authenticated']);
        exit;
    }
    $tokenHash = hash('sha256', $tokenRaw);
    $stmt = $conn->prepare('SELECT user_id FROM api_tokens WHERE token_hash = ?');
    $stmt->bind_param('s', $tokenHash);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$row) {
        http_response_code(401);
        echo json_encode(['error' => 'Invalid API token']);
        exit;
    }
    $authenticated_user_id = (int)$row['user_id'];
    $upd = $conn->prepare('UPDATE api_tokens SET last_used_at = NOW() WHERE token_hash = ?');
    $upd->bind_param('s', $tokenHash);
    $upd->execute();
    $upd->close();
}

// --- Route ------------------------------------------------------------------
$action = $_GET['action'] ?? '';
switch ($action) {
    case 'resume':              handleResume($conn, $authenticated_user_id); break;
    case 'pause':               handlePause($conn, $authenticated_user_id); break;
    case 'status':              handleStatus($conn, $authenticated_user_id); break;
    case 'reserve':             handleReserve($conn, $authenticated_user_id); break;
    case 'reservations':        handleGetReservations($conn, $authenticated_user_id); break;
    case 'cancel_reservation':  handleCancelReservation($conn, $authenticated_user_id); break;
    case 'extend_reservation':  handleExtendReservation($conn, $authenticated_user_id); break;
    default:
        http_response_code(400);
        echo json_encode(['error' => 'Unknown action']);
}

// --- Helpers ----------------------------------------------------------------
function surfApiCall($method, $path, $body = null) {
    $url = rtrim(SURF_API_BASE, '/') . $path;
    $ch  = curl_init($url);
    $headers = ['Authorization: ' . SURF_API_TOKEN, 'Expect: '];
    if ($body !== null) { $headers[] = 'Content-Type: application/json'; }
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST  => $method,
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_POSTFIELDS     => $body,
        CURLOPT_TIMEOUT        => 30,
    ]);
    $response = curl_exec($ch);
    $code     = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return [$code, $response];
}

function logAction($conn, $userId, $action, $result) {
    $stmt = $conn->prepare('INSERT INTO surf_log (user_id, action, result) VALUES (?, ?, ?)');
    $stmt->bind_param('iss', $userId, $action, $result);
    $stmt->execute();
    $stmt->close();
}

function cleanupExpired($conn) {
    $conn->query("DELETE FROM server_reservations WHERE end_time < DATE_SUB(NOW(), INTERVAL 1 HOUR)");
}

function requirePost() {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        echo json_encode(['error' => 'POST required']);
        return false;
    }
    return true;
}

// --- Handlers ---------------------------------------------------------------
function handleResume($conn, $userId) {
    if (!requirePost()) return;
    [$code, $response] = surfApiCall('POST', '/workspaces/' . SURF_WORKSPACE_ID . '/actions/resume/', '{}');
    logAction($conn, $userId, 'resume', "http_$code");
    if ($code >= 200 && $code < 300) {
        echo json_encode(['status' => 'ok', 'message' => 'Server resuming']);
    } elseif ($code == 400) {
        echo json_encode(['status' => 'ok', 'message' => 'Server may already be running', 'detail' => json_decode($response, true)]);
    } else {
        http_response_code(502);
        echo json_encode(['status' => 'error', 'http_code' => $code, 'response' => $response]);
    }
}

function handlePause($conn, $userId) {
    if (!requirePost()) return;
    [$code, $response] = surfApiCall('POST', '/workspaces/' . SURF_WORKSPACE_ID . '/actions/pause/', '{}');
    logAction($conn, $userId, 'pause', "http_$code");
    if ($code >= 200 && $code < 300) {
        echo json_encode(['status' => 'ok', 'message' => 'Server pausing']);
    } elseif ($code == 400) {
        echo json_encode(['status' => 'ok', 'message' => 'Server may already be paused', 'detail' => json_decode($response, true)]);
    } else {
        http_response_code(502);
        echo json_encode(['status' => 'error', 'http_code' => $code, 'response' => $response]);
    }
}

function handleStatus($conn, $userId) {
    [$code, $response] = surfApiCall('GET', '/workspaces/' . SURF_WORKSPACE_ID . '/');
    logAction($conn, $userId, 'status', "http_$code");
    if ($code == 200) {
        $data = json_decode($response, true);
        echo json_encode([
            'status'          => $data['status'] ?? 'unknown',
            'name'            => $data['name'] ?? '',
            'allowed_actions' => $data['allowed_actions'] ?? [],
        ]);
    } else {
        http_response_code(502);
        echo json_encode(['status' => 'error', 'http_code' => $code]);
    }
}

function handleReserve($conn, $userId) {
    if (!requirePost()) return;
    $input = json_decode(file_get_contents('php://input'), true);
    $hours = isset($input['hours']) ? (float)$input['hours'] : 0;

    if ($hours < RESERVATION_MIN_HOURS || $hours > RESERVATION_MAX_HOURS) {
        http_response_code(400);
        echo json_encode(['error' => 'Hours must be between ' . RESERVATION_MIN_HOURS . ' and ' . RESERVATION_MAX_HOURS]);
        return;
    }

    $startTime = date('Y-m-d H:i:s');
    $endTime   = date('Y-m-d H:i:s', time() + (int)($hours * 3600));

    // Replace any existing active reservation by the same user.
    $del = $conn->prepare('DELETE FROM server_reservations WHERE user_id = ? AND end_time > NOW()');
    $del->bind_param('i', $userId);
    $del->execute();
    $del->close();

    $stmt = $conn->prepare('INSERT INTO server_reservations (user_id, start_time, end_time) VALUES (?, ?, ?)');
    $stmt->bind_param('iss', $userId, $startTime, $endTime);
    $stmt->execute();
    $newId = $stmt->insert_id;
    $stmt->close();

    cleanupExpired($conn);
    logAction($conn, $userId, 'reserve', "reserved {$hours}h until $endTime");

    [$rCode] = surfApiCall('POST', '/workspaces/' . SURF_WORKSPACE_ID . '/actions/resume/', '{}');
    $resumed = ($rCode >= 200 && $rCode < 400);
    logAction($conn, $userId, 'auto_resume', "http_$rCode");

    echo json_encode([
        'status'         => 'ok',
        'id'             => $newId,
        'start_time'     => $startTime,
        'end_time'       => $endTime,
        'server_resumed' => $resumed,
    ]);
}

function handleGetReservations($conn, $userId) {
    cleanupExpired($conn);
    $stmt = $conn->prepare(
        'SELECT r.id, r.user_id, u.full_name, r.start_time, r.end_time, r.created_at
           FROM server_reservations r
           JOIN users u ON r.user_id = u.id
          WHERE r.end_time > NOW()
          ORDER BY r.start_time ASC'
    );
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    $now = time();
    foreach ($rows as &$row) {
        $end   = strtotime($row['end_time']);
        $start = strtotime($row['start_time']);
        $row['remaining_minutes'] = max(0, (int)round(($end - $now) / 60));
        $row['is_active']         = ($start <= $now && $end > $now);
        $row['is_own']            = ((int)$row['user_id'] === (int)$userId);
    }
    echo json_encode(['reservations' => $rows]);
}

function handleCancelReservation($conn, $userId) {
    if (!requirePost()) return;
    $input = json_decode(file_get_contents('php://input'), true);
    $id    = (int)($input['id'] ?? 0);

    $stmt = $conn->prepare('SELECT user_id FROM server_reservations WHERE id = ?');
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$row) {
        http_response_code(404);
        echo json_encode(['error' => 'Reservation not found']);
        return;
    }
    // Allow admins to cancel anyone; users can only cancel their own.
    if ((int)$row['user_id'] !== (int)$userId && !isAdmin()) {
        http_response_code(403);
        echo json_encode(['error' => 'Forbidden']);
        return;
    }

    $del = $conn->prepare('DELETE FROM server_reservations WHERE id = ?');
    $del->bind_param('i', $id);
    $del->execute();
    $del->close();
    logAction($conn, $userId, 'cancel_reservation', "cancelled #$id");
    echo json_encode(['status' => 'ok']);
}

function handleExtendReservation($conn, $userId) {
    if (!requirePost()) return;
    $input      = json_decode(file_get_contents('php://input'), true);
    $id         = (int)($input['id'] ?? 0);
    $extraHours = (float)($input['hours'] ?? 0);

    if ($extraHours < RESERVATION_MIN_HOURS || $extraHours > RESERVATION_MAX_HOURS) {
        http_response_code(400);
        echo json_encode(['error' => 'Extension must be between ' . RESERVATION_MIN_HOURS . ' and ' . RESERVATION_MAX_HOURS . ' hours']);
        return;
    }

    $stmt = $conn->prepare('SELECT user_id, start_time, end_time FROM server_reservations WHERE id = ?');
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$row) {
        http_response_code(404);
        echo json_encode(['error' => 'Reservation not found']);
        return;
    }
    if ((int)$row['user_id'] !== (int)$userId) {
        http_response_code(403);
        echo json_encode(['error' => 'Can only extend your own reservations']);
        return;
    }

    $newEnd     = date('Y-m-d H:i:s', strtotime($row['end_time']) + (int)($extraHours * 3600));
    $totalHours = (strtotime($newEnd) - strtotime($row['start_time'])) / 3600;
    if ($totalHours > RESERVATION_MAX_HOURS) {
        http_response_code(400);
        echo json_encode(['error' => 'Total reservation cannot exceed ' . RESERVATION_MAX_HOURS . ' hours']);
        return;
    }

    $upd = $conn->prepare('UPDATE server_reservations SET end_time = ? WHERE id = ?');
    $upd->bind_param('si', $newEnd, $id);
    $upd->execute();
    $upd->close();
    logAction($conn, $userId, 'extend_reservation', "extended #$id by {$extraHours}h to $newEnd");
    echo json_encode(['status' => 'ok', 'new_end_time' => $newEnd]);
}
