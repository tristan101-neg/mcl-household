<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

error_log("SESSION ROLE: " . ($_SESSION['role'] ?? 'NOT SET'));

if (!isset($_SESSION['role'])) {
    echo "DEBUG: role not set in session";
    exit;
}

$role = $_SESSION['role'];

if (!in_array($role, ['admin', 'encoder', 'viewer'], true)) {
    echo "DEBUG: invalid role = " . htmlspecialchars($role);
    exit;
}