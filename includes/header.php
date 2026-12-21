<?php
// includes/header.php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require_once __DIR__ . '/config.php';
$db = getDB();
$db->exec("SET time_zone = '+08:00'");

if (!isset($_SESSION['username'])) {
    header('Location: /login.php');
    exit;
}
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Cache-Control: post-check=0, pre-check=0', false);
header('Pragma: no-cache');
header('Expires: Sat, 01 Jan 2000 00:00:00 GMT');
$username    = $_SESSION['username']        ?? 'Guest';
$role        = $_SESSION['role']            ?? 'viewer';
$firstName   = trim($_SESSION['first_name'] ?? '');
$lastName    = trim($_SESSION['last_name']  ?? '');
$userImage   = $_SESSION['profile_image']   ?? '';
$cleanImage  = !empty($userImage) ? 'uploads/' . ltrim($userImage, '/') : '';
$imgSrc      = '/uploads/' . ($userImage ? ltrim($userImage, '/') : '');
$displayName = trim("$firstName $lastName") ?: $username;
$initials    = ($firstName !== '' && $lastName !== '')
    ? strtoupper($firstName[0] . $lastName[0])
    : strtoupper(substr($displayName, 0, 2));
$roleLabel = match ($role) {
    'admin'   => 'Administrator',
    'encoder' => 'Encoder',
    'viewer'  => 'Viewer',
    default   => ucfirst($role),
};
$roleBadgeClass = match ($role) {
    'admin'   => 'badge-admin',
    'encoder' => 'badge-encoder',
    default   => 'badge-viewer',
};
$canEdit = in_array($role, ['admin', 'encoder']);
$isAdmin = $role === 'admin';
// ── Fetch active online users ──
try {
    $cutoff = date('Y-m-d H:i:s', strtotime('-30 minutes'));
    $onlineStmt = $db->prepare("
        SELECT DISTINCT u.id, u.username, u.first_name, u.last_name, u.role, u.profile_image
        FROM user_sessions us
        JOIN users u ON us.user_id = u.id
        WHERE us.last_seen >= ?
          AND us.is_active = 1
          AND us.revoked = 0
        ORDER BY us.last_seen DESC
    ");
    $onlineStmt->execute([$cutoff]);
    $onlineUsers = $onlineStmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {
    $onlineUsers = [];
}
?>