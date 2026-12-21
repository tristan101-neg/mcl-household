<?php
defined('MCL_APP') || exit;   // part of mcl_scanner/index.php — not opened on its own
/* Sends ?img / ?find / ?dash / ?save / ?fields / ?saveall / ?lookup to its file in api/.
   Same order as before; each request ends there. */
foreach ([
    'img'     => 'img.php',
    'find'    => 'find.php',
    'dash'    => 'dash.php',
    'save'    => 'save.php',
    'fields'  => 'edit_all.php',
    'saveall' => 'edit_all.php',
    'lookup'  => 'lookup.php',
] as $key => $file) {
    if (isset($_GET[$key])) { require dirname(__DIR__) . '/api/' . $file; exit; }
}
