<?php
/**
 * household_apk/index.php — the Household app for Android (APK / WebView), phones and tablets.
 * Folder sits next to login.php. Point the APK to:  https://household.mclcares.com/household_apk/
 *
 *  - Not signed in  → phone-sized sign-in (same accounts as the website, via /login_process.php)
 *  - Signed in      → the app: Home · Residents · Scan · Households · Assistance
 *                     encoders / admins can add households and members, edit residents and give assistance
 *                     (saved by the website's own /backend/residents/add.php and /backend/assistance/received.php,
 *                      so the same rules and audit log apply)
 *                     House Location: pin + photo of a house, saved by /backend/pages/map_editor.php
 *  - ?logout=1      → signs out (same as /logout.php) and opens https://household.mclcares.com/
 *  - ?api=…         → JSON for the app (read only) — api/<name>.php
 * It also sets the "hh_app" cookie, so the QR scanner knows it runs inside the app.
 *
 *   inc/helpers.php   shared PHP helpers (names, ages, photos, voter match, photo upload)
 *   inc/api.php       ?api=… → api/<name>.php (meta, news, stats, residents, person, households,
 *                     household, heads, lookup, assistance, photo, locations, location)
 *   views/app.php     the app page        assets/app.css, assets/app.js
 *   views/login.php   the sign-in page    assets/login.css, assets/login.js
 */
date_default_timezone_set('Asia/Manila');
const APK_ROOT = __DIR__;                 // this folder
const APK_SITE = __DIR__ . '/..';         // the Household site (includes/, assets/, …)
require_once __DIR__ . '/../includes/config.php';
if (session_status() === PHP_SESSION_NONE) session_start();

const APK_HOME    = '/household_apk/';
const APK_SCANNER = '/household_scanner/index.php';
const APK_AFTER_LOGOUT = 'https://household.mclcares.com/';   // where "Sign out" goes

// Mark this phone as "app mode" (1 year)
if (($_COOKIE['hh_app'] ?? '') !== '1') {
    setcookie('hh_app', '1', ['expires' => time() + 31536000, 'path' => '/', 'samesite' => 'Lax', 'secure' => !empty($_SERVER['HTTPS'])]);
}

header('Cache-Control: no-cache, no-store, must-revalidate');
header('Pragma: no-cache');
header('X-LiteSpeed-Cache-Control: no-cache');

/* ── Sign out (same steps as /logout.php) ─────────────────────────── */
if (isset($_GET['logout'])) {
    try {
        $db = getDB();
        $db->exec("SET time_zone = '+08:00'");
        if (isset($_SESSION['user_id'])) {
            if (!empty($_SESSION['session_token'])) {
                $db->prepare("UPDATE user_sessions SET is_active = 0 WHERE user_id = ? AND session_token = ?")
                   ->execute([$_SESSION['user_id'], $_SESSION['session_token']]);
            } else {
                $db->prepare("UPDATE user_sessions SET is_active = 0 WHERE user_id = ? AND is_active = 1 ORDER BY last_seen DESC LIMIT 1")
                   ->execute([$_SESSION['user_id']]);
            }
        }
    } catch (Throwable $e) {
        // not fatal: the session is ended below anyway
    }
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
    }
    session_destroy();
    header('Location: ' . APK_AFTER_LOGOUT);
    exit;
}

require __DIR__ . '/inc/helpers.php';
require __DIR__ . '/inc/api.php';

// Assets with a version stamp, so the app picks up changes right away
$asset = function (string $f): string {
    return htmlspecialchars(APK_HOME . $f . '?v=' . (@filemtime(__DIR__ . '/' . $f) ?: '1'));
};

/* ── App data ─────────────────────────────────────────────────────── */
if (isset($_GET['api'])) apk_api((string)$_GET['api']);

/* ── Already signed in → the app ──────────────────────────────────── */
if (!empty($_SESSION['user_id'])) {
    if (isset($_GET['check'])) { header('Location: ' . APK_HOME); exit; }   // used by the sign-in page when the app comes back to the front
    $canEdit  = in_array($_SESSION['role'] ?? '', ['encoder', 'admin'], true);
    // House locations are saved by the website's Map Editor, which asks for this key
    if ($canEdit && empty($_SESSION['map_token'])) $_SESSION['map_token'] = bin2hex(random_bytes(16));
    $userName = trim(($_SESSION['first_name'] ?? '') . ' ' . ($_SESSION['last_name'] ?? '')) ?: (string)($_SESSION['username'] ?? '');
    require __DIR__ . '/views/app.php';
    exit;
}

$notice = '';
if (isset($_GET['out']))     $notice = 'You have signed out.';
if (isset($_GET['expired'])) $notice = 'Your session has ended. Please sign in again.';

require __DIR__ . '/views/login.php';
