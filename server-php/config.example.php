<?php
// =============================================================================
// surf-keepalive — server-php configuration
// Copy this file to config.php and fill in your own values.
// config.php is gitignored — never commit real credentials.
// =============================================================================

// --- Database (MySQL / MariaDB) ---------------------------------------------
define('DB_HOST', 'localhost');
define('DB_PORT', 3306);
define('DB_NAME', 'surf_keepalive');
define('DB_USER', 'changeme');
define('DB_PASS', 'changeme');

// --- SURF Research Cloud API ------------------------------------------------
// Get the token from your SURF Research Cloud user profile.
// Get the workspace UUID from the workspaces list (the dashboard's Health tab
// will print all workspaces visible to your token if the configured ID is wrong).
define('SURF_API_BASE',     'https://gw.live.surfresearchcloud.nl/v1/workspace');
define('SURF_API_TOKEN',    '');                  // e.g. "abcdef0123..."
define('SURF_WORKSPACE_ID', '');                  // workspace UUID

// --- Session / cookie -------------------------------------------------------
// Set this to the domain you serve the dashboard from, or leave empty to let
// PHP infer it from the current request.
define('COOKIE_DOMAIN', '');

// Reservation limits (hours)
define('RESERVATION_MIN_HOURS', 0.5);
define('RESERVATION_MAX_HOURS', 6);

// --- Bootstrap --------------------------------------------------------------
$conn = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME, DB_PORT);
if ($conn->connect_error) {
    http_response_code(500);
    die('Database connection failed');
}
$conn->set_charset('utf8mb4');
