<?php
// DIAGNOSTIC SCRIPT — read-only, changes nothing in your database.
//
// HOW TO USE:
// 1. Copy this file into the SAME folder as your api.php / auth.php / config.php
//    (the /api folder).
// 2. Open it in your browser, e.g. http://localhost/your-app-folder/api/diagnose.php
// 3. Read the report, or paste the output back here so I can tell you exactly
//    which rows to fix/delete.
// 4. Delete this file when you're done — it's a debugging tool, not part of
//    the app.

define('APP_ENTRY', true);
require __DIR__ . '/config.php';

header('Content-Type: text/plain; charset=utf-8');

function money($n) { return number_format((float)$n, 2); }

echo "=========================================\n";
echo " EXPENSE TOTAL DIAGNOSTIC\n";
echo "=========================================\n\n";

// 1. The raw number the Dashboard / contract-amount check both rely on.
$rawTotal = $pdo->query("SELECT COALESCE(SUM(qty * unit_cost), 0) FROM expenses")->fetchColumn();
echo "1) SUM(qty * unit_cost) across ALL expense rows (this is the ~1,866,463 figure):\n";
echo "   " . money($rawTotal) . "\n\n";

// 2. Split into linked-to-a-real-billing vs orphaned/unlinked.
$orphanTotal = $pdo->query("
    SELECT COALESCE(SUM(e.qty * e.unit_cost), 0)
    FROM expenses e
    LEFT JOIN billings b ON e.billing_id = b.id
    WHERE e.billing_id IS NULL OR b.id IS NULL
")->fetchColumn();
$linkedTotal = $rawTotal - $orphanTotal;

echo "2) Split of that total:\n";
echo "   Linked to a real, existing billing:  " . money($linkedTotal) . "  <-- should be close to your 541k\n";
echo "   Unlinked / orphaned (no valid billing): " . money($orphanTotal) . "\n\n";

// 3. Check for legacy columns that might be feeding the frontend a stale number
//    even on rows that ARE correctly linked.
$cols = $pdo->query("SHOW COLUMNS FROM expenses")->fetchAll(PDO::FETCH_COLUMN);
echo "3) Columns actually present on the expenses table:\n";
echo "   " . implode(', ', $cols) . "\n\n";

$legacyCols = array_intersect(['total_cost', 'material_cost', 'labor_cost', 'labor_pct', 'equipment_cost'], $cols);
if ($legacyCols) {
    echo "   NOTE: found legacy column(s): " . implode(', ', $legacyCols) . "\n";
    echo "   The frontend prefers 'total_cost' over qty*unit_cost when present.\n";
    echo "   Checking for rows where total_cost disagrees with qty*unit_cost...\n\n";

    if (in_array('total_cost', $cols)) {
        $stmt = $pdo->query("
            SELECT id, project_id, billing_id, description, qty, unit_cost, total_cost,
                   (qty * unit_cost) AS computed
            FROM expenses
            WHERE total_cost IS NOT NULL
              AND total_cost != 0
              AND ABS(total_cost - (qty * unit_cost)) > 0.01
            ORDER BY total_cost DESC
        ");
        $mismatches = $stmt->fetchAll();
        echo "   Rows where total_cost != qty*unit_cost: " . count($mismatches) . "\n";
        foreach ($mismatches as $m) {
            echo "     id={$m['id']} project_id={$m['project_id']} billing_id=" . ($m['billing_id'] ?? 'NULL')
               . " desc=\"{$m['description']}\" qty={$m['qty']} unit_cost={$m['unit_cost']}"
               . " total_cost={$m['total_cost']} (computed={$m['computed']})\n";
        }
    }
} else {
    echo "   No legacy cost columns found — total_cost/material_cost etc. don't exist here.\n";
}
echo "\n";

// 4. List the actual orphaned/unlinked rows, biggest first — these are your
//    prime suspects for the discrepancy.
echo "4) Orphaned / unlinked expense rows (biggest amount first):\n";
$rows = $pdo->query("
    SELECT e.id, e.project_id, e.billing_id, e.description, e.expense_date,
           e.qty, e.unit_cost, (e.qty * e.unit_cost) AS amount
    FROM expenses e
    LEFT JOIN billings b ON e.billing_id = b.id
    WHERE e.billing_id IS NULL OR b.id IS NULL
    ORDER BY amount DESC
")->fetchAll();

if (!$rows) {
    echo "   None found — orphaned/unlinked rows are NOT the cause of the discrepancy.\n";
    echo "   (Look at section 3 above instead.)\n";
} else {
    foreach ($rows as $r) {
        echo "   id={$r['id']} project_id={$r['project_id']} billing_id=" . ($r['billing_id'] ?? 'NULL')
           . " date={$r['expense_date']} desc=\"{$r['description']}\""
           . " qty={$r['qty']} unit_cost={$r['unit_cost']} amount=" . money($r['amount']) . "\n";
    }
}

echo "\n=========================================\n";
echo " END OF REPORT\n";
echo "=========================================\n";
