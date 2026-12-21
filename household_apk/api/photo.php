<?php
defined('APK_ROOT') || exit;   // part of household_apk/index.php — not opened on its own
/* ?api=photo  — runs inside apk_api() (inc/api.php): $db, $lim, $off are ready */
apk_photoUpload($db);   // POST: upload / remove a resident's photo
