<?php
/**
 * household.mclcares.com/mcl_scanner/index.php — MCL Cares scanner inside the Household site.
 * Opened from the landing-page login ("Open after login" → MCL). Uses the normal Household login.
 *
 *   inc/bootstrap.php     config, session, MCL database, shared helpers, login check
 *   inc/edit_helpers.php  Edit info fields + admin password check
 *   inc/api.php           sends ?find / ?lookup / ?dash / ?save / ?fields / ?saveall / ?img to api/
 *   api/*.php             one file per request
 *   views/page.php        the page (top bar, bottom nav, Home)
 *   views/dialogs.php     result sheet, dialogs, Edit info page, face camera
 *   assets/mcl.css        styles
 *   assets/mcl.js         page script
 */
define('MCL_APP', 1);
require __DIR__ . '/inc/bootstrap.php';
require __DIR__ . '/inc/edit_helpers.php';
require __DIR__ . '/inc/api.php';          // JSON and image requests end here

$userName = trim(($_SESSION['first_name'] ?? '') . ' ' . ($_SESSION['last_name'] ?? '')) ?: (string)($_SESSION['username'] ?? '');
header('Cache-Control: no-cache, no-store, must-revalidate');
header('Pragma: no-cache');

// Assets with a version stamp, so phones pick up changes right away
$asset = function (string $f): string {
    $base = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
    return htmlspecialchars($base . '/' . $f . '?v=' . (@filemtime(__DIR__ . '/' . $f) ?: '1'));
};

require __DIR__ . '/views/page.php';
