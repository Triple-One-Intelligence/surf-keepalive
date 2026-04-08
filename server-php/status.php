<?php
// Public JSON endpoint consumed by keepalive-sh/check.sh.
// Reports whether the SURF workspace currently has any active reservation
// and, if so, who holds it and when it expires.
//
// No authentication — designed to be polled from a remote machine over HTTPS.

require_once __DIR__ . '/config.php';

header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');

// Drop reservations that ended more than an hour ago.
$conn->query("DELETE FROM server_reservations WHERE end_time < DATE_SUB(NOW(), INTERVAL 1 HOUR)");

$stmt = $conn->prepare(
    "SELECT r.end_time, u.full_name
       FROM server_reservations r
       JOIN users u ON r.user_id = u.id
      WHERE r.start_time <= NOW() AND r.end_time > NOW()
      ORDER BY r.end_time DESC"
);
$stmt->execute();
$rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

if (!empty($rows)) {
    $now = time();
    $reservations = [];
    foreach ($rows as $r) {
        $endTs = strtotime($r['end_time']);
        $reservations[] = [
            'reserved_by'       => $r['full_name'],
            'end_time'          => date('c', $endTs),
            'remaining_minutes' => max(0, (int)round(($endTs - $now) / 60)),
        ];
    }
    echo json_encode(['alive' => true, 'reservations' => $reservations]);
} else {
    echo json_encode(['alive' => false, 'reservations' => []]);
}

$conn->close();
