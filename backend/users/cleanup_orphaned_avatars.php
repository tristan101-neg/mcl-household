<?php
// backend/users/cleanup_orphaned_avatars.php
//
// One-time cleanup: deletes files in uploads/ that are no longer referenced
// by any row in `users` or `user_sessions`. Run once (browser or CLI), check
// the output, then DELETE THIS FILE — it's destructive and shouldn't stay
// reachable on a live server.

require_once __DIR__ . '/../../includes/config.php';
$pdo = getDB();

$uploadDir = __DIR__ . '/uploads/';

if (!is_dir($uploadDir)) {
    die("Upload directory not found: $uploadDir\n");
}

// Collect every filename currently referenced in the DB
$referenced = [];

foreach ($pdo->query("SELECT profile_image FROM users WHERE profile_image IS NOT NULL AND profile_image != ''") as $row) {
    $referenced[$row['profile_image']] = true;
}
foreach ($pdo->query("SELECT profile_image FROM user_sessions WHERE profile_image IS NOT NULL AND profile_image != ''") as $row) {
    $referenced[$row['profile_image']] = true;
}

$deleted = [];
$kept    = 0;

foreach (scandir($uploadDir) as $file) {
    if ($file === '.' || $file === '..') continue;
    if (!is_file($uploadDir . $file)) continue;

    if (!isset($referenced[$file])) {
        if (@unlink($uploadDir . $file)) {
            $deleted[] = $file;
        }
    } else {
        $kept++;
    }
}

$isCli = (php_sapi_name() === 'cli');
$nl = $isCli ? "\n" : "<br>";

echo "Deleted " . count($deleted) . " orphaned file(s):" . $nl;
foreach ($deleted as $f) {
    echo " - " . htmlspecialchars($f) . $nl;
}
echo "Kept " . $kept . " referenced file(s)." . $nl;