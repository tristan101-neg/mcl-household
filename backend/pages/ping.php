<?php
/**
 * backend/ping.php
 * Called by session_timeout.js when the user clicks "Stay logged in".
 * Simply touching the session resets PHP's session garbage-collection clock.
 */
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Must be logged in to ping
if (empty($_SESSION['username'])) {
    http_response_code(401);
    exit;
}

// Reset the session's last-active timestamp
$_SESSION['last_active'] = time();

header('Content-Type: application/json');
echo json_encode(['ok' => true]);