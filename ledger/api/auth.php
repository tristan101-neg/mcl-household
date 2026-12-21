<?php

define('APP_ENTRY', true);

// NOTE: session_start() happens inside config.php (with hardened cookie params).
// config.php lives in this same /api folder alongside auth.php.
require __DIR__ . "/config.php";

$input = json_decode(file_get_contents("php://input"), true) ?? [];
$action = $input["action"] ?? ($_GET["action"] ?? "");

if ($action === "login") {

    $username = trim($input["username"] ?? "");
    $password = trim($input["password"] ?? "");

    if ($username === "" || $password === "") {
        http_response_code(400);
        echo json_encode([
            "error" => "Username and password are required."
        ]);
        exit;
    }

    // Lockout columns (failed_attempts, locked_until) may not exist yet if the DB
    // migration hasn't been run — fall back gracefully so login still works either
    // way; lockout just won't be enforced until the migration is applied.
    $hasLockoutColumns = true;
    try {
        $stmt = $pdo->prepare(
            "SELECT id, username, password_hash, failed_attempts, locked_until
             FROM users
             WHERE username = ?
             LIMIT 1"
        );
        $stmt->execute([$username]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        // Missing lockout columns (or some other issue with that query) — retry
        // without them. This fallback gets its own try/catch: if it fails too
        // (e.g. the `users` table doesn't exist at all yet), we still want a
        // clean JSON error instead of an uncaught exception.
        $hasLockoutColumns = false;
        try {
            $stmt = $pdo->prepare(
                "SELECT id, username, password_hash
                 FROM users
                 WHERE username = ?
                 LIMIT 1"
            );
            $stmt->execute([$username]);
            $user = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($user) {
                $user["failed_attempts"] = 0;
                $user["locked_until"] = null;
            }
        } catch (PDOException $e2) {
            error_log("Login query failed: " . $e2->getMessage());
            http_response_code(500);
            echo json_encode([
                "error" => "Could not check login. Make sure the users table exists (import database/schema.sql)."
            ]);
            exit;
        }
    }

    // Generic message for both "no such user" and "wrong password" — telling an
    // attacker which one it was lets them enumerate valid usernames.
    $invalidMsg = "Invalid username or password.";

    // Brute-force lockout: after 5 failed attempts, lock that account for 15 minutes.
    if ($user && $hasLockoutColumns && !empty($user["locked_until"]) && strtotime($user["locked_until"]) > time()) {
        $waitMins = max(1, ceil((strtotime($user["locked_until"]) - time()) / 60));
        http_response_code(429);
        echo json_encode([
            "error" => "Too many failed attempts. Try again in about {$waitMins} minute(s)."
        ]);
        exit;
    }

    if (!$user) {
        // Run password_verify against a dummy hash anyway so a nonexistent username
        // doesn't respond noticeably faster than a real one with a wrong password.
        password_verify($password, '$2y$10$abcdefghijklmnopqrstuuIuFakeFakeFakeFakeFakeFakeFak');
        http_response_code(401);
        echo json_encode(["error" => $invalidMsg]);
        exit;
    }

    $storedHash = $user["password_hash"];
    $isValid = false;

    // Normal case: stored value is a real password_hash() hash.
    if (password_verify($password, $storedHash)) {
        $isValid = true;
    }
    // Fallback: stored value isn't a bcrypt/argon hash at all (e.g. a
    // plaintext password left over from manual test data). Accept a
    // direct match once, then immediately upgrade it to a real hash.
    elseif (
        !preg_match('/^\$2y\$|^\$2a\$|^\$argon2/', $storedHash)
        && hash_equals($storedHash, $password)
    ) {
        $isValid = true;

        $newHash = password_hash($password, PASSWORD_DEFAULT);
        $upgrade = $pdo->prepare(
            "UPDATE users SET password_hash = ? WHERE id = ?"
        );
        $upgrade->execute([$newHash, $user["id"]]);
    }

    if (!$isValid) {
        if ($hasLockoutColumns) {
            try {
                $attempts = (int)$user["failed_attempts"] + 1;
                if ($attempts >= 5) {
                    $lockUntil = date("Y-m-d H:i:s", time() + 15 * 60);
                    $upd = $pdo->prepare("UPDATE users SET failed_attempts = ?, locked_until = ? WHERE id = ?");
                    $upd->execute([$attempts, $lockUntil, $user["id"]]);
                } else {
                    $upd = $pdo->prepare("UPDATE users SET failed_attempts = ? WHERE id = ?");
                    $upd->execute([$attempts, $user["id"]]);
                }
            } catch (PDOException $e) { /* lockout columns missing — ignore, login path still works */ }
        }

        http_response_code(401);
        echo json_encode(["error" => $invalidMsg]);
        exit;
    }

    // Successful login — clear any lockout state, and regenerate the session ID to
    // prevent session fixation (an attacker who set a victim's session ID before
    // login can't reuse it afterward).
    if ($hasLockoutColumns) {
        try {
            $reset = $pdo->prepare("UPDATE users SET failed_attempts = 0, locked_until = NULL WHERE id = ?");
            $reset->execute([$user["id"]]);
        } catch (PDOException $e) { /* lockout columns missing — ignore */ }
    }
    session_regenerate_id(true);

    $_SESSION["user"] = $user["username"];

    echo json_encode([
        "ok" => true,
        "user" => $user["username"],
        "csrf" => $_SESSION['csrf_token'] ?? null
    ]);

    exit;
}

if ($action === "logout") {

    $_SESSION = [];

    session_destroy();

    echo json_encode([
        "ok" => true
    ]);

    exit;
}

if ($action === "check") {

    echo json_encode([
        "ok" => true,
        "user" => $_SESSION["user"] ?? null,
        "csrf" => $_SESSION['csrf_token'] ?? null
    ]);

    exit;
}

http_response_code(400);

echo json_encode([
    "error" => "Unknown auth action."
]);