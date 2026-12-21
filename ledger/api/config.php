<?php
// This file must only be reached via `require` from api.php or auth.php, which
// define APP_ENTRY first. Blocks anyone from hitting config.php directly.
if (!defined('APP_ENTRY')) {
    http_response_code(403);
    exit('Direct access not permitted.');
}

// ---------------------------------------------------------------
// Error handling — log everything, but never let a stray PHP notice/
// warning/fatal print raw HTML into what's supposed to be a JSON
// response. That's what makes fetch() calls look like they "failed"
// client-side even though the server responded 200: app.js gets HTML
// instead of JSON and throws "Invalid JSON returned" trying to parse it.
// ---------------------------------------------------------------
error_reporting(E_ALL);
ini_set('display_errors', '0');   // never echo errors to the browser
ini_set('log_errors', '1');       // do log them server-side (see your PHP error_log)

register_shutdown_function(function () {
    $err = error_get_last();
    if ($err && in_array($err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
        error_log("Fatal error: {$err['message']} in {$err['file']}:{$err['line']}");
        if (!headers_sent()) {
            http_response_code(500);
            header('Content-Type: application/json');
        }
        // Still valid JSON even if output already started — the frontend's
        // JSON.parse will get a clean object instead of a stray HTML fragment.
        echo json_encode(['error' => 'Server error. Check the PHP error log for details.']);
    }
});

// ---------------------------------------------------------------
// Database connection settings for a default local XAMPP install.
// Change these only if your MySQL setup is different.
// ---------------------------------------------------------------
$DB_HOST = "localhost";
$DB_NAME = "u562908097_ledger";
$DB_USER = "u562908097_ledger";
$DB_PASS = "Ledger_12345"; // default XAMPP MySQL root password is blank
// SECURITY NOTE: a blank root password is fine for local development only.
// If this app is ever exposed beyond your own machine, create a dedicated
// MySQL user with a real password and least-privilege access instead.

// ---------------------------------------------------------------
// Session save path — some shared hosts restrict or don't provide a
// writable default session directory, which silently breaks session
// persistence: PHP starts a "new" session on every request instead of
// resuming the old one, so anything stored in $_SESSION (like the login
// user or CSRF token) never survives from one request to the next. This
// explicitly points sessions at a folder we control and can verify is
// writable, one level above the web-servable /api folder.
// ---------------------------------------------------------------
if (session_status() === PHP_SESSION_NONE) {
    $sessionPath = __DIR__ . '/../sessions';
    if (!is_dir($sessionPath)) {
        @mkdir($sessionPath, 0700, true);
    }
    if (is_dir($sessionPath) && is_writable($sessionPath)) {
        session_save_path($sessionPath);
    } else {
        error_log("Session path {$sessionPath} is missing or not writable — falling back to PHP's default session save path.");
    }

    // ---------------------------------------------------------------
    // Session cookie hardening — must happen BEFORE session_start().
    // ---------------------------------------------------------------
    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['SERVER_PORT'] ?? '') === '443');

    session_set_cookie_params([
        'lifetime' => 0,          // expires when the browser closes
        'path'     => '/',
        'httponly' => true,       // JavaScript can't read the session cookie (XSS mitigation)
        'samesite' => 'Lax',      // cross-site requests (e.g. an <img>/<form> on another site) won't carry this cookie
        'secure'   => $isHttps,   // only sent over HTTPS when HTTPS is actually in use
    ]);
    session_start();

    // Idle timeout: sign the user out automatically after 45 minutes of inactivity.
    $idleLimit = 45 * 60;
    if (!empty($_SESSION['user']) && !empty($_SESSION['last_activity']) && (time() - $_SESSION['last_activity']) > $idleLimit) {
        $_SESSION = [];
        session_destroy();
        session_start();
    }
    $_SESSION['last_activity'] = time();

    // CSRF token — generated once per session and handed to the frontend by
    // auth.php's login/check responses. api.php requires it (via the
    // X-CSRF-Token header) on every state-changing request. SameSite=Lax
    // cookies already block most cross-site POSTs, but this covers the gap
    // (e.g. a same-site XSS elsewhere, or a Lax-ignoring browser quirk)
    // without costing normal same-origin usage anything.
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }

    // TEMPORARY DIAGNOSTIC — remove this line once sessions are confirmed
    // to be persisting correctly. Check your PHP error log after logging in
    // and again right before an action that fails, and compare the session
    // IDs: if they differ, sessions are not persisting between requests.
    error_log('SESSION ID: ' . session_id() . ' | user=' . ($_SESSION['user'] ?? 'none') . ' | CSRF: ' . ($_SESSION['csrf_token'] ?? 'MISSING'));
}

// ---------------------------------------------------------------
// Baseline security headers for every API response.
// ---------------------------------------------------------------
header("X-Content-Type-Options: nosniff");
header("X-Frame-Options: DENY");
header("Referrer-Policy: same-origin");

try {
    $pdo = new PDO(
        "mysql:host={$DB_HOST};dbname={$DB_NAME};charset=utf8mb4",
        $DB_USER,
        $DB_PASS,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]
    );
} catch (PDOException $e) {
    // Log the real error server-side only — never send DB details (host, schema,
    // driver internals) back to the browser, since that's information an attacker
    // could use and is none of a normal user's business.
    error_log("DB connection failed: " . $e->getMessage());
    http_response_code(500);
    header("Content-Type: application/json");
    echo json_encode(["error" => "Database connection failed. Make sure MySQL is running in XAMPP and that you imported database/schema.sql."]);
    exit;
}

header("Content-Type: application/json");