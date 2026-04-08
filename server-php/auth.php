<?php
// Minimal session-based auth for the dashboard.
// Loads $conn from config.php and exposes a few helpers.

require_once __DIR__ . '/config.php';

if (session_status() === PHP_SESSION_NONE) {
    $cookieParams = [
        'lifetime' => 0,
        'path'     => '/',
        'secure'   => !empty($_SERVER['HTTPS']),
        'httponly' => true,
        'samesite' => 'Lax',
    ];
    if (defined('COOKIE_DOMAIN') && COOKIE_DOMAIN !== '') {
        $cookieParams['domain'] = COOKIE_DOMAIN;
    }
    session_set_cookie_params($cookieParams);
    session_start();
}

function isLoggedIn() {
    return isset($_SESSION['user_id']);
}

function isAdmin() {
    return !empty($_SESSION['is_admin']);
}

function requireLogin() {
    if (!isLoggedIn()) {
        header('Location: login.php');
        exit;
    }
}

function currentUserId() {
    return $_SESSION['user_id'] ?? null;
}
