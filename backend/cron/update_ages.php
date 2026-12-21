<?php
require_once __DIR__ . '/../../includes/config.php';
$db = getDB();

$affected = $db->exec("
    UPDATE persons
    SET age = TIMESTAMPDIFF(YEAR, birthday, CURDATE())
    WHERE birthday IS NOT NULL
      AND birthday != '0000-00-00'
      AND (age IS NULL OR age != TIMESTAMPDIFF(YEAR, birthday, CURDATE()))
");

echo "Ages updated: " . $affected . " records changed.\n";